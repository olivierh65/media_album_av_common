<?php

namespace Drupal\media_album_av_common\Plugin\Field\FieldWidget;

use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Field\WidgetBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Drupal\media_album_av_common\Service\AlbumGroupingFieldsService;
use Drupal\media_album_av_common\Service\DirectoryService;
use Drupal\Component\Utility\NestedArray;
use Drupal\image\Entity\ImageStyle;

/**
 * Plugin implementation of the 'grouping_fields_widget'.
 *
 * @FieldWidget(
 * id = "grouping_fields_widget",
 * label = @Translation("Grouping Fields Selector"),
 * field_types = {
 * "string_long"
 * },
 * multiple_values = TRUE
 * )
 */
class GroupingFieldsWidget extends WidgetBase implements ContainerFactoryPluginInterface {

  /**
   * The grouping fields service.
   *
   * @var \Drupal\media_album_av_common\Service\AlbumGroupingFieldsService
   */
  protected $groupingFieldsService;

  /**
   * The directory service.
   *
   * @var \Drupal\media_album_av_common\Service\DirectoryService
   */
  protected $directoryService;

  public function __construct($plugin_id, $plugin_definition, FieldDefinitionInterface $field_definition, array $settings, array $third_party_settings, AlbumGroupingFieldsService $grouping_fields_service, DirectoryService $directory_service) {
    parent::__construct($plugin_id, $plugin_definition, $field_definition, $settings, $third_party_settings);
    $this->groupingFieldsService = $grouping_fields_service;
    $this->directoryService = $directory_service;
  }

