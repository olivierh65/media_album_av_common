<?php

namespace Drupal\media_album_av_common\Plugin\Action;

use Drupal\media_album_av_common\Service\DirectoryService;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Ajax\MessageCommand;

/**
 * Moves media entities to an album node with optional directory and field values.
 *
 * @Action(
 *   id = "media_drop_move_to_album",
 *   label = @Translation("Move to Album"),
 *   type = "media",
 *   category = @Translation("Media Drop"),
 *   confirm = TRUE,
 *   configurable = TRUE,
 *   prepare_js_function = "prepareActionData",
 * )
 */
class MoveMediaToAlbumAction extends BaseAlbumAction {

  /**
   * Source album per media, from the prepared selection (light table nid).
   *
   * Lets execute() remove the link from the album the media was
   * selected in, instead of every album referencing it.
   *
   * @var array<int, int>
   */
  protected array $sourceAlbumByMedia = [];

  /**
   * TRUE while executeMultiple() drives a whole selection.
   *
   * In bulk mode the target album is loaded once, its media index is kept in
   * memory and it is saved once at the end - instead of reloading, scanning
   * and saving it for every media (O(n) instead of O(n^2)).
   */
  protected bool $bulkMode = FALSE;

  /**
   * Media already linked to the target album, keyed by media ID.
   *
   * @var array<int, bool>
   */
  protected array $albumMediaIndex = [];

  /**
   * Whether the in-memory target album has references to save.
   */
  protected bool $albumChanged = FALSE;

  /**
   * Source links to remove after the loop, grouped by source album ID.
   *
   * @var array<int, array<int, int>>
   */
  protected array $pendingSourceRemovals = [];

  /**
   * Source links whose source album is unknown, keyed by media ID.
   *
   * @var array<int, int>
   */
  protected array $pendingUnknownRemovals = [];

  /**
   * Storage scheme of the target album, resolved once per album.
   *
   * @var string|null
   */
  protected ?string $albumTargetScheme = NULL;

  /**
   * Whether the target album storage policy was already resolved.
   */
  protected bool $albumPolicyResolved = FALSE;

  /**
   * {@inheritdoc}
   */
  public function __construct(array $configuration, $plugin_id, $plugin_definition, EntityTypeManagerInterface $entity_type_manager, DirectoryService $taxonomy_service) {
    parent::__construct($configuration, $plugin_id, $plugin_definition, $entity_type_manager, $taxonomy_service);

    $this->move = TRUE;
  }

  /**
   * {@inheritdoc}
   */
  public function executeMultiple(array $data) {
    // Remember each media's source album (prepared items carry nid) so
    // execute() can remove the source link after a successful move.
    $this->sourceAlbumByMedia = [];
    foreach ((array) ($data['selected_items'] ?? []) as $item) {
      if (is_array($item) && !empty($item['media_id']) && !empty($item['nid']) && (int) $item['nid'] > 0) {
        $this->sourceAlbumByMedia[(int) $item['media_id']] = (int) $item['nid'];
      }
    }
    // No specific order - process as is.
    $skipped = 0;
    $done = 0;
    $no_entity = 0;
    $no_media = 0;
    $no_album = 0;
    $moved_ids = [];

    // Load the target album once. execute() keeps it in memory and it is
    // saved once after the loop, so each media no longer pays a reload, a
    // full media scan and a node save.
    $this->albumNode = $this->entityTypeManager->getStorage('node')->load($data['album_id']);
    $this->albumPolicyResolved = FALSE;
    $this->albumTargetScheme = NULL;
    $this->albumMediaIndex = [];
    if ($this->albumNode) {
      foreach (array_keys($this->getMediaIdsInAlbum($this->albumNode)) as $existing_mid) {
        $this->albumMediaIndex[(int) $existing_mid] = TRUE;
      }
    }
    $this->bulkMode = TRUE;
    $this->albumChanged = FALSE;
    $this->pendingSourceRemovals = [];
    $this->pendingUnknownRemovals = [];

    try {
      foreach ($data['entities'] as $entity) {
        switch ($this->execute($data['album_id'], $entity)) {
          case 'skipped':
            $skipped++;
            break;

          case 'done':
            $moved_ids[] = $entity->id();
            $done++;
            break;

          case 'no_entity':
            $no_entity++;
            break;

          case 'no_media':
            $no_media++;
            break;

          case 'no_album':
            $no_album++;
            break;
        }
      }
    }
    finally {
      if ($this->albumNode) {
        if ($this->albumChanged) {
          $this->albumNode->save();
        }
        $this->flushSourceRemovals((int) $this->albumNode->id());
      }
      $this->bulkMode = FALSE;
      $this->albumChanged = FALSE;
      $this->pendingSourceRemovals = [];
      $this->pendingUnknownRemovals = [];
    }

    $response[] = new MessageCommand(
    $this->t('Action completed: @done moved, @skipped skipped, @no_entity with no entity, @no_media with non-media entity, @no_album with no album.', [
      '@done' => $done,
      '@skipped' => $skipped,
      '@no_entity' => $no_entity,
      '@no_media' => $no_media,
      '@no_album' => $no_album,
    ]), NULL, ['type' => $done > 0 ? 'status' : ($skipped > 0 ? 'warning' : 'error')]
    );

    $counts = [
      'done' => $done,
      'skipped' => $skipped,
      'errors' => $no_entity + $no_media + $no_album,
    ];

    if ($done > 0) {
      return [
        'status' => 'success',
        'response' => $response,
        'moved_ids' => $moved_ids,
        'counts' => $counts,
      ];
    }
    elseif ($skipped > 0) {
      return [
        'status' => 'warning',
        'response' => $response,
        'moved_ids' => $moved_ids,
        'counts' => $counts,
      ];
    }
    else {
      return [
        'status' => 'error',
        'response' => $response,
        'moved_ids' => $moved_ids,
        'counts' => $counts,
      ];
    }

  }

