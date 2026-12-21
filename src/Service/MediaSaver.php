<?php

namespace Drupal\media_album_av_common\Service;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileExists;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\file\FileInterface;
use Drupal\file\FileRepositoryInterface;
use Drupal\media\MediaInterface;

/**
 * Unified save logic for album media, local-first.
 *
 * Single pipeline for every target scheme (private://, public://,
 * albumav://):
 * 1. Contrib presave hooks run on UNSAVED temporary entities pointing at
 *    the local staging file (realpath always valid there): EXIF rotation
 *    (exif_orientation), video thumbnail (media_thumbnails), metadata
 *    (exif). The hooks mutate the temp entities in place, exactly as if
 *    the file lived locally.
 * 2. The (possibly rotated) staging file is copied to the target scheme
 *    and the File entity is created -> fid.
 * 3. The thumbnail produced in step 1 (or provided from an export package)
 *    is copied to its target URI -> thumbnail fid.
 * 4. The Media entity referencing the fids is created.
 *
 * The service is idempotent: an existing File entity for the target URI is
 * reused instead of duplicated, so re-running an import does not create
 * duplicates.
 *
 * Heavy work (EXIF read, ffmpeg) happens OUTSIDE any entity save
 * transaction, on local staging data — never via self-HTTP on a protected
 * route, never inside the media save transaction.
 */
class MediaSaver {

  /**
   * Schemes where native presave hooks work (realpath available).
   */
  const NATIVE_HOOK_SCHEMES = ['private', 'public'];

  /**
   * The entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  /**
   * The file system service.
   *
   * @var \Drupal\Core\File\FileSystemInterface
   */
  protected $fileSystem;

  /**
   * The file repository service.
   *
   * @var \Drupal\file\FileRepositoryInterface
   */
  protected $fileRepository;

  /**
   * The logger.
   *
   * @var \Psr\Log\LoggerInterface
   */
  protected $logger;

  /**
   * When TRUE, source-reading media presave hooks are skipped.
   *
   * Used when a media entity is saved only to update a bookkeeping field
   * (e.g. the "checked" flag). Without this, contrib hooks such as
   * media_thumbnails and exif download the whole remote video again through
   * the albumav:// stream wrapper.
   *
   * @var bool
   */
  public static bool $suppressSourceReadHooks = FALSE;

  /**
   * When TRUE, the staging pipeline already ran the contrib presave hooks
   * on the local file (saveMediaFromLocal() non-deferred mode), so the
   * media presave wrappers must keep their historical behaviour on the
   * real save instead of deferring the work to the background worker.
   *
   * @var bool
   */
  public static bool $stagingProcessingDone = FALSE;

  /**
   * Constructs a MediaSaver.
   */
  public function __construct(EntityTypeManagerInterface $entity_type_manager, FileSystemInterface $file_system, FileRepositoryInterface $file_repository, LoggerChannelFactoryInterface $logger_factory) {
    $this->entityTypeManager = $entity_type_manager;
    $this->fileSystem = $file_system;
    $this->fileRepository = $file_repository;
    $this->logger = $logger_factory->get('media_album_av_common');
  }

  /**
   * Journalise via AlbumLogger (niveau par module) si dispo, sinon logger.
   */
  protected function albumLog(string $level, string $message, array $context = []): void {
    try {
      if (\Drupal::hasService('media_album_av_common.album_logger')) {
        \Drupal::service('media_album_av_common.album_logger')->log('media_album_av_common', $level, $message, $context);
        return;
      }
    }
    catch (\Throwable) {
    }
    try {
      $this->logger->log($level, $message, $context);
    }
    catch (\Throwable) {
    }
  }

  /**
   * Checks whether native presave hooks can handle a target URI.
   *
   * @param string $target_uri
   *   Destination URI (ex: private://AlbumsAV/photo.jpg).
   *
   * @return bool
   *   TRUE for private:// and public://, FALSE for albumav:// and others.
   */
  public static function usesNativeHooks(string $target_uri): bool {
    $scheme = \Drupal::service('stream_wrapper_manager')->getScheme($target_uri);
    return in_array($scheme, self::NATIVE_HOOK_SCHEMES, TRUE);
  }

  /**
   * Resolves the source field name for a media bundle.
   *
   * Same approach as media_drop UploadController::getMediaSourceField().
   *
   * @param string $bundle
   *   Media bundle id.
   *
   * @return string|null
   *   Source field name, or NULL when the bundle is unknown.
   */
  public function resolveSourceField(string $bundle): ?string {
    try {
      $media_type = $this->entityTypeManager->getStorage('media_type')->load($bundle);
    }
    catch (\Exception $e) {
      return NULL;
    }
    if (!$media_type) {
      return NULL;
    }
    return $media_type->getSource()->getConfiguration()['source_field'] ?? NULL;
  }

  /**
   * Computes the perceptual hash (pHash) of a LOCAL image file, if wanted.
   *
   * Shared by every upload entry point (Media Drop deposit page, light
   * table album upload) so the fingerprint can be calculated while the
   * file is still the local temporary upload — no re-download from the
   * target storage later. Delegates to the optional
   * media_album_av_phash submodule service and checks that the target
   * bundle actually carries the fingerprint field.
   *
   * @param string|null $local_path
   *   Local readable image path (assembled upload temp file).
   * @param string $bundle
   *   Target media bundle.
   *
   * @return string|null
   *   16-char hex fingerprint, or NULL when not computable/applicable.
   */
  public function computePhashForLocalFile(?string $local_path, string $bundle): ?string {
    if (!$local_path || !is_file($local_path)) {
      return NULL;
    }
    try {
      if (!\Drupal::moduleHandler()->moduleExists('media_album_av_phash')
        || !\Drupal::hasService('media_album_av_phash.hash')) {
        return NULL;
      }
      $definitions = \Drupal::service('entity_field.manager')
        ->getFieldDefinitions('media', $bundle);
      if (!isset($definitions['field_media_album_av_phash'])) {
        return NULL;
      }
      $hash = \Drupal::service('media_album_av_phash.hash')->hashLocalFile($local_path);
      return is_string($hash) && $hash !== '' ? strtolower($hash) : NULL;
    }
    catch (\Throwable $e) {
      $this->albumLog('warning', 'pHash computation failed for @path (@bundle): @msg.', [
        '@path' => $local_path,
        '@bundle' => $bundle,
        '@msg' => $e->getMessage(),
      ]);
      return NULL;
    }
  }

  /**
   * Loads a File entity by URI.
   *
   * @param string $uri
   *   File URI.
   *
   * @return \Drupal\file\FileInterface|null
   *   The file entity, if any.
   */
  public function loadFileByUri(string $uri): ?FileInterface {
    try {
      $files = $this->entityTypeManager->getStorage('file')->loadByProperties(['uri' => $uri]);
    }
    catch (\Exception $e) {
      return NULL;
    }
    return $files ? reset($files) : NULL;
  }