  /**
   *
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    return new static(
    $plugin_id,
    $plugin_definition,
    $configuration['field_definition'],
    $configuration['settings'],
    $configuration['third_party_settings'],
    $container->get('media_album_av_common.grouping_fields'),
    $container->get('media_album_av_common.directory_service')
    );
  }

  /**
   *
   */
  public function formElement(FieldItemListInterface $items, $delta, array $element, array &$form, FormStateInterface $form_state) {
    $element['#attached']['library'][] = 'core/drupal.tabledrag';
    $element['#attached']['library'][] = 'core/drupal.ajax';

    // Disable field-level validation to allow custom JSON values
    // Validation will be handled in massageFormValues()
    $element['#validated'] = TRUE;

    $field_options = $this->getFieldOptions();
    if (empty($field_options)) {
      $element['warning'] = [
        '#type' => 'markup',
        '#markup' => '<div class="messages messages--warning">' . $this->t('No grouping fields available.') . '</div>',
      ];
      return $element;
    }

    $caption_field_options = $this->getCaptionFieldOptions();
    $media_caption_field_options = $this->getMediaCaptionFieldOptions($form_state);
    $image_style_options = $this->getImageStyleOptions();
    $default_caption_field =
      \Drupal::config('media_album_av.settings')->get('caption_field')
      ?? 'field_media_album_av_description';
    // Build a map field_name => type|field_name for backward-compat lookup.
    $caption_field_name_map = [];
    foreach (array_keys($caption_field_options) as $key) {
      $parts = explode('|', $key, 2);
      $caption_field_name_map[$parts[1]] = $key;
    }
    $media_caption_field_name_map = [];
    foreach (array_keys($media_caption_field_options) as $key) {
      $parts = explode('|', $key, 2);
      $media_caption_field_name_map[$parts[1]] = $key;
    }
    $selected_caption_field = $caption_field_name_map[$default_caption_field] ?? '';
    $selected_media_caption_field = '';
    $selected_image_style = $this->getDefaultImageStyle($image_style_options);
    $selected_thumbnail_style = $this->getDefaultThumbnailStyle($image_style_options);

    foreach ($items as $item) {
      if (empty($item->value)) {
        continue;
      }
      $config_data = json_decode($item->value, TRUE);
      if (!empty($config_data['caption_field'])) {
        $stored = $config_data['caption_field'];
        // Accept new format (type|name) or legacy (name only).
        if (isset($caption_field_options[$stored])) {
          $selected_caption_field = $stored;
        }
        elseif (isset($caption_field_name_map[$stored])) {
          $selected_caption_field = $caption_field_name_map[$stored];
        }
      }

      if (!empty($config_data['media_caption_field'])) {
        $stored_media = $config_data['media_caption_field'];
        // Accept new format (type|name) or legacy (name only).
        if (isset($media_caption_field_options[$stored_media])) {
          $selected_media_caption_field = $stored_media;
        }
        elseif (isset($media_caption_field_name_map[$stored_media])) {
          $selected_media_caption_field = $media_caption_field_name_map[$stored_media];
        }
      }

      if (!empty($config_data['image_style']) && isset($image_style_options[$config_data['image_style']])) {
        $selected_image_style = (string) $config_data['image_style'];
      }

      if (array_key_exists('thumbnail_style', $config_data) && isset($image_style_options[$config_data['thumbnail_style']])) {
        $selected_thumbnail_style = (string) $config_data['thumbnail_style'];
      }
    }

    $element['caption_field'] = [
      '#type' => 'select',
      '#title' => $this->t('Cover caption field'),
      '#options' => ['' => $this->t('- None -')] + $caption_field_options,
      '#default_value' => isset($caption_field_options[$selected_caption_field])
        ? $selected_caption_field
        : '',
      '#description' => $this->t('Select the node field used as caption for the cover image only.'),
    ];

    $element['media_caption_field'] = [
      '#type' => 'select',
      '#title' => $this->t('Media caption field'),
      '#options' => ['' => $this->t('- None -')] + $media_caption_field_options,
      '#default_value' => isset($media_caption_field_options[$selected_media_caption_field])
        ? $selected_media_caption_field
        : '',
      '#description' => $this->t('Select the media field used as caption for album medias.'),
    ];

    $element['image_style'] = [
      '#type' => 'select',
      '#title' => $this->t('Image style'),
      '#options' => ['' => $this->t('- None -')] + $image_style_options,
      '#default_value' => isset($image_style_options[$selected_image_style]) ? $selected_image_style : '',
      '#description' => $this->t('Style applied to full-size images in the album gallery.'),
    ];

    $element['thumbnail_style'] = [
      '#type' => 'select',
      '#title' => $this->t('Thumbnail style'),
      '#options' => ['' => $this->t('- None -')] + $image_style_options,
      '#default_value' => isset($image_style_options[$selected_thumbnail_style]) ? $selected_thumbnail_style : '',
      '#description' => $this->t('Style applied to thumbnails in the album gallery.'),
    ];

    $element['grouping_fieldset'] = [
      '#type' => 'details',
      '#title' => $this->t('Define grouping hierarchy'),
      '#open' => TRUE,
      '#element_validate' => [[static::class, 'validateGroupingFieldset']],
    ];

    $element['grouping_fieldset']['grouping_table'] = [
      '#type' => 'table',
      '#header' => [$this->t('Level'), $this->t('Field configuration'), $this->t('Weight')],
      '#attributes' => ['id' => 'grouping-fields-table'],
      '#tabledrag' => [['action' => 'order', 'relationship' => 'sibling', 'group' => 'grouping-order-weight']],
    ];

    // Create rows for grouping levels (up to 5 levels).
    $max_levels = 5;
    $stored_values = [];

    for ($d = 0; $d < $max_levels; $d++) {
      if (isset($items[$d]) && !empty($items[$d]->value)) {
        $stored_values[$d] = $items[$d]->value;
      }
      else {
        $stored_values[$d] = '';
      }
    }

    foreach ($stored_values as $d => $value) {
      $wrapper_id = 'terms-wrapper-' . $d;

      // --- DÉTECTION DE LA VALEUR SÉLECTIONNÉE (AJAX ou DB) ---
      $user_input = $form_state->getUserInput();
      $field_name = $this->fieldDefinition->getName();
      $input_path = [$field_name, 'grouping_fieldset', 'grouping_table', $d, 'field_container', 'field'];
      $current_selection = NestedArray::getValue($user_input, $input_path);

      if ($current_selection !== NULL) {
        $selected_field = $current_selection;
        $data = ['field' => $selected_field, 'terms' => []];
      }
      else {
        $data = json_decode($value, TRUE) ?: ['field' => $value, 'terms' => []];
        $selected_field = $data['field'] ?? '';

        // Debug: log restored data.
        if (!empty($value) && is_array($data) && !empty($data['terms'])) {
          \Drupal::logger('media_album_av_common')->debug(
          'Restored level @level: field=@field, terms=@terms',
          [
            '@level' => $d,
            '@field' => $selected_field,
            '@terms' => json_encode($data['terms']),
          ]
          );
        }
      }

      $element['grouping_fieldset']['grouping_table'][$d]['#attributes']['class'] = ['draggable'];

      $element['grouping_fieldset']['grouping_table'][$d]['level'] = [
        '#markup' => '<strong>' . $this->t('Level @level', ['@level' => $d + 1]) . '</strong>',
      ];

      // Conteneur de configuration dans la cellule centrale.
      $element['grouping_fieldset']['grouping_table'][$d]['field_container'] = [
        '#type' => 'container',
      ];

      $element['grouping_fieldset']['grouping_table'][$d]['field_container']['field'] = [
        '#type' => 'select',
        '#options' => ['' => $this->t('- Select field -')] + $field_options,
        '#default_value' => $selected_field,
        '#ajax' => [
          'callback' => [static::class, 'ajaxRefreshTerms'],
          'wrapper' => $wrapper_id,
          'effect' => 'fade',
        ],
      ];

      // Le wrapper AJAX.
      $element['grouping_fieldset']['grouping_table'][$d]['field_container']['terms_config'] = [
        '#type' => 'container',
        '#attributes' => ['id' => $wrapper_id],
      ];

      // Affichage des termes si sélectionné.
      if (!empty($selected_field)) {
        // Extract entity type and field name from the selected field.
        $field_parts = explode(':', $selected_field);
        $entity_type = count($field_parts) === 2 ? $field_parts[0] : 'media';
        $clean_field_name = end($field_parts);

        // Get the vocabulary ID based on entity type and node context.
        $vocab_id = $this->getVocabularyForField($clean_field_name, $entity_type, $form_state);

        // Get terms, filtered by those used in album medias if applicable.
        $terms = $this->getFilteredTermsForField($clean_field_name, $entity_type, $vocab_id, $form_state);

        if (!empty($terms)) {
          // Sort terms by their saved weights.
          $terms_with_weights = [];
          foreach ($terms as $tid => $term_label) {
            $tid_key = (string) $tid;
            // For the pseudo-term "0" (Non classé), default weight to 100 to position at the end.
            $default_weight = ($tid === 0) ? 100 : 0;
            $weight = $data['terms'][$tid_key] ?? $default_weight;
            $terms_with_weights[$tid] = [
              'label' => $term_label,
              'weight' => $weight,
            ];
          }

          // Sort by weight, then by label for consistency.
          uasort($terms_with_weights, function ($a, $b) {
            $cmp = $a['weight'] <=> $b['weight'];
            return $cmp !== 0 ? $cmp : strcasecmp($a['label'], $b['label']);
          });

          $element['grouping_fieldset']['grouping_table'][$d]['field_container']['terms_config']['details'] = [
            '#type' => 'details',
            '#title' => $this->t('Ordre des termes pour %field', ['%field' => $clean_field_name]),
            '#open' => TRUE,
          ];

          $element['grouping_fieldset']['grouping_table'][$d]['field_container']['terms_config']['details']['term_order'] = [
            '#type' => 'table',
            '#header' => [$this->t('Terme'), $this->t('Poids')],
            '#tabledrag' => [['action' => 'order', 'relationship' => 'sibling', 'group' => 'term-weight-' . $d]],
          ];

          foreach ($terms_with_weights as $tid => $term_data) {
            $element['grouping_fieldset']['grouping_table'][$d]['field_container']['terms_config']['details']['term_order'][$tid] = [
              '#attributes' => ['class' => ['draggable']],
              'label' => ['#markup' => $term_data['label']],
              'weight' => [
                '#type' => 'weight',
                '#default_value' => $term_data['weight'],
                '#attributes' => ['class' => ['term-weight-' . $d]],
                '#delta' => 50,
              ],
            ];
          }
        }
      }

      $element['grouping_fieldset']['grouping_table'][$d]['weight'] = [
        '#type' => 'weight',
        '#default_value' => $d,
        '#attributes' => ['class' => ['grouping-order-weight']],
      ];
    }

    return $element;
  }