  /**
   * {@inheritdoc}
   */
  public function execute($album_id = NULL, $entity = NULL) {
    if (!$entity) {
      return 'no_entity';
    }

    if ($entity->getEntityTypeId() !== 'media') {
      return 'no_media';
    }

    if (!$this->albumNode) {
      $this->albumNode = $this->entityTypeManager
        ->getStorage('node')
        ->load($album_id);
      $this->albumPolicyResolved = FALSE;
      $this->albumTargetScheme = NULL;
    }

    if (!$this->albumNode) {
      \Drupal::messenger()->addError(
      $this->t('album node not found.')
      );
      return 'no_album';
    }

    // Check if media is already in the album - skip if it is. In bulk mode
    // the index is maintained in memory instead of rescanning every
    // reference on each iteration.
    $media_id = (int) $entity->id();
    $existing_media = $this->bulkMode
      ? $this->albumMediaIndex
      : $this->getMediaIdsInAlbum($this->albumNode);
    if (isset($existing_media[$media_id])) {
      \Drupal::logger('media_drop')->info('Skipping media @mid - already in album', [
        '@mid' => $media_id,
      ]);
      return 'skipped';
    }

    // Move to directory if configured (including ROOT which is NULL in database, 0 internally).
    if (isset($this->configuration['directory_tid']) && $this->configuration['directory_tid'] !== NULL && $this->configuration['directory_tid'] !== '') {

      if ($entity->hasField('directory')) {
        // Set directory field. For ROOT (0 or -1), convert to NULL for database storage.
        if ($this->configuration['directory_tid'] == 0 || $this->configuration['directory_tid'] == -1) {
          // ROOT directory - set as NULL in database.
          $entity->set('directory', NULL);
        }
        else {
          // Regular directory - set the target_id.
          $entity->set('directory', $this->configuration['directory_tid']);
        }
      }
      else {
        \Drupal::logger('media_drop')->warning('execute() - Media @mid does not have directory field', [
          '@mid' => $entity->id(),
        ]);
      }

      // Move the physical files to the corresponding directory, honouring
      // the album storage policy (field_media_album_av_storage, e.g. S3).
      // The policy only depends on the target album: resolve it once.
      if (!$this->albumPolicyResolved) {
        try {
          $policy = \Drupal::service('media_album_av_common.album_storage_resolver')
            ->resolve($this->albumNode);
          $this->albumTargetScheme = $policy['scheme'] ?? NULL;
        }
        catch (\Exception $e) {
          $this->albumTargetScheme = NULL;
          \Drupal::logger('media_drop')->warning('Could not resolve album storage policy for album @nid: @message', [
            '@nid' => $this->albumNode->id(),
            '@message' => $e->getMessage(),
          ]);
        }
        $this->albumPolicyResolved = TRUE;
      }
      $this->taxonomyService->moveMediaFilesToDirectory($entity, $this->configuration['directory_tid'], TRUE, $this->albumTargetScheme);
    }
    else {
      \Drupal::logger('media_drop')->notice('execute() - No directory_tid configured (value: @val)', [
        '@val' => var_export($this->configuration['directory_tid'], TRUE),
      ]);
    }

    $media_field_found = $this->addMediaToAlbumField($entity);

    // Apply field values to media entity.
    if (!empty($this->configuration['grouped_media_fields'])) {
      $this->applyFieldValuesToMedia($entity);
    }

    $entity->save();

    if ($media_field_found) {
      $this->albumMediaIndex[$media_id] = TRUE;
      if ($this->bulkMode) {
        // Album saved once after the loop; source links grouped by album.
        $this->albumChanged = TRUE;
        $this->queueSourceRemoval($entity, (int) $this->albumNode->id());
      }
      else {
        $this->albumNode->save();
        // Album-to-album move: now that the media is linked to the target
        // album, remove its link from the source album (Move only; the
        // Add subclass keeps every existing link).
        $this->removeMediaFromSourceAlbums($entity, (int) $this->albumNode->id());
      }
    }
    return 'done';
  }

