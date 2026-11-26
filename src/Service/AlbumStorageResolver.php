<?php

declare(strict_types=1);

namespace Drupal\media_album_av_common\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\node\NodeInterface;

/**
 * Resolves the effective storage policy for a media album.
 *
 * The album content type carries optional per-album overrides:
 * - field_media_album_av_storage (public|private|albumav)
 * - field_mav_thumbnail_storage (local|s3)
 * - field_media_album_av_directory (taxonomy term)
 *
 * When an album does not set a value, the global media_album_av.settings
 * values are used. This makes the global settings a default instead of a
 * site-wide hard rule.
 *
 * Consumers (upload flows, actions, derivatives) should call resolve() so all
 * of them agree on the same scheme, directory and thumbnail backend.
 */
class AlbumStorageResolver {

  /**
   * Allowed media storage schemes.
   */
  const SCHEMES = ['public', 'private', 'albumav'];

  /**
   * Allowed thumbnail storage modes.
   */
  const THUMBNAIL_MODES = ['local', 's3'];

  /**
   * The config factory.
   *
   * @var \Drupal\Core\Config\ConfigFactoryInterface
   */
  protected $configFactory;

  /**
   * The entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  /**
   * The module handler.
   *
   * @var \Drupal\Core\Extension\ModuleHandlerInterface
   */
  protected $moduleHandler;

  /**
   * Constructs an AlbumStorageResolver.
   */
  public function __construct(ConfigFactoryInterface $config_factory, EntityTypeManagerInterface $entity_type_manager, ModuleHandlerInterface $module_handler) {
    $this->configFactory = $config_factory;
    $this->entityTypeManager = $entity_type_manager;
    $this->moduleHandler = $module_handler;
  }

  /**
   * Gets the per-album storage field name.
   */
  public function getStorageField(): string {
    $field = $this->configFactory->get('media_album_av.settings')->get('storage_field');
    return is_string($field) && $field !== '' ? $field : 'field_media_album_av_storage';
  }

  /**
   * Gets the per-album thumbnail storage field name.
   */
  public function getThumbnailStorageField(): string {
    $field = $this->configFactory->get('media_album_av.settings')->get('thumbnail_storage_field');
    return is_string($field) && $field !== '' ? $field : 'field_mav_thumbnail_storage';
  }

  /**
   * Gets the per-album directory field name.
   */
  public function getDirectoryField(): string {
    $field = $this->configFactory->get('media_album_av.settings')->get('prefered_media_directory_field');
    return is_string($field) && $field !== '' ? $field : 'field_media_album_av_directory';
  }

  /**
   * Gets the global default storage scheme.
   */
  public function getDefaultScheme(): string {
    $scheme = $this->configFactory->get('media_album_av.settings')->get('prefered_storage_location');
    return $this->normalizeScheme(is_string($scheme) ? $scheme : NULL);
  }

  /**
   * Gets the global default thumbnail storage mode.
   */
  public function getDefaultThumbnailStorage(): string {
    $mode = $this->configFactory->get('media_album_av.settings')->get('prefered_thumbnail_storage');
    return in_array($mode, self::THUMBNAIL_MODES, TRUE) ? $mode : 'local';
  }

  /**
   * Normalizes a storage scheme, falling back to a safe value.
   *
   * albumav:// requires the media_album_s3 module; otherwise private:// is
   * used so uploads never fail on a missing stream wrapper.
   */
  public function normalizeScheme(?string $scheme): string {
    if (!in_array($scheme, self::SCHEMES, TRUE)) {
      return 'private';
    }
    if ($scheme === 'albumav' && !$this->moduleHandler->moduleExists('media_album_s3')) {
      return 'private';
    }
    return $scheme;
  }

  /**
   * Resolves the effective storage policy for an album.
   *
   * @param \Drupal\node\NodeInterface|int|string|null $album
   *   The album node, its id, or NULL.
   *
   * @return array
   *   An array with keys: album_id, scheme, thumbnail_storage,
   *   directory_tid.
   */
  public function resolve($album = NULL): array {
    $node = $this->loadAlbum($album);

    $scheme = NULL;
    $thumbnail_storage = NULL;
    $directory_tid = NULL;

    if ($node) {
      $scheme = $this->readListValue($node, $this->getStorageField());
      $thumbnail_storage = $this->readListValue($node, $this->getThumbnailStorageField());
      $directory_tid = $this->readTargetId($node, $this->getDirectoryField());
    }

    return [
      'album_id' => $node ? (int) $node->id() : NULL,
      'scheme' => $this->normalizeScheme($scheme ?? $this->getDefaultScheme()),
      'thumbnail_storage' => in_array($thumbnail_storage, self::THUMBNAIL_MODES, TRUE)
        ? $thumbnail_storage
        : $this->getDefaultThumbnailStorage(),
      'directory_tid' => $directory_tid,
    ];
  }

  /**
   * Loads an album node from various input shapes.
   */
  protected function loadAlbum($album): ?NodeInterface {
    if ($album instanceof NodeInterface) {
      return $album;
    }

    if (is_int($album) || (is_string($album) && ctype_digit($album))) {
      $node = $this->entityTypeManager->getStorage('node')->load((int) $album);
      return $node instanceof NodeInterface ? $node : NULL;
    }

    return NULL;
  }

  /**
   * Reads a non-empty list_string field value.
   */
  protected function readListValue(NodeInterface $node, string $field_name): ?string {
    if ($field_name === '' || !$node->hasField($field_name) || $node->get($field_name)->isEmpty()) {
      return NULL;
    }
    $values = $node->get($field_name)->getValue();
    $value = $values[0]['value'] ?? NULL;
    return is_string($value) && $value !== '' ? $value : NULL;
  }

  /**
   * Reads a positive taxonomy target id from an entity reference field.
   */
  protected function readTargetId(NodeInterface $node, string $field_name): ?int {
    if ($field_name === '' || !$node->hasField($field_name) || $node->get($field_name)->isEmpty()) {
      return NULL;
    }
    $values = $node->get($field_name)->getValue();
    $tid = (int) ($values[0]['target_id'] ?? 0);
    return $tid > 0 ? $tid : NULL;
  }

}