  /**
   *
   */
  public static function ajaxRefreshTerms(array $form, FormStateInterface $form_state) {
    $triggering_element = $form_state->getTriggeringElement();
    $array_parents = $triggering_element['#array_parents'];
    // On remonte de 'field' vers 'terms_config'.
    array_pop($array_parents);
    $array_parents[] = 'terms_config';

    return NestedArray::getValue($form, $array_parents);
  }

  /**
   * Get available grouping field options from the service.
   *
   * @return array
   *   Array of field options keyed by 'entity_type:field_name'.
   */
  protected function getFieldOptions() {
    $options = [];
    try {
      $node_fields = $this->groupingFieldsService->getNodeFields();
      foreach ($node_fields as $fn => $cfg) {
        $options['node:' . $fn] = $cfg['label'] . ' (Album)';
      }
      $media_fields = $this->groupingFieldsService->getMediaFields();
      foreach ($media_fields as $fn => $cfg) {
        $options['media:' . $fn] = $cfg['label'] . ' (Media)';
      }
    }
    catch (\Exception $e) {
      \Drupal::logger('media_album_av_common')->error(
      'Error getting field options: @message',
      ['@message' => $e->getMessage()]
        );
    }
    return $options;
  }

  /**
   *
   */
  public function massageFormValues(array $values, array $form, FormStateInterface $form_state) {
    $result = [];
    $rows = $values['grouping_fieldset']['grouping_table'] ?? [];
    uasort($rows, function ($a, $b) {
      return (int) $a['weight'] <=> (int) $b['weight'];
    });

    foreach ($rows as $row) {
      if (!empty($row['field_container']['field'])) {
        $storage = [
          'field' => $row['field_container']['field'],
          'terms' => [],
        ];
        if (!empty($row['field_container']['terms_config']['details']['term_order'])) {
          foreach ($row['field_container']['terms_config']['details']['term_order'] as $tid => $term_row) {
            // Convert tid to string for JSON consistency.
            $tid_key = (string) $tid;
            $storage['terms'][$tid_key] = (int) $term_row['weight'];
          }
          asort($storage['terms']);
        }
        $result[] = ['value' => json_encode($storage)];
      }
    }

    $caption_field = $values['caption_field'] ?? '';
    if (!empty($caption_field)) {
      $result[] = ['value' => json_encode(['caption_field' => $caption_field])];
    }

    $media_caption_field = $values['media_caption_field'] ?? '';
    if (!empty($media_caption_field)) {
      $result[] = ['value' => json_encode(['media_caption_field' => $media_caption_field])];
    }

    if (array_key_exists('image_style', $values)) {
      $image_style = $values['image_style'] ?? '';
      $result[] = ['value' => json_encode(['image_style' => $image_style])];
    }

    if (array_key_exists('thumbnail_style', $values)) {
      $thumbnail_style = $values['thumbnail_style'] ?? '';
      $result[] = ['value' => json_encode(['thumbnail_style' => $thumbnail_style])];
    }

    return $result;
  }

