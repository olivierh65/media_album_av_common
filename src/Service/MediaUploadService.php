<?php

namespace Drupal\media_album_av_common\Service;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\file\FileInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Shared HTTP upload transport primitives.
 *
 * Extracted from media_drop's UploadController so both consumers share one
 * implementation:
 * - the public Media Drop deposit page (media_drop),
 * - the album light-table direct upload (media_album_light_table_style).
 *
 * This service only deals with the transport layer: collecting the
 * uploaded file(s) from the request (single or Dropzone-chunked), guessing
 * the MIME type, sanitising relative folder paths and checking for
 * duplicates at the destination. Persisting the file and creating the
 * Media entity stays with MediaSaver (see ::storeFileData() and
 * ::getMediaSourceField() delegations).
 */
class MediaUploadService {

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
   * The media saver service (file/media persistence pipeline).
   *
   * @var \Drupal\media_album_av_common\Service\MediaSaver
   */
  protected $mediaSaver;

  /**
   * The MIME type guesser.
   *
   * @var \Symfony\Component\Mime\MimeTypeGuesserInterface
   */
  protected $mimeTypeGuesser;

  /**
   * The logger.
   *
   * @var \Psr\Log\LoggerInterface
   */
  protected $logger;

  /**
   * Constructs a MediaUploadService.
   */
  public function __construct(EntityTypeManagerInterface $entity_type_manager, FileSystemInterface $file_system, MediaSaver $media_saver, $mime_type_guesser, LoggerChannelFactoryInterface $logger_factory) {
    $this->entityTypeManager = $entity_type_manager;
    $this->fileSystem = $file_system;
    $this->mediaSaver = $media_saver;
    $this->mimeTypeGuesser = $mime_type_guesser;
    $this->logger = $logger_factory->get('media_album_av_common');
  }

  /**
   * Whether the request is a Dropzone chunked upload.
   */
  public function isChunkedRequest(Request $request): bool {
    return $request->request->get('dzchunkindex') !== NULL;
  }

  /**
   * Collects the uploaded file descriptor(s) from a request.
   *
   * Handles both Dropzone modes (see media-drop-upload.js): chunked uploads
   * are appended to a temporary file and only surfaced on the last chunk;
   * plain uploads are surfaced immediately.
   *
   * @return array
   *   List of descriptors, each with keys: tmpPath, originalName,
   *   mimeType, errorCode. Empty while a chunked upload is incomplete.
   */
  public function collectUploadedFiles(Request $request): array {
    if (!$request->files->get('file')) {
      return [];
    }
    return $this->isChunkedRequest($request)
      ? $this->collectChunkUpload($request)
      : $this->collectSingleUpload($request);
  }

  /**
   * Appends a Dropzone chunk to its temporary file.
   *
   * @return array
   *   One descriptor on the last chunk, empty otherwise.
   */
  protected function collectChunkUpload(Request $request): array {
    $file = $request->files->get('file');
    if (!$file) {
      return [];
    }
    $chunkIndex = $request->request->get('dzchunkindex');
    $totalChunks = $request->request->get('dztotalchunkcount');
    $fileUuid = preg_replace('/[^a-zA-Z0-9-]/', '', (string) $request->request->get('dzuuid'));
    if ($fileUuid === NULL || $fileUuid === '' || $fileUuid === '.') {
      $fileUuid = uniqid('chunk');
    }
    $originalName = $request->request->get('dzuploadname', $file->getClientOriginalName());

    $tempDir = sys_get_temp_dir() . '/upload_chunks';
    if (!file_exists($tempDir)) {
      mkdir($tempDir, 0777, TRUE);
    }
    $tempFilePath = $tempDir . '/' . $fileUuid;

    // Append the chunk to the temporary file.
    file_put_contents($tempFilePath, file_get_contents($file->getRealPath()), FILE_APPEND);

    // Only surface the file once the last chunk landed.
    if ($chunkIndex + 1 == $totalChunks) {
      return [[
        'tmpPath' => $tempFilePath,
        'originalName' => $originalName,
        // Approximate, recomputed by the caller when creating the media.
        'mimeType' => $file->getClientMimeType(),
        'errorCode' => $file->getError(),
      ]];
    }

    return [];
  }

