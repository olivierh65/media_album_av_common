<?php

declare(strict_types=1);

namespace Drupal\media_album_av_common\Plugin\Field\FieldType;

use Drupal\options\Plugin\Field\FieldType\ListStringItem;

/**
 * Bookkeeping status field for deferred media processing.
 *
 * Adding a field of this type to a media bundle is the opt-in marker for
 * background enrichment (video thumbnail, EXIF extraction, pHash): the
 * wrappers in media_album_av_common.module only defer the heavy presave
 * hooks when a field of this exact type exists on the bundle (see
 * MediaProcessingService::findStatusFieldName()). Bundles without it keep
 * the historical synchronous processing. The allowed values are fixed by
 * the type itself so an administrator only has to add the field.
 *
 * @FieldType(
 *   id = "media_album_av_processing_status",
 *   label = @Translation("Media Album AV - Processing status"),
 *   description = @Translation("Bookkeeping status of the deferred media processing (thumbnail, EXIF, hash)."),
 *   category = "selection_list",
 *   weight = -40,
 *   default_widget = "options_select",
 *   default_formatter = "list_default",
 * )
 */
class MediaAlbumProcessingStatusItem extends ListStringItem {

  /**
   * {@inheritdoc}
   */
  public static function defaultStorageSettings() {
    return [
      'allowed_values' => [
        'pending' => 'En attente de traitement',
        'processing' => 'Traitement en cours',
        'ready' => 'Terminé',
        'failed' => 'Échec du traitement',
        'cancelled' => 'Annulé',
      ],
      'allowed_values_function' => '',
    ] + parent::defaultStorageSettings();
  }

}