  /**
   * Loads a media entity referencing a file id on its source field.
   *
   * @param int $fid
   *   Source file id.
   * @param string $source_field
   *   Source field name.
   *
   * @return \Drupal\media\MediaInterface|null
   *   The media entity, if any.
   */
  public function loadMediaByFile(int $fid, string $source_field): ?MediaInterface {
    if ($fid <= 0 || $source_field === '') {
      return NULL;
    }
    try {
      $mids = $this->entityTypeManager->getStorage('media')->getQuery()
        ->accessCheck(FALSE)
        ->condition($source_field . '.target_id', $fid)
        ->range(0, 1)
        ->execute();
    }
    catch (\Exception $e) {
      return NULL;
    }
    if (empty($mids)) {
      return NULL;
    }
    $media = $this->entityTypeManager->getStorage('media')->load(reset($mids));
    return $media instanceof MediaInterface ? $media : NULL;
  }

  /**
   * Saves a local file to a target scheme and creates its File entity.
   *
   * Idempotent: an existing File entity for the same URI is reused.
   * Used for the albumav:// (manual) pipeline.
   *
   * @param string $local_path
   *   Local readable file path (staging dir, temporary://, ...).
   * @param string $target_uri
   *   Destination URI (ex: albumav://AlbumsAV/.../photo.jpg).
   * @param bool $replace
   *   If TRUE and a File entity already exists for the URI, the physical
   *   object is overwritten and the entity reused. If FALSE, the existing
   *   entity is returned untouched.
   *
   * @return \Drupal\file\FileInterface|null
   *   The File entity, or NULL on failure.
   */
  public function saveFile(string $local_path, string $target_uri, bool $replace = FALSE): ?FileInterface {
    if (!is_file($local_path) || !is_readable($local_path)) {
      return NULL;
    }
    // Authoritative size: the local staging copy we are about to push.
    // Core File::preSave() re-derives the size via filesize($uri), which
    // fails on S3-backed schemes (s3fs url_stat relies on its metadata
    // cache and returns FALSE for freshly written objects), leaving the
    // recorded filesize NULL — which later breaks ranged video playback.
    $size = @filesize($local_path);
    $existing = $this->loadFileByUri($target_uri);
    if ($existing && !$replace) {
      if ($size !== FALSE) {
        $this->backfillFileSize($existing, (int) $size);
      }
      return $existing;
    }
    $directory = $this->fileSystem->dirname($target_uri);
    $dir_copy = $directory;
    if (!$this->fileSystem->prepareDirectory($dir_copy, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS)) {
      $this->albumLog('error', 'Could not prepare directory @dir.', ['@dir' => $directory]);
      return NULL;
    }
    if ($existing) {
      // Overwrite the object, keep the entity (stable fid).
      try {
        $this->fileSystem->copy($local_path, $target_uri, FileExists::Replace);
      }
      catch (\Exception $e) {
        $this->albumLog('error', 'Could not overwrite @uri: @msg.', ['@uri' => $target_uri, '@msg' => $e->getMessage()]);
        return NULL;
      }
      if ($size !== FALSE) {
        $this->backfillFileSize($existing, (int) $size);
      }
      return $existing;
    }
    try {
      $uri = $this->fileSystem->copy($local_path, $target_uri, FileExists::Rename);
    }
    catch (\Exception $e) {
      $this->albumLog('error', 'Could not copy @src to @uri: @msg.', ['@src' => $local_path, '@uri' => $target_uri, '@msg' => $e->getMessage()]);
      return NULL;
    }
    if (!$uri) {
      return NULL;
    }
    // A rename may have occurred on collision: reuse if it already exists.
    $file = $this->loadFileByUri($uri);
    if ($file) {
      if ($size !== FALSE) {
        $this->backfillFileSize($file, (int) $size);
      }
      return $file;
    }
    $file = $this->entityTypeManager->getStorage('file')->create([
      'uri' => $uri,
      'status' => 1,
    ]);
    if ($size !== FALSE && $size > 0) {
      $file->setSize((int) $size);
    }
    try {
      $file->save();
    }
    catch (\Exception $e) {
      $this->albumLog('error', 'Could not save file entity @uri: @msg.', ['@uri' => $uri, '@msg' => $e->getMessage()]);
      return NULL;
    }
    return $file;
  }

  /**
   * Records the authoritative file size on a File entity.
   *
   * Core File::preSave() derives the size via filesize($uri), which fails
   * for S3-backed schemes (s3fs url_stat relies on its metadata cache and
   * returns FALSE for freshly written objects), leaving filesize NULL.
   * The size of the local source that was just pushed is authoritative.
   *
   * @param \Drupal\file\FileInterface $file
   *   The managed file entity to update.
   * @param int $size
   *   The authoritative size in bytes.
   */
  protected function backfillFileSize(FileInterface $file, int $size): void {
    if ($size <= 0 || (int) $file->getSize() === $size) {
      return;
    }
    try {
      $file->setSize($size);
      $file->save();
    }
    catch (\Exception $e) {
      $this->albumLog('warning', 'Could not record size for @uri: @msg.', [
        '@uri' => $file->getFileUri(),
        '@msg' => $e->getMessage(),
      ]);
    }
  }

  /**
   * Saves file data (binary string) like media_drop does.
   *
   * Uses file.repository::writeData() so native hooks apply. Idempotent
   * when $replace is FALSE: an existing File entity for the URI is reused.
   *
   * @param string $data
   *   Binary file contents.
   * @param string $destination_uri
   *   Destination URI (private:// or public:// recommended).
   * @param bool $replace
   *   Passed to writeData() as FileExists mode.
   *
   * @return \Drupal\file\FileInterface|null
   *   The File entity, or NULL on failure.
   */
  public function saveFileData(string $data, string $destination_uri, bool $replace = FALSE): ?FileInterface {
    if (!$replace) {
      $existing = $this->loadFileByUri($destination_uri);
      if ($existing) {
        return $existing;
      }
    }
    try {
      $file = $this->fileRepository->writeData(
        $data,
        $destination_uri,
        $replace ? FileExists::Replace : FileExists::Rename
      );
    }
    catch (\Exception $e) {
      $this->albumLog('error', 'Could not write data to @uri: @msg.', ['@uri' => $destination_uri, '@msg' => $e->getMessage()]);
      return NULL;
    }
    if ($file) {
      // writeData() relies on core preSave/filesize(), unreliable on
      // S3-backed schemes: the byte length of $data is authoritative.
      $this->backfillFileSize($file, strlen($data));
    }
    return $file ?: NULL;
  }

