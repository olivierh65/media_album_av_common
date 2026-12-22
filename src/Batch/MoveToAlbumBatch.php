<?php

namespace Drupal\media_album_av_common\Batch;

use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Batch operations for the "Move to Album" action.
 *
 * A synchronous move of a few hundred media exceeds the gateway timeout:
 * the batch splits the selection in small chunks, lets Drupal stop between
 * chunks when the request time limit approaches, and always ends with a
 * report (success or errors) before redirecting back to the media list.
 */
class MoveToAlbumBatch {

  /**
   * Number of media moved per batch iteration.
   *
   * Small enough that one iteration (including S3 file moves) stays well
   * below the PHP and gateway timeouts.
   */
  const CHUNK_SIZE = 10;

  /**
   * Batch operation: move a slice of the selection to the album.
   *
   * @param int[] $media_ids
   *   Media IDs to process.
   * @param array $action_config
   *   Configuration of the MoveMediaToAlbumAction plugin.
   * @param array<int, int> $source_map
   *   Source album ID per media ID (from the prepared selection).
   * @param array $context
   *   The batch context.
   */
  public static function process(array $media_ids, array $action_config, array $source_map, array &$context): void {
    if (!isset($context['sandbox']['progress'])) {
      $context['sandbox']['progress'] = 0;
      $context['sandbox']['max'] = count($media_ids);
      $context['results']['moved_ids'] = $context['results']['moved_ids'] ?? [];
      $context['results']['counts'] = $context['results']['counts'] ?? [
        'done' => 0,
        'skipped' => 0,
        'errors' => 0,
      ];
    }

    $chunk = array_slice($media_ids, $context['sandbox']['progress'], self::CHUNK_SIZE);
    if ($chunk) {
      $entities = \Drupal::entityTypeManager()
        ->getStorage('media')
        ->loadMultiple($chunk);

      $selected_items = [];
      foreach ($chunk as $media_id) {
        $item = ['media_id' => (int) $media_id];
        if (isset($source_map[$media_id])) {
          $item['nid'] = (int) $source_map[$media_id];
        }
        $selected_items[] = $item;
      }

      try {
        $action = \Drupal::service('plugin.manager.action')
          ->createInstance('media_drop_move_to_album', $action_config);
        $result = $action->executeMultiple([
          'album_id' => $action_config['album_id'] ?? NULL,
          'entities' => array_values($entities),
          'selected_items' => $selected_items,
        ]);
        $context['results']['moved_ids'] = array_merge(
          $context['results']['moved_ids'],
          $result['moved_ids'] ?? []
        );
        foreach (['done', 'skipped', 'errors'] as $key) {
          $context['results']['counts'][$key] += (int) ($result['counts'][$key] ?? 0);
        }
      }
      catch (\Throwable $e) {
        $context['results']['counts']['errors'] += count($chunk);
        \Drupal::logger('media_album_av_common')->error(
          'Move to album failed for a batch of @count media: @message',
          [
            '@count' => count($chunk),
            '@message' => $e->getMessage(),
          ]
        );
      }

      $context['sandbox']['progress'] += count($chunk);
    }

    // Shown under the progress bar: the operation-level @current/@total
    // cannot express media counts, the sandbox can.
    $context['message'] = new TranslatableMarkup(
      'Processed @current out of @total media.',
      [
        '@current' => $context['sandbox']['progress'],
        '@total' => $context['sandbox']['max'],
      ]
    );

    $context['finished'] = $context['sandbox']['max'] > 0
      ? $context['sandbox']['progress'] / $context['sandbox']['max']
      : 1;
  }

  /**
   * Batch finished callback: always reports the outcome.
   *
   * @param bool $success
   *   Whether the batch completed without a fatal error.
   * @param array $results
   *   Accumulated batch results.
   * @param array $operations
   *   Remaining operations.
   * @param string|null $elapsed
   *   Formatted elapsed time.
   */
  public static function finished(bool $success, array $results, array $operations, ?string $elapsed): void {
    $counts = $results['counts'] ?? [];
    $done = (int) ($counts['done'] ?? 0);
    $skipped = (int) ($counts['skipped'] ?? 0);
    $errors = (int) ($counts['errors'] ?? 0);

    if ($success && $errors === 0) {
      \Drupal::messenger()->addStatus(new TranslatableMarkup(
        'Move to album finished: @done media moved, @skipped skipped.',
        ['@done' => $done, '@skipped' => $skipped]
      ));
      return;
    }

    \Drupal::messenger()->addError(new TranslatableMarkup(
      'Move to album ended with errors: @done moved, @skipped skipped, @errors failed. Check the logs for details.',
      ['@done' => $done, '@skipped' => $skipped, '@errors' => $errors]
    ));
  }

}
