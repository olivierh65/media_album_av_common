<?php

namespace Drupal\media_album_av_common\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\node\NodeInterface;

/**
 * Album editable media fields, grouped by designation.
 *
 * Extracted from BaseAlbumAction (where the step-2 action forms use it)
 * so the same grouping can be reused outside the AJAX action modals —
 * notably the light-table album upload attributes form, which renders
 * the very same widgets as the media-drop/manage step 2.
 *
 * The grouping logic itself is unchanged; the only parameterisation is
 * $notify on getGroupedFields(): the original code added a messenger
 * status when several media bundles are accepted, which the action
 * forms want but a page-embedded form does not.
 */
class AlbumEditableFieldsService {

  use StringTranslationTrait;

  /**
   * The entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  /**
   * The config factory.
   *
   * @var \Drupal\Core\Config\ConfigFactoryInterface
   */
  protected $configFactory;

  /**
   * The messenger.
   *
   * @var \Drupal\Core\Messenger\MessengerInterface
   */
  protected $messenger;

  /**
   * Constructs an AlbumEditableFieldsService.
   */
  public function __construct(EntityTypeManagerInterface $entity_type_manager, ConfigFactoryInterface $config_factory, MessengerInterface $messenger) {
    $this->entityTypeManager = $entity_type_manager;
    $this->configFactory = $config_factory;
    $this->messenger = $messenger;
  }

  /**
   * First target vocabulary for a media taxonomy reference field.
   */
  public function vocabularyForField(string $bundle, string $field_name): ?string {
    $config = $this->entityTypeManager->getStorage('field_config')
      ->load('media.' . $bundle . '.' . $field_name);
    if (!$config) {
      return NULL;
    }
    $vocabularies = $config->getSetting('handler_settings')['target_bundles'] ?? [];
    if (empty($vocabularies)) {
      return NULL;
    }
    $vid = reset($vocabularies);
    return $vid !== FALSE ? (string) $vid : NULL;
  }

  /**
   * Whether creating new taxonomy terms is allowed for a media field.
   *
   * Mirrors the ecosystem rule used by the step-2 forms: the module
   * settings autocreate flags (category_fields/author_fields per media
   * type) OR the field handler_settings auto_create flag.
   */
  public function isAutocreateAllowed(string $bundle, string $field_name): bool {
    $settings = $this->configFactory->get('media_album_av.settings');
    foreach (['category_fields', 'author_fields'] as $config_key) {
      $field_cfg = $settings->get($config_key . '.' . $bundle);
      if (is_array($field_cfg) && (($field_cfg['field_name'] ?? '') === $field_name)) {
        if (!empty($field_cfg['autocreate'])) {
          return TRUE;
        }
        break;
      }
    }
    $config = $this->entityTypeManager->getStorage('field_config')
      ->load('media.' . $bundle . '.' . $field_name);
    $handler = $config ? ($config->getSetting('handler_settings') ?? []) : [];
    return !empty($handler['auto_create']);
  }


  protected function getFieldDesignation($field_config) {
    $field_type = $field_config->get('field_type');
    $field_label = $field_config->get('label');

    // For taxonomy fields, include the target vocabularies in the designation.
    if ($field_type === 'entity_reference' &&
    $field_config->getSetting('target_type') === 'taxonomy_term') {
      $target_bundles = $field_config->getSetting('handler_settings')['target_bundles'] ?? [];
      $vocab_key = !empty($target_bundles) ?
        implode(',', array_keys($target_bundles)) : 'all';
      return "{$field_type}|{$field_label}|{$vocab_key}";
    }

    return "{$field_type}|{$field_label}";
  }

