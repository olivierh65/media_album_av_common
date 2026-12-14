<?php

namespace Drupal\media_album_av_common\Service;

use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;

/**
 * Single source of truth for the caption-field selects of an album.
 *
 * Both album forms expose the same two selects:
 * - "Cover caption field": node field used as caption for the cover image
 *   only, populated by CreateAlbumForm (creation) and by
 *   GroupingFieldsWidget (node edition).
 * - "Media caption field": media field used as caption for album medias,
 *   populated by the same two forms.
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
   * @param string $node_bundle
   *   The album node bundle (content type).
   *
   * @return array
   *   Eligible node fields keyed by "type|field_name", labels as values.
   */
  public function getCoverCaptionFieldOptions(string $node_bundle): array {
    $options = [];
    try {
      foreach ($this->entityFieldManager->getFieldDefinitions('node', $node_bundle) as $field_name => $field_definition) {
        if ($this->isCaptionEligible($field_definition)) {
          $options[$field_definition->getType() . '|' . $field_name] = $field_definition->getLabel() ?: $field_name;
        }
      }
    }
    catch (\Throwable $e) {
      $this->logger->warning(
        'Error while loading cover caption field options for @bundle: @message',
        ['@bundle' => $node_bundle, '@message' => $e->getMessage()]
      );
    }
    return $options;
  }

  /**
   * Options for the "Media caption field" select of an album.
   *
   * Collects the media bundles accepted by the node's media reference
   * fields ('entity_reference' AND the custom
   * 'media_album_media_reference', both targeting 'media'), then lists
   * their eligible caption fields. This is the logic the creation form
   * already used; the edition widget missed the custom type and
   * returned no option at all.
   *
   * @param string $node_bundle
   *   The album node bundle (content type).
   *
   * @return array
   *   Eligible media fields keyed by "type|field_name", labels as values.
   */
  public function getMediaCaptionFieldOptions(string $node_bundle): array {
    $options = [];
    try {
      foreach ($this->getAcceptedMediaBundles($node_bundle) as $media_bundle) {
        $media_fields = $this->entityFieldManager->getFieldDefinitions('media', $media_bundle);
        foreach ($media_fields as $field_name => $field_definition) {
          if ($this->isCaptionEligible($field_definition)) {
            $key = $field_definition->getType() . '|' . $field_name;
            if (!isset($options[$key])) {
              $options[$key] = $field_definition->getLabel() ?: $field_name;
            }
          }
        }
      }
    }
    catch (\Throwable $e) {
      $this->logger->warning(
        'Error while loading media caption field options for @bundle: @message',
        ['@bundle' => $node_bundle, '@message' => $e->getMessage()]
      );
    }
    return $options;
  }

  /**
   * Resolve a stored caption-field value to a select option key.
   *
   * Accepts the current "type|field_name" format and the legacy plain
   * field name, and returns '' when the value matches no option (e.g.
   * the field was removed). Shared by both forms, which previously
   * rebuilt the same field-name map inline.
   *
   * @param array $options
   *   Options keyed by "type|field_name".
   * @param string|null $stored
   *   Stored value (current or legacy format).
   */
  public function resolveCaptionFieldKey(array $options, ?string $stored): string {
    if (empty($stored)) {
      return '';
    }
    if (isset($options[$stored])) {
      return $stored;
    }
    foreach (array_keys($options) as $key) {
      $parts = explode('|', $key, 2);
      if (($parts[1] ?? NULL) === $stored) {
        return $key;
      }
    }
    return '';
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
