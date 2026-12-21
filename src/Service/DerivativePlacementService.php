<?php

namespace Drupal\media_album_av_common\Service;

use Drupal\Core\StreamWrapper\StreamWrapperManager;
use Drupal\image\ImageStyleInterface;

/**
 * Resolves where album derivatives and thumbnails are stored.
 *
 * Pure placement policy (no IO, no S3 dependency): given a source URI
 * and optionally an album, computes the URI where the derivative or
 * generated thumbnail must live, honouring the per-album thumbnail
 * storage setting (local private:// vs albumav:// S3). Consumers then
 * read/write that URI through the standard stream-wrapper layer
 * (`file_system`, `fopen()`, image styles) — the scheme decides the
 * backend, nobody needs to know about S3.
 *
 * This is the av_common counterpart of media_album_s3 ThumbnailStorage
 * (kept there for the S3 module's own generators/proxy); both must
 * compute identical URIs — see the tests mirroring the S3 service.
 */
class DerivativePlacementService {

  /**
   * Local storage mode.
   */
  const MODE_LOCAL = 'local';

  /**
   * S3 storage mode.
   */
  const MODE_S3 = 's3';

  /**
   * Local directory used for all generated thumbnails.
   */
  const LOCAL_THUMBNAIL_DIRECTORY = 'albumav_thumbnails';

  /**
   * S3 prefix used for generated thumbnails.
   */
  const S3_THUMBNAIL_DIRECTORY = 'thumbnails';

  /**
   * The album storage resolver.
   *
   * @var \Drupal\media_album_av_common\Service\AlbumStorageResolver
   */
  protected AlbumStorageResolver $storageResolver;

  /**
   * The album lookup service.
   *
   * @var \Drupal\media_album_av_common\Service\AlbumLookup
   */
  protected AlbumLookup $albumLookup;

  /**
   * Constructs a DerivativePlacementService object.
   */
  public function __construct(AlbumStorageResolver $storage_resolver, AlbumLookup $album_lookup) {
    $this->storageResolver = $storage_resolver;
    $this->albumLookup = $album_lookup;
  }

  /**
   * Returns the configured storage mode, optionally for a given album.
   */
  public function getMode(?int $album_id = NULL): string {
    $mode = $this->storageResolver->resolve($album_id)['thumbnail_storage'];
    return in_array($mode, [self::MODE_LOCAL, self::MODE_S3], TRUE) ? $mode : self::MODE_LOCAL;
  }

  /**
   * Checks whether thumbnails are stored locally.
   */
  public function isLocal(?int $album_id = NULL): bool {
    return $this->getMode($album_id) === self::MODE_LOCAL;
  }

  /**
   * Checks whether thumbnails are stored on S3.
   */
  public function isS3(?int $album_id = NULL): bool {
    return $this->getMode($album_id) === self::MODE_S3;
  }

  /**
   * Resolves the album id for a source URI when it was not supplied.
   */
  protected function resolveAlbumId(?int $album_id, ?string $source_uri = NULL): ?int {
    if ($album_id !== NULL) {
      return $album_id;
    }
    if ($source_uri === NULL || $source_uri === '') {
      return NULL;
    }
    try {
      return $this->albumLookup->findAlbumIdForUri($source_uri);
    }
    catch (\Throwable $e) {
      return NULL;
    }
  }

  /**
   * Builds the storage URI for an image style derivative.
   *
   * Core always builds an albumav:// derivative URI because AlbumsStream is
   * writable. We relocate only derivatives whose source is albumav://;
   * private:// sources keep the core private derivative path. The configured
   * thumbnail storage decides between:
   * - local: private://albumav_thumbnails/styles/{style}/albumav/{path}
   * - S3: albumav://thumbnails/styles/{style}/albumav/{path}
   */
  public function getDerivativeUri(ImageStyleInterface $style, string $source_uri, ?int $album_id = NULL): string {
    $core_uri = $style->buildUri($source_uri);

    $album_id = $this->resolveAlbumId($album_id, $source_uri);
    $root = $this->isLocal($album_id)
      ? 'private://' . self::LOCAL_THUMBNAIL_DIRECTORY
      : 'albumav://' . self::S3_THUMBNAIL_DIRECTORY;

    // Sources already stored in the thumbnail root (generated video and
    // media thumbnails) share a single layout: every derivative lives under
    // {root}/styles/{style}/{relative path}.
    $relative = $this->getThumbnailRelativePath($source_uri);
    if ($relative !== NULL) {
      return $root . '/styles/' . $style->id() . '/' . $relative;
    }

    if (StreamWrapperManager::getScheme($source_uri) !== 'albumav') {
      return $core_uri;
    }

    $target = StreamWrapperManager::getTarget($core_uri);
    if ($target === FALSE || $target === '') {
      return $core_uri;
    }

    if ($this->isLocal($album_id)) {
      return 'private://' . self::LOCAL_THUMBNAIL_DIRECTORY . '/' . $target;
    }

    return 'albumav://' . self::S3_THUMBNAIL_DIRECTORY . '/' . $target;
  }