  public function getGroupedFields(NodeInterface $node, bool $notify = FALSE): array {
    $grouped_fields = [];

    try {
      // Find the first media reference field on the node.
      $query = $this->entityTypeManager->getStorage('field_config')
        ->getQuery()
        ->condition('entity_type', 'node')
        ->condition('bundle', $node->bundle())
        ->condition('field_type', ['entity_reference', 'media_album_media_reference'], 'IN');

      $field_ids = $query->execute();
      $media_field = NULL;

      if (!empty($field_ids)) {
        $field_configs = $this->entityTypeManager->getStorage('field_config')
          ->loadMultiple($field_ids);

        // Find the first media reference field.
        foreach ($field_configs as $field_config) {
          if ($field_config->getSetting('target_type') === 'media') {
            $media_field = $field_config;
            break;
          }
        }
      }

      if (!$media_field) {
        \Drupal::logger('media_drop')->notice('No media field found on node @nid', ['@nid' => $node->id()]);
        return $grouped_fields;
      }

      // Get the media bundles this field accepts.
      $target_bundles = $media_field->getSetting('handler_settings')['target_bundles'] ?? [];

      // Determine which media bundles to load fields from.
      $media_bundles_to_load = [];

      if (!empty($target_bundles)) {
        // Media field restricts to specific bundles.
        $media_bundles_to_load = array_keys($target_bundles);
      }
      else {
        // If no bundles restricted, use bundles from actual media in node.
        $media_bundles_to_load = $this->getMediaBundlesInNode($node);
      }

      if (empty($media_bundles_to_load)) {
        \Drupal::logger('media_drop')->notice('No media bundles found');
        return $grouped_fields;
      }

      // Show message about multiple types.
      if ($notify && count($media_bundles_to_load) > 1) {
        $this->messenger->addStatus(
        $this->t('Media field accepts multiple types: <strong>@types</strong>. Fields will be applied only where they exist.', [
          '@types' => implode(', ', $media_bundles_to_load),
        ])
        );
      }

      // Types of fields to exclude (main media content).
      $excluded_field_types = ['image', 'file', 'video_file', 'audio_file', 'document'];
      // Specific field names to exclude (e.g. event group that is deducted from event media).
      // The gallery visibility flag is managed per media (light table eye icon),
      // never bulk-applied: a bulk form would otherwise overwrite individual
      // choices with the form default (unchecked = hidden).
      $excluded_field_names = [
        'field_media_album_av_event_group',
        'field_media_album_av_in_gallery',
      ];
      // Load fields from ALL acceptable media bundles and group by designation.
      foreach ($media_bundles_to_load as $media_bundle) {
        $query = $this->entityTypeManager->getStorage('field_config')
          ->getQuery()
          ->condition('entity_type', 'media')
          ->condition('bundle', $media_bundle);

        $field_ids = $query->execute();

        if (!empty($field_ids)) {
          $field_configs = $this->entityTypeManager->getStorage('field_config')
            ->loadMultiple($field_ids);

          foreach ($field_configs as $field_config) {
            $field_type = $field_config->get('field_type');
            $is_base_field = $field_config->getFieldStorageDefinition()->isBaseField();

            // Only include custom fields that are not excluded types or EXIF fields.
            if (!$is_base_field &&
            !in_array($field_type, $excluded_field_types) &&
            !in_array($field_config->getName(), $excluded_field_names) &&
            !$this->isExifField($field_config->getName())) {

              // Get the designation for this field.
              $designation = $this->getFieldDesignation($field_config);

              // Add to grouped fields.
              if (!isset($grouped_fields[$designation])) {
                $grouped_fields[$designation] = [
                  'designation' => $field_config->get('label'),
                  'field_config' => $field_config,
                  'field_names' => [],
                ];
              }

              // Add this field name to the list for this designation.
              if (!in_array($field_config->getName(), $grouped_fields[$designation]['field_names'])) {
                $grouped_fields[$designation]['field_names'][] = $field_config->getName();
              }
            }
            // Also handle entity_reference fields to include related entity fields.
            elseif (($field_type === 'entity_reference' || $field_type === 'media_album_media_reference') && !$is_base_field) {
              $target_type = $field_config->getSetting('target_type');
              $target_bundles = $field_config->getSetting('handler_settings')['target_bundles'] ?? [];

              // Load fields from the target entity type(s).
              if (!empty($target_type)) {
                $target_bundles_to_check = !empty($target_bundles) ? array_keys($target_bundles) : [];

                // If no specific bundles, load all.
                if (empty($target_bundles_to_check)) {
                  $bundle_query = $this->entityTypeManager->getStorage('field_config')
                    ->getQuery()
                    ->condition('entity_type', $target_type);
                  $bundle_field_ids = $bundle_query->execute();
                  $target_bundles_to_check = [];

                  if (!empty($bundle_field_ids)) {
                    $target_bundle_configs = $this->entityTypeManager->getStorage('field_config')
                      ->loadMultiple($bundle_field_ids);
                    foreach ($target_bundle_configs as $cfg) {
                      $bundle_name = $cfg->getTargetBundle();
                      if (!in_array($bundle_name, $target_bundles_to_check)) {
                        $target_bundles_to_check[] = $bundle_name;
                      }
                    }
                  }
                }

                // Load and process fields from related entity bundles.
                foreach ($target_bundles_to_check as $related_bundle) {
                  $related_query = $this->entityTypeManager->getStorage('field_config')
                    ->getQuery()
                    ->condition('entity_type', $target_type)
                    ->condition('bundle', $related_bundle);

                  $related_field_ids = $related_query->execute();

                  if (!empty($related_field_ids)) {
                    $related_field_configs = $this->entityTypeManager->getStorage('field_config')
                      ->loadMultiple($related_field_ids);

                    foreach ($related_field_configs as $related_config) {
                      $related_field_type = $related_config->get('field_type');
                      $related_is_base = $related_config->getFieldStorageDefinition()->isBaseField();

                      // Include editable related fields (text, taxonomies, etc.)
                      if (!$related_is_base &&
                      !in_array($related_field_type, $excluded_field_types) &&
                      !$this->isExifField($related_config->getName()) &&
                      in_array($related_field_type, ['string', 'string_long', 'text', 'text_long', 'text_with_summary', 'entity_reference'])) {

                        $related_designation = $this->getFieldDesignation($related_config);

                        // Add to grouped fields if not already there.
                        if (!isset($grouped_fields[$related_designation])) {
                          $grouped_fields[$related_designation] = [
                            'designation' => $related_config->get('label'),
                            'field_config' => $related_config,
                            'field_names' => [],
                          ];
                        }

                        // Add this field name to the list.
                        if (!in_array($related_config->getName(), $grouped_fields[$related_designation]['field_names'])) {
                          $grouped_fields[$related_designation]['field_names'][] = $related_config->getName();
                        }
                      }
                    }
                  }
                }
              }
            }
          }
        }
      }

      \Drupal::logger('media_drop')->notice('Grouped fields by designation: @count groups', ['@count' => count($grouped_fields)]);
    }
    catch (\Exception $e) {
      \Drupal::logger('media_drop')
        ->warning('Error getting album editable fields grouped: @message', [
          '@message' => $e->getMessage(),
        ]);
    }

    return $grouped_fields;
  }

