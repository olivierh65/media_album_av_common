<?php

namespace Drupal\media_album_av_common\Service;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\media\MediaInterface;
use Drupal\node\NodeInterface;

/**
 * Manages the media <-> album (node) relationship.
 *
 * Consolidates the logic previously spread across:
 * - media_drop FieldConfigHelper::addMediaToNode(),
 * - media_album_av_common AddMediaToNodeAction::addMediaToNode(),
 * - media_album_av MediaAlbumAvExportImport::importNode().
 *
 * All methods accept either entities or ids, check bundle compatibility
 * against the reference field handler settings, skip duplicates, and save
 * the node only when something changed.
 */
class AlbumMediaManager {

  /**
   * The entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  /**
   * The logger.
   *
   * @var \Psr\Log\LoggerInterface
   */
  protected $logger;

  /**
   * Constructs an AlbumMediaManager.
   */
  public function __construct(EntityTypeManagerInterface $entity_type_manager, LoggerChannelFactoryInterface $logger_factory) {
    $this->entityTypeManager = $entity_type_manager;
    $this->logger = $logger_factory->get('media_album_av_common');
  }

  /**
   * Finds media reference fields on a node bundle.
   *
   * @param string $bundle
   *   Node bundle id.
   * @param string|null $media_bundle
   *   Optional media bundle to restrict to compatible fields only.
   *
   * @return string[]
   *   Field names referencing media (compatible with $media_bundle first).
   */
  public function getAlbumMediaFields(string $bundle, ?string $media_bundle = NULL): array {
    $compatible = [];
    $others = [];
    try {
      $field_configs = $this->entityTypeManager->getStorage('field_config')->loadByProperties([
        'entity_type' => 'node',
        'bundle' => $bundle,
      ]);
    }
    catch (\Exception $e) {
      return [];
    }
    foreach ($field_configs as $field_config) {
      $field_type = $field_config->getType();
      if (($field_type !== 'entity_reference' && $field_type !== 'media_album_media_reference') ||
          $field_config->getSetting('target_type') !== 'media') {
        continue;
      }
      $field_name = $field_config->getName();
      if ($media_bundle === NULL) {
        $compatible[] = $field_name;
        continue;
      }
      $target_bundles = $field_config->getSetting('handler_settings')['target_bundles'] ?? [];
      if (empty($target_bundles) || isset($target_bundles[$media_bundle])) {
        $compatible[] = $field_name;
      }
      else {
        $others[] = $field_name;
      }
    }
    return array_merge($compatible, $others);
  }

  /**
   * Resolves the media field to use on an album node.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The album node.
   * @param string|null $field_name
   *   Explicit field name, or NULL for auto-detection.
   * @param string|null $media_bundle
   *   Optional media bundle for compatibility check.
   *
   * @return string|null
   *   Field name, or NULL when none is usable.
   */
  public function resolveAlbumField(NodeInterface $node, ?string $field_name = NULL, ?string $media_bundle = NULL): ?string {
    if ($field_name !== NULL) {
      if (!$node->hasField($field_name)) {
        return NULL;
      }
      if ($media_bundle !== NULL && !$this->isMediaCompatible($node, $field_name, $media_bundle)) {
        return NULL;
      }
      return $field_name;
    }
    $fields = $this->getAlbumMediaFields($node->bundle(), $media_bundle);
    foreach ($fields as $candidate) {
      if ($node->hasField($candidate)) {
        return $candidate;
      }
    }
    return NULL;
  }

  /**
   * Checks whether a media bundle is accepted by a node reference field.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The album node.
   * @param string $field_name
   *   Reference field name.
   * @param string $media_bundle
   *   Media bundle id.
   *
   * @return bool
   *   TRUE when compatible (or no restriction configured).
   */
  public function isMediaCompatible(NodeInterface $node, string $field_name, string $media_bundle): bool {
    try {
      $field_config = $this->entityTypeManager->getStorage('field_config')->load('node.' . $node->bundle() . '.' . $field_name);
    }
    catch (\Exception $e) {
      return FALSE;
    }
    if (!$field_config) {
      return FALSE;
    }
    $target_bundles = $field_config->getSetting('handler_settings')['target_bundles'] ?? [];
    return empty($target_bundles) || isset($target_bundles[$media_bundle]);
  }

