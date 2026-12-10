<?php

namespace Drupal\media_album_av_common\Plugin\Action;

use Drupal\media_album_av_common\Service\DirectoryService;
use Drupal\Core\Entity\EntityTypeManagerInterface;

/**
 * Adds media entities to an album node WITHOUT moving the media files.
 *
 * Same behaviour as MoveMediaToAlbumAction with the move flag off:
 * medias are referenced by the target album (field values applied)
 * without physical relocation or directory change. Sharing Move's
 * implementation keeps the two actions from diverging; activation is
 * controlled in ActionConfigForm, where this action is currently
 * intercepted as "not yet available".
 *
 * @Action(
 *   id = "media_drop_add_to_album",
 *   label = @Translation("Add to Album"),
 *   type = "media",
 *   category = @Translation("Media Drop"),
 *   confirm = TRUE,
 *   configurable = TRUE,
 *   prepare_js_function = "prepareActionData",
 * )
 */
class AddToAlbumAction extends MoveMediaToAlbumAction {

  /**
   * {@inheritdoc}
   */
  public function __construct(array $configuration, $plugin_id, $plugin_definition, EntityTypeManagerInterface $entity_type_manager, DirectoryService $taxonomy_service) {
    parent::__construct($configuration, $plugin_id, $plugin_definition, $entity_type_manager, $taxonomy_service);

    $this->move = FALSE;
  }

}
