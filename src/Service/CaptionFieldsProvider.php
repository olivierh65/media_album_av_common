<?php

namespace Drupal\media_album_av_common\Service;

use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\Plugin\Field\FieldType\EntityReferenceItemInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\datetime\Plugin\Field\FieldType\DateTimeItem;

/**
 * Single source of truth for the caption-field selects of an album.
 *
 * Both album forms expose the same two selects:
 * - "Cover caption field": field used as caption for the cover image
 *   only, populated by CreateAlbumForm (creation) and by
 *   GroupingFieldsWidget (node edition).
 * - "Media caption field": field used as caption for album medias,
 *   populated by the same two forms.
 *
 * Both selects deliberately propose fields from BOTH sources: album
 * (node) fields, prefixed "[A] ", and media fields, prefixed "[M] ",
 * grouped album-first then media, alphabetical within each group. A
 * media caption can thus come from the media itself or from its album
 * (same value for every media of the album), and a cover caption can
 * come from the album or from the cover media. Option keys carry the
 * source ("a|type|field_name" / "m|type|field_name") so same-named
 * fields on both entities stay distinct; legacy stored values
 * ("type|field_name" or plain field name, from when the selects were
 * single-source) are still resolved, preferring the select's historic
 * source (cover => album, media => media).
 *
 * The eligibility logic used to be duplicated in both places and had
 * diverged: the edition widget only recognised plain 'entity_reference'
 * media fields, whereas the creation form also accepts the custom
 * 'media_album_media_reference' field type used by album nodes. As a
 * result the "Media caption field" select was empty on edition. It now
 * lives here only, so creation and edition can never diverge again.
 */
class CaptionFieldsProvider {

  /**
   * Field types eligible as a caption (text-like).
   */
  protected const TEXT_TYPES = ['string', 'string_long', 'text', 'text_long', 'text_with_summary'];

  /**
   * Field types eligible as a caption (date-like).
   */
  protected const DATE_TYPES = ['datetime', 'daterange', 'timestamp', 'created', 'changed'];

  /**
   * Field types that can reference medias on an album node.
   */
  protected const MEDIA_REFERENCE_TYPES = ['entity_reference', 'media_album_media_reference'];

  /**
   * Label prefix for album (node) fields in caption selects.
   */
  public const PREFIX_ALBUM = '[A] ';

  /**
   * Label prefix for media fields in caption selects.
   */
  public const PREFIX_MEDIA = '[M] ';

  /**
   * Option-key source segment for album (node) fields.
   */
  public const SOURCE_ALBUM = 'a';

  /**
   * Option-key source segment for media fields.
   */
  public const SOURCE_MEDIA = 'm';

  /**
   * The entity field manager.
   */
  protected EntityFieldManagerInterface $entityFieldManager;

  /**
   * The logger channel.
   */
  protected LoggerChannelInterface $logger;

  public function __construct(EntityFieldManagerInterface $entity_field_manager, LoggerChannelFactoryInterface $logger_factory) {
    $this->entityFieldManager = $entity_field_manager;
    $this->logger = $logger_factory->get('media_album_av_common');
  }

  /**
   * Options for the "Cover caption field" select of an album node bundle.
   *
   * Album fields ("[A] ", from the node) AND media fields ("[M] ", from
   * the media bundles accepted by the album): a cover caption may come
   * from the album itself or from the cover media. Grouped album-first
   * then media, alphabetical within each group.
   *
   * @param string $node_bundle
   *   The album node bundle (content type).
   *
   * @return array
   *   Eligible fields keyed by "source|type|field_name" ("a|..." album,
   *   "m|..." media), labels prefixed accordingly.
   */
  public function getCoverCaptionFieldOptions(string $node_bundle): array {
    return $this->getAllCaptionFieldOptions($node_bundle);
  }

  /**
   * Options for the "Media caption field" select of an album.
   *
   * Same mixed list as the cover select: media fields ("[M] ") from the
   * media bundles accepted by the node's media reference fields
   * ('entity_reference' AND the custom 'media_album_media_reference',
   * both targeting 'media' — the custom type was missed by the edition
   * widget, leaving the select empty), plus album fields ("[A] ") so a
   * media caption can also be read from the containing album.
   *
   * @param string $node_bundle
   *   The album node bundle (content type).
   *
   * @return array
   *   Eligible fields keyed by "source|type|field_name", labels prefixed
   *   accordingly, grouped album-first then media.
   */
  public function getMediaCaptionFieldOptions(string $node_bundle): array {
    return $this->getAllCaptionFieldOptions($node_bundle);
  }