  /**
   * Returns the media ids referenced by an album node.
   *
   * @param \Drupal\node\NodeInterface|int $node
   *   Node entity or nid.
   * @param string|null $field_name
   *   Reference field, or NULL for all media fields.
   *
   * @return int[]
   *   Media ids in field order.
   */
  public function getAlbumMediaIds($node, ?string $field_name = NULL): array {
    $node = $this->loadNode($node);
    if (!$node) {
      return [];
    }
    $fields = $field_name !== NULL ? [$field_name] : $this->getAlbumMediaFields($node->bundle());
    $ids = [];
    foreach ($fields as $candidate) {
      if (!$node->hasField($candidate)) {
        continue;
      }
      foreach ($node->get($candidate) as $item) {
        if (!empty($item->target_id)) {
          $ids[] = (int) $item->target_id;
        }
      }
    }
    return array_values(array_unique($ids));
  }

  /**
   * Adds one or more medias to an album.
   *
   * Skips medias already referenced (idempotent) and incompatible bundles.
   * The node is saved once, only when at least one media was added.
   *
   * @param \Drupal\media\MediaInterface|int|array $media
   *   Media entity, mid, or list of those.
   * @param \Drupal\node\NodeInterface|int $node
   *   Album node entity or nid.
   * @param string|null $field_name
   *   Reference field, or NULL for auto-detection.
   *
   * @return array
   *   ['added' => int[], 'skipped_duplicate' => int[], 'skipped_incompatible' => int[], 'field' => ?string].
   */
  public function addMediaToAlbum($media, $node, ?string $field_name = NULL): array {
    $result = ['added' => [], 'skipped_duplicate' => [], 'skipped_incompatible' => [], 'field' => NULL];
    $node = $this->loadNode($node);
    if (!$node) {
      return $result;
    }
    $medias = $this->loadMedias($media);
    if (empty($medias)) {
      return $result;
    }
    // Resolve the field on the first media bundle; all medias share it.
    $first = reset($medias);
    $field = $this->resolveAlbumField($node, $field_name, $first->bundle());
    if ($field === NULL) {
      $result['skipped_incompatible'] = array_keys($medias);
      return $result;
    }
    $result['field'] = $field;

    $current = $node->get($field)->getValue();
    $existing = [];
    foreach ($current as $item) {
      if (!empty($item['target_id'])) {
        $existing[(int) $item['target_id']] = TRUE;
      }
    }
    foreach ($medias as $mid => $media_entity) {
      if (isset($existing[$mid])) {
        $result['skipped_duplicate'][] = $mid;
        continue;
      }
      if (!$this->isMediaCompatible($node, $field, $media_entity->bundle())) {
        $result['skipped_incompatible'][] = $mid;
        continue;
      }
      $current[] = ['target_id' => $mid];
      $existing[$mid] = TRUE;
      $result['added'][] = $mid;
    }
    if (!empty($result['added'])) {
      try {
        $node->set($field, $current);
        $node->save();
      }
      catch (\Exception $e) {
        $this->logger->error('Could not add @count media(s) to album @nid: @msg.', [
          '@count' => count($result['added']),
          '@nid' => $node->id(),
          '@msg' => $e->getMessage(),
        ]);
        $result['skipped_incompatible'] = array_merge($result['skipped_incompatible'], $result['added']);
        $result['added'] = [];
      }
    }
    return $result;
  }

  /**
   * Removes one or more medias from an album.
   *
   * @param \Drupal\media\MediaInterface|int|array $media
   *   Media entity, mid, or list of those.
   * @param \Drupal\node\NodeInterface|int $node
   *   Album node entity or nid.
   * @param string|null $field_name
   *   Reference field, or NULL for all media fields.
   *
   * @return array
   *   ['removed' => int[], 'missing' => int[]].
   */
  public function removeMediaFromAlbum($media, $node, ?string $field_name = NULL): array {
    $result = ['removed' => [], 'missing' => []];
    $node = $this->loadNode($node);
    if (!$node) {
      return $result;
    }
    $mids = [];
    foreach ((array) $media as $item) {
      $mids[] = $item instanceof MediaInterface ? (int) $item->id() : (int) $item;
    }
    $mids = array_values(array_unique(array_filter($mids)));
    if (empty($mids)) {
      return $result;
    }
    $fields = $field_name !== NULL ? [$field_name] : $this->getAlbumMediaFields($node->bundle());
    $changed = FALSE;
    foreach ($fields as $candidate) {
      if (!$node->hasField($candidate)) {
        continue;
      }
      $values = $node->get($candidate)->getValue();
      $kept = [];
      foreach ($values as $item) {
        if (!empty($item['target_id']) && in_array((int) $item['target_id'], $mids, TRUE)) {
          $result['removed'][] = (int) $item['target_id'];
          $changed = TRUE;
          continue;
        }
        $kept[] = $item;
      }
      if ($changed) {
        $node->set($candidate, $kept);
      }
    }
    $result['removed'] = array_values(array_unique($result['removed']));
    $result['missing'] = array_values(array_diff($mids, $result['removed']));
    if ($changed) {
      try {
        $node->save();
      }
      catch (\Exception $e) {
        $this->logger->error('Could not remove media(s) from album @nid: @msg.', ['@nid' => $node->id(), '@msg' => $e->getMessage()]);
        $result['missing'] = $mids;
        $result['removed'] = [];
      }
    }
    return $result;
  }

