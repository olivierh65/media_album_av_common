<?php

namespace Drupal\media_album_av_common\Form;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\media_album_av_common\Service\DirectoryService;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Drupal\media_album_av_common\Traits\FieldWidgetBuilderTrait;
use Drupal\Core\Ajax\AjaxResponse;
use Drupal\Core\Ajax\CloseModalDialogCommand;
use Drupal\Core\Ajax\ReplaceCommand;
use Drupal\Core\Ajax\MessageCommand;
use Drupal\Core\Ajax\InvokeCommand;
use Drupal\Core\Action\ActionManager;
use Drupal\media_album_av_common\Traits\TaxonomyTrait;
use Drupal\Core\Ajax\SettingsCommand;
use Drupal\Core\Ajax\RedirectCommand;
use Drupal\Core\Batch\BatchBuilder;
use Drupal\media_album_av_common\Batch\MoveToAlbumBatch;

/**
 * Form for configuring media album actions.
 */
class ActionConfigForm extends FormBase {

  /**
   * Action IDs listed in the light-table toolbar but not yet functional.
   *
   * They stay visible (so the intended surface is clear) but are
   * intercepted before any configuration/execution: the dialog only
   * shows a "not yet available" notice and submitting closes it with
   * a warning. Activation = remove the ID from this list (the Add
   * action already inherits Move's implementation with move = FALSE;
   * EXIF keeps its doExtractExifData() path ready to rewire).
   */
  private const UNAVAILABLE_ACTIONS = [
    'media_drop_add_to_album',
    'add_to_album',
    'media_drop_extract_exif',
  ];

  /**
   * Selection size above which the move runs in the Batch API.
   *
   * Below it the action stays synchronous (instant in-place feedback); above
   * it, one AJAX request would hit the gateway timeout.
   */
  private const MOVE_BATCH_THRESHOLD = 50;

  use FieldWidgetBuilderTrait;
  use TaxonomyTrait;
  /**
   * The entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  /**
   * The taxonomy service.
   *
   * @var \Drupal\media_album_av_common\Service\DirectoryService
   */
  protected $taxonomyService;

  /**
   * Media entities to add to album.
   *
   * @var array
   */
  protected $mediaEntities = [];

  /**
   * The selected album node.
   *
   * @var \Drupal\node\NodeInterface
   */
  protected $albumNode;

  /**
   * Selected media from action.
   *
   * @var array
   */
  protected $selectedMedia = [];

  /**
   * Cache for used directories in album.
   *
   * @var array
   */
  protected $usedDirectoriesCache = [];

  /**
   * The action plugin manager.
   *
   * @var \Drupal\Core\Action\ActionManager
   */
  protected $actionPluginManager;

  /**
   * Is media must be moved to another directory.
   *
   * @var bool
   */
  protected $move;

  /**
   * Action ID.
   *
   * @var string
   */

  protected $actionId;
  /**
   * The album group.
   *
   * @var string
   */

  protected $albumGrp;
  /**
   * The prepared data.
   *
   * @var array
   */
  protected $preparedData;

