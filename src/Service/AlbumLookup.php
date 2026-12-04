<?php

declare(strict_types=1);

namespace Drupal\media_album_av_common\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;

/**
 * Resolves the album node that owns a file or a media.
 *
 * This is the reverse of AlbumStorageResolver: given a file (or its URI), it
 * finds the album node referencing the media that uses the file. Consumers
 * such as derivative generators can then resolve the per-album storage policy
 * even when they only know the source file URI.
 *
 * Lookups are cached per request to avoid repeating entity queries when the
 * same file is requested several times (for example multiple image styles).
 */
class AlbumLookup {

  /**
   * The entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected EntityTypeManagerInterface $entityTypeManager;

  /**
   * The entity field manager.
   *
   * @var \Drupal\Core\Entity\EntityFieldManagerInterface
   */
  protected EntityFieldManagerInterface $entityFieldManager;

  /**
   * The config factory.
   *
   * @var \Drupal\Core\Config\ConfigFactoryInterface
   */
  protected ConfigFactoryInterface $configFactory;

  /**
   * Per-request cache of album ids keyed by file id.
   *
   * @var array<int, int|null>
   */
  protected array $fileAlbumCache = [];

  /**
   * Per-request cache of media ids keyed by file id.
   *
   * @var array<int, int[]>
   */
  protected array $fileMediaCache = [];

  /**
   * Per-request cache of album node ids keyed by media id.
   *
   * @var array<int, int[]>
   */
  protected array $mediaNodeCache = [];

  /**
   * Cached media file field names.
   *
   * @var string[]|null
   */
  protected ?array $mediaFileFields = NULL;

  /**
   * Cached node media reference field names keyed by album bundle.
   *
   * @var array<string, string[]>
   */
  protected array $nodeMediaFields = [];

  /**
   * Constructs an AlbumLookup object.
   */
  public function __construct(EntityTypeManagerInterface $entity_type_manager, EntityFieldManagerInterface $entity_field_manager, ConfigFactoryInterface $config_factory) {
    $this->entityTypeManager = $entity_type_manager;
    $this->entityFieldManager = $entity_field_manager;
    $this->configFactory = $config_factory;
  }

  /**
   * Gets the configured album content type.
   */
  public function getAlbumContentType(): string {
    $bundle = $this->configFactory->get('media_album_av.settings')->get('album_content_type');
    return is_string($bundle) && $bundle !== '' ? $bundle : 'media_album_av';
  }

  /**
   * Finds the album id for a file URI.
   *
   * @param string $uri
   *   The file URI (for example albumav://... or private://...).
   *
   * @return int|null
   *   The album node id, or NULL when the file does not belong to an album.
   */
  public function findAlbumIdForUri(string $uri): ?int {
    if ($uri === '') {
      return NULL;
    }

    try {
      $fids = $this->entityTypeManager->getStorage('file')->getQuery()
        ->accessCheck(FALSE)
        ->condition('uri', $uri)
        ->range(0, 1)
        ->execute();
    }
    catch (\Throwable $e) {
      return NULL;
    }

    if (empty($fids)) {
      return NULL;
    }

    return $this->findAlbumIdForFileId((int) reset($fids));
  }

  /**
   * Finds the album id for a file id.
   *
   * @param int $fid
   *   The file id.
   *
   * @return int|null
   *   The album node id, or NULL when the file does not belong to an album.
   */
  public function findAlbumIdForFileId(int $fid): ?int {
    if (array_key_exists($fid, $this->fileAlbumCache)) {
      return $this->fileAlbumCache[$fid];
    }

    $album_bundle = $this->getAlbumContentType();
    $album_id = NULL;

    foreach ($this->findMediaIdsForFileId($fid) as $mid) {
      foreach ($this->findAlbumNodeIdsForMediaId($mid, $album_bundle) as $nid) {
        $album_id = $nid;
        break 2;
      }
    }

    return $this->fileAlbumCache[$fid] = $album_id;
  }

  /**
   * Finds media ids whose file/image field points to a file id.
   *
   * @param int $fid
   *   The file id.
   *
   * @return int[]
   *   Media ids referencing the file.
   */
  protected function findMediaIdsForFileId(int $fid): array {
    if (isset($this->fileMediaCache[$fid])) {
      return $this->fileMediaCache[$fid];
    }

    $mids = [];
    foreach ($this->getMediaFileFields() as $field_name) {
      try {
        $found = $this->entityTypeManager->getStorage('media')->getQuery()
          ->accessCheck(FALSE)
          ->condition($field_name . '.target_id', $fid)
          ->range(0, 50)
          ->execute();
      }
      catch (\Throwable $e) {
        continue;
      }
      foreach ($found as $mid) {
        $mids[(int) $mid] = (int) $mid;
      }
    }

    return $this->fileMediaCache[$fid] = array_values($mids);
  }

  /**
   * Finds album node ids of a given bundle referencing a media id.
   *
   * @param int $mid
   *   The media id.
   * @param string $album_bundle
   *   The album content type.
   *
   * @return int[]
   *   Album node ids referencing the media.
   */
  protected function findAlbumNodeIdsForMediaId(int $mid, string $album_bundle): array {
    $cache_key = $mid . ':' . $album_bundle;
    if (isset($this->mediaNodeCache[$cache_key])) {
      return $this->mediaNodeCache[$cache_key];
    }

    $nids = [];
    foreach ($this->getNodeMediaFields($album_bundle) as $field_name) {
      try {
        $found = $this->entityTypeManager->getStorage('node')->getQuery()
          ->accessCheck(FALSE)
          ->condition('type', $album_bundle)
          ->condition($field_name . '.target_id', $mid)
          ->range(0, 50)
          ->execute();
      }
      catch (\Throwable $e) {
        continue;
      }
      foreach ($found as $nid) {
        $nids[(int) $nid] = (int) $nid;
      }
    }

    return $this->mediaNodeCache[$cache_key] = array_values($nids);
  }

  /**
   * Gets media field names that store file or image references.
   *
   * @return string[]
   *   Field names on media entities.
   */
  protected function getMediaFileFields(): array {
    if ($this->mediaFileFields !== NULL) {
      return $this->mediaFileFields;
    }

    $fields = [];
    foreach (['file', 'image', 'video_file', 'file_default'] as $field_type) {
      try {
        $map = $this->entityFieldManager->getFieldMapByFieldType($field_type);
      }
      catch (\Throwable $e) {
        continue;
      }
      foreach (array_keys($map['media'] ?? []) as $field_name) {
        $fields[$field_name] = $field_name;
      }
    }

    return $this->mediaFileFields = array_values($fields);
  }

  /**
   * Gets node field names of an album bundle that reference media entities.
   *
   * @param string $album_bundle
   *   The album content type.
   *
   * @return string[]
   *   Field names on the album bundle.
   */
  protected function getNodeMediaFields(string $album_bundle): array {
    if (isset($this->nodeMediaFields[$album_bundle])) {
      return $this->nodeMediaFields[$album_bundle];
    }

    $fields = [];
    try {
      $definitions = $this->entityFieldManager->getFieldDefinitions('node', $album_bundle);
    }
    catch (\Throwable $e) {
      return $this->nodeMediaFields[$album_bundle] = [];
    }

    foreach ($definitions as $field_name => $definition) {
      $field_type = $definition->getType();
      if (($field_type !== 'entity_reference' && $field_type !== 'media_album_media_reference') ||
          $definition->getSetting('target_type') !== 'media') {
        continue;
      }
      $fields[$field_name] = $field_name;
    }

    return $this->nodeMediaFields[$album_bundle] = array_values($fields);
  }

}