  public function getFieldValuesByDesignation(NodeInterface $node): array {
    $values = [];

    try {
      // Get all field definitions for the node bundle.
      $field_definitions = $this->entityTypeManager
        ->getStorage('field_config')
        ->getQuery()
        ->condition('entity_type', 'node')
        ->condition('bundle', $node->bundle())
        ->execute();

      if (empty($field_definitions)) {
        return $values;
      }

      $field_configs = $this->entityTypeManager
        ->getStorage('field_config')
        ->loadMultiple($field_definitions);

      foreach ($field_configs as $field_config) {
        // Only consider taxonomy/entity reference fields that could match media fields.
        if ($field_config->getType() === 'entity_reference') {
          $target_type = $field_config->getSetting('target_type');
          if ($target_type === 'taxonomy_term') {
            // Compute the designation key for this album field.
            $designation_key = $this->getFieldDesignation($field_config);

            // Get the field value from the node.
            if ($node->hasField($field_config->getName()) &&
                !$node->get($field_config->getName())->isEmpty()) {
              $first_item = $node->get($field_config->getName())->first();
              if ($first_item && !empty($first_item->target_id)) {
                $values[$designation_key] = $first_item->target_id;
              }
            }
          }
        }
      }
    }
    catch (\Exception $e) {
      \Drupal::logger('media_drop')->warning(
        'Error getting album field values by designation: @message',
        ['@message' => $e->getMessage()]
      );
    }

    return $values;
  }

  protected function getMediaBundlesInNode($node) {
    $bundles = [];

    try {
      // Find all media reference fields on the node.
      $query = $this->entityTypeManager->getStorage('field_config')
        ->getQuery()
        ->condition('entity_type', 'node')
        ->condition('bundle', $node->bundle())
        ->condition('field_type', ['entity_reference', 'media_album_media_reference'], 'IN');

      $field_ids = $query->execute();

      if (!empty($field_ids)) {
        $field_configs = $this->entityTypeManager->getStorage('field_config')
          ->loadMultiple($field_ids);

        foreach ($field_configs as $field_config) {
          if ($field_config->getSetting('target_type') === 'media') {
            $field_name = $field_config->getName();

            if ($node->hasField($field_name)) {
              // Get all media in this field (load latest revisions).
              $media_storage = $this->entityTypeManager->getStorage('media');
              foreach ($node->get($field_name) as $item) {
                $media_id = $item->target_id;
                if ($media_id) {
                  $latest_revision_id = $media_storage->getLatestRevisionId($media_id);
                  if ($latest_revision_id) {
                    $media = $media_storage->loadRevision($latest_revision_id);
                    if ($media) {
                      $bundle = $media->bundle();
                      if (!in_array($bundle, $bundles)) {
                        $bundles[] = $bundle;
                      }
                    }
                  }
                }
              }
            }
          }
        }
      }
    }
    catch (\Exception $e) {
      \Drupal::logger('media_drop')
        ->warning('Error getting media bundles in node: @message', [
          '@message' => $e->getMessage(),
        ]);
    }

    return $bundles;
  }

  /**
   * Whether a field name looks like an EXIF field.
   */
  protected function isExifField($field_name) {
    // EXIF fields typically start with 'field_exif_' or are named 'exif_data'.
    return strpos($field_name, 'field_exif_') === 0 || $field_name === 'exif_data';
  }

}