  /**
   * Get available image style options.
   *
   * @return array
   *   Array of image style options keyed by style ID.
   */
  protected function getImageStyleOptions(): array {
    $options = [];

    foreach (ImageStyle::loadMultiple() as $style) {
      $options[$style->id()] = $style->label();
    }

    return $options;
  }

  /**
   * Resolve the default full image style.
   *
   * @param array $image_style_options
   *   Available image style options.
   *
   * @return string
   *   The default style ID or empty string.
   */
  protected function getDefaultImageStyle(array $image_style_options): string {
    if (isset($image_style_options['media_album_av'])) {
      return 'media_album_av';
    }
    return '';
  }

  /**
   * Resolve the default thumbnail style.
   *
   * @param array $image_style_options
   *   Available image style options.
   *
   * @return string
   *   The default style ID or empty string.
   */
  protected function getDefaultThumbnailStyle(array $image_style_options): string {
    if (isset($image_style_options['medium'])) {
      return 'medium';
    }
    if (isset($image_style_options['thumbnail'])) {
      return 'thumbnail';
    }
    return '';
  }

  /**
   * Get caption field options from the current node bundle.
   *
   * @return array
   *   Array of eligible text fields.
   */
  protected function getCaptionFieldOptions(): array {
    $options = [];

    try {
      $bundle = $this->fieldDefinition->getTargetBundle() ?: 'media_album_av';
      $field_definitions = \Drupal::service('entity_field.manager')
        ->getFieldDefinitions('node', $bundle);

      foreach ($field_definitions as $field_name => $field_def) {
        $field_type = $field_def->getType();
        if (in_array($field_type, ['string', 'string_long', 'text', 'text_long', 'text_with_summary', 'datetime', 'daterange', 'timestamp', 'created', 'changed', 'entity_reference', 'media_album_media_reference']) && ($field_type !== 'entity_reference' && $field_type !== 'media_album_media_reference' || $field_def->getSetting('target_type') === 'taxonomy_term')) {
          $options[$field_type . '|' . $field_name] = $field_def->getLabel() ?: $field_name;
        }
      }
    }
    catch (\Exception $e) {
      \Drupal::logger('media_album_av_common')->warning(
        'Error while loading caption field options: @message',
        ['@message' => $e->getMessage()]
      );
    }

    return $options;
  }