  /**
   * Queues removal of a media's link(s) from its source album(s).
   *
   * @param \Drupal\media\MediaInterface $media
   *   The moved media.
   * @param int $target_album_id
   *   Destination album node ID.
   */
  protected function queueSourceRemoval($media, int $target_album_id): void {
    if (!$this->move) {
      return;
    }
    $media_id = (int) $media->id();
    $source_nid = $this->sourceAlbumByMedia[$media_id] ?? NULL;

    if ($source_nid !== NULL) {
      if ($source_nid !== $target_album_id) {
        $this->pendingSourceRemovals[$source_nid][$media_id] = $media_id;
      }
      return;
    }

    // Source album unknown: resolve it once for all such media afterwards.
    $this->pendingUnknownRemovals[$media_id] = $media_id;
  }

  /**
   * Applies queued source link removals, one save per source album.
   *
   * @param int $target_album_id
   *   Destination album node ID.
   *
   * @return int
   *   Number of source links removed.
   */
  protected function flushSourceRemovals(int $target_album_id): int {
    $removed = 0;
    $node_storage = $this->entityTypeManager->getStorage('node');

    foreach ($this->pendingSourceRemovals as $nid => $media_ids) {
      if ((int) $nid === $target_album_id) {
        continue;
      }
      $source_album = $node_storage->load($nid);
      if (!$source_album || !$source_album->hasField('field_media_album_av_media')) {
        continue;
      }
      $removed += $this->removeMediaIdsFromAlbum($source_album, $media_ids);
    }

    if ($this->pendingUnknownRemovals) {
      $nids = $node_storage->getQuery()
        ->accessCheck(FALSE)
        ->condition('field_media_album_av_media.target_id', array_keys($this->pendingUnknownRemovals), 'IN')
        ->execute();
      foreach ($node_storage->loadMultiple($nids) as $source_album) {
        if ((int) $source_album->id() === $target_album_id || !$source_album->hasField('field_media_album_av_media')) {
          continue;
        }
        $removed += $this->removeMediaIdsFromAlbum($source_album, $this->pendingUnknownRemovals);
      }
    }

    $this->pendingSourceRemovals = [];
    $this->pendingUnknownRemovals = [];

    return $removed;
  }

  /**
   * Removes a set of media IDs from an album's media reference field.
   *
   * @param \Drupal\node\NodeInterface $source_album
   *   Source album node.
   * @param array<int, int> $media_ids
   *   Media IDs to remove, keyed by media ID.
   *
   * @return int
   *   Number of links removed.
   */
  protected function removeMediaIdsFromAlbum($source_album, array $media_ids): int {
    $before = $source_album->get('field_media_album_av_media')->getValue();
    $kept = array_values(array_filter(
      $before,
      static fn($item) => !isset($media_ids[(int) ($item['target_id'] ?? 0)])
    ));
    $count = count($before) - count($kept);
    if ($count === 0) {
      return 0;
    }

    $source_album->set('field_media_album_av_media', $kept);
    $source_album->save();
    \Drupal::logger('media_drop')->info('Moved media links: removed @count link(s) from source album @nid', [
      '@count' => $count,
      '@nid' => $source_album->id(),
    ]);

    return $count;
  }