  /**
   * Applies EXIF orientation to a LOCAL image file.
   *
   * Reads EXIF from the local path only (never an HTTP URL), rotates the
   * image in place when needed. To be called BEFORE the File entity save so
   * the recorded size matches the rotated object.
   *
   * @param string $local_path
   *   Local image path (will be modified in place if rotated).
   *
   * @return int
   *   Rotation applied in degrees (0 when none).
   */
  public function applyExifOrientation(string $local_path): int {
    if (!function_exists('exif_read_data')) {
      return 0;
    }
    $mime = @mime_content_type($local_path);
    if (!in_array($mime, ['image/jpeg', 'image/png'], TRUE)) {
      return 0;
    }
    $exif = @exif_read_data($local_path);
    if (!is_array($exif) || !isset($exif['Orientation'])) {
      return 0;
    }
    switch ($exif['Orientation']) {
      case 3:
        $degrees = 180;
        break;

      case 6:
        $degrees = 90;
        break;

      case 8:
        $degrees = 270;
        break;

      default:
        return 0;
    }
    try {
      $image = \Drupal::service('image.factory')->get($local_path);
      if ($image->isValid() && $image->rotate($degrees) && $image->save($local_path)) {
        return $degrees;
      }
    }
    catch (\Throwable $e) {
      $this->albumLog('warning', 'EXIF rotation failed for @path: @msg.', ['@path' => $local_path, '@msg' => $e->getMessage()]);
    }
    return 0;
  }

  /**
   * Détecte si un fichier MP4/MOV a son atome moov en fin de fichier.
   *
   * Un moov en fin force le player à télécharger la fin du fichier avant
   * de démarrer (Range vers les derniers Ko puis re-téléchargement) :
   * c'est la cause principale des démarrages vidéo très lents.
   *
   * @param string $local_path
   *   Chemin local du fichier.
   *
   * @return bool
   *   TRUE si le moov est après le mdat (faststart manquant), FALSE si
   *   déjà optimisé ou format non concerné.
   */
  public static function needsFaststart(string $local_path): bool {
    if (!is_file($local_path) || !is_readable($local_path)) {
      return FALSE;
    }
    $ext = strtolower(pathinfo($local_path, PATHINFO_EXTENSION));
    if (!in_array($ext, ['mp4', 'm4v', 'mov'], TRUE)) {
      return FALSE;
    }
    $fh = @fopen($local_path, 'rb');
    if (!$fh) {
      return FALSE;
    }
    try {
      // Lit les 32 premiers octets : doit contenir 'ftyp'.
      $head = fread($fh, 32);
      if ($head === FALSE || strpos($head, 'ftyp') === FALSE) {
        return FALSE;
      }
      // Scanne les boîtes de premier niveau (taille 4 octets + nom 4 octets)
      // jusqu'à trouver moov ou mdat. Si mdat vient avant moov -> à corriger.
      // On limite le scan aux 32 premiers Mo (moov en tête s'y trouve).
      //
      // Attention : beaucoup de MP4 ont une petite boîte `free` (souvent
      // taille 8) juste après `ftyp`. Elle ne doit PAS arrêter le scan : on
      // l'a déjà « consommée » en lisant son en-tête de 8 octets, il suffit
      // de passer à la boîte suivante. Sinon `needsFaststart()` conclut à
      // tort « déjà optimisé » (moov/mdat jamais atteints), `applyFaststart()`
      // ne fait rien et un fichier à remuxer reste éternellement anomalie.
      $limit = 32 * 1024 * 1024;
      $pos = 0;
      while ($pos < $limit) {
        if (fseek($fh, $pos) !== 0) {
          break;
        }
        $header = fread($fh, 8);
        if ($header === FALSE || strlen($header) < 8) {
          break;
        }
        $size = unpack('N', substr($header, 0, 4))[1];
        $name = substr($header, 4, 4);
        if ($name === 'moov') {
          return FALSE;
        }
        if ($name === 'mdat') {
          return TRUE;
        }
        $header_size = 8;
        if ($size === 1) {
          // Boîte de 64 bits : la taille réelle suit l'en-tête.
          $ext_size = fread($fh, 8);
          if ($ext_size === FALSE || strlen($ext_size) < 8) {
            break;
          }
          $parts = unpack('N2', $ext_size);
          $size = $parts[1] * 4294967296 + $parts[2];
          $header_size = 16;
        }
        elseif ($size === 0) {
          // Taille 0 : la boîte s'étend jusqu'à la fin du fichier.
          break;
        }
        if ($size < $header_size) {
          break;
        }
        $pos += $size;
      }
    }
    finally {
      fclose($fh);
    }
    return FALSE;
  }

  /**
   * Applique le faststart (moov en tête) à une vidéo MP4/MOV locale.
   *
   * Remux sans ré-encodage (-c copy) : rapide, qualité inchangée. Si ffmpeg
   * est indisponible ou échoue, le fichier est laissé tel quel.
   *
   * @param string $local_path
   *   Chemin local (modifié en place en cas de succès).
   *
   * @return bool
   *   TRUE si le fichier a été réécrit avec moov en tête.
   */
  public function applyFaststart(string $local_path): bool {
    if (!self::needsFaststart($local_path)) {
      return FALSE;
    }
    $ffmpeg = $this->resolveFfmpegBinary();
    if ($ffmpeg === NULL) {
      $this->albumLog('warning', 'Faststart ignoré pour @path : ffmpeg introuvable.', ['@path' => $local_path]);
      return FALSE;
    }
    $tmp = $local_path . '.faststart.mp4';
    @unlink($tmp);
    $cmd = escapeshellarg($ffmpeg)
      . ' -y -hide_banner -loglevel error'
      . ' -i ' . escapeshellarg($local_path)
      . ' -c copy -movflags +faststart'
      . ' ' . escapeshellarg($tmp)
      . ' 2>&1';
    exec($cmd, $output, $code);
    if ($code !== 0 || !is_file($tmp) || filesize($tmp) === 0) {
      $this->albumLog('warning', 'Faststart échoué pour @path : @msg.', ['@path' => $local_path, '@msg' => implode("\n", $output)]);
      @unlink($tmp);
      return FALSE;
    }
    // Remplace l'original seulement si le résultat est valide (moov en tête).
    if (self::needsFaststart($tmp)) {
      $this->albumLog('warning', 'Faststart sans effet pour @path (moov toujours en fin).', ['@path' => $local_path]);
      @unlink($tmp);
      return FALSE;
    }
    if (!@rename($tmp, $local_path)) {
      @unlink($tmp);
      return FALSE;
    }
    $this->albumLog('info', 'Faststart appliqué à @path.', ['@path' => $local_path]);
    return TRUE;
  }

  /**
   * Résout le binaire ffmpeg (config media_thumbnails_video ou PATH).
   */
  protected function resolveFfmpegBinary(): ?string {
    return $this->resolveVideoBinary('ffmpeg');
  }

  /**
   * Résout un binaire vidéo (config media_thumbnails_video ou PATH).
   *
   * @param string $binary
   *   Nom du binaire ('ffmpeg' ou 'ffprobe'), aussi clé de configuration.
   */
  protected function resolveVideoBinary(string $binary): ?string {
    try {
      $config = \Drupal::config('media_thumbnails_video.settings');
      $configured = $config->get($binary);
      if ($configured && is_executable($configured)) {
        return $configured;
      }
    }
    catch (\Throwable) {
    }
    foreach (["/usr/sbin/$binary", "/usr/bin/$binary", $binary] as $candidate) {
      if ($candidate === $binary) {
        exec('command -v ' . $binary . ' 2>/dev/null', $out, $code);
        if ($code === 0 && !empty($out[0])) {
          return trim($out[0]);
        }
        continue;
      }
      if (is_executable($candidate)) {
        return $candidate;
      }
    }
    return NULL;
  }