  /**
   * Collects plain (non-chunked) uploaded file descriptors.
   */
  protected function collectSingleUpload(Request $request): array {
    $files = $request->files->get('file');
    if (!is_array($files)) {
      $files = [$files];
    }

    $results = [];
    foreach ($files as $file) {
      if (!$file) {
        continue;
      }
      $results[] = [
        'tmpPath' => $file->getRealPath(),
        'originalName' => $file->getClientOriginalName(),
        'mimeType' => $file->getClientMimeType(),
        'errorCode' => $file->getError(),
      ];
    }
    return $results;
  }

  /**
   * Guesses a usable MIME type for an uploaded file.
   *
   * Client-provided types are unreliable (chunked uploads arrive as
   * application/octet-stream or "blob"); fall back to the extension, then
   * to sniffing the temporary file contents.
   */
  public function guessMimeType(?string $client_mime_type, string $filename, ?string $real_path = NULL): ?string {
    $mime_type = $client_mime_type;
    if ($mime_type === 'application/octet-stream' || empty($mime_type)) {
      $mime_type = $this->mimeTypeGuesser->guessMimeType($filename);
    }
    if (($mime_type === 'application/octet-stream' || empty($mime_type)) && $real_path) {
      $mime_type = $this->mimeTypeGuesser->guessMimeType($real_path);
    }
    return $mime_type ?: NULL;
  }

  /**
   * Stores file contents at a destination URI (replace mode).
   *
   * Delegates to MediaSaver::saveFileData() so the recorded size stays
   * authoritative on stream wrappers whose metadata cache cannot be
   * trusted (albumav:// S3), exactly like the previous in-controller
   * writeData() implementation.
   */
  public function storeFileData(string $data, string $destination_uri): ?FileInterface {
    return $this->mediaSaver->saveFileData($data, $destination_uri, TRUE);
  }

  /**
   * Computes the perceptual hash of a local uploaded image, when wanted.
   *
   * Same shared code path as the light-table album upload: the caller
   * passes the local temporary upload path; the optional phash submodule
   * service does the computation (NULL when unavailable/not applicable).
   */
  public function computePhashForLocalFile(?string $local_path, string $bundle): ?string {
    return $this->mediaSaver->computePhashForLocalFile($local_path, $bundle);
  }

  /**
   * Resolves the source field name for a media bundle.
   *
   * Delegates to MediaSaver::resolveSourceField().
   */
  public function getMediaSourceField(string $media_type_id): ?string {
    return $this->mediaSaver->resolveSourceField($media_type_id);
  }

  /**
   * Builds the optional folder hierarchy for an upload.
   *
   * The optional dropdown subfolder is used as the first level, then the
   * relative directory of a recursively uploaded folder is appended.
   *
   * @param string|array|null $subfolder
   *   The selected subfolder (or an array of already sanitized segments).
   * @param string $relative_path
   *   The relative path of the uploaded file (ex: "Day 1/DSC0001.jpg").
   *
   * @return array
   *   The sanitized folder segments, in order.
   */
  public function getUploadFolderSegments($subfolder, string $relative_path = ''): array {
    $segments = $this->normalizePathSegments($subfolder);

    $relative_path = str_replace('\\', '/', $relative_path);
    $relative_path = ltrim($relative_path, '/');
    if ($relative_path !== '') {
      $directory = dirname($relative_path);
      if ($directory !== '.' && $directory !== '') {
        $segments = array_merge($segments, $this->normalizePathSegments($directory));
      }
    }

    return $segments;
  }

  /**
   * Sanitizes a folder path into safe path segments.
   *
   * Empty segments, "." and ".." are dropped to prevent path traversal.
   * The depth is capped to avoid creating abusive directory trees.
   *
   * @param string|array|null $path
   *   A path string or an array of path segments.
   *
   * @return array
   *   The sanitized segments.
   */
  public function normalizePathSegments($path): array {
    if ($path === NULL || $path === '') {
      return [];
    }

    $parts = is_array($path) ? $path : preg_split('#[\\\\/]+#', (string) $path);
    $segments = [];

    foreach ($parts as $part) {
      $part = trim((string) $part);
      if ($part === '' || $part === '.' || $part === '..') {
        continue;
      }

      $safe = preg_replace('/[^a-z0-9_\-\.]/', '_', strtolower($part));
      if ($safe === '' || $safe === '.' || $safe === '..') {
        continue;
      }

      $segments[] = $safe;

      // Protect against excessively deep folder structures.
      if (count($segments) >= 32) {
        break;
      }
    }

    return $segments;
  }

