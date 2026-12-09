<?php

namespace Drupal\media_album_av_common\Plugin\Action;

use Drupal\Core\Ajax\MessageCommand;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\media_album_av_common\Service\DirectoryService;
use Drupal\user\Entity\Role;

/**
 * Sets per-album access rights (roles / gallery visibility) on selected media.
 *
 * Unlike the global field_media_album_av_in_gallery flag, rights are stored
 * on the album->media link (field_media_album_av_media item columns
 * allowed_roles and in_album_gallery), so the same media can be public in
 * one album and restricted in another.
 *
 * @Action(
 *   id = "media_album_av_set_access",
 *   label = @Translation("Set album access rights"),
 *   type = "media",
 *   category = @Translation("Media Album"),
 *   confirm = TRUE,
 *   configurable = TRUE,
 *   prepare_js_function = "prepareAccessData",
 * )
 */
class SetAlbumAccessAction extends BaseAlbumAction {

  /**
   * {@inheritdoc}
   */
  public function __construct(array $configuration, $plugin_id, $plugin_definition, EntityTypeManagerInterface $entity_type_manager, DirectoryService $taxonomy_service) {
    parent::__construct($configuration, $plugin_id, $plugin_definition, $entity_type_manager, $taxonomy_service);
  }

  /**
   * {@inheritdoc}
   */
  public function defaultConfiguration() {
    return [
      'album_id' => NULL,
      'allowed_roles' => [],
      'in_album_gallery' => NULL,
      'mode' => 'replace',
    ] + parent::defaultConfiguration();
  }