  /**
   * Codecs lisibles nativement par les navigateurs (sans ré-encodage).
   *
   * HEVC/H.265 volontairement exclus : Chrome et Firefox ne le décodent
   * pas en <video> (écran noir malgré une lecture qui démarre) ; seul
   * Safari le gère. Le déclarer lisible classait les vidéos HEVC
   * « conformes » alors qu'elles sont invisibles en galerie.
   */
  const BROWSER_VIDEO_CODECS = ['h264', 'avc', 'vp9', 'av1'];

  /**
   * Conteneurs lisibles nativement par les navigateurs.
   */
  const BROWSER_VIDEO_CONTAINERS = ['mp4', 'm4v', 'mov', 'webm'];

  /**
   * Analyse une vidéo locale (ffprobe) : codecs, faststart, lisibilité.
   *
   * @param string $local_path
   *   Chemin local de la vidéo.
   *
   * @return array
   *   ['probe' => bool, 'video_codec' => string, 'audio_codec' => string,
   *   'container' => string, 'faststart' => bool, 'browser_readable' => bool,
   *   'needs_remux' => bool, 'needs_transcode' => bool, 'error' => string].
   */
  public function probeVideo(string $local_path): array {
    $result = [
      'probe' => FALSE,
      'video_codec' => '',
      'audio_codec' => '',
      'container' => strtolower(pathinfo($local_path, PATHINFO_EXTENSION)),
      'faststart' => FALSE,
      'browser_readable' => FALSE,
      'needs_remux' => FALSE,
      'needs_transcode' => FALSE,
      'error' => '',
    ];
    if (!is_file($local_path) || !is_readable($local_path)) {
      $result['error'] = 'Fichier illisible.';
      return $result;
    }
    $ffprobe = $this->resolveFfprobeBinary();
    if ($ffprobe === NULL) {
      $result['error'] = 'ffprobe introuvable.';
      return $result;
    }
    $cmd = escapeshellarg($ffprobe)
      . ' -v error -show_entries stream=codec_name,codec_type'
      . ' -show_entries format=format_name -of json'
      . ' ' . escapeshellarg($local_path) . ' 2>&1';
    exec($cmd, $output, $code);
    if ($code !== 0) {
      $result['error'] = 'ffprobe a échoué : ' . implode("\n", $output);
      return $result;
    }
    $data = json_decode(implode("\n", $output), TRUE);
    if (!is_array($data)) {
      $result['error'] = 'Sortie ffprobe illisible.';
      return $result;
    }
    foreach ($data['streams'] ?? [] as $stream) {
      if (($stream['codec_type'] ?? '') === 'video' && $result['video_codec'] === '') {
        $result['video_codec'] = strtolower($stream['codec_name'] ?? '');
      }
      if (($stream['codec_type'] ?? '') === 'audio' && $result['audio_codec'] === '') {
        $result['audio_codec'] = strtolower($stream['codec_name'] ?? '');
      }
    }
    $result['probe'] = TRUE;
    $result['faststart'] = !self::needsFaststart($local_path);
    $codec_ok = in_array($result['video_codec'], self::BROWSER_VIDEO_CODECS, TRUE);
    $container_ok = in_array($result['container'], self::BROWSER_VIDEO_CONTAINERS, TRUE);
    $result['browser_readable'] = $codec_ok && $container_ok;
    $result['needs_remux'] = $result['browser_readable'] && !$result['faststart'];
    $result['needs_transcode'] = !$result['browser_readable'];
    return $result;
  }

  /**
   * Ré-encode une vidéo locale en H.264/AAC MP4 faststart (lisible partout).
   *
   * Encodeur choisi automatiquement parmi ceux disponibles :
   * libx264 (préféré) > libopenh264 > mpeg4 (fallback universel).
   * -c:a aac (ou libfdk_aac si dispo), +faststart. Le fichier est remplacé
   * en place en cas de succès.
   *
   * @param string $local_path
   *   Chemin local (modifié en place en cas de succès).
   *
   * @return bool
   *   TRUE si ré-encodé avec succès.
   */
  public function transcodeToBrowserMp4(string $local_path): bool {
    $ffmpeg = $this->resolveFfmpegBinary();
    if ($ffmpeg === NULL) {
      $this->albumLog('warning', 'Transcodage ignoré pour @path : ffmpeg introuvable.', ['@path' => $local_path]);
      return FALSE;
    }
    $video_encoder = $this->resolveVideoEncoder($ffmpeg);
    if ($video_encoder === NULL) {
      $this->albumLog('warning', 'Transcodage ignoré pour @path : aucun encodeur H.264/MPEG-4 disponible.', ['@path' => $local_path]);
      return FALSE;
    }
    $audio_encoder = $this->resolveAudioEncoder($ffmpeg);
    $tmp = $local_path . '.browser.mp4';
    @unlink($tmp);
    // Options vidéo selon l'encodeur (openh264 n'a pas preset/crf).
    $video_opts = match ($video_encoder) {
      'libx264' => '-c:v libx264 -preset veryfast -crf 23 -pix_fmt yuv420p',
      'libopenh264' => '-c:v libopenh264 -pix_fmt yuv420p -b:v 8M',
      default => '-c:v mpeg4 -q:v 3 -pix_fmt yuv420p',
    };
    $cmd = escapeshellarg($ffmpeg)
      . ' -y -hide_banner -loglevel error'
      . ' -i ' . escapeshellarg($local_path)
      . ' ' . $video_opts
      . ' -c:a ' . $audio_encoder . ' -b:a 128k -movflags +faststart'
      . ' ' . escapeshellarg($tmp)
      . ' 2>&1';
    exec($cmd, $output, $code);
    if ($code !== 0 || !is_file($tmp) || filesize($tmp) === 0) {
      $this->albumLog('warning', 'Transcodage échoué pour @path (@enc) : @msg.', ['@path' => $local_path, '@enc' => $video_encoder, '@msg' => implode("\n", $output)]);
      @unlink($tmp);
      return FALSE;
    }
    if (!@rename($tmp, $local_path)) {
      @unlink($tmp);
      return FALSE;
    }
    $this->albumLog('info', 'Vidéo transcodée (@enc/AAC faststart) : @path.', ['@enc' => $video_encoder, '@path' => $local_path]);
    return TRUE;
  }

  /**
   * Choisit le meilleur encodeur vidéo dispo : libx264 > libopenh264 > mpeg4.
   *
   * L'ordre peut être contraint par la config media_album_av.settings
   * (video_encoder : auto | libx264 | libopenh264 | mpeg4) pour s'adapter
   * aux builds ffmpeg de chaque environnement.
   */
  protected function resolveVideoEncoder(string $ffmpeg): ?string {
    $preferred = 'auto';
    try {
      $preferred = (string) (\Drupal::config('media_album_av.settings')->get('video_encoder') ?? 'auto');
    }
    catch (\Throwable) {
    }
    exec(escapeshellarg($ffmpeg) . ' -hide_banner -encoders 2>/dev/null | grep -oE "libx264|libopenh264| mpeg4 " | tr -d " "', $out);
    $available = implode(',', $out ?? []);
    $has = fn($enc) => str_contains($available, $enc);
    if (in_array($preferred, ['libx264', 'libopenh264', 'mpeg4'], TRUE)) {
      return $has($preferred) ? $preferred : NULL;
    }
    foreach (['libx264', 'libopenh264', 'mpeg4'] as $enc) {
      if ($has($enc)) {
        return $enc;
      }
    }
    return NULL;
  }