  /**
   * Constructs an ActionConfigForm object.
   */
  public function __construct(EntityTypeManagerInterface $entity_type_manager, ActionManager $action_plugin_manager, DirectoryService $taxonomy_service) {
    $this->entityTypeManager = $entity_type_manager;
    $this->actionPluginManager = $action_plugin_manager;
    $this->taxonomyService = $taxonomy_service;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('entity_type.manager'),
      $container->get('plugin.manager.action'),
      $container->get('media_drop.taxonomy_service')
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'media_album_action_config_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, $action_id = NULL, $album_grp = NULL, array $prepared_data = []) {

    $this->actionId     = $action_id;
    $this->albumGrp     = $album_grp;
    $this->preparedData = $prepared_data;

    $user_id = (string) \Drupal::currentUser()->id();

    // Cache le formulaire uniquement si c'est une requête POST.
    if (\Drupal::request()->isMethod('POST')) {
      $form_state->setCached(TRUE);
    }

    // Vérifier si on est dans un callback AJAX en regardant l'élément trigger.
    // Si l'élément trigger a un callback AJAX défini (#ajax), ne pas rebuilder
    // pour laisser le callback AJAX s'exécuter.
    $trigger = $form_state->getTriggeringElement();
    $is_ajax_callback = $trigger && isset($trigger['#ajax']['callback']);

    // Rebuilder sauf si c'est un callback AJAX en cours.
    if (!$is_ajax_callback) {
      $form_state->setRebuild(TRUE);
    }

    // Récupérer les paramètres additionnels depuis l'état du formulaire.
    $build_info = $form_state->getBuildInfo();

    $user_input = $form_state->getUserInput();

    // Premier chargement : récupérer depuis les args.
    if (empty($user_input['action_data_flag'])) {
      $user_input['action_id'] = $build_info['args'][0] ?? NULL;
      $user_input['album_grp'] = $build_info['args'][1] ?? NULL;
      $user_input['prepared_data'] = json_encode($build_info['args'][2] ?? []);
      // Juste un flag pour indiquer que les données sont initialisées.
      $user_input['action_data_flag'] = 1;

      $form_state->setUserInput($user_input);
    }
    // Rechargements AJAX : récupérer depuis form_state.
    $action_id = $user_input['action_id'] ?? NULL;
    $album_grp = $user_input['album_grp'] ?? NULL;
    $prepared_data = json_decode($user_input['prepared_data'], TRUE) ?? [];
    $action_data_flag = $user_input['action_data_flag'] ?? NULL;

    $action_manager = \Drupal::service('plugin.manager.action');
    /** @var \Drupal\Core\Action\ConfigurableActionInterface $action */
    $action = $action_manager->createInstance($action_id);

    // Extraire les media_id depuis les données préparées.
    $media_ids = array_map(function ($item) {
      return $item['media_id'] ?? NULL;
    }, $prepared_data['selected_items'] ?? []);

    // Filtrer les valeurs NULL.
    $media_ids = array_filter($media_ids);

    if (!empty($media_ids)) {
      // Load the LATEST revision of each media to get current field values.
      $media_storage = \Drupal::entityTypeManager()->getStorage('media');
      $mediaEntities = [];
      foreach ($media_ids as $media_id) {
        $latest_revision_id = $media_storage->getLatestRevisionId($media_id);
        if ($latest_revision_id) {
          $mediaEntities[$media_id] = $media_storage->loadRevision($latest_revision_id);
        }
      }
      $action->setMediaEntities($mediaEntities);
    }
    else {
      // No media IDs provided - return early with a message.
      $form['#type'] = 'container';
      $form['message'] = [
        '#markup' => '<div class="messages messages--error">' .
        $this->t('No media selected. Please select media before opening this dialog.') .
        '</div>',
      ];
      return $form;
    }

    if (in_array($action_id, self::UNAVAILABLE_ACTIONS, TRUE)) {
      $form['not_available'] = [
        '#markup' => '<div class="messages messages--warning">' .
          $this->t('@action is not yet available.', ['@action' => $action->getPluginDefinition()['label'] ?? $action_id]) .
          '</div>',
      ];
    }
    else {
      // Ajouter les éléments de formulaire propres à l'action.
      $form = $action->buildConfigurationForm($form, $form_state);
    }

    // Champs cachés pour persister les données essentielles à travers les reloads AJAX.
    $form['action_id_hidden'] = [
      '#type' => 'hidden',
      '#value' => $action_id,
    ];

    $form['album_grp_hidden'] = [
      '#type' => 'hidden',
      '#value' => $album_grp,
    ];

    $form['prepared_data_hidden'] = [
      '#type' => 'hidden',
      '#value' => json_encode($prepared_data),
    ];

    $form['action_data_flag_hidden'] = [
      '#type' => 'hidden',
      '#value' => 1,
    ];

    // Attach autocomplete libraries to the main form.
    $form['#attached'] = [
      'library' => [
        'core/drupal.autocomplete',
        'core/drupal.form-states',
      ],
    ];

    // Forcer l'attachement des behaviors AJAX dans la modal.
    $form['#attached']['library'][] = 'core/drupal.ajax';
    $form['#attached']['drupalSettings']['behaviors']['ajaxForm'] = TRUE;

    // Wrapper pour les messages.
    $form['messages'] = [
      '#type' => 'container',
      '#attributes' => ['id' => 'modal-messages'],
    ];

    // Actions.
    $form['actions'] = [
      '#type' => 'actions',
    ];

    // Add states to disable submit button until an album is selected.
    // Submit button is enabled only when album_id is not empty.
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('OK'),
      '#button_type' => 'primary',
      '#states' => [
        'disabled' => [
          ':input[name="step_1[album_id]"]' => ['value' => ''],
        ],
      ],
      '#attributes' => [
        'class' => ['media-album-action-submit', 'button', 'js-form-submit', 'form-submit'],
        /* 'data-album-grp' => $album_grp,
        'data-unique-key' => 'submit_action_' . $album_grp,
        'data-prepare-function' => 'prepareActionData', */
      ],
      '#ajax' => [
        'callback' => [
          '\Drupal\media_album_av_common\Form\ActionConfigForm',
          'submitFormAjax',
        ],
        'event' => 'click',
        'progress' => [
          'type' => 'throbber',
          'message' => $this->t('Processing...'),
        ],
      ],
    ];

    // Add cancel button to close the modal.
    $form['actions']['cancel'] = [
      '#type' => 'button',
      '#value' => $this->t('Cancel'),
      '#attributes' => [
        'class' => ['dialog-cancel', 'button'],
      ],
      '#ajax' => [
        'callback' => [
          '\Drupal\media_album_av_common\Form\ActionConfigForm',
          'cancelFormAjax',
        ],
        'event' => 'click',
      ],
      '#limit_validation_errors' => [],
    ];