  /**
   * {@inheritdoc}
   */
  public function buildConfigurationForm(array $form, FormStateInterface $form_state) {
    $form = parent::buildConfigurationForm($form, $form_state);

    // Try to detect the album from the selected media (light table context:
    // all selected items belong to the same album group).
    $album_id = $this->configuration['album_id'] ?? NULL;
    if (!$album_id && !empty($this->mediaEntities)) {
      $album_id = $this->detectAlbumFromMedia(array_keys($this->mediaEntities));
      if ($album_id) {
        $this->configuration['album_id'] = $album_id;
      }
    }

    $media_count = count($this->mediaEntities);
    $form['info'] = [
      '#markup' => '<div class="messages messages--status">' .
        $this->t('Set access rights for @count selected media in the album. Rights apply to this album only.', ['@count' => $media_count]) .
        '</div>',
    ];

    // Album is fixed by the light table context when provided.
    $album_id = $this->configuration['album_id'] ?? $form_state->get('album_id');
    if ($album_id) {
      $form['album_id'] = [
        '#type' => 'hidden',
        '#value' => (int) $album_id,
      ];
      $album = $this->entityTypeManager->getStorage('node')->load((int) $album_id);
      if ($album) {
        $form['album_label'] = [
          '#markup' => '<p><strong>' . $this->t('Album: @title', ['@title' => $album->label()]) . '</strong></p>',
        ];
      }
    }
    else {
      $form['album_id'] = [
        '#type' => 'entity_autocomplete',
        '#target_type' => 'node',
        '#selection_handler' => 'default:node',
        '#selection_settings' => [
          'target_bundles' => ['media_album_av' => 'media_album_av'],
        ],
        '#title' => $this->t('Album'),
        '#description' => $this->t('The album in which access rights apply.'),
        '#required' => TRUE,
        '#default_value' => NULL,
      ];
    }

    $roles = Role::loadMultiple();
    unset($roles['anonymous'], $roles['authenticated']);
    $options = [];
    foreach ($roles as $rid => $role) {
      $options[$rid] = $role->label();
    }

    $form['mode'] = [
      '#type' => 'radios',
      '#title' => $this->t('Apply mode'),
      '#options' => [
        'replace' => $this->t('Replace roles (empty = public)'),
        'add' => $this->t('Add these roles to existing ones'),
        'remove' => $this->t('Remove these roles from existing ones'),
      ],
      '#default_value' => $this->configuration['mode'] ?? 'replace',
      '#required' => TRUE,
    ];

    $form['allowed_roles'] = [
      '#type' => 'checkboxes',
      '#title' => $this->t('Allowed roles'),
      '#description' => $this->t('Roles allowed to view the selected media in this album. Leave empty with "Replace" for public access.'),
      '#options' => $options,
      '#default_value' => $this->configuration['allowed_roles'] ?? [],
    ];

    $form['in_album_gallery'] = [
      '#type' => 'select',
      '#title' => $this->t('Gallery visibility'),
      '#options' => [
        '' => $this->t('- Keep unchanged -'),
        '1' => $this->t('Show in this album gallery'),
        '0' => $this->t('Hide from this album gallery'),
      ],
      '#default_value' => isset($this->configuration['in_album_gallery']) ? (string) $this->configuration['in_album_gallery'] : '',
    ];

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitConfigurationForm(array &$form, FormStateInterface $form_state) {
    parent::submitConfigurationForm($form, $form_state);
    $album_id = $form_state->getValue('album_id');
    if (is_array($album_id)) {
      $album_id = $album_id[0]['target_id'] ?? NULL;
    }
    $this->configuration['album_id'] = $album_id ? (int) $album_id : NULL;
    $roles = $form_state->getValue('allowed_roles') ?? [];
    $this->configuration['allowed_roles'] = is_array($roles)
      ? array_values(array_filter($roles, function ($v) { return !empty($v) && $v !== 0 && $v !== '0'; }))
      : [];
    $this->configuration['mode'] = $form_state->getValue('mode') ?? 'replace';
    $gallery = $form_state->getValue('in_album_gallery');
    $this->configuration['in_album_gallery'] = ($gallery === '' || $gallery === NULL) ? NULL : (int) $gallery;
  }

  /**
   * {@inheritdoc}
   */
  public function executeMultiple(array $data) {
    $album_id = $this->configuration['album_id'] ?? $data['album_id'] ?? NULL;
    if (is_array($album_id)) {
      $album_id = $album_id[0]['target_id'] ?? NULL;
    }
    // Fallback: derive the album from the selected items (light table
    // sends nid per item; all items of a group share the same album).
    if (empty($album_id) && !empty($data['entities'])) {
      foreach ($data['entities'] as $entity) {
        if (is_array($entity) && !empty($entity['nid'])) {
          $album_id = (int) $entity['nid'];
          break;
        }
      }
    }
    if (empty($album_id) && !empty($data['selected_items'])) {
      foreach ((array) $data['selected_items'] as $item) {
        if (is_array($item) && !empty($item['nid'])) {
          $album_id = (int) $item['nid'];
          break;
        }
      }
    }
    $album_id = (int) $album_id;
    if (!$album_id) {
      return [
        'status' => 'error',
        'response' => [new MessageCommand($this->t('No album selected.'), NULL, ['type' => 'error'])],
        'updated' => [],
      ];
    }

    $album = $this->entityTypeManager->getStorage('node')->load($album_id);
    if (!$album || $album->bundle() !== 'media_album_av' || !$album->hasField('field_media_album_av_media')) {
      return [
        'status' => 'error',
        'response' => [new MessageCommand($this->t('Album not found.'), NULL, ['type' => 'error'])],
        'updated' => [],
      ];
    }

    $selected = $this->configuration['selected_media'] ?? [];
    if (empty($selected) && !empty($data['entities'])) {
      $selected = array_keys($data['entities']);
    }
    // MediaActionService passes media IDs; VBO passes entities.
    $mids = [];
    foreach ((array) $selected as $key => $value) {
      if (is_object($value) && method_exists($value, 'id')) {
        $mids[] = (int) $value->id();
      }
      elseif (is_numeric($value)) {
        $mids[] = (int) $value;
      }
      elseif (is_numeric($key)) {
        $mids[] = (int) $key;
      }
    }
    $mids = array_values(array_unique(array_filter($mids)));
    if (empty($mids)) {
      return [
        'status' => 'warning',
        'response' => [new MessageCommand($this->t('No media selected.'), NULL, ['type' => 'warning'])],
        'updated' => [],
      ];
    }

    $mode = $this->configuration['mode'] ?? 'replace';
    $new_roles = $this->configuration['allowed_roles'] ?? [];
    $gallery = $this->configuration['in_album_gallery'] ?? NULL;

    $updated = [];
    foreach ($album->get('field_media_album_av_media') as $item) {
      $mid = (int) ($item->target_id ?? 0);
      if (!in_array($mid, $mids, TRUE)) {
        continue;
      }
      $current = method_exists($item, 'getAllowedRoles') ? $item->getAllowedRoles() : [];
      if ($mode === 'replace') {
        $final = $new_roles;
      }
      elseif ($mode === 'add') {
        $final = array_values(array_unique(array_merge($current, $new_roles)));
      }
      else {
        $final = array_values(array_diff($current, $new_roles));
      }
      if (method_exists($item, 'setAllowedRoles')) {
        $item->setAllowedRoles($final);
      }
      else {
        $item->set('allowed_roles', $final ? json_encode($final) : NULL);
      }
      if ($gallery !== NULL && $gallery !== '') {
        if (method_exists($item, 'setInAlbumGallery')) {
          $item->setInAlbumGallery((bool) $gallery);
        }
        else {
          $item->set('in_album_gallery', (int) $gallery);
        }
      }
      $updated[] = $mid;
    }

    if (!empty($updated)) {
      $album->save();
    }

    return [
      'status' => 'success',
      'response' => [
        new MessageCommand(
          $this->t('Access rights updated for @count media in album "@title".', [
            '@count' => count($updated),
            '@title' => $album->label(),
          ]),
          NULL,
          ['type' => 'status']
        ),
      ],
      'updated' => $updated,
    ];
  }

  /**
   * {@inheritdoc}
   *
   * Light table execution path: the action is created with the selected
   * items as configuration (see MediaLightTableActionsForm::callbackExecuteAction),
   * each item carrying media_id + nid. The album is taken from the first
   * item; roles/gallery come from the submitted configuration form.
   */
  public function execute($entity = NULL) {
    $items = [];
    if (is_array($this->configuration)) {
      // Direct array of items (callbackExecuteAction passes selected_items).
      if (isset($this->configuration[0]) && is_array($this->configuration[0])) {
        $items = $this->configuration;
      }
      elseif (!empty($this->configuration['selected_items']) && is_array($this->configuration['selected_items'])) {
        $items = $this->configuration['selected_items'];
      }
    }
    // Single-entity fallback (MediaActionService::executeActionOnMedia).
    if (empty($items) && $entity && $entity->getEntityTypeId() === 'media') {
      $items = [['media_id' => $entity->id(), 'nid' => $this->configuration['album_id'] ?? 0]];
    }
    if (empty($items)) {
      return NULL;
    }

    // Album from the first item (all items share the light table group).
    $album_id = 0;
    foreach ($items as $item) {
      if (is_array($item) && !empty($item['nid'])) {
        $album_id = (int) $item['nid'];
        break;
      }
    }
    if (!$album_id) {
      $album_id = (int) ($this->configuration['album_id'] ?? 0);
    }
    if (!$album_id) {
      return NULL;
    }
    $album = $this->entityTypeManager->getStorage('node')->load($album_id);
    if (!$album || $album->bundle() !== 'media_album_av' || !$album->hasField('field_media_album_av_media')) {
      return NULL;
    }

    $mids = [];
    foreach ($items as $item) {
      $mid = is_array($item) ? ($item['media_id'] ?? NULL) : NULL;
      if ($mid === NULL && $entity) {
        $mid = $entity->id();
      }
      if (is_numeric($mid)) {
        $mids[] = (int) $mid;
      }
    }
    $mids = array_values(array_unique(array_filter($mids)));
    if (empty($mids)) {
      return NULL;
    }

    $mode = $this->configuration['mode'] ?? 'replace';
    $new_roles = $this->configuration['allowed_roles'] ?? [];
    if (!is_array($new_roles)) {
      $new_roles = [$new_roles];
    }
    $new_roles = array_values(array_unique(array_filter(array_map('strval', $new_roles), function ($v) {
      return $v !== '' && $v !== '0';
    })));
    $gallery = $this->configuration['in_album_gallery'] ?? NULL;
    if ($gallery === '') {
      $gallery = NULL;
    }

    $updated = [];
    foreach ($album->get('field_media_album_av_media') as $item) {
      $mid = (int) ($item->target_id ?? 0);
      if (!in_array($mid, $mids, TRUE)) {
        continue;
      }
      $current = method_exists($item, 'getAllowedRoles') ? $item->getAllowedRoles() : [];
      if ($mode === 'replace') {
        $final = $new_roles;
      }
      elseif ($mode === 'add') {
        $final = array_values(array_unique(array_merge($current, $new_roles)));
      }
      else {
        $final = array_values(array_diff($current, $new_roles));
      }
      if (method_exists($item, 'setAllowedRoles')) {
        $item->setAllowedRoles($final);
      }
      else {
        $item->set('allowed_roles', $final ? json_encode($final) : NULL);
      }
      if ($gallery !== NULL) {
        if (method_exists($item, 'setInAlbumGallery')) {
          $item->setInAlbumGallery((bool) $gallery);
        }
        else {
          $item->set('in_album_gallery', (int) $gallery);
        }
      }
      $updated[] = $mid;
    }
    if (!empty($updated)) {
      $album->save();
    }
    return $updated;
  }

  /**
   * Detect the album containing the given media.
   *
   * @param int[] $mids
   *   Media IDs.
   *
   * @return int|null
   *   The album node ID, or NULL if not found.
   */
  protected function detectAlbumFromMedia(array $mids): ?int {
    if (empty($mids)) {
      return NULL;
    }
    $mid = (int) reset($mids);
    try {
      $nids = $this->entityTypeManager->getStorage('node')->getQuery()
        ->condition('type', 'media_album_av')
        ->condition('field_media_album_av_media', $mid)
        ->accessCheck(FALSE)
        ->range(0, 1)
        ->execute();
      if (!empty($nids)) {
        return (int) reset($nids);
      }
    }
    catch (\Throwable $e) {
      // Ignore: album selection falls back to manual select.
    }
    return NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function access($object, ?AccountInterface $account = NULL, $return_as_object = FALSE) {
    return $account && $account->hasPermission('administer media') ? TRUE : FALSE;
  }

}