  /**
   * Choisit le meilleur encodeur audio dispo : aac natif > libfdk_aac.
   */
  protected function resolveAudioEncoder(string $ffmpeg): string {
    exec(escapeshellarg($ffmpeg) . ' -hide_banner -encoders 2>/dev/null | grep -oE "libfdk_aac| aac " | tr -d " "', $out);
    $available = implode(',', $out ?? []);
    return str_contains($available, 'libfdk_aac') ? 'libfdk_aac' : 'aac';
  }

  /**
   * Résout le binaire ffprobe (config media_thumbnails_video ou PATH).
   */
  protected function resolveFfprobeBinary(): ?string {
    return $this->resolveVideoBinary('ffprobe');
  }

  /**
   * Marque un média vidéo comme vérifié (flag field_media_album_av_video_check).
   *
   * @param int $mid
   *   ID du média.
   */
  public function markVideoChecked(int $mid): void {
    try {
      $media = $this->entityTypeManager->getStorage('media')->load($mid);
      if (!$media || !$media->hasField('field_media_album_av_video_check')) {
        return;
      }
      // Nothing to do when the media is already flagged: saving it would
      // trigger the media_thumbnails and exif presave hooks, which both
      // download the entire remote video again.
      if ((int) $media->get('field_media_album_av_video_check')->value === 1) {
        return;
      }
      $media->set('field_media_album_av_video_check', 1);
      // Suppress the source-reading presave hooks for this bookkeeping save.
      self::$suppressSourceReadHooks = TRUE;
      try {
        $media->save();
      }
      finally {
        self::$suppressSourceReadHooks = FALSE;
      }
    }
    catch (\Throwable) {
    }
  }

  /**
   * Marque un média vidéo comme NON vérifié (flag remis à 0).
   *
   * Utilisé quand le rescan constate qu'un fichier précédemment marqué
   * conforme ne l'est plus (moov en fin, codec illisible, fichier
   * remplacé/corrompu) : sans cela le média reste caché dans la liste des
   * « Conformes » et n'est plus jamais sélectionnable pour correction.
   *
   * @param int $mid
   *   ID du média.
   */
  public function markVideoUnchecked(int $mid): void {
    try {
      $media = $this->entityTypeManager->getStorage('media')->load($mid);
      if (!$media || !$media->hasField('field_media_album_av_video_check')) {
        return;
      }
      if ((int) $media->get('field_media_album_av_video_check')->value !== 1) {
        return;
      }
      $media->set('field_media_album_av_video_check', 0);
      self::$suppressSourceReadHooks = TRUE;
      try {
        $media->save();
      }
      finally {
        self::$suppressSourceReadHooks = FALSE;
      }
    }
    catch (\Throwable) {
    }
  }

  /**
   * Stream un échantillon (max $max_bytes) d'un fichier vers un fichier local.
   *
   * Pour albumav:// : UNE seule requête S3 GetObject avec Range explicite,
   * écrite par chunks (pas de chargement complet en mémoire). Pour les
   * autres schemes : copie streamée avec limite stricte. Le process batch
   * ne bloque plus sur le téléchargement complet et la mémoire reste stable.
   *
   * @return int|false
   *   Nombre d'octets écrits, ou FALSE en cas d'échec.
   */
  public static function streamSample(string $uri, string $dest_path, int $max_bytes): int|false {
    if (\Drupal::service('stream_wrapper_manager')->getScheme($uri) === 'albumav') {
      try {
        if (!\Drupal::hasService('media_album_s3.presigned_url_generator')) {
          return FALSE;
        }
        $files = \Drupal::entityTypeManager()->getStorage('file')->loadByProperties(['uri' => $uri]);
        $file = $files ? reset($files) : NULL;
        if ($file) {
          $gen = \Drupal::service('media_album_s3.presigned_url_generator');
          $data = $gen->readRange($uri, 0, $max_bytes - 1);
          if ($data !== FALSE && $data !== '') {
            // Écriture par chunks (pas de pic mémoire même à 8 Mo).
            $fh = @fopen($dest_path, 'wb');
            if (!$fh) {
              return FALSE;
            }
            $written = 0;
            $offset = 0;
            $len = strlen($data);
            try {
              while ($offset < $len) {
                $n = fwrite($fh, substr($data, $offset, 1048576));
                if ($n === FALSE) {
                  break;
                }
                $written += $n;
                $offset += $n;
              }
            }
            finally {
              fclose($fh);
            }
            unset($data);
            return $written > 0 ? $written : FALSE;
          }
        }
      }
      catch (\Throwable) {
      }
      return FALSE;
    }
    // Autres schemes : copie streamée avec limite stricte.
    try {
      $in = @fopen($uri, 'rb');
    }
    catch (\Throwable) {
      return FALSE;
    }
    if (!$in) {
      return FALSE;
    }
    $out = @fopen($dest_path, 'wb');
    if (!$out) {
      fclose($in);
      return FALSE;
    }
    $remaining = $max_bytes;
    $written = 0;
    try {
      while ($remaining > 0 && !feof($in)) {
        $chunk = fread($in, (int) min(1048576, $remaining));
        if ($chunk === FALSE || $chunk === '') {
          break;
        }
        if (fwrite($out, $chunk) === FALSE) {
          break;
        }
        $written += strlen($chunk);
        $remaining -= strlen($chunk);
      }
    }
    finally {
      fclose($in);
      fclose($out);
    }
    return $written > 0 ? $written : FALSE;
  }

  /**
   * Lit au plus $max_bytes au début d'un fichier (tous schemes, homogène).
   *
   * Utilise les streams PHP (fopen/fread/fseek) quel que soit le scheme :
   * c'est le stream wrapper (ex. ChunkedReader S3 via le proxy) qui gère
   * le Range côté stockage. L'appelant ne fait que limiter sa lecture à
   * $max_bytes — traitement homogène public://, private://, albumav://.
   *
   * @return string|false
   *   Les données lues, ou FALSE en cas d'échec.
   */
  public static function readSample(string $uri, int $max_bytes): string|false {
    // Pour albumav://, UNIQUEMENT readRange() (Range S3 strict, UNE seule
    // requête). Pas de fallback fopen() : le wrapper s3fs ouvre un range de
    // 128 Mo et télécharge le fichier entier même pour 8 Mo demandés.
    // Mieux vaut FALSE (fichier "illisible", re-tenté au prochain rescan)
    // qu'un téléchargement complet silencieux.
    if (\Drupal::service('stream_wrapper_manager')->getScheme($uri) === 'albumav') {
      try {
        if (!\Drupal::hasService('media_album_s3.presigned_url_generator')) {
          return FALSE;
        }
        $files = \Drupal::entityTypeManager()->getStorage('file')->loadByProperties(['uri' => $uri]);
        $file = $files ? reset($files) : NULL;
        if ($file) {
          $gen = \Drupal::service('media_album_s3.presigned_url_generator');
          return $gen->readRange($uri, 0, $max_bytes - 1);
        }
      }
      catch (\Throwable) {
      }
      return FALSE;
    }
    try {
      $fh = @fopen($uri, 'rb');
    }
    catch (\Throwable) {
      return FALSE;
    }
    if (!$fh) {
      return FALSE;
    }
    $data = '';
    $remaining = $max_bytes;
    try {
      while ($remaining > 0 && !feof($fh)) {
        $chunk = fread($fh, min(1048576, $remaining));
        if ($chunk === FALSE || $chunk === '') {
          break;
        }
        $data .= $chunk;
        $remaining -= strlen($chunk);
      }
    }
    finally {
      fclose($fh);
    }
    return $data;
  }