  /**
   * Reorders the medias of an album field.
   *
   * @param \Drupal\node\NodeInterface|int $node
   *   Album node entity or nid.
   * @param int[] $ordered_mids
   *   Media ids in the desired order. Ids not listed are kept at the end in
   *   their current relative order.
   * @param string|null $field_name
   *   Reference field, or NULL for auto-detection.
   *
   * @return bool
   *   TRUE when the order was applied and saved.
   */
  public function reorderAlbumMedias($node, array $ordered_mids, ?string $field_name = NULL): bool {
    $node = $this->loadNode($node);
    if (!$node) {
      return FALSE;
    }
    $field = $this->resolveAlbumField($node, $field_name);
    if ($field === NULL) {
      return FALSE;
    }
    $ordered_mids = array_values(array_unique(array_map('intval', array_filter($ordered_mids))));
    if (empty($ordered_mids)) {
      return FALSE;
    }
    $current = [];
    foreach ($node->get($field) as $item) {
      // $item is an EntityReferenceItem object when iterating the field
      // directly (not an array as with getValue()).
      if (!empty($item->target_id)) {
        $current[] = (int) $item->target_id;
      }
    }
    $wanted = [];
    foreach ($ordered_mids as $mid) {
      if (in_array($mid, $current, TRUE)) {
        $wanted[] = $mid;
      }
    }
    foreach ($current as $mid) {
      if (!in_array($mid, $wanted, TRUE)) {
        $wanted[] = $mid;
      }
    }
    if ($wanted === $current) {
      return TRUE;
    }
    $values = [];
    foreach ($wanted as $mid) {
      $values[] = ['target_id' => $mid];
    }
    try {
      $node->set($field, $values);
      $node->save();
    }
    catch (\Exception $e) {
      $this->logger->error('Could not reorder medias of album @nid: @msg.', ['@nid' => $node->id(), '@msg' => $e->getMessage()]);
      return FALSE;
    }
    return TRUE;
  }

  /**
   * Loads a node from an entity or id.
   *
   * @param \Drupal\node\NodeInterface|int $node
   *   Node entity or nid.
   *
   * @return \Drupal\node\NodeInterface|null
   *   The node, or NULL when it cannot be loaded.
   */
  protected function loadNode($node): ?NodeInterface {
    if ($node instanceof NodeInterface) {
      return $node;
    }
    if (!is_numeric($node) || (int) $node <= 0) {
      return NULL;
    }
    try {
      $loaded = $this->entityTypeManager->getStorage('node')->load((int) $node);
    }
    catch (\Exception $e) {
      return NULL;
    }
    return $loaded instanceof NodeInterface ? $loaded : NULL;
  }

  /**
   * Loads medias from entities, ids or a mix.
   *
   * @param \Drupal\media\MediaInterface|int|array $media
   *   Media entity, mid, or list of those.
   *
   * @return \Drupal\media\MediaInterface[]
   *   Loaded medias keyed by mid.
   */
  protected function loadMedias($media): array {
    $items = $media instanceof MediaInterface || is_numeric($media) ? [$media] : (array) $media;
    $entities = [];
    $mids = [];
    foreach ($items as $item) {
      if ($item instanceof MediaInterface) {
        $entities[(int) $item->id()] = $item;
      }
      elseif (is_numeric($item) && (int) $item > 0) {
        $mids[] = (int) $item;
      }
    }
    if (!empty($mids)) {
      try {
        $loaded = $this->entityTypeManager->getStorage('media')->loadMultiple(array_unique($mids));
      }
      catch (\Exception $e) {
        $loaded = [];
      }
      foreach ($loaded as $mid => $entity) {
        if ($entity instanceof MediaInterface) {
          $entities[(int) $mid] = $entity;
        }
      }
    }
    return $entities;
  }

}