  /**
   * Get media caption field options from accepted media types on this node.
   *
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return array
   *   Array of eligible fields keyed by "type|field_name".
   */
  protected function getMediaCaptionFieldOptions(FormStateInterface $form_state): array {
    $options = [];

    try {
      $form_object = $form_state->getFormObject();
      if (!$form_object || !method_exists($form_object, 'getEntity')) {
        return $options;
      }
      $entity = $form_object->getEntity();
      if (!$entity || $entity->getEntityTypeId() !== 'node') {
        return $options;
      }

      $field_manager = \Drupal::service('entity_field.manager');
      $node_fields = $field_manager->getFieldDefinitions('node', $entity->bundle());
      $media_types = [];

      // Collect all accepted media bundles from node media reference fields.
      foreach ($node_fields as $field_def) {
        $field_type = $field_def->getType();
        if ($field_type === 'entity_reference'
          && $field_def->getSetting('target_type') === 'media') {
          $handler_settings = $field_def->getSetting('handler_settings') ?? [];
          foreach (($handler_settings['target_bundles'] ?? []) as $media_bundle) {
            $media_types[$media_bundle] = $media_bundle;
          }
        }
      }

      if (empty($media_types)) {
        return $options;
      }

      foreach ($media_types as $media_bundle) {
        $media_fields = $field_manager->getFieldDefinitions('media', $media_bundle);
        foreach ($media_fields as $field_name => $field_def) {
          $field_type = $field_def->getType();
          $is_text = in_array($field_type, ['string', 'string_long', 'text', 'text_long', 'text_with_summary']);
          $is_date = in_array($field_type, ['datetime', 'daterange', 'timestamp', 'created', 'changed']);
          $is_taxo = $field_type === 'entity_reference' && $field_def->getSetting('target_type') === 'taxonomy_term';

          if ($is_text || $is_date || $is_taxo) {
            $option_key = $field_type . '|' . $field_name;
            if (!isset($options[$option_key])) {
              $options[$option_key] = $field_def->getLabel() ?: $field_name;
            }
          }
        }
      }
    }
    catch (\Exception $e) {
      \Drupal::logger('media_album_av_common')->warning(
        'Error while loading media caption field options: @message',
        ['@message' => $e->getMessage()]
      );
    }

    return $options;
  }

  /**
   * Get filtered taxonomy terms based on album medias.
   *
   * If the album (node) contains medias, returns only terms used in those
   * medias. Otherwise, returns all terms for the vocabulary.
   *
   * @param string $field_name
   *   The field name (without entity type prefix).
   * @param string $entity_type
   *   The entity type (e.g., 'media', 'node'). Defaults to 'media'.
   * @param string|null $vocab_id
   *   The vocabulary ID.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state to extract entity context.
   *
   * @return array
   *   Array of terms keyed by tid with name as value.
   */
  protected function getFilteredTermsForField($field_name, $entity_type, $vocab_id, FormStateInterface $form_state) {
    try {
      $form_object = $form_state->getFormObject();
      if (!$form_object || !method_exists($form_object, 'getEntity')) {
        return $this->getTermsForField($field_name, $entity_type, $vocab_id);
      }

      $entity = $form_object->getEntity();
      if (!$entity) {
        return $this->getTermsForField($field_name, $entity_type, $vocab_id);
      }

      // Only filter for media fields on node albums.
      if ($entity_type === 'media' && $entity->getEntityTypeId() === 'node') {
        // Load all terms first.
        $all_terms = $this->getTermsForField($field_name, $entity_type, $vocab_id);

        // Get medias linked to this album node.
        $media_ids = $this->getMediasForAlbum($entity);

        if (!empty($media_ids)) {
          // Extract terms used in these medias for the field.
          $used_terms = $this->getTermsUsedInMedias($media_ids, $field_name, $vocab_id);

          if (!empty($used_terms)) {
            // Return only terms that are used in medias, plus "Non classé".
            $filtered_terms = array_intersect_key($all_terms, $used_terms);
            // Always include the pseudo-term "Non classé" if it exists.
            if (isset($all_terms[0])) {
              $filtered_terms[0] = $all_terms[0];
            }
            return $filtered_terms;
          }
        }
      }

      // Fallback: return all terms if not filtering.
      return $this->getTermsForField($field_name, $entity_type, $vocab_id);
    }
    catch (\Exception $e) {
      // Fallback to all terms on error.
      return $this->getTermsForField($field_name, $entity_type, $vocab_id);
    }
  }