  /**
   * Builds a video thumbnail PNG from a LOCAL video file.
   *
   * @param string $local_video_path
   *   Local video path.
   * @param int $width
   *   Optional resize width (0 = keep native size).
   *
   * @return string|null
   *   Local path of the generated PNG, or NULL on failure. The caller owns
   *   the file (must move/unlink it).
   */
  public function buildVideoThumbnail(string $local_video_path, int $width = 0): ?string {
    if (!is_file($local_video_path)) {
      return NULL;
    }
    if (!class_exists('Drupal\media_album_s3\Plugin\MediaThumbnail\AlbumVideoThumbnail') && !class_exists('\FFMpeg\FFMpeg')) {
      return NULL;
    }
    try {
      $config = \Drupal::config('media_thumbnails_video.settings');
      $configuration = [
        'timeout' => $config->get('timeout') ?: 300,
        'ffmpeg.threads' => $config->get('threads') ?: 4,
        'temporary_directory' => $this->fileSystem->getTempDirectory(),
      ];
      if ($ffmpeg_binary = $config->get('ffmpeg')) {
        $configuration['ffmpeg.binaries'] = $ffmpeg_binary;
      }
      if ($ffprobe_binary = $config->get('ffprobe')) {
        $configuration['ffprobe.binaries'] = $ffprobe_binary;
      }
      $ffmpeg = \FFMpeg\FFMpeg::create($configuration);
      $thumbnail_path = $local_video_path . '.thumb.png';
      $video = $ffmpeg->open($local_video_path);
      $video->frame(\FFMpeg\Coordinate\TimeCode::fromSeconds(1))->save($thumbnail_path);
      if ($width > 0 && ($image = @imagecreatefrompng($thumbnail_path))) {
        $scaled = imagescale($image, $width);
        if ($scaled) {
          imagepng($scaled, $thumbnail_path);
          imagedestroy($scaled);
        }
        imagedestroy($image);
      }
      return is_file($thumbnail_path) ? $thumbnail_path : NULL;
    }
    catch (\Throwable $e) {
      $this->albumLog('warning', 'Video thumbnail failed for @path: @msg.', ['@path' => $local_video_path, '@msg' => $e->getMessage()]);
    }
    return NULL;
  }

  /**
   * Régénère la vignette d'un média vidéo depuis un fichier LOCAL.
   *
   * Utilisé après remux/transcode : le fichier corrigé est déjà en local
   * ($tmp du batch), donc 0 lecture S3 supplémentaire — contrairement au
   * hook media_thumbnails qui re-téléchargerait la vidéo entière via le
   * wrapper. Ne fait rien si la vignette est déjà réelle.
   *
   * @param int $mid
   *   ID du média.
   * @param string $local_video_path
   *   Chemin local de la vidéo (déjà téléchargée/traitée).
   *
   * @return bool
   *   TRUE si une nouvelle vignette a été posée.
   */
  public function refreshVideoThumbnailFromLocal(int $mid, string $local_video_path): bool {
    try {
      $media = $this->entityTypeManager->getStorage('media')->load($mid);
      if (!$media || !$media->hasField('thumbnail')) {
        return FALSE;
      }
      // Vignette déjà réelle : rien à faire.
      if (!$media->get('thumbnail')->isEmpty()) {
        try {
          $thumb = $media->get('thumbnail')->entity;
          $uri = $thumb ? $thumb->getFileUri() : NULL;
          $generic_dir = \Drupal::config('media.settings')->get('icon_base_uri');
          if ($uri && (!$generic_dir || !str_starts_with($uri, (string) $generic_dir))) {
            return FALSE;
          }
        }
        catch (\Throwable) {
        }
      }
      $thumb_local = $this->buildVideoThumbnail($local_video_path);
      if ($thumb_local === NULL) {
        return FALSE;
      }
      try {
        $source_uri = NULL;
        try {
          $source_field = $media->getSource()->getConfiguration()['source_field'] ?? '';
          if ($source_field !== '' && $media->hasField($source_field)) {
            $src = $media->get($source_field)->entity;
            $source_uri = $src ? $src->getFileUri() : NULL;
          }
        }
        catch (\Throwable) {
        }
        $dest_uri = $source_uri && \Drupal::hasService('media_album_s3.thumbnail_storage')
          ? \Drupal::service('media_album_s3.thumbnail_storage')->getVideoThumbnailUri($source_uri)
          : 'private://albumav_thumbnails/video/' . $mid . '-' . substr(hash('sha256', $local_video_path), 0, 8) . '.png';
        $dir = $this->fileSystem->dirname($dest_uri);
        // prepareDirectory() du wrapper s3fs exige un passage par référence
        // et échoue sur certains sous-chemins : mkdir natif pour les
        // schemes locaux (private://, public://, temporary://).
        $scheme = \Drupal::service('stream_wrapper_manager')->getScheme($dest_uri);
        if (in_array($scheme, ['private', 'public', 'temporary'], TRUE)) {
          $real = $this->fileSystem->realpath($dir);
          if ($real === FALSE) {
            // realpath échoue si le dossier n'existe pas : on le construit
            // à partir du realpath du scheme.
            $base = rtrim((string) $this->fileSystem->realpath($scheme . '://'), '/');
            $target = (string) \Drupal\Core\StreamWrapper\StreamWrapperManager::getTarget($dir);
            $real = $base !== '' ? $base . '/' . ltrim($target, '/') : FALSE;
            if ($real !== FALSE && !is_dir($real) && !@mkdir($real, 0775, TRUE) && !is_dir($real)) {
              return FALSE;
            }
          }
        }
        else {
          $dir_copy = $dir;
          if (!$this->fileSystem->prepareDirectory($dir_copy, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS)) {
            return FALSE;
          }
        }
        $thumb_file = $this->saveFile($thumb_local, $dest_uri, TRUE);
        @unlink($thumb_local);
        if (!$thumb_file) {
          return FALSE;
        }
        $media->set('thumbnail', ['target_id' => (int) $thumb_file->id()]);
        // Save comptable : pas de re-téléchargement via les hooks contrib.
        self::$suppressSourceReadHooks = TRUE;
        try {
          $media->save();
        }
        finally {
          self::$suppressSourceReadHooks = FALSE;
        }
        return TRUE;
      }
      catch (\Throwable) {
        @unlink($thumb_local);
        return FALSE;
      }
    }
    catch (\Throwable) {
      return FALSE;
    }
  }