  /**
   * Removes a media's link(s) from its source album(s) after a move.
   *
   * Only runs in move mode (`$this->move`, i.e. not for the Add
   * subclass). The physical file move and its name-conflict handling
   * already happened earlier in execute() via
   * DirectoryService::moveMediaFilesToDirectory() (EXISTS_RENAME).
   * Scope: the album the media was selected from when known
   * (prepared items carry nid); otherwise every other album
   * referencing the media. The target album is never touched.
   *
   * @param \Drupal\media\MediaInterface $media
   *   The moved media.
   * @param int $target_album_id
   *   Destination album node ID.
   *
   * @return int
   *   Number of source links removed.
   */
  protected function removeMediaFromSourceAlbums($media, int $target_album_id): int {
    $this->queueSourceRemoval($media, $target_album_id);
    return $this->flushSourceRemovals($target_album_id);
  }

  /**
   * {@inheritdoc}
   */
  public function defaultConfiguration() {
    return [];
  }

  /**
   * {@inheritdoc}
   */
  public function buildConfigurationForm(array $form, FormStateInterface $form_state) {
    $form['#tree'] = TRUE;

    $form = parent::buildConfigurationForm($form, $form_state);

    $form['album_defaults'] = [
      '#type' => 'hidden',
      '#value' => $form_state->getValue(['album_defaults']) ?? '',
    ];

    // Step 1: Select an Album and Directory.
    $form['step_1'] = [
      '#type' => 'details',
      '#title' => $this->t('Step 1: Select an Album and Directory'),
      '#open' => TRUE,
      '#tree' => TRUE,
    ];

    $form['step_1']['info'] = [
      '#markup' => '<div class="messages messages--status">' .
      $this->t('Selected media: <strong>@count</strong>', ['@count' => count($this->mediaEntities)]) .
      '</div>',
    ];

    // Album selection.
    $album_bundles = [];
    $album_options = $this->getAvailableAlbums($album_bundles);

    $form['step_1']['album_id'] = [
      '#type' => 'select',
      '#title' => $this->t('Select Album'),
      '#description' => $this->t('Select an existing album (node) with media fields to add the selected media to.'),
      '#options' => $album_options,
      '#required' => TRUE,
      '#default_value' => '',
      '#disabled' => FALSE,
      '#parents' => ['step_1', 'album_id'],
      '#empty_option' => $this->t('- Select an album -'),
      '#ajax' => [
        'callback' => [$this, 'ajaxUpdateAlbumFields'],
        'wrapper' => 'album-fields-wrapper',
        'event' => 'change',
      ],
    ];

    $form['step_1']['order'] = [
      '#type' => 'hidden',
      '#value' => [1, 2, 3],
      '#attributes' => [
        'class' => ['media-drop-order-step1'],
      ],
    ];

    // Wrapper for AJAX updates.
    $form['step_2_wrapper'] = [
      '#type' => 'container',
      '#tree' => TRUE,
      '#attributes' => ['id' => 'album-fields-wrapper'],
    ];

    $form['step_2_wrapper']['order'] = [
      '#type' => 'hidden',
      '#value' => [11, 22, 33],
      '#attributes' => [
        'class' => ['media-drop-order'],
      ],
    ];

    // Directory selection has been moved to Step 2.
    // Step 2: Configure Album Fields.
    if ($form_state->getValue(['step_1', 'album_id'])) {
      $album_id = $form_state->getValue(['step_1', 'album_id']);
      $this->albumNode = $this->entityTypeManager->getStorage('node')->load($album_id);

      if ($this->albumNode) {
        // Build step_2 inside wrapper.
        $form['step_2_wrapper']['step_2'] = $this->buildAlbumConfigurationForm($form_state, []);
      }
    }
    else {
      // Return hidden step_2 if no album selected.
      $form['step_2_wrapper']['step_2'] = [
        '#type' => 'details',
        '#title' => $this->t('Step 2: Configure Album Fields'),
        '#open' => TRUE,
        '#tree' => TRUE,
        '#access' => FALSE,
      ];
    }

    return $form;
  }