  /**
   * Mixed album + media caption options, grouped [A] then [M].
   *
   * @return array
   *   Options keyed by "source|type|field_name", each group sorted
   *   alphabetically by label.
   */
  protected function getAllCaptionFieldOptions(string $node_bundle): array {
    $options = [];
    try {
      $album_options = $this->getAlbumCaptionFieldOptions($node_bundle);
      $media_options = $this->getMediaCaptionFieldOptionsForBundle($node_bundle);
      asort($album_options, SORT_NATURAL | SORT_FLAG_CASE);
      asort($media_options, SORT_NATURAL | SORT_FLAG_CASE);
      $options = $album_options + $media_options;
    }
    catch (\Throwable $e) {
      $this->logger->warning(
        'Error while loading caption field options for @bundle: @message',
        ['@bundle' => $node_bundle, '@message' => $e->getMessage()]
      );
    }
    return $options;
  }

  /**
   * Eligible album (node) caption fields, keys "a|type|field_name".
   */
  protected function getAlbumCaptionFieldOptions(string $node_bundle): array {
    $options = [];
    foreach ($this->entityFieldManager->getFieldDefinitions('node', $node_bundle) as $field_name => $field_definition) {
      if ($this->isCaptionEligible($field_definition)) {
        $options[self::SOURCE_ALBUM . '|' . $field_definition->getType() . '|' . $field_name] = self::PREFIX_ALBUM . ($field_definition->getLabel() ?: $field_name);
      }
    }
    return $options;
  }

  /**
   * Eligible media caption fields, keys "m|type|field_name".
   */
  protected function getMediaCaptionFieldOptionsForBundle(string $node_bundle): array {
    $options = [];
    foreach ($this->getAcceptedMediaBundles($node_bundle) as $media_bundle) {
      $media_fields = $this->entityFieldManager->getFieldDefinitions('media', $media_bundle);
      foreach ($media_fields as $field_name => $field_definition) {
        if ($this->isCaptionEligible($field_definition)) {
          $key = self::SOURCE_MEDIA . '|' . $field_definition->getType() . '|' . $field_name;
          if (!isset($options[$key])) {
            $options[$key] = self::PREFIX_MEDIA . ($field_definition->getLabel() ?: $field_name);
          }
        }
      }
    }
    return $options;
  }

  /**
   * Resolve a stored caption-field value to a select option key.
   *
   * Accepts the current "source|type|field_name" format (exact match),
   * and legacy formats from the single-source era: "type|field_name"
   * (cover values were album fields, media values were media fields)
   * and plain "field_name". For legacy values matching both sources,
   * $preferred_source wins; without it, the first group in option order
   * (album) wins. Returns '' when nothing matches.
   *
   * @param array $options
   *   Options keyed by "source|type|field_name".
   * @param string|null $stored
   *   Stored value (current or legacy format).
   * @param string|null $preferred_source
   *   self::SOURCE_ALBUM for the cover select, self::SOURCE_MEDIA for
   *   the media select; only used for legacy ambiguous values.
   */
  public function resolveCaptionFieldKey(array $options, ?string $stored, ?string $preferred_source = NULL): string {
    if (empty($stored)) {
      return '';
    }
    if (isset($options[$stored])) {
      return $stored;
    }
    $parts = explode('|', $stored);
    $is_sourced = count($parts) === 3 && in_array($parts[0], [self::SOURCE_ALBUM, self::SOURCE_MEDIA], TRUE);
    if ($is_sourced) {
      // Explicit source but unknown key: do not guess another source.
      return '';
    }
    // Legacy "type|field_name" or plain "field_name": strip the source
    // segment from option keys and compare the remainder.
    $candidates = [];
    foreach (array_keys($options) as $key) {
      $key_parts = explode('|', $key);
      $remainder = count($key_parts) === 3 ? implode('|', array_slice($key_parts, 1)) : $key;
      $field_name = count($key_parts) === 3 ? $key_parts[2] : ($key_parts[1] ?? $key_parts[0] ?? '');
      if ($remainder === $stored || $field_name === $stored) {
        $candidates[] = $key;
      }
    }
    if ($preferred_source !== NULL) {
      foreach ($candidates as $key) {
        if (str_starts_with($key, $preferred_source . '|')) {
          return $key;
        }
      }
    }
    return $candidates[0] ?? '';
  }