  /**
   * Creates a Media entity referencing existing File entities.
   *
   * @param string $bundle
   *   Media bundle.
   * @param string $name
   *   Media label.
   * @param int $status
   *   Published status (0/1).
   * @param string $source_field
   *   Source field name (ex: field_media_album_av_photo).
   * @param int $fid
   *   Source file id.
   * @param int|null $thumbnail_fid
   *   Optional thumbnail file id.
   * @param array $fields
   *   Optional extra field values (already remapped).
   *
   * @return \Drupal\media\MediaInterface|null
   *   The saved media, or NULL on failure.
   */
  public function createMedia(string $bundle, string $name, int $status, string $source_field, int $fid, ?int $thumbnail_fid = NULL, array $fields = []): ?MediaInterface {
    $values = [
      'bundle' => $bundle,
      'name' => $name,
      'status' => $status,
      $source_field => ['target_id' => $fid],
    ];
    $media = $this->entityTypeManager->getStorage('media')->create($values);
    foreach ($fields as $field_name => $field_values) {
      if ($field_name === 'thumbnail' || !$media->hasField($field_name)) {
        continue;
      }
      try {
        $media->set($field_name, $field_values);
      }
      catch (\Throwable $e) {
        $this->albumLog('warning', 'Could not set field @field on media @name: @msg.', ['@field' => $field_name, '@name' => $name, '@msg' => $e->getMessage()]);
      }
    }
    if ($thumbnail_fid !== NULL && $media->hasField('thumbnail')) {
      $media->set('thumbnail', ['target_id' => $thumbnail_fid]);
    }
    try {
      $media->save();
    }
    catch (\Exception $e) {
      $this->albumLog('error', 'Could not save media @name: @msg.', ['@name' => $name, '@msg' => $e->getMessage()]);
      return NULL;
    }
    return $media;
  }

  /**
   * Full pipeline: local file -> contrib hooks on staging -> File entity ->
   * thumbnail -> Media entity. Same treatment for every target scheme.
   *
   * @param string $local_path
   *   Local source file path.
   * @param string $target_uri
   *   Destination URI for the source file.
   * @param string|null $local_thumbnail_path
   *   Optional local thumbnail path (used as-is when provided, e.g. from an
   *   export package). When NULL and the source is a video, a thumbnail is
   *   generated by the media_thumbnails hook on the staging file.
   * @param string|null $thumbnail_uri
   *   Destination URI for the thumbnail (required when a thumbnail is
   *   provided or generated).
   * @param string $bundle
   *   Media bundle.
   * @param string $name
   *   Media label.
   * @param int $status
   *   Published status.
   * @param string $source_field
   *   Source field name. When empty, resolved from the bundle.
   * @param array $fields
   *   Extra field values (already remapped).
   * @param bool $replace
   *   Reuse existing File entities for the same URIs (idempotent reimport).
   * @param bool $defer
   *   When TRUE and the bundle carries a field of type
   *   "media_album_av_processing_status", only the (cheap, local) EXIF
   *   rotation runs here; thumbnail/EXIF/faststart are deferred to the
   *   background worker and the media is created with status "pending".
   *   Without the field the pipeline stays fully synchronous. Callers
   *   that need the historical synchronous behaviour (import/export)
   *   simply leave this FALSE.
   * @param callable|null $before_store
   *   Optional callback invoked with ($local_path, $target_uri) once the
   *   local file is final (EXIF rotation / faststart applied) and before it
   *   is copied to the target scheme. The album upload uses it to generate
   *   image derivatives from the local file instead of reading the original
   *   back from S3. Exceptions are logged and never block the upload.
   *
   * @return array
   *   ['file' => FileInterface|null, 'thumbnail_file' => FileInterface|null,
   *   'media' => MediaInterface|null].
   */
  public function saveMediaFromLocal(string $local_path, string $target_uri, ?string $local_thumbnail_path, ?string $thumbnail_uri, string $bundle, string $name, int $status, string $source_field = '', array $fields = [], bool $replace = FALSE, bool $defer = FALSE, ?callable $before_store = NULL): array {
    $result = ['file' => NULL, 'thumbnail_file' => NULL, 'media' => NULL];

    if ($source_field === '') {
      $source_field = $this->resolveSourceField($bundle) ?? '';
    }
    if ($source_field === '') {
      $this->albumLog('error', 'Could not resolve source field for bundle @bundle.', ['@bundle' => $bundle]);
      return $result;
    }

    // Idempotence: reuse existing media when the target file already exists.
    $existing_file = $this->loadFileByUri($target_uri);
    if ($existing_file) {
      $existing_media = $this->loadMediaByFile((int) $existing_file->id(), $source_field);
      if ($existing_media && !$replace) {
        $result['file'] = $existing_file;
        $result['media'] = $existing_media;
        return $result;
      }
    }

    // Deferred mode (bundle opted in via its processing-status field):
    // only the cheap local EXIF rotation runs now, before the copy to the
    // target scheme; thumbnail, EXIF extraction and faststart move to the
    // background worker (MediaProcessingService). The media is created
    // with status "pending" below and enqueued by the entity_insert hook.
    $status_field = NULL;
    $defer_processing = FALSE;
    if ($defer && \Drupal::hasService('media_album_av_common.media_processing')) {
      $status_field = \Drupal::service('media_album_av_common.media_processing')->findStatusFieldName($bundle);
      $defer_processing = $status_field !== NULL;
    }

    // 0. Run contrib presave hooks on UNSAVED temp entities pointing at the
    // staging file (realpath valid). Hooks mutate the temp entities in
    // place: EXIF rotation rewrites $local_path, media_thumbnails sets a
    // thumbnail fid on the temp media.
    $hook_thumbnail_fid = NULL;
    if ($defer_processing) {
      $this->applyExifOrientation($local_path);
    }
    else {
      $hook_thumbnail_fid = $this->runContribHooksOnStaging($local_path, $bundle, $name, $status, $source_field, $fields);

      // 0b. Faststart MP4/MOV : moov en tête (remux -c copy, sans ré-encodage)
      // pour un démarrage de lecture immédiat. Avant la copie vers la cible.
      $this->applyFaststart($local_path);
    }

    // 0c. Optional work on the final local file, before it is pushed to the
    // target scheme (e.g. image derivatives generated from the upload).
    if ($before_store !== NULL) {
      try {
        $before_store($local_path, $target_uri);
      }
      catch (\Throwable $e) {
        $this->albumLog('warning', 'Pre-store callback failed for @uri: @msg.', [
          '@uri' => $target_uri,
          '@msg' => $e->getMessage(),
        ]);
      }
    }

    // 1. File entity for the (possibly rotated) staging file.
    $file = $this->saveFile($local_path, $target_uri, $replace);
    if (!$file) {
      return $result;
    }
    $result['file'] = $file;

    // 2. Thumbnail: package thumbnail wins, else hook-generated one.
    $thumb_local = NULL;
    $thumb_generated = FALSE;
    if ($local_thumbnail_path !== NULL && is_file($local_thumbnail_path)) {
      $thumb_local = $local_thumbnail_path;
    }
    elseif ($hook_thumbnail_fid !== NULL && $thumbnail_uri !== NULL) {
      try {
        $hook_thumb = $this->entityTypeManager->getStorage('file')->load($hook_thumbnail_fid);
        if ($hook_thumb) {
          $thumb_local = $this->fileSystem->realpath($hook_thumb->getFileUri()) ?: NULL;
        }
      }
      catch (\Exception $e) {
        $thumb_local = NULL;
      }
    }
    if ($thumb_local !== NULL && $thumbnail_uri !== NULL) {
      $thumb_file = $this->saveFile($thumb_local, $thumbnail_uri, $replace);
      if ($thumb_file) {
        $result['thumbnail_file'] = $thumb_file;
      }
      if ($thumb_generated) {
        @unlink($thumb_local);
      }
    }

    // 3. Media referencing the fids.
    if ($defer_processing && $status_field !== NULL) {
      $fields[$status_field] = MediaProcessingService::STATUS_PENDING;
    }
    // Non-deferred mode: the contrib hooks already ran on the staging
    // file above, so the presave wrappers must not defer this save to
    // the background worker (they keep their historical behaviour).
    self::$stagingProcessingDone = !$defer_processing;
    try {
      $media = $this->createMedia(
        $bundle,
        $name,
        $status,
        $source_field,
        (int) $file->id(),
        $result['thumbnail_file'] ? (int) $result['thumbnail_file']->id() : NULL,
        $fields
      );
    }
    finally {
      self::$stagingProcessingDone = FALSE;
    }
    $result['media'] = $media;
    return $result;
  }