  /**
   * Build the album configuration form section.
   *
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param array $wrapper
   *   Unused, kept for compatibility.
   *
   * @return array
   *   The step_2 element ready to add to main form.
   */
  protected function buildAlbumConfigurationForm(FormStateInterface $form_state, array $wrapper) {
    if (!$this->albumNode) {
      return [
        '#type' => 'container',
        '#access' => FALSE,
        '#tree' => TRUE,
        '#weight' => 10,
      ];
    }

    /*  $step_2 = [
    '#type' => 'details',
    '#title' => $this->t('Step 2: Configure album Fields'),
    '#open' => TRUE,
    '#tree' => TRUE,
    '#attributes' => ['id' => 'album-fields-wrapper'],
    '#access' => TRUE,
    ]; */

    // Initialize step_2 array.
    $step_2 = [];

    $step_2['info'] = [
      '#markup' => '<div class="messages messages--status">' .
      $this->t('Album: <strong>@album_title</strong>', ['@album_title' => $this->albumNode->label()]) .
      '</div>',
    ];

    // Hidden input to signal that step_2 is fully rendered (for form states).
    // This input only exists when step_2 is created, so form states can use it to detect
    // when step_2 is ready.
    $step_2['step_2_ready_marker'] = [
      '#type' => 'hidden',
      '#value' => '1',
    ];

    // Show existing media in album and which ones will be added.
    $existing_media = $this->getMediaIdsInAlbum($this->albumNode);
    $new_media_count = 0;
    $duplicate_count = 0;
    $new_media_list = '';
    $duplicate_list = '';

    foreach ($this->mediaEntities as $media_id => $media) {
      if (isset($existing_media[$media_id])) {
        $duplicate_count++;
        $duplicate_list .= '<li>' . $media->label() . ' (ID: ' . $media_id . ')</li>';
      }
      else {
        $new_media_count++;
        $new_media_list .= '<li>' . $media->label() . ' (ID: ' . $media_id . ')</li>';
      }
    }

    // Show summary of media processing status.
    $not_processed_count = $duplicate_count + count($this->getIncompatibleMedia($this->albumNode));
    if ($not_processed_count > 0) {
      $step_2['summary_warning'] = [
        '#markup' => '<div class="messages messages--warning">' .
        $this->t('<strong>⚠️ @count media will NOT be processed</strong> (expand the sections below to see details)', ['@count' => $not_processed_count]) .
        '</div>',
      ];
    }

    // Show media already in album (in collapsible details).
    if (!empty($existing_media)) {
      $existing_list = '';
      foreach ($existing_media as $media_id => $label) {
        $existing_list .= '<li>' . $label . ' (ID: ' . $media_id . ')</li>';
      }
      $step_2['existing_media'] = [
        '#type' => 'details',
        '#title' => $this->t('Media already in album (@count)', ['@count' => count($existing_media)]),
        '#open' => FALSE,
        '#markup' => '<ul>' . $existing_list . '</ul>',
      ];
    }

    // Show duplicates (media already in album that were selected).
    if ($duplicate_count > 0) {
      $step_2['duplicates'] = [
        '#type' => 'details',
        '#title' => $this->t('Selected media already in album - will be skipped (@count)', ['@count' => $duplicate_count]),
        '#open' => FALSE,
        '#markup' => '<ul>' . $duplicate_list . '</ul>',
      ];
    }

    // Show media that will be added (in collapsible details).
    if ($new_media_count > 0) {
      $step_2['new_media'] = [
        '#type' => 'details',
        '#title' => $this->t('✓ Media to be added to the album (@count)', ['@count' => $new_media_count]),
        '#open' => TRUE,
        '#markup' => '<ul>' . $new_media_list . '</ul>',
      ];
    }

    // Show media compatibility info (in collapsible details).
    $incompatible_media = $this->getIncompatibleMedia($this->albumNode);
    if (!empty($incompatible_media)) {
      $incompatible_list = '';
      foreach ($incompatible_media as $media) {
        $incompatible_list .= '<li>' . $media->label() . ' (' . $media->bundle() . ')</li>';
      }
      $step_2['incompatible_warning'] = [
        '#type' => 'details',
        '#title' => $this->t('Incompatible media - will NOT be imported (@count)', ['@count' => count($incompatible_media)]),
        '#open' => FALSE,
        '#markup' => '<ul>' . $incompatible_list . '</ul>',
      ];
    }

    $album_defaults = $this->getAlbumDefaults($this->albumNode->id());
    $form_state->setValue(['album_defaults'], json_encode($album_defaults));

    if ($this->move) {
      // Directory selection (if media_directories is enabled).
      if (\Drupal::moduleHandler()->moduleExists('media_directories')) {
        $directory_element = $this->buildDirectorySelector($album_defaults['album_prefered_directory_tid'] ?? -1);
        if ($directory_element) {
          $step_2['directory_tid'] = $directory_element;
        }
      }
    }
    // Show album editable fields - grouped by designation.
    $grouped_media_fields = $this->getAlbumEditableFieldsGrouped($this->albumNode);

    // Precompute album node field values by designation for better matching.
    // This allows matching fields by label/designation when machine names differ.
    $album_field_values_by_designation = $this->getAlbumFieldValuesByDesignation($this->albumNode);

    if (!empty($grouped_media_fields)) {
      $step_2['grouped_media_fields'] = [
        '#type' => 'details',
        '#title' => $this->t('Media Type Fields (from Media Field)'),
        '#open' => TRUE,
        '#tree' => TRUE,
      ];

      foreach ($grouped_media_fields as $designation_key => $field_group) {
        $field_config = $field_group['field_config'];
        $field_label = $field_group['designation'];
        $field_names = $field_group['field_names'];

        $step_2['grouped_media_fields'][$designation_key] = [
          '#type' => 'details',
          '#title' => $field_label,
          '#open' => FALSE,
        ];

        // Try to get default value from album node:
        // 1. First try exact machine name match (existing behavior)
        $default_from_node = NULL;
        if (($this->albumNode->hasField($field_group['field_names'][0])) &&
            (!empty($this->albumNode->get($field_group['field_names'][0])->first()))) {
          $tid = $this->albumNode->get($field_group['field_names'][0])->first()->get('target_id')->getValue();
          $default_from_node = [['target_id' => $tid]];
        }
        // 2. Fallback: match by designation (label + vocabulary) if available
        elseif (isset($album_field_values_by_designation[$designation_key])) {
          $default_from_node = [['target_id' => $album_field_values_by_designation[$designation_key]]];
        }

        $default_value = $this->configuration['grouped_media_fields'][$designation_key] ??
          $default_from_node ?? NULL;

        $step_2['grouped_media_fields'][$designation_key]['value'] = $this->buildFieldWidget(
        $field_config,
        $default_value
        );

        // Store the field names that belong to this designation for later processing.
        $step_2['grouped_media_fields'][$designation_key]['field_names'] = [
          '#type' => 'value',
          '#value' => $field_names,
        ];

        $taxonomy_autocreate_enabled = NULL;
        $vocabulary_id = NULL;
        if ($field_config->getType() === 'entity_reference' && $field_config->getSetting('target_type') === 'taxonomy_term') {
          $handler_settings = $field_config->getSetting('handler_settings') ?? [];
          // [] = "no bundles" in Drupal – use !empty() to treat [] same as NULL.
          $target_bundles = !empty($handler_settings['target_bundles']) ? $handler_settings['target_bundles'] : NULL;
          $vocabulary_id = $target_bundles
            ? array_key_first($target_bundles)
            : (($handler_settings['auto_create_bundle'] ?? NULL) ?: NULL);

          if ($vocabulary_id) {
            $taxonomy_autocreate_enabled = $this->isAutocreateVocabulary($vocabulary_id, $field_config->getName());
          }
        }

        $field_names_display = implode(', ', $field_names);
        $status_class = '';
        $status_text = '';
        if ($taxonomy_autocreate_enabled === TRUE) {
          $status_class = 'is-possible';
          $status_text = $this->t('Taxonomy autocreate: possible (new terms can be created).');
        }
        elseif ($taxonomy_autocreate_enabled === FALSE) {
          $status_class = 'is-impossible';
          $status_text = $this->t('Taxonomy autocreate: impossible (only existing terms can be selected).');
        }

        $description_markup = '<p><em>' . $this->t('This value will be applied to all selected media (fields: @fields).', ['@fields' => $field_names_display]) . '</em></p>';
        if (!empty($status_text)) {
          $description_markup .= '<p class="media-album-av-autocreate-status ' . $status_class . '"><strong>' . $status_text . '</strong></p>';
        }

        $step_2['grouped_media_fields'][$designation_key]['description'] = [
          '#markup' => $description_markup,
        ];

        $widget = $this->buildFieldWidget($field_config, $default_value);

        // Ajouter #autocreate uniquement sur les taxonomies "libres".
        if ($field_config->getType() === 'entity_reference') {
          $target_type = $field_config->getSetting('target_type');
          if ($target_type === 'taxonomy_term') {
            if ($vocabulary_id && $this->isAutocreateVocabulary($vocabulary_id, $field_config->getName())) {
              $widget['#autocreate'] = ['bundle' => $vocabulary_id];
            }
          }
        }

        $step_2['grouped_media_fields'][$designation_key]['value'] = $widget;
      }
    }

    return $step_2;
  }