  /**
   * Checks if a file already exists with the same size at the destination.
   *
   * Prevents path traversal via $destination_uri: only a plain file name
   * directly inside the destination directory is considered. The
   * basename() call strips any directory component ('../', absolute paths,
   * Windows separators), any '..' segment is rejected outright (the
   * server-built destination prefix never contains one), and for local
   * stream schemes the resolved path is additionally required to stay
   * inside the destination directory (blocks symlink escapes).
   *
   * @param string $destination_uri
   *   The destination URI, filename included.
   * @param int $file_size
   *   The size of the candidate file, in bytes.
   *
   * @return array
   *   ['exists' => bool] plus 'path'/'size' when a duplicate was found.
   */
  public function checkDuplicateFile(string $destination_uri, int $file_size): array {
    $destination_uri = str_replace('\\', '/', $destination_uri);
    if (in_array('..', explode('/', $destination_uri), TRUE)) {
      return ['exists' => FALSE];
    }
    $file_name = basename($destination_uri);
    if ($file_name === '' || $file_name === '.' || $file_name === '..') {
      return ['exists' => FALSE];
    }
    $candidate_uri = dirname($destination_uri) . '/' . $file_name;

    $scheme = \Drupal::service('stream_wrapper_manager')->getScheme($candidate_uri);
    if (in_array($scheme, [NULL, 'public', 'private', 'temporary'], TRUE)) {
      $directory_path = $this->fileSystem->realpath(dirname($destination_uri));
      $candidate_path = $this->fileSystem->realpath($candidate_uri);
      if ($directory_path === FALSE || $candidate_path === FALSE) {
        return ['exists' => FALSE];
      }
      if (!str_starts_with($candidate_path, rtrim($directory_path, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)) {
        return ['exists' => FALSE];
      }
      $existing_size = is_file($candidate_path) ? filesize($candidate_path) : FALSE;
    }
    else {
      // Remote schemes (ex: S3) have no local realpath; the basename()
      // sanitization above already restricts the lookup to a plain file
      // name inside the destination directory. file_exists() answers from
      // the s3fs metadata cache for remote schemes and misses objects
      // uploaded directly to the bucket, so prefer the authoritative
      // listing-based status (media_album_s3) when available. An unknown
      // status is treated as "not a duplicate": the upload proceeds and
      // the usual destination naming avoids collisions.
      $remote_status = $this->resolveRemoteFileStatus();
      if ($remote_status !== NULL) {
        // Exact-key HeadObject when available: a duplicate check only needs
        // this one candidate file, not a full listing of the folder.
        $status = method_exists($remote_status, 'getFileStatus')
          ? $remote_status->getFileStatus($candidate_uri)
          : $remote_status->getStatus($candidate_uri);
        $existing_size = ($status['known'] && $status['exists'] === TRUE && !$status['is_directory'])
          ? $status['size']
          : FALSE;
      }
      else {
        $existing_size = file_exists($candidate_uri) ? filesize($candidate_uri) : FALSE;
      }
    }

    // Consider it a duplicate if sizes match (same content is likely).
    if ($existing_size !== FALSE && $existing_size === $file_size) {
      return [
        'exists' => TRUE,
        'path' => $candidate_uri,
        'size' => $existing_size,
      ];
    }
    return ['exists' => FALSE];
  }

  /**
   * Lazily resolves the optional S3 remote file status service.
   *
   * @return object|null
   *   The media_album_s3 remote file status service, or NULL when the
   *   module is not enabled.
   */
  protected function resolveRemoteFileStatus() {
    try {
      if (\Drupal::hasService('media_album_s3.remote_file_status')) {
        return \Drupal::service('media_album_s3.remote_file_status');
      }
    }
    catch (\Throwable) {
    }
    return NULL;
  }

}