  /**
   * Runs contrib presave hooks on unsaved temp entities (staging file).
   *
   * Builds a File entity (unsaved, uri = temporary:// staging copy) and a
   * Media entity (unsaved, source field -> temp file), then invokes the
   * presave hooks that normally run on save:
   * - exif_orientation_file_presave(): rotates the staging file in place
   *   when EXIF Orientation requires it (realpath valid on staging);
   * - media_thumbnails_media_presave(): generates a video thumbnail from
   *   the staging file and sets it on the temp media;
   * - exif entity_presave: reads metadata from the staging file.
   *
   * Nothing is saved here: the caller copies the (rotated) staging file to
   * its final URI afterwards. The returned thumbnail fid (if any) points
   * to a real saved File entity created by the thumbnail plugin.
   *
   * @param string $local_path
   *   Local staging file path (may be rewritten in place by EXIF rotation).
   * @param string $bundle
   *   Media bundle.
   * @param string $name
   *   Media label.
   * @param int $status
   *   Published status.
   * @param string $source_field
   *   Source field name.
   * @param array $fields
   *   Extra field values.
   *
   * @return int|null
   *   Thumbnail fid produced by the hooks, or NULL.
   */
  protected function runContribHooksOnStaging(string $local_path, string $bundle, string $name, int $status, string $source_field, array $fields): ?int {
    if (!is_file($local_path) || !is_readable($local_path)) {
      return NULL;
    }
    $module_handler = \Drupal::moduleHandler();

    // Temp File entity pointing at the staging copy. Unsaved: no fid, no
    // storage write — but a full FileInterface for the hooks.
    try {
      $temp_file = $this->entityTypeManager->getStorage('file')->create([
        'uri' => $local_path,
        'status' => 0,
      ]);
    }
    catch (\Exception $e) {
      return NULL;
    }

    // 1. EXIF rotation (same hook as on a real file save).
    if ($module_handler->moduleExists('exif_orientation')) {
      try {
        $module_handler->invoke('exif_orientation', 'file_presave', [$temp_file]);
      }
      catch (\Throwable $e) {
        $this->albumLog('warning', 'EXIF hook failed on staging file @path: @msg.', ['@path' => $local_path, '@msg' => $e->getMessage()]);
      }
    }

    // Temp Media entity referencing the (rotated) staging file.
    try {
      $temp_media = $this->entityTypeManager->getStorage('media')->create([
        'bundle' => $bundle,
        'name' => $name,
        'status' => $status,
        $source_field => ['target_id' => 0],
      ]);
      // Point the source field at the temp file without a fid: set the
      // entity directly so getSource()/getFileUri() resolve to staging.
      if ($temp_media->hasField($source_field)) {
        $temp_media->set($source_field, ['entity' => $temp_file]);
      }
      foreach ($fields as $field_name => $field_values) {
        if ($field_name === 'thumbnail' || !$temp_media->hasField($field_name)) {
          continue;
        }
        try {
          $temp_media->set($field_name, $field_values);
        }
        catch (\Throwable $e) {
        }
      }
    }
    catch (\Exception $e) {
      return NULL;
    }

    // 2. Video thumbnail generation (same hook as on a real media save).
    if ($module_handler->moduleExists('media_thumbnails')) {
      try {
        $module_handler->invoke('media_thumbnails', 'media_presave', [$temp_media]);
      }
      catch (\Throwable $e) {
        $this->albumLog('warning', 'Thumbnail hook failed on staging file @path: @msg.', ['@path' => $local_path, '@msg' => $e->getMessage()]);
      }
    }

    // 3. EXIF metadata extraction. The exif entity_presave hook cannot run
    // here: it does File::load((int) getSourceFieldValue()), which returns
    // NULL for our unsaved temp media (target_id = 0). Call ExifContent
    // directly on the staging URI instead — same read, no entity needed.
    if ($module_handler->moduleExists('exif') && class_exists('Drupal\exif\ExifContent')) {
      try {
        $exif_content = new \Drupal\exif\ExifContent();
        $exif_content->getDataFromFileUri($local_path);
      }
      catch (\Throwable $e) {
        $this->albumLog('warning', 'EXIF metadata read failed on staging file @path: @msg.', ['@path' => $local_path, '@msg' => $e->getMessage()]);
      }
    }

    if ($temp_media->hasField('thumbnail') && !$temp_media->get('thumbnail')->isEmpty()) {
      $thumb = $temp_media->get('thumbnail')->entity;
      if ($thumb) {
        return (int) $thumb->id();
      }
    }
    return NULL;
  }

  /**
   * Guesses whether a local file is a video.
   *
   * @param string $local_path
   *   Local file path.
   *
   * @return bool
   *   TRUE for video mimetypes.
   */
  protected function isVideoMime(string $local_path): bool {
    $mime = @mime_content_type($local_path);
    if (is_string($mime) && str_starts_with($mime, 'video/')) {
      return TRUE;
    }
    $ext = strtolower(pathinfo($local_path, PATHINFO_EXTENSION));
    return in_array($ext, ['mp4', 'mov', 'avi', 'webm', 'mkv', 'm4v'], TRUE);
  }

}