  /**
   * {@inheritdoc}
   */
  public function submitConfigurationForm(array &$form, FormStateInterface $form_state) {
    $values = $form_state->getValues();

    $this->configuration['album_id'] = $values['step_1']['album_id'] ?? NULL;

    // Get directory_tid from step_2 inside wrapper.
    $directory_tid = NULL;
    if (isset($values['step_2_wrapper']['step_2']) && is_array($values['step_2_wrapper']['step_2'])) {
      $directory_tid = $values['step_2_wrapper']['step_2']['directory_tid'] ?? NULL;
      // Ensure directory_tid is an integer (not a string).
      if ($directory_tid !== NULL && $directory_tid !== '') {
        $directory_tid = (int) $directory_tid;
      }
    }
    $this->configuration['directory_tid'] = $directory_tid;

    // Store album field values.
    if (isset($values['step_2_wrapper']['step_2']['grouped_media_fields'])) {
      if (!isset($this->configuration['grouped_media_fields'])) {
        $this->configuration['grouped_media_fields'] = [];
      }

      $submitted_fields = $values['step_2_wrapper']['step_2']['grouped_media_fields'];
      $processed_fields = is_array($submitted_fields) ? $submitted_fields : [];

      $this->configuration['grouped_media_fields'] = array_merge(
        $this->configuration['grouped_media_fields'],
        $processed_fields
      );
    }

    // Store media metadata (title, alt) with their field_names.
    if (isset($values['step_2_wrapper']['step_2']['media_metadata'])) {
      if (!isset($this->configuration['media_metadata'])) {
        $this->configuration['media_metadata'] = [];
      }

      foreach ($values['step_2_wrapper']['step_2']['media_metadata'] as $metadata_type => $metadata_data) {
        // Only process if there's actual data (title or alt).
        if (is_array($metadata_data) && isset($metadata_data['value'])) {
          $this->configuration['media_metadata'][$metadata_type] = [
            'value' => $metadata_data['value'],
            'field_names' => $metadata_data['field_names'] ?? [],
          ];
        }
      }
    }
  }

  /**
   * Get all media IDs already present in the depot node.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The depot node.
   *
   * @return array
   *   Array of media IDs with their labels, indexed by media ID.
   */
  protected function getMediaIdsInDepot($node) {
    $existing_media = [];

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
              // Get all media in this field.
              $media_storage = $this->entityTypeManager->getStorage('media');
              foreach ($node->get($field_name) as $item) {
                $media_id = $item->target_id;
                if ($media_id) {
                  $latest_revision_id = $media_storage->getLatestRevisionId($media_id);
                  if ($latest_revision_id) {
                    $media = $media_storage->loadRevision($latest_revision_id);
                    if ($media) {
                      $existing_media[$media_id] = $media->label();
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
        ->warning('Error getting media IDs in depot: @message', [
          '@message' => $e->getMessage(),
        ]);
    }

    return $existing_media;
  }

}