  /**
   * Returns the path of a URI relative to a thumbnail storage root.
   *
   * Generated thumbnails live under private://albumav_thumbnails (local) or
   * albumav://thumbnails (S3); their derivatives must stay in the same tree.
   *
   * @param string $uri
   *   The file URI.
   *
   * @return string|null
   *   The path below the root (e.g. "video/2026-11/clip-abc.png"), or NULL
   *   when the URI is not stored in a thumbnail root.
   */
  public function getThumbnailRelativePath(string $uri): ?string {
    $target = (string) StreamWrapperManager::getTarget($uri);
    if ($target === '') {
      return NULL;
    }
    foreach ([
      'private://' . self::LOCAL_THUMBNAIL_DIRECTORY,
      'albumav://' . self::S3_THUMBNAIL_DIRECTORY,
    ] as $root_uri) {
      $root_target = (string) StreamWrapperManager::getTarget($root_uri);
      if ($root_target !== '' && str_starts_with($target, $root_target . '/')) {
        return substr($target, strlen($root_target) + 1);
      }
    }
    return NULL;
  }

  /**
   * Builds the storage URI for a generated video thumbnail.
   *
   * The source directory tree is preserved, like image derivatives:
   * albumav://2026-11/VIDEO.mp4 gives
   * private://albumav_thumbnails/video/2026-11/VIDEO-<hash>.png
   * in local mode, or albumav://thumbnails/video/2026-11/... in S3.
   */
  public function getVideoThumbnailUri(string $source_uri, ?int $album_id = NULL): string {
    return $this->getThumbnailFileUri($source_uri, $this->buildVideoThumbnailFilename($source_uri), 'video', $album_id);
  }

  /**
   * Builds the storage URI for a standalone media thumbnail file.
   *
   * - local: private://albumav_thumbnails/{kind}/{source dir}/{filename}
   * - S3: albumav://thumbnails/{kind}/{source dir}/{filename}
   */
  public function getThumbnailFileUri(string $source_uri, string $filename, string $kind = 'media', ?int $album_id = NULL): string {
    $album_id = $this->resolveAlbumId($album_id, $source_uri);

    $target = (string) StreamWrapperManager::getTarget($source_uri);
    $directory = trim((string) pathinfo($target, PATHINFO_DIRNAME), '/');
    $directory = ($directory === '' || $directory === '.') ? '' : $directory . '/';
    $kind = trim($kind, '/');
    $filename = basename($filename);

    if ($this->isLocal($album_id)) {
      return 'private://' . self::LOCAL_THUMBNAIL_DIRECTORY . '/' . $kind . '/' . $directory . $filename;
    }

    return 'albumav://' . self::S3_THUMBNAIL_DIRECTORY . '/' . $kind . '/' . $directory . $filename;
  }

  /**
   * Returns the local directory for a style.
   */
  public function getLocalStyleDirectory(ImageStyleInterface $style): string {
    return 'private://' . self::LOCAL_THUMBNAIL_DIRECTORY . '/styles/' . $style->id();
  }

  /**
   * Returns the S3 directory for a style.
   */
  public function getS3StyleDirectory(ImageStyleInterface $style): string {
    return 'albumav://' . self::S3_THUMBNAIL_DIRECTORY . '/styles/' . $style->id();
  }

  /**
   * Returns the local root thumbnail directory.
   */
  public function getLocalRootDirectory(): string {
    return 'private://' . self::LOCAL_THUMBNAIL_DIRECTORY;
  }

  /**
   * Builds a stable, filesystem-safe video thumbnail filename.
   */
  public function buildVideoThumbnailFilename(string $source_uri): string {
    $target = (string) StreamWrapperManager::getTarget($source_uri);
    $basename = pathinfo($target, PATHINFO_FILENAME);
    $basename = preg_replace('/[^A-Za-z0-9._-]+/', '_', $basename) ?: 'video';
    $hash = substr(hash('sha256', $source_uri), 0, 16);

    return $basename . '-' . $hash . '.png';
  }

}
