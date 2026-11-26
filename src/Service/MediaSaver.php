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
   * Constructs a MediaSaver.
   */
  public function __construct(EntityTypeManagerInterface $entity_type_manager, FileSystemInterface $file_system, FileRepositoryInterface $file_repository, LoggerChannelFactoryInterface $logger_factory) {
    $this->entityTypeManager = $entity_type_manager;
    $this->fileSystem = $file_system;
    $this->fileRepository = $file_repository;
    $this->logger = $logger_factory->get('media_album_av_common');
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
    $existing = $this->loadFileByUri($target_uri);
    if ($existing && !$replace) {
      return $existing;
    }
    $directory = $this->fileSystem->dirname($target_uri);
    $dir_copy = $directory;
    if (!$this->fileSystem->prepareDirectory($dir_copy, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS)) {
      $this->logger->error('Could not prepare directory @dir.', ['@dir' => $directory]);
      return NULL;
    }
    if ($existing) {
      // Overwrite the object, keep the entity (stable fid).
      try {
        $this->fileSystem->copy($local_path, $target_uri, FileExists::Replace);
      }
      catch (\Exception $e) {
        $this->logger->error('Could not overwrite @uri: @msg.', ['@uri' => $target_uri, '@msg' => $e->getMessage()]);
        return NULL;
      }
      return $existing;
    }
    try {
      $uri = $this->fileSystem->copy($local_path, $target_uri, FileExists::Rename);
    }
    catch (\Exception $e) {
      $this->logger->error('Could not copy @src to @uri: @msg.', ['@src' => $local_path, '@uri' => $target_uri, '@msg' => $e->getMessage()]);
      return NULL;
    }
    if (!$uri) {
      return NULL;
    }
    // A rename may have occurred on collision: reuse if it already exists.
    $file = $this->loadFileByUri($uri);
    if ($file) {
      return $file;
    }
    $file = $this->entityTypeManager->getStorage('file')->create([
      'uri' => $uri,
      'status' => 1,
    ]);
    try {
      $file->save();
    }
    catch (\Exception $e) {
      $this->logger->error('Could not save file entity @uri: @msg.', ['@uri' => $uri, '@msg' => $e->getMessage()]);
      return NULL;
    }
    return $file;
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
      $this->logger->error('Could not write data to @uri: @msg.', ['@uri' => $destination_uri, '@msg' => $e->getMessage()]);
      return NULL;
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
      $this->logger->warning('EXIF rotation failed for @path: @msg.', ['@path' => $local_path, '@msg' => $e->getMessage()]);
    }
    return 0;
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
      $this->logger->warning('Video thumbnail failed for @path: @msg.', ['@path' => $local_video_path, '@msg' => $e->getMessage()]);
    }
    return NULL;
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
        $this->logger->warning('Could not set field @field on media @name: @msg.', ['@field' => $field_name, '@name' => $name, '@msg' => $e->getMessage()]);
      }
    }
    if ($thumbnail_fid !== NULL && $media->hasField('thumbnail')) {
      $media->set('thumbnail', ['target_id' => $thumbnail_fid]);
    }
    try {
      $media->save();
    }
    catch (\Exception $e) {
      $this->logger->error('Could not save media @name: @msg.', ['@name' => $name, '@msg' => $e->getMessage()]);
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
   *
   * @return array
   *   ['file' => FileInterface|null, 'thumbnail_file' => FileInterface|null,
   *   'media' => MediaInterface|null].
   */
  public function saveMediaFromLocal(string $local_path, string $target_uri, ?string $local_thumbnail_path, ?string $thumbnail_uri, string $bundle, string $name, int $status, string $source_field = '', array $fields = [], bool $replace = FALSE): array {
    $result = ['file' => NULL, 'thumbnail_file' => NULL, 'media' => NULL];

    if ($source_field === '') {
      $source_field = $this->resolveSourceField($bundle) ?? '';
    }
    if ($source_field === '') {
      $this->logger->error('Could not resolve source field for bundle @bundle.', ['@bundle' => $bundle]);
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

    // 0. Run contrib presave hooks on UNSAVED temp entities pointing at the
    // staging file (realpath valid). Hooks mutate the temp entities in
    // place: EXIF rotation rewrites $local_path, media_thumbnails sets a
    // thumbnail fid on the temp media.
    $hook_thumbnail_fid = $this->runContribHooksOnStaging($local_path, $bundle, $name, $status, $source_field, $fields);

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
    $media = $this->createMedia(
      $bundle,
      $name,
      $status,
      $source_field,
      (int) $file->id(),
      $result['thumbnail_file'] ? (int) $result['thumbnail_file']->id() : NULL,
      $fields
    );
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
        $this->logger->warning('EXIF hook failed on staging file @path: @msg.', ['@path' => $local_path, '@msg' => $e->getMessage()]);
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
        $this->logger->warning('Thumbnail hook failed on staging file @path: @msg.', ['@path' => $local_path, '@msg' => $e->getMessage()]);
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
        $this->logger->warning('EXIF metadata read failed on staging file @path: @msg.', ['@path' => $local_path, '@msg' => $e->getMessage()]);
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
