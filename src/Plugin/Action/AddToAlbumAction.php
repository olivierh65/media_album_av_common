<?php

namespace Drupal\media_album_av_common\Plugin\Action;

use Drupal\media_album_av_common\Service\DirectoryService;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormStateInterface;

/**
 * Adds media entities to an album node WITHOUT moving the media files.
 *
 * This action only adds media references to the album node, without changing
 * the physical location or directory of the media files.
 *
 * @Action(
 *   id = "media_drop_add_to_album",
 *   label = @Translation("Add to Album"),
 *   type = "media",
 *   category = @Translation("Media Drop"),
 *   confirm = TRUE
 * )
 */
class AddToAlbumAction extends BaseAlbumAction {

  /**
   * {@inheritdoc}
   */
  public function __construct(array $configuration, $plugin_id, $plugin_definition, EntityTypeManagerInterface $entity_type_manager, DirectoryService $taxonomy_service) {
    parent::__construct($configuration, $plugin_id, $plugin_definition, $entity_type_manager, $taxonomy_service);

    $this->move = FALSE;
  }

  /**
   *
   */
  public function buildConfigurationForm(array $form, FormStateInterface $form_state) {
    // This method is meant to be overridden by child classes.
    return $form;
  }

  /**
   *
   */
  public function executeMultiple(array $entities) {
    // Récupérer le service de stockage temporaire privé.
    $tempstore_factory = \Drupal::service('tempstore.private');

    // Créer ou récupérer une collection "media_drop".
    $tempstore = $tempstore_factory->get('media_drop');

    $order = $tempstore->get('ordered_media_ids');

    // Check if entities have been ordered.
    if ($order) {
      $insert_order = [];
      foreach ($entities as $entity) {
        $key = array_search($entity->id(), $order);
        if ($key !== FALSE) {
          $insert_order[$key] = $entity;
          \Drupal::logger('media_drop')->notice('Processing media @mid at order position @pos', [
            '@mid' => $entity->id(),
            '@pos' => $key,
          ]);
        }
        else {
          \Drupal::logger('media_drop')->notice('Processing media @mid with no specific order', [
            '@mid' => $entity->id(),
          ]);
        }
      }

      foreach ($insert_order as $entity) {
        $this->execute($entity);
      }
    }
    else {
      // No specific order - process as is.
      foreach ($entities as $entity) {
        $this->execute($entity);
      }
    }
  }

  /**
   * {@inheritdoc}
   */
  public function execute($entity = NULL) {
    if (!$entity) {
      return;
    }

    if ($entity->getEntityTypeId() !== 'media') {
      return;
    }

    if (!$this->albumNode) {
      $this->albumNode = $this->entityTypeManager
        ->getStorage('node')
        ->load($this->configuration['album_id']);
    }

    if (!$this->albumNode) {
      \Drupal::messenger()->addError(
        $this->t('album node not found.')
      );
      return;
    }

    // Check if media is already in the album - skip if it is.
    $existing_media = $this->getMediaIdsInAlbum($this->albumNode);
    $media_id = $entity->id();
    if (isset($existing_media[$media_id])) {
      \Drupal::logger('media_drop')->info('Skipping media @mid - already in album', [
        '@mid' => $media_id,
      ]);
      return;
    }

    $media_field_found = $this->addMediaToAlbumField($entity);

    // Apply field values to media entity.
    if (!empty($this->configuration['album_field_values'])) {
      $this->applyFieldValuesToMedia($entity);
    }

    $entity->save();

    if ($media_field_found) {
      $this->albumNode->save();
    }
  }

}