  /**
   * Get media IDs linked to an album node.
   *
   * @param object $node
   *   The album node entity.
   *
   * @return array
   *   Array of media IDs.
   */
  protected function getMediasForAlbum($node) {
    $media_ids = [];

    try {
      // Look for media reference fields on the node.
      if (method_exists($node, 'getFields')) {
        $fields = $node->getFields();
        foreach ($fields as $field) {
          $field_def = $field->getFieldDefinition();
          if (($field_def->getType() === 'entity_reference' || $field_def->getType() === 'media_album_media_reference') &&
            $field_def->getSetting('target_type') === 'media') {

            $values = $field->getValue();
            foreach ($values as $item) {
              if (!empty($item['target_id'])) {
                $media_ids[] = $item['target_id'];
              }
            }
          }
        }
      }
    }
    catch (\Exception $e) {
      // Silently fail and return empty.
    }

    return $media_ids;
  }

  /**
   * Get terms used in medias for a given field.
   *
   * @param array $media_ids
   *   Array of media IDs.
   * @param string $field_name
   *   The field name to check.
   * @param string|null $vocab_id
   *   The vocabulary ID (for validation).
   *
   * @return array
   *   Array keyed by term ID with TRUE as value.
   */
  protected function getTermsUsedInMedias(array $media_ids, $field_name, $vocab_id) {
    $used_terms = [];

    try {
      $storage = \Drupal::entityTypeManager()->getStorage('media');
      $medias = $storage->loadMultiple($media_ids);

      foreach ($medias as $media) {
        if (method_exists($media, 'hasField') && $media->hasField($field_name)) {
          $field_values = $media->get($field_name)->getValue();
          foreach ($field_values as $item) {
            if (!empty($item['target_id'])) {
              $tid = $item['target_id'];
              // Validate term belongs to the vocabulary if vocab_id provided.
              if ($vocab_id) {
                $term = \Drupal::entityTypeManager()
                  ->getStorage('taxonomy_term')
                  ->load($tid);
                if ($term && $term->bundle() === $vocab_id) {
                  $used_terms[$tid] = TRUE;
                }
              }
              else {
                $used_terms[$tid] = TRUE;
              }
            }
          }
        }
      }
    }
    catch (\Exception $e) {
      // Silently fail and return empty.
    }

    return $used_terms;
  }

  /**
   * Get taxonomy terms for a field reference.
   *
   * Simple version: uses DirectoryService to load terms from vocabulary.
   *
   * @param string $field_name
   *   The field name (without entity type prefix).
   * @param string $entity_type
   *   The entity type (e.g., 'media', 'node'). Defaults to 'media'.
   * @param string|null $vocab_id
   *   The vocabulary ID. If provided, only terms from this vocab are loaded.
   *
   * @return array
   *   Array of terms keyed by tid with name as value, or empty array.
   */
  protected function getTermsForField($field_name, $entity_type = 'media', $vocab_id = NULL) {
    try {
      if (!$vocab_id) {
        return [];
      }

      // Use DirectoryService to load terms properly.
      $tree_data = $this->directoryService->getDirectoryTreeData($vocab_id);

      // Convert tree structure to flat options array.
      $options = [];
      $this->flattenTreeToOptions($tree_data, $options);

      // Add pseudo-term for unclassified/ungrouped items (termid = 0).
      // Position it at the end by default with a higher weight.
      $options[0] = $this->t('Non classé');

      return $options;
    }
    catch (\Exception $e) {
      \Drupal::logger('media_album_av_common')->warning(
        'Error getting terms for field @field on @type: @message',
        [
          '@field' => $field_name,
          '@type' => $entity_type,
          '@message' => $e->getMessage(),
        ]
          );
      return [];
    }
  }