  /**
   * Resolve the caption text of an entity for a stored caption config.
   *
   * Single implementation shared by the gallery renderers (fancybox,
   * glightbox), which previously each had a copy whose entity-reference
   * branch was dead: it tested `method_exists($item, 'entity')`, but
   * `entity` is a magic property of EntityReferenceItem (not a method),
   * so taxonomy captions always resolved to ''. Note that
   * `$item->getEntity()` is NOT the referenced entity either (it returns
   * the containing entity); the referenced entity is `$item->entity`.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The node (cover) or media whose caption is wanted.
   * @param string $caption_config
   *   Stored config: "source|type|field_name", legacy
   *   "type|field_name", or plain "field_name".
   *
   * @return string
   *   Caption text (taxonomy labels joined with ", " for multi-value
   *   references), or '' when unset/unresolvable.
   */
  public function resolveCaptionValue(EntityInterface $entity, string $caption_config): string {
    if ($caption_config === '') {
      return '';
    }
    // Parse the config: current "source|type|field_name" (source 'a' =
    // album/node, 'm' = media; a mismatch with the given entity yields
    // '' so callers can fall back to the other entity), legacy
    // "type|field_name", or plain "field_name" (resolved on the given
    // entity, whatever its type).
    $parts = explode('|', $caption_config);
    if (count($parts) === 3 && in_array($parts[0], [self::SOURCE_ALBUM, self::SOURCE_MEDIA], TRUE)) {
      $expected_entity_type = $parts[0] === self::SOURCE_ALBUM ? 'node' : 'media';
      if ($entity->getEntityTypeId() !== $expected_entity_type) {
        return '';
      }
      $field_name = $parts[2];
    }
    elseif (count($parts) >= 2) {
      $field_name = $parts[count($parts) - 1];
    }
    else {
      $field_name = $caption_config;
    }
    if ($field_name === '' || !$entity->hasField($field_name)) {
      return '';
    }
    $field = $entity->get($field_name);
    if ($field->isEmpty()) {
      return '';
    }

    foreach ($field as $item) {
      // Entity reference (e.g. taxonomy term): referenced label(s).
      if ($item instanceof EntityReferenceItemInterface) {
        $referenced = $item->entity ?? NULL;
        $label = $referenced ? (string) ($referenced->label() ?? '') : '';
        if ($label !== '') {
          $labels[] = $label;
        }
        continue;
      }
      // Date field: formatted d/m/Y (existing behaviour).
      if ($item instanceof DateTimeItem && isset($item->value) && $item->date) {
        return $item->date->format('d/m/Y');
      }
      // Text / string fields: first non-empty value wins.
      $value = (string) ($item->value ?? '');
      if ($value !== '') {
        return $value;
      }
    }
    return isset($labels) ? implode(', ', $labels) : '';
  }

  /**
   * Whether a field definition can serve as a caption field.
   *
   * Text and date fields, plus taxonomy term references (whose label(s)
   * can be rendered as a caption). Identical for node (cover) and media
   * fields, and identical in the creation form and the edition widget.
   */
  protected function isCaptionEligible(FieldDefinitionInterface $field_definition): bool {
    $field_type = $field_definition->getType();
    if (in_array($field_type, self::TEXT_TYPES, TRUE) || in_array($field_type, self::DATE_TYPES, TRUE)) {
      return TRUE;
    }
    return $field_type === 'entity_reference'
      && $field_definition->getSetting('target_type') === 'taxonomy_term';
  }

  /**
   * Media bundles accepted by the media reference fields of a node bundle.
   *
   * @return string[]
   *   De-duplicated media bundle machine names.
   */
  protected function getAcceptedMediaBundles(string $node_bundle): array {
    $media_bundles = [];
    $node_fields = $this->entityFieldManager->getFieldDefinitions('node', $node_bundle);
    foreach ($node_fields as $field_definition) {
      if (in_array($field_definition->getType(), self::MEDIA_REFERENCE_TYPES, TRUE)
        && $field_definition->getSetting('target_type') === 'media') {
        $handler_settings = $field_definition->getSetting('handler_settings') ?? [];
        foreach (($handler_settings['target_bundles'] ?? []) as $bundle) {
          $media_bundles[$bundle] = $bundle;
        }
      }
    }
    return array_values($media_bundles);
  }

}