    return $form;
  }

  /**
   * Callback Ajax pour le bouton Annuler.
   */
  public static function cancelFormAjax(array &$form, FormStateInterface $form_state) {
    $response = new AjaxResponse();

    // Simplement fermer la modale.
    $response->addCommand(new CloseModalDialogCommand());

    return $response;
  }

  /**
   * Callback Ajax pour le bouton OK/Submit.
   */
  public static function submitFormAjax(array &$form, FormStateInterface $form_state) {
    $response = new AjaxResponse();
    // Vérifier les erreurs de validation.
    if ($form_state->hasAnyErrors()) {
      // Afficher les erreurs dans la modale.
      $response->addCommand(new ReplaceCommand('#modal-messages', [
        '#type' => 'status_messages',
      ]));
      return $response;
    }

    // Exécuter l'action.
    try {
      $action_id = $form_state->getBuildInfo()['args'][0] ?? NULL;
      $album_grp = $form_state->getBuildInfo()['args'][1] ?? NULL;

      // Get the form object to call instance methods.
      $form_class = new self(
        \Drupal::entityTypeManager(),
        \Drupal::service('plugin.manager.action'),
        \Drupal::service('media_drop.taxonomy_service')
      );

      // Votre logique métier ici.
      $return = $form_class->executeAction($action_id, $form_state->getValues());

      if ($return) {
        // Batch started: navigate to the batch page; it reports the result
        // and redirects back to the media list.
        if (($return['status'] ?? '') === 'batch' && !empty($return['batch_redirect'])) {
          $response->addCommand(new RedirectCommand($return['batch_redirect']));
          return $response;
        }
        foreach ($return['response'] as $command) {
          $response->addCommand($command);
        }
        if ($return['status'] !== 'error') {
          // Données communes.
          $settings_data = [
            'albumGrp' => $album_grp,
            'result'   => [
              'success' => TRUE,
            ],
          ];

          // Selon l'action : moved_ids ou reordered_ids.
          // ⚠️ IMPORTANT: Ajouter les triggers AVANT closeDialog, sinon l'élément n'existe plus dans le DOM!
          if (!empty($return['moved_ids'])) {
            $settings_data['result']['moved_ids'] = $return['moved_ids'];
            $response->addCommand(new SettingsCommand(['mediaAction' => $settings_data], TRUE));
            $response->addCommand(new InvokeCommand(
              '.media-light-table-execute-action[data-album-grp="' . $album_grp . '"]',
              'trigger', ['executeActionResponse']
            ));
          }
          elseif (!empty($return['reordered_ids'])) {
            $settings_data['result']['reordered_ids'] = $return['reordered_ids'];
            $response->addCommand(new SettingsCommand(['mediaSort' => $settings_data], TRUE));
            $response->addCommand(new InvokeCommand(
              '.media-light-table-execute-action[data-album-grp="' . $album_grp . '"]',
              'trigger', ['executeActionResponse']
            ));
          }
          elseif (isset($return['phash_album_id'])) {
            // Mise en évidence des images similaires (pHash) : les clusters
            // sont appliqués par le JS de la light table à la réception de
            // l'événement dédié (même patron que mediaAction/mediaSort).
            $settings_data['result'] = [
              'success' => $return['status'] !== 'error',
              'album_id' => (int) $return['phash_album_id'],
              'clusters' => $return['phash_clusters'] ?? [],
              'message' => $return['phash_message'] ?? '',
            ];
            $response->addCommand(new SettingsCommand(['mediaPhashHighlight' => $settings_data], TRUE));
            $response->addCommand(new InvokeCommand(
              '.media-light-table-execute-action[data-album-grp="' . $album_grp . '"]',
              'trigger', ['phashHighlightResponse']
            ));
          }
          else {
            // Action d'édition (ex. "Edit media (grouped)") : les valeurs des
            // médias ont changé sans déplacement ni tri. Demander au JS de
            // recharger uniquement la light table pour refléter ces valeurs.
            $response->addCommand(new InvokeCommand(
              '.media-light-table-execute-action[data-album-grp="' . $album_grp . '"]',
              'trigger', ['refreshLightTableResponse']
            ));
          }

          // Fermer la modal EN DERNIER après tous les triggers et settings.
          $response->addCommand(new CloseModalDialogCommand());
        }

      }
      else {
        // Afficher l'erreur dans la modale.
        \Drupal::messenger()->addError(t('Action execution failed. Please try again.'));
        $response->addCommand(new ReplaceCommand('#modal-messages', [
          '#type' => 'status_messages',
        ]));
      }

    }
    catch (\Exception $e) {
      \Drupal::messenger()->addError(t('An error occurred: @error', ['@error' => $e->getMessage()]));
      $response->addCommand(new ReplaceCommand('#modal-messages', [
        '#type' => 'status_messages',
      ]));
    }

    return $response;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state) {
    // Votre validation.
    if (empty($form_state->getValue('action_data_flag'))) {
      $form_state->setErrorByName('action_data_flag', $this->t('Action data is required.'));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    // Cette méthode est requise mais ne sera pas utilisée avec Ajax
    // La logique est dans submitFormAjax()
  }

  /**
   * Exécute l'action demandée.
   */
  protected function executeAction($action_id, $values) : array {

    $response = [];
    if (in_array($action_id, self::UNAVAILABLE_ACTIONS, TRUE)) {
      $definition = \Drupal::service('plugin.manager.action')->getDefinition($action_id);
      $label = $definition['label'] ?? $action_id;
      $response['status'] = 'warning';
      $response['response'][] = new MessageCommand(
        $this->t('@action is not yet available.', ['@action' => $label]),
        NULL,
        ['type' => 'warning']
      );
      return $response;
    }
    $action_manager = \Drupal::service('plugin.manager.action');
    /** @var \Drupal\Core\Action\ConfigurableActionInterface $action */
    $action = $action_manager->createInstance($action_id);
    // Votre logique métier.
    switch ($action_id) {
      case 'add_to_album':
        // Logique pour ajouter les médias à l'album.
        break;

      case 'media_drop_move_to_album':
        return $this->doMoveToAlbum($action_id, $values, $response, $action_manager);

      break;

      case 'media_drop_sort_media':
        // Logique pour trier les médias dans l'album.
        return $this->doSortMedia($action_id, $values, $response, $action_manager);

      break;

      case 'media_drop_extract_exif':
        return $this->doExtractExifData($action_id, $values, $response, $action_manager);

      break;

      case 'media_drop_bulk_edit':
        return $this->doBulkEdit($action_id, $values, $response, $action_manager);

      break;

      case 'media_album_av_set_access':
        return $this->doSetAlbumAccess($action_id, $values, $response, $action_manager);

      break;

      case 'media_album_av_phash_highlight_similar':
        return $this->doHighlightSimilarImages($action_id, $values, $response, $action_manager);

      break;

      default:
        $response['status'] = 'error';
        $response['response'][] = new MessageCommand($this->t('Unknown action.'), NULL, ['type' => 'error']);
    }
    return $response;
  }

  /**
   * Met en évidence les images similaires de l'album des médias sélectionnés.
   *
   * L'album est porté par chaque item sélectionné (nid du groupe light
   * table) ; tous ceux d'un même groupe partagent le même album. Le
   * plugin retourne les clusters, transmis au JS par submitFormAjax().
   */
  private function doHighlightSimilarImages($action_id, $values, $response, $action_manager) {
    $data = json_decode($values['prepared_data'] ?? '[]', TRUE);

    if (empty($data['selected_items'])) {
      $response['response'][] = new MessageCommand(
        $this->t('No media selected.'),
        NULL,
        ['type' => 'warning']
      );
      $response['status'] = 'warning';
      return $response;
    }

    $entities = [];
    $album_id = NULL;
    $scope_term_id = NULL;
    foreach ($data['selected_items'] as $item) {
      if (!empty($item['media_id'])) {
        $media = $this->entityTypeManager
          ->getStorage('media')
          ->load($item['media_id']);
        if ($media) {
          $entities[$media->id()] = $media;
        }
      }
      if (empty($album_id) && !empty($item['nid']) && (int) $item['nid'] > 0) {
        $album_id = (int) $item['nid'];
      }
      // No-album contexts (media_drop directory grouping): carry the
      // directory term so the library fallback stays scoped to it.
      if (empty($scope_term_id) && !empty($item['termid']) && (int) $item['termid'] > 0) {
        $scope_term_id = (int) $item['termid'];
      }
    }

    if (empty($entities)) {
      $response['response'][] = new MessageCommand(
        $this->t('No valid media found to process.'),
        NULL,
        ['type' => 'warning']
      );
      $response['status'] = 'warning';
      return $response;
    }

    $action = $action_manager->createInstance($action_id, [
      'album_id' => $album_id,
      'scope_term_id' => $scope_term_id,
      'threshold' => isset($values['threshold']) && is_numeric($values['threshold'])
        ? max(0, min(64, (int) $values['threshold']))
        : NULL,
      'compute_missing' => (bool) ($values['compute_missing'] ?? TRUE),
    ]);

    return $action->executeMultiple([
      'album_id' => $album_id,
      'entities' => $entities,
      'selected_items' => $data['selected_items'],
    ]);
  }

  /**
   * Exécute l'action de droits d'accès par album sur les médias sélectionnés.
   */
  private function doSetAlbumAccess($action_id, $values, $response, $action_manager) {
    $data = json_decode($values['prepared_data'], TRUE);

    if (empty($data['selected_items'])) {
      $response['response'][] = new MessageCommand(
        $this->t('No media selected.'), NULL,
        ['type' => 'warning']
      );
      $response['status'] = 'warning';
      return $response;
    }

    $entities = [];
    $album_id = NULL;
    foreach ($data['selected_items'] as $item) {
      if (!empty($item['media_id'])) {
        $media = $this->entityTypeManager
          ->getStorage('media')
          ->load($item['media_id']);
        if ($media) {
          // Keyed by media ID: SetAlbumAccessAction::executeMultiple()
          // derives the target IDs from the entity keys. A plain list
          // (0, 1, 2…) made it update media 0/1/2 — i.e. none.
          $entities[$media->id()] = $media;
        }
      }
      // L'album est porté par chaque item (nid du groupe light table).
      if (empty($album_id) && !empty($item['nid']) && (int) $item['nid'] > 0) {
        $album_id = (int) $item['nid'];
      }
    }

    if (empty($entities)) {
      $response['response'][] = new MessageCommand(
        $this->t('No valid media found to process.'), NULL,
        ['type' => 'warning']
      );
      $response['status'] = 'warning';
      return $response;
    }

    $mode = $values['mode'] ?? 'replace';
    $allowed_roles = [];
    foreach ((array) ($values['allowed_roles'] ?? []) as $rid => $checked) {
      if (!empty($checked) && $checked !== 0 && $checked !== '0') {
        $allowed_roles[] = is_string($rid) && !is_numeric($rid) ? $rid : (string) $checked;
      }
    }
    // Normaliser : checkboxes renvoient [rid => rid] ou [0 => rid].
    $allowed_roles = array_values(array_unique(array_filter($allowed_roles, function ($v) {
      return is_string($v) && $v !== '' && $v !== '0';
    })));
    $gallery = $values['in_album_gallery'] ?? NULL;
    if ($gallery === '' || $gallery === NULL) {
      $gallery = NULL;
    }
    else {
      $gallery = (int) $gallery;
    }
    $visu_public = $values['visu_public'] ?? NULL;
    if ($visu_public === '' || $visu_public === NULL) {
      $visu_public = NULL;
    }
    else {
      $visu_public = (int) $visu_public;
    }

    $action = $action_manager->createInstance($action_id, [
      'album_id' => $album_id ?: NULL,
      'mode' => $mode,
      'allowed_roles' => $allowed_roles,
      'in_album_gallery' => $gallery,
      'visu_public' => $visu_public,
    ]);

    return $action->executeMultiple([
      'album_id' => $album_id,
      'entities' => $entities,
    ]);
  }

  /**
   * Exécute l'action d'édition en masse sur les médias sélectionnés.
   */
  private function doBulkEdit($action_id, $values, $response, $action_manager) {
    $data = json_decode($values['prepared_data'], TRUE);

    if (empty($data['selected_items'])) {
      return [
        'status'   => 'warning',
        'response' => [new MessageCommand($this->t('No media selected.'), NULL, ['type' => 'warning'])],
      ];
    }

    // Récupérer les entités médias.
    $entities = [];
    foreach ($data['selected_items'] as $item) {
      if (!empty($item['media_id'])) {
        $media = $this->entityTypeManager
          ->getStorage('media')
          ->load($item['media_id']);
        if ($media) {
          $entities[$media->id()] = $media;
        }
      }
    }

    if (empty($entities)) {
      return [
        'status'   => 'warning',
        'response' => [new MessageCommand($this->t('No valid media found to process.'), NULL, ['type' => 'warning'])],
      ];
    }

    // Extraire les modifications de champs depuis les valeurs du formulaire.
    // La clé 'fields' correspond à $form['fields'] dans BulkEditMediaAction.
    $field_values = [];
    $clear_fields = [];
    foreach ($values['fields'] ?? [] as $field_name => $field_data) {
      $toggles = $field_data['toggles'] ?? [];
      if (!empty($toggles['clear'])) {
        $clear_fields[] = $field_name;
      }
      elseif (!empty($toggles['modify'])) {
        $field_values[$field_name] = $field_data['value'] ?? NULL;
      }
    }

    // Créer l'instance du plugin avec la configuration correcte.
    $action = $action_manager->createInstance($action_id, [
      'field_values' => $field_values,
      'clear_fields' => $clear_fields,
      'album_grp'    => $values['album_grp'] ?? NULL,
    ]);

    // Exécuter l'action.
    return $action->executeMultiple($entities);
  }

  /**
   * Exécute l'action de déplacement vers un album.
   */
  private function doMoveToAlbum($action_id, $values, $response, $action_manager) {
    // 1️⃣ Récupération album
    $album_id = $values['step_1']['album_id'] ?? NULL;

    if (!$album_id) {
      $response['response'][] = new MessageCommand(
      $this->t('No album selected. Please select an album.'), NULL,
      ['type' => 'error']
      );
      $response['status'] = 'error';
      return $response;
    }

    $album_node = $this->entityTypeManager
      ->getStorage('node')
      ->load($album_id);

    if (!$album_node) {
      $response['response'][] = new MessageCommand(
      $this->t('Album node not found.'), NULL,
      ['type' => 'error']
      );
      $response['status'] = 'error';
      return $response;
    }

    // 2️⃣ Config module
    $config = \Drupal::config('media_album_av.settings');

    // Per-album storage policy, with global settings as defaults.
    $storage_policy = \Drupal::service('media_album_av_common.album_storage_resolver')
      ->resolve($album_node);

    $event_field = $config->get('event_field');

    $album_fields = [
      'event' => NULL,
      'storage_location' => $storage_policy['scheme'],
      'thumbnail_storage' => $storage_policy['thumbnail_storage'],
      'media_directory' => $config->get('prefered_media_directory'),
    ];

    if ($event_field && $album_node->hasField($event_field)) {
      $album_fields['event'] =
          $album_node->get($event_field)->target_id;
    }

    $prefered_directory_field = $this->getTaxonomyReferenceFields($album_node->bundle(), $album_fields['media_directory']);
    if ($prefered_directory_field && $album_node->hasField($prefered_directory_field[0])) {
      $album_fields['prefered_directory'] =
          $album_node->get($prefered_directory_field[0])->target_id;
    }

    // 3️⃣ Récupération médias
    $data = json_decode($values['prepared_data'], TRUE);

    if (empty($data['selected_items'])) {
      $response['response'][] = new MessageCommand(
      $this->t('No data to process.'), NULL,
      ['type' => 'warning']
      );
      $response['status'] = 'warning';
      return $response;
    }

    // Load every selected media in one query (order preserved, duplicates
    // dropped) instead of one entity load per item.
    $media_ids = [];
    foreach ($data['selected_items'] as $item) {
      if (!empty($item['media_id'])) {
        $mid = (int) $item['media_id'];
        $media_ids[$mid] = $mid;
      }
    }
    $loaded_media = $media_ids
      ? $this->entityTypeManager->getStorage('media')->loadMultiple($media_ids)
      : [];
    $entities = [];
    foreach ($media_ids as $mid) {
      if (isset($loaded_media[$mid])) {
        $entities[] = $loaded_media[$mid];
      }
    }

    if (empty($entities)) {
      $response['response'][] = new MessageCommand(
      $this->t('No valid media found to process.'), NULL,
      ['type' => 'warning']
      );
      $response['status'] = 'warning';
      return $response;
    }

    // 4️⃣ Résolution des termes autocreate AVANT instanciation du plugin.
    $grouped_media_fields = $values['step_2_wrapper']['step_2']['grouped_media_fields'] ?? NULL;

    if (!empty($grouped_media_fields)) {
      $grouped_media_fields = $this->resolveAutocreateTerms($grouped_media_fields);
    }

    $action_config = [
      'album_grp' => $values['album_grp'] ?? NULL,
      'album_id' => $album_id ?? NULL,
      'directory_tid' => $values['step_2_wrapper']['step_2']['directory_tid'] ?? NULL,
      'grouped_media_fields' => $grouped_media_fields ?? NULL,
      'album_fields' => $album_fields,
      'move' => TRUE,
      'event_id' => $album_fields['event'],
      'prefered_storage_location' => $album_fields['storage_location'],
      'prefered_thumbnail_storage' => $album_fields['thumbnail_storage'],
      'prefered_media_directory' => $album_fields['prefered_directory'],
    ];

    // Large selections go through the Batch API: a single AJAX request for
    // a few hundred media hits the gateway timeout (504), leaving the modal
    // without any message. The batch reports its outcome and redirects back
    // to the media list.
    if (count($entities) > self::MOVE_BATCH_THRESHOLD) {
      return $this->startMoveToAlbumBatch($entities, $action_config, $data);
    }

    // 5️⃣ Instanciation propre du plugin AVEC config
    $action = $action_manager->createInstance($action_id, $action_config);

    // 5️⃣ Exécution
    $result = $action->executeMultiple([
      'album_id' => $album_id,
      'entities' => $entities,
      // Carries each media's source album (nid) so a move can remove
      // the source link after adding the target one.
      'selected_items' => $data['selected_items'] ?? [],
    ]);

    return $result;
  }

  /**
   * Starts a "move to album" through the Batch API.
   *
   * @param \Drupal\media\MediaInterface[] $entities
   *   Media to move.
   * @param array $action_config
   *   Configuration of the MoveMediaToAlbumAction plugin.
   * @param array $data
   *   Prepared selection data (selected_items carry each media source nid).
   *
   * @return array
   *   Response fragment understood by submitFormAjax(): a batch redirect.
   */
  protected function startMoveToAlbumBatch(array $entities, array $action_config, array $data): array {
    $media_ids = [];
    foreach ($entities as $entity) {
      $media_ids[] = (int) $entity->id();
    }

    $source_map = [];
    foreach ((array) ($data['selected_items'] ?? []) as $item) {
      if (is_array($item) && !empty($item['media_id']) && !empty($item['nid'])) {
        $source_map[(int) $item['media_id']] = (int) $item['nid'];
      }
    }

    // The main progress line counts batch OPERATIONS, and the whole move is
    // one sandboxed operation: "@current out of @total" would always read
    // "0 out of 1". Keep it generic and report media counts from
    // MoveToAlbumBatch::process() through $context['message'] instead.
    $batch = (new BatchBuilder())
      ->setTitle($this->t('Moving media to album'))
      ->setInitMessage($this->t('Starting…'))
      ->setProgressMessage($this->t('Moving media to album…'))
      ->setErrorMessage($this->t('An error occurred while moving media.'));
    $batch->addOperation([MoveToAlbumBatch::class, 'process'], [$media_ids, $action_config, $source_map]);
    $batch->setFinishCallback([MoveToAlbumBatch::class, 'finished']);

    batch_set($batch->toArray());
    $redirect = batch_process($this->getBatchRedirectUrl());

    return [
      'status' => 'batch',
      'response' => [
        new MessageCommand(
          $this->t('Moving @count media to the album…', ['@count' => count($media_ids)]),
          NULL,
          ['type' => 'status']
        ),
      ],
      'batch_redirect' => $redirect ? $redirect->getTargetUrl() : NULL,
    ];
  }

  /**
   * Returns the page to come back to once the batch is finished.
   *
   * The media list that opened the modal (same-host referer), or the manage
   * page as a fallback.
   */
  protected function getBatchRedirectUrl(): string {
    $request = \Drupal::request();
    $referer = (string) $request->headers->get('referer');
    if ($referer !== '') {
      $parts = parse_url($referer);
      if (!empty($parts['host']) && $parts['host'] === $request->getHost()) {
        $path = $parts['path'] ?? '/';
        $query = isset($parts['query']) ? '?' . $parts['query'] : '';
        return $path . $query;
      }
    }
    return '/admin/config/media/media-drop/manage';
  }

  /**
   *
   */
  private function doSortMedia($action_id, $values, $response, $action_manager) {
    $sort_by    = $values['sort_config']['sort_by'] ?? 'title';
    $sort_order = $values['sort_config']['sort_order'] ?? 'ASC';

    $data = json_decode($values['prepared_data'], TRUE);

    if (empty($data['selected_items'])) {
      return [
        'status'        => 'warning',
        'response'      => [new MessageCommand($this->t('No media selected.'), NULL, ['type' => 'warning'])],
        'reordered_ids' => [],
      ];
    }

    $action = $action_manager->createInstance($action_id, [
      'sort_by'        => $sort_by,
      'sort_order'     => $sort_order,
      'album_grp'      => $values['album_grp'] ?? NULL,
      'selected_media' => $data['selected_items'] ?? [],
      'all_media'      => $data['all_items'] ?? [],
    ]);

    return $action->executeMultiple([]);
  }

  /**
   * Exécute l'action d'extraction EXIF sur les médias sélectionnés.
   */
  private function doExtractExifData($action_id, $values, $response, $action_manager) {
    $data = json_decode($values['prepared_data'], TRUE);

    if (empty($data['selected_items'])) {
      return [
        'status'   => 'warning',
        'response' => [new MessageCommand($this->t('No media selected.'), NULL, ['type' => 'warning'])],
      ];
    }

    // Récupérer les entités médias.
    $entities = [];
    foreach ($data['selected_items'] as $item) {
      if (!empty($item['media_id'])) {
        $media = $this->entityTypeManager
          ->getStorage('media')
          ->load($item['media_id']);
        if ($media) {
          $entities[] = $media;
        }
      }
    }

    if (empty($entities)) {
      return [
        'status'   => 'warning',
        'response' => [new MessageCommand($this->t('No valid media found to process.'), NULL, ['type' => 'warning'])],
      ];
    }

    // Récupérer la configuration EXIF du formulaire.
    $auto_create_fields = $values['exif_config']['auto_create_fields'] ?? FALSE;
    $exif_keys = $values['exif_config']['exif_keys'] ?? [];

    // Filter out unchecked values (checkboxes return 0 for unchecked items)
    $exif_keys = array_filter($exif_keys);

    // If no keys selected, we'll use empty array and let executeMultiple use defaults.
    \Drupal::logger('media_drop')->info('EXIF keys from form: @keys',
      ['@keys' => empty($exif_keys) ? 'EMPTY' : implode(', ', $exif_keys)]
    );

    // Créer l'instance de l'action avec la configuration.
    $action = $action_manager->createInstance($action_id, [
      'auto_create_fields' => $auto_create_fields,
      'exif_keys' => $exif_keys,
      'album_grp' => $values['album_grp'] ?? NULL,
    ]);

    // Exécuter l'action.
    return $action->executeMultiple(['entities' => $entities]);
  }

  /**
   * Résout les valeurs autocreate des champs taxonomie avant exécution.
   *
   * Pour chaque champ taxonomy avec autocreate activé, crée le terme s'il
   * n'existe pas encore et remplace la valeur string par l'ID du terme.
   *
   * @param array $grouped_media_fields
   *   Les champs groupés issus du form_state.
   *
   * @return array
   *   Les champs avec les valeurs string remplacées par des term IDs.
   */
  protected function resolveAutocreateTerms(array $grouped_media_fields): array {
    $config = \Drupal::config('media_album_av.settings');
    $media_types = $this->entityTypeManager->getStorage('media_type')->loadMultiple();

    foreach ($grouped_media_fields as $designation_key => &$field_data) {
      if (!is_array($field_data) || empty($field_data['field_names'])) {
        continue;
      }

      $raw_value = $field_data['value'] ?? NULL;
      if ($raw_value === NULL || $raw_value === '') {
        continue;
      }

      // Cas 1 : Drupal a déjà créé l'entité non sauvegardée via autocreate natif
      // (widget entity_autocomplete sans #tags → stocke ['entity' => TermObject]).
      // On la sauvegarde directement sans vérifier should_autocreate.
      if (is_array($raw_value)) {
        $first_item = reset($raw_value);
        $has_entity = ($first_item instanceof EntityInterface)
          || (is_array($first_item) && isset($first_item['entity']) && $first_item['entity'] instanceof EntityInterface);
        if ($has_entity) {
          $resolved_id = $this->resolveTermValue($raw_value, '');
          if ($resolved_id) {
            $field_data['value'] = $resolved_id;
          }
          continue;
        }
      }

      // Cas 2 : valeur textuelle → nécessite vocabulaire + autorisation autocreate.
      foreach ($field_data['field_names'] as $field_name) {
        foreach ($media_types as $media_type_id => $media_type) {
          $vocabulary_id = NULL;
          $should_autocreate = FALSE;

          // Vérifier moment_fields ET author_fields.
          foreach (['moment_fields', 'author_fields'] as $config_key) {
            $field_cfg = $config->get($config_key . '.' . $media_type_id);
            if ($field_cfg && ($field_cfg['field_name'] ?? '') === $field_name) {
              $should_autocreate = (bool) ($field_cfg['autocreate'] ?? FALSE);

              $field_config = $this->entityTypeManager
                ->getStorage('field_config')
                ->load('media.' . $media_type_id . '.' . $field_name);

              if ($field_config) {
                $handler_settings = $field_config->getSetting('handler_settings') ?? [];
                // [] = "no bundles" en Drupal — utiliser !empty() pour traiter [] comme NULL.
                $target_bundles = !empty($handler_settings['target_bundles']) ? $handler_settings['target_bundles'] : NULL;
                $vocabulary_id = $target_bundles
                  ? array_key_first($target_bundles)
                  : (($handler_settings['auto_create_bundle'] ?? NULL) ?: NULL);
              }
              break;
            }
          }
          if (!$vocabulary_id || !$should_autocreate) {
            continue;
          }

          $resolved_id = $this->resolveTermValue($raw_value, $vocabulary_id);
          if ($resolved_id) {
            $field_data['value'] = $resolved_id;
            \Drupal::logger('media_drop')->info(
              'Autocreate: terme résolu "@val" → ID @id (vocab: @vocab)',
              [
                '@val'   => is_string($raw_value) ? $raw_value : json_encode($raw_value),
                '@id'    => $resolved_id,
                '@vocab' => $vocabulary_id,
              ]
            );
          }
          break;
        }
      }
    }

    return $grouped_media_fields;
  }

  /**
   * Résout une valeur de widget entity_reference vers un term ID entier.
   *
   * Gère les formats produits par le widget autocomplete Drupal :
   *   - Entité non sauvegardée : ['entity' => TermObject] (autocreate natif)
   *   - Format autocomplete   : "Label (123)" ou "123|Label"
   *   - ID numérique pur      : "42" ou 42
   *   - String libre          : "Nouveau terme" → findOrCreateTaxonomyTerm()
   *
   * @param mixed $value
   *   La valeur brute issue du form_state.
   * @param string $vocabulary_id
   *   Le vocabulaire cible.
   *
   * @return int|null
   *   L'ID du terme, ou NULL si non résolu.
   */
  public function resolveTermValue($value, string $vocabulary_id): ?int {

    // Cas 0 : objet Term directement (autocreate déjà sauvegardé par Drupal).
    if ($value instanceof EntityInterface) {
      if ($value->isNew()) {
        $value->save();
      }
      return (int) $value->id();
    }

    // Cas 1 : tableau avec entité non sauvegardée (autocreate Drupal natif).
    if (is_array($value)) {
      $item = reset($value);
      // Sous-cas : l'item lui-même est un objet Term.
      if ($item instanceof EntityInterface) {
        if ($item->isNew()) {
          $item->save();
        }
        return (int) $item->id();
      }
      if (isset($item['entity']) && $item['entity'] instanceof EntityInterface) {
        if ($item['entity']->isNew()) {
          $item['entity']->save();
        }
        return (int) $item['entity']->id();
      }
      if (!empty($item['target_id']) && is_numeric($item['target_id'])) {
        return (int) $item['target_id'];
      }
      return NULL;
    }

    if (!is_string($value) && !is_numeric($value)) {
      return NULL;
    }

    $value = trim((string) $value);

    // Format "Label (123)".
    if (preg_match('/\((\d+)\)\s*$/', $value, $matches)) {
      return (int) $matches[1];
    }
    // Format "123|Label".
    if (preg_match('/^(\d+)\|/', $value, $matches)) {
      return (int) $matches[1];
    }
    // ID numérique pur.
    if (is_numeric($value)) {
      return (int) $value;
    }
    // Label libre → findOrCreate.
    if (!empty($value)) {
      return $this->findOrCreateTaxonomyTerm($value, $vocabulary_id);
    }
    return NULL;
  }

}