  /**
   * Helper to flatten jstree data to options array.
   *
   * @param array $tree_data
   *   Tree data from DirectoryService.
   * @param array $options
   *   Options array to populate (by reference).
   * @param int $depth
   *   Current depth for indentation.
   */
  protected function flattenTreeToOptions(array $tree_data, array &$options, $depth = 0) {
    $prefix = str_repeat('-- ', $depth);

    foreach ($tree_data as $node) {
      $options[$node['id']] = $prefix . $node['text'];

      if (!empty($node['children'])) {
        $this->flattenTreeToOptions($node['children'], $options, $depth + 1);
      }
    }
  }

  /**
   * Get the vocabulary ID for a field based on entity context.
   *
   * @param string $field_name
   *   The field name (without entity type prefix).
   * @param string $entity_type
   *   The entity type (e.g., 'media', 'node').
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state to extract entity context.
   *
   * @return string|null
   *   The vocabulary ID, or NULL if not determined.
   */
  protected function getVocabularyForField($field_name, $entity_type, FormStateInterface $form_state) {
    try {
      $entity = $form_state->getFormObject()->getEntity();

      if ($entity_type === 'node' && $entity->getEntityTypeId() === 'node') {
        // For node fields, get vocabulary from the node field config.
        $field_manager = \Drupal::service('entity_field.manager');
        $fields = $field_manager->getFieldDefinitions('node', $entity->bundle());

        if (isset($fields[$field_name])) {
          $settings = $fields[$field_name]->getSettings();
          if (isset($settings['target_type']) && $settings['target_type'] === 'taxonomy_term') {
            $target_bundles = $settings['handler_settings']['target_bundles'] ?? NULL;
            if (!empty($target_bundles) && is_array($target_bundles)) {
              return reset($target_bundles);
            }
          }
        }
      }
      elseif ($entity_type === 'media') {
        // For media fields, get vocabulary directly from media_type field config.
        // The field is attached to the media type itself, not through node reference.
        if ($entity->getEntityTypeId() === 'node') {
          $field_manager = \Drupal::service('entity_field.manager');
          $node_fields = $field_manager->getFieldDefinitions('node', $entity->bundle());

          // Look for media reference field (e.g., field_media_album_av_media).
          foreach ($node_fields as $fname => $fdef) {
            if (($fdef->getType() === 'entity_reference' || $fdef->getType() === 'media_album_media_reference') && $fdef->getSetting('target_type') === 'media') {
              $handler_settings = $fdef->getSetting('handler_settings');
              $media_types = $handler_settings['target_bundles'] ?? [];

              if (!empty($media_types)) {
                // Loop through all media types to find the field with its taxonomy.
                // use the first matching one.
                foreach ($media_types as $media_type) {
                  $media_fields = $field_manager->getFieldDefinitions('media', $media_type);

                  if (isset($media_fields[$field_name])) {
                    $settings = $media_fields[$field_name]->getSettings();
                    if (isset($settings['target_type']) && $settings['target_type'] === 'taxonomy_term') {
                      $target_bundles = $settings['handler_settings']['target_bundles'] ?? NULL;
                      if (!empty($target_bundles) && is_array($target_bundles)) {
                        return reset($target_bundles);
                      }
                    }
                  }
                }
              }
              break;
            }
          }
        }
      }
    }
    catch (\Exception $e) {
      \Drupal::logger('media_album_av_common')->debug(
        'Could not determine vocabulary for field @field: @message',
        [
          '@field' => $field_name,
          '@message' => $e->getMessage(),
        ]
          );
    }

    return NULL;
  }

  /**
   * Custom validation for grouping field values.
   *
   * Allows JSON string values for the grouping configuration.
   *
   * @param array $element
   *   The form element.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public static function validateGroupingFieldset(array $element, FormStateInterface $form_state) {
    // This validation is intentionally empty to allow custom JSON values
    // The actual data transformation happens in massageFormValues().
    // This prevents the default field validation from rejecting our JSON values.
  }

}
