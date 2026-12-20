<?php

namespace Drupal\media_album_av_common\Service;

use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileExists;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Queue\QueueFactory;
use Drupal\Core\Queue\QueueWorkerManagerInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\media\MediaInterface;

/**
 * Deferred (background) enrichment of media entities.
 *
 * A bundle opts in simply by carrying a field of type
 * "media_album_av_processing_status" (see MediaAlbumProcessingStatusItem):
 * the field's presence is the marker, discovered here by field type, never
 * by bundle name. Bundles without it are processed synchronously by the
 * historical presave hooks and never reach this service.
 *
 * The heavy work (video thumbnail via ffmpeg, EXIF extraction into fields,
 * optional pHash) is done here, in a queue worker, on a local copy of the
 * source file: one local read whatever the target scheme (private://
 * realpath is free, albumav:// is copied once to temporary://).
 */
class MediaProcessingService {

  use StringTranslationTrait;

  /**
   * Field type id marking a bundle as deferred-processing enabled.
   */
  const FIELD_TYPE = 'media_album_av_processing_status';

  /**
   * Suggested machine name for the status field (preference when several
   * fields of the type exist on one bundle).
   */
  const FIELD_NAME_SUGGESTED = 'field_album_av_processing';

  const STATUS_PENDING = 'pending';
  const STATUS_PROCESSING = 'processing';
  const STATUS_READY = 'ready';
  const STATUS_FAILED = 'failed';
  const STATUS_CANCELLED = 'cancelled';

  /**
   * Queue id shared by the enqueue helper and the worker plugin.
   */
  const QUEUE_ID = 'media_album_av_media_processing';

  protected $entityTypeManager;
  protected $fieldManager;
  protected $fileSystem;
  protected $queueFactory;
  protected $logger;
  protected $mediaSaver;
  protected $moduleHandler;
  protected $queueWorkerManager;

  /**
   * Per-bundle cache of the discovered status field name.
   *
   * @var array<string, string|null>
   */
  protected array $fieldNameByBundle = [];

  public function __construct(EntityTypeManagerInterface $entity_type_manager, EntityFieldManagerInterface $field_manager, FileSystemInterface $file_system, QueueFactory $queue_factory, LoggerChannelFactoryInterface $logger_factory, MediaSaver $media_saver, $module_handler, QueueWorkerManagerInterface $queue_worker_manager) {
    $this->entityTypeManager = $entity_type_manager;
    $this->fieldManager = $field_manager;
    $this->fileSystem = $file_system;
    $this->queueFactory = $queue_factory;
    $this->logger = $logger_factory->get('media_album_av_common');
    $this->mediaSaver = $media_saver;
    $this->moduleHandler = $module_handler;
    $this->queueWorkerManager = $queue_worker_manager;
  }

  /**
   * Discovers the processing-status field name for a bundle, if any.
   *
   * Detection is by field TYPE, so any present or future bundle (e.g. a
   * "media_album_av_video_hq" created by an administrator) is recognised
   * as soon as a field of this type is added to it — no bundle list, no
   * provisioning hook.
   */
  public function findStatusFieldName(string $bundle): ?string {
    if (array_key_exists($bundle, $this->fieldNameByBundle)) {
      return $this->fieldNameByBundle[$bundle];
    }
    $found = NULL;
    try {
      foreach ($this->fieldManager->getFieldDefinitions('media', $bundle) as $name => $definition) {
        if ($definition->getType() === self::FIELD_TYPE) {
          if ($name === self::FIELD_NAME_SUGGESTED) {
            $found = $name;
            break;
          }
          $found ??= $name;
        }
      }
    }
    catch (\Throwable) {
      $found = NULL;
    }
    return $this->fieldNameByBundle[$bundle] = $found;
  }

  /**
   * Whether deferred processing applies to a bundle.
   */
  public function supportsDeferred(string $bundle): bool {
    return $this->findStatusFieldName($bundle) !== NULL;
  }

  /**
   * Current processing status of a media (empty/absent field reads ready).
   */
  public function getStatus(MediaInterface $media): string {
    $field_name = $this->findStatusFieldName($media->bundle());
    if ($field_name === NULL || !$media->hasField($field_name) || $media->get($field_name)->isEmpty()) {
      return self::STATUS_READY;
    }
    $value = (string) $media->get($field_name)->value;
    return $value !== '' ? $value : self::STATUS_READY;
  }

  /**
   * Sets the processing status on a media (no-op without the field).
   */
  public function setStatus(MediaInterface $media, string $status): void {
    $field_name = $this->findStatusFieldName($media->bundle());
    if ($field_name !== NULL && $media->hasField($field_name)) {
      $media->set($field_name, $status);
    }
  }

  /**
   * Saves a media with the source-reading presave hooks suppressed.
   *
   * Bookkeeping saves (status transitions, worker results) must never
   * re-trigger media_thumbnails/exif, which would re-download remote
   * files: this is exactly what MediaSaver::$suppressSourceReadHooks is
   * for.
   */
  public function saveWithSuppressedHooks(MediaInterface $media): void {
    MediaSaver::$suppressSourceReadHooks = TRUE;
    try {
      $media->save();
    }
    finally {
      MediaSaver::$suppressSourceReadHooks = FALSE;
    }
  }

  /**
   * Enqueues a media for background processing.
   *
   * @param array $options
   *   Supported keys: 'attempts' (int, carried across requeues),
   *   'compute_phash' (bool, compute the fingerprint on the local copy).
   */
  public function enqueue(MediaInterface|int $media, array $options = []): bool {
    $mid = $media instanceof MediaInterface ? (int) $media->id() : (int) $media;
    if ($mid <= 0) {
      return FALSE;
    }
    try {
      return (bool) $this->queueFactory->get(self::QUEUE_ID)->createItem([
        'media_id' => $mid,
        'attempts' => (int) ($options['attempts'] ?? 0),
        'compute_phash' => !empty($options['compute_phash']),
      ]);
    }
    catch (\Throwable $e) {
      $this->logger->error('Could not enqueue media @mid for processing: @msg', [
        '@mid' => $mid,
        '@msg' => $e->getMessage(),
      ]);
      return FALSE;
    }
  }

  /**
   * Resets a failed/cancelled media back to pending (manual retry).
   */
  public function resetToPending(int $mid): bool {
    $media = $this->entityTypeManager->getStorage('media')->load($mid);
    if (!$media instanceof MediaInterface) {
      return FALSE;
    }
    $this->setStatus($media, self::STATUS_PENDING);
    try {
      $this->saveWithSuppressedHooks($media);
      return TRUE;
    }
    catch (\Throwable $e) {
      $this->logger->error('Could not reset media @mid to pending: @msg', [
        '@mid' => $mid,
        '@msg' => $e->getMessage(),
      ]);
      return FALSE;
    }
  }

  /**
   * Loads a media without access checks (worker context).
   */
  protected function loadMedia(int $mid): ?MediaInterface {
    $media = $this->entityTypeManager->getStorage('media')->load($mid);
    return $media instanceof MediaInterface ? $media : NULL;
  }

  /**
   * Processes one media in background. Returns the resulting status.
   *
   * Idempotent: a ready media (or one whose thumbnail/EXIF are already in
   * place, e.g. produced synchronously by the import pipeline) is simply
   * marked ready without redoing the heavy work.
   */
  public function processMedia(int $mid, array $options = []): string {
    $media = $this->loadMedia($mid);
    if ($media === NULL) {
      return self::STATUS_CANCELLED;
    }
    $field_name = $this->findStatusFieldName($media->bundle());
    if ($field_name === NULL) {
      return self::STATUS_READY;
    }
    $status = $this->getStatus($media);
    // "ready" is terminal for a plain enrichment pass, but an explicit
    // re-encode request reprocesses the media (video transcode/remux +
    // thumbnail regeneration) even when it was already enriched.
    if ($status === self::STATUS_CANCELLED) {
      return $status;
    }
    if ($status === self::STATUS_READY && empty($options['reencode'])) {
      // Recover queue items left behind by the former synchronous button:
      // the media was wrongly marked ready without consuming its queue
      // entry (and therefore without its requested pHash / video thumbnail).
      $needs_recovery = FALSE;
      if (!empty($options['compute_phash'])
        && $media->hasField('field_media_album_av_phash')
        && $media->get('field_media_album_av_phash')->isEmpty()) {
        $needs_recovery = TRUE;
      }
      elseif ($media->getSource()->getPluginId() === 'video_file'
        && function_exists('media_album_av_common_has_real_thumbnail')
        && !media_album_av_common_has_real_thumbnail($media)) {
        $needs_recovery = TRUE;
      }
      if (!$needs_recovery) {
        return $status;
      }
    }

    $tmp_uri = NULL;
    try {
      $this->setStatus($media, self::STATUS_PROCESSING);
      $this->saveWithSuppressedHooks($media);

      $source_field = $this->mediaSaver->resolveSourceField($media->bundle()) ?? '';
      $file = ($source_field !== '' && $media->hasField($source_field)) ? $media->get($source_field)->entity : NULL;
      if (!$file) {
        throw new \RuntimeException('Source file not found for media ' . $mid);
      }
      $uri = $file->getFileUri();
      $mime = $file->getMimeType() ?? '';

      // One local copy of the source, whatever the scheme.
      [$local_path, $tmp_uri, $local_error] = $this->localCopy($uri, $mid);
      if ($local_path === NULL || !is_file($local_path)) {
        throw new \RuntimeException('Could not obtain a local copy of ' . $uri . ($local_error ? ' (' . $local_error . ')' : ''));
      }

      // Video: faststart remux on the local copy, pushed back in place
      // (same URI/fid), then thumbnail from that same local file. When
      // the local path IS the destination (private/public realpath),
      // the remux/transcode already rewrote it in place: nothing to push
      // back (saveFile would refuse to copy a file onto itself).
      // With the "reencode" option (single-media treatment, e.g. from
      // the Manage screen): probe first, transcode to browser MP4 when
      // not readable, remux when only the moov is misplaced, verify the
      // result is conforming, then mark the media video-checked. This
      // mirrors the per-file steps of the album Videos batch
      // (MediaAlbumAvVideoForm) at single-media granularity.
      if (str_starts_with($mime, 'video/')) {
        $changed = FALSE;
        if (!empty($options['reencode'])) {
          $probe = $this->mediaSaver->probeVideo($local_path);
          if (empty($probe['probe'])) {
            throw new \RuntimeException('Video probe failed for media ' . $mid);
          }
          if (!empty($probe['needs_transcode'])) {
            if (!$this->mediaSaver->transcodeToBrowserMp4($local_path)) {
              $this->mediaSaver->albumLog('warning', 'Video transcode failed for media ' . $mid);
            } else {
              $changed = TRUE;
            }
          }
          elseif (!empty($probe['needs_remux'])) {
            $changed = $this->mediaSaver->applyFaststart($local_path);
          }
          if ($changed) {
            $probe_after = $this->mediaSaver->probeVideo($local_path);
            if (empty($probe_after['probe']) || !empty($probe_after['needs_transcode'])) {
              throw new \RuntimeException('Video still not browser-readable after treatment for media ' . $mid);
            }
          }
        }
        else {
          $changed = $this->mediaSaver->applyFaststart($local_path);
        }
        if ($changed) {
          $dest_real = $this->fileSystem->realpath($uri);
          if ($dest_real === FALSE || $dest_real !== $local_path) {
            $this->mediaSaver->saveFile($local_path, $uri, TRUE);
          }
        }
        $this->mediaSaver->refreshVideoThumbnailFromLocal($mid, $local_path);
        if (!empty($options['reencode'])) {
          $this->mediaSaver->markVideoChecked($mid);
        }
      }

      // EXIF extraction into fields (string/text mappings, empty fields
      // only), collected first so they survive the media reload below.
      $exif_values = $this->extractExifValues($media, $local_path);

      $phash = NULL;
      if (!empty($options['compute_phash'])) {
        $phash = $this->mediaSaver->computePhashForLocalFile($local_path, $media->bundle());
      }

      // Reload: refreshVideoThumbnailFromLocal() saved its own copy.
      $media = $this->loadMedia($mid);
      if ($media === NULL || $this->getStatus($media) === self::STATUS_CANCELLED) {
        return self::STATUS_CANCELLED;
      }
      foreach ($exif_values as $name => $value) {
        if ($media->hasField($name) && $media->get($name)->isEmpty()) {
          $media->set($name, $value);
        }
      }
      if ($phash !== NULL && $media->hasField('field_media_album_av_phash')) {
        $media->set('field_media_album_av_phash', $phash);
      }
      $this->setStatus($media, self::STATUS_READY);
      $this->saveWithSuppressedHooks($media);
      return self::STATUS_READY;
    }
    catch (\Throwable $e) {
      $this->logger->error('Deferred processing failed for media @mid: @msg', [
        '@mid' => $mid,
        '@msg' => $e->getMessage(),
      ]);
      $media = $this->loadMedia($mid);
      if ($media !== NULL && $this->getStatus($media) !== self::STATUS_CANCELLED) {
        $this->setStatus($media, self::STATUS_FAILED);
        try {
          $this->saveWithSuppressedHooks($media);
        }
        catch (\Throwable) {
        }
      }
      return self::STATUS_FAILED;
    }
    finally {
      if ($tmp_uri !== NULL) {
        $this->fileSystem->delete($tmp_uri);
      }
    }
  }

  /**
   * Returns [local path, temporary URI to clean up (or NULL), error detail].
   */
  protected function localCopy(string $uri, int $mid): array {
    $scheme = \Drupal::service('stream_wrapper_manager')->getScheme($uri);
    if (in_array($scheme, ['private', 'public', 'file'], TRUE)) {
      $real = $this->fileSystem->realpath($uri);
      if ($real !== FALSE && is_file($real)) {
        return [$real, NULL, NULL];
      }
    }
    $tmp_dir_uri = 'temporary://media_album_av_processing';
    $tmp_uri = $tmp_dir_uri . '/' . $mid . '-' . basename($uri);

    // albumav:// : téléchargement S3 direct quand le service est disponible.
    // Le cache de métadonnées s3fs peut ignorer un objet pourtant présent
    // dans le bucket, et la copie via le wrapper échoue alors sans détail.
    if ($scheme === 'albumav' && \Drupal::hasService('media_album_s3.presigned_url_generator')) {
      $s3_error = NULL;
      try {
        $this->fileSystem->prepareDirectory($tmp_dir_uri, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS);
        $tmp_dir = $this->fileSystem->realpath($tmp_dir_uri);
        $generator = \Drupal::service('media_album_s3.presigned_url_generator');
        if ($tmp_dir !== FALSE && method_exists($generator, 'downloadToFile')) {
          $dest = $tmp_dir . '/' . $mid . '-' . basename($uri);
          if ($generator->downloadToFile($uri, $dest) && is_file($dest)) {
            return [$dest, $tmp_uri, NULL];
          }
          $s3_error = 'direct S3 download failed';
        }
      }
      catch (\Throwable $e) {
        $s3_error = $e->getMessage();
      }
      // Fall through to the stream-wrapper copy as a last resort.
      try {
        $copied = $this->fileSystem->copy($uri, $tmp_uri, FileExists::Replace);
        if ($copied) {
          $real = $this->fileSystem->realpath($copied);
          if ($real !== FALSE && is_file($real)) {
            return [$real, $copied, NULL];
          }
        }
      }
      catch (\Throwable $e) {
        $s3_error = trim((string) $s3_error . ' / ' . $e->getMessage(), ' /');
      }
      return [NULL, NULL, $s3_error ?: 'copy failed'];
    }

    try {
      $copied = $this->fileSystem->copy($uri, $tmp_uri, FileExists::Replace);
    }
    catch (\Throwable $e) {
      return [NULL, NULL, $e->getMessage()];
    }
    if (!$copied) {
      return [NULL, NULL, 'copy failed'];
    }
    $real = $this->fileSystem->realpath($copied);
    return [$real !== FALSE ? $real : NULL, $copied, $real !== FALSE ? NULL : 'realpath failed'];
  }

  /**
   * Extracts EXIF metadata from a local file into field values.
   *
   * Mirrors the string/text branch of the contrib exif presave mapping
   * (ExifHooks::entityPresave): configured field_map of the media type,
   * only fields that are still empty. Entity-reference mappings are left
   * to the synchronous path (bundles carrying this status field have none
   * configured; the check is logged at debug level when skipped).
   *
   * @return array<string, string>
   *   Field name => value.
   */
  protected function extractExifValues(MediaInterface $media, string $local_path): array {
    if (!$this->moduleHandler->moduleExists('exif') || !class_exists('Drupal\exif\ExifContent')) {
      return [];
    }
    $media_type = $this->entityTypeManager->getStorage('media_type')->load($media->bundle());
    if (!$media_type) {
      return [];
    }
    $field_map = $media_type->getThirdPartySettings('exif')['field_map'] ?? [];
    if (empty($field_map)) {
      return [];
    }
    try {
      $metadata = (new \Drupal\exif\ExifContent())->getDataFromFileUri($local_path);
    }
    catch (\Throwable $e) {
      $this->logger->warning('EXIF read failed for media @mid: @msg', [
        '@mid' => $media->id(),
        '@msg' => $e->getMessage(),
      ]);
      return [];
    }
    if (!is_array($metadata)) {
      return [];
    }
    $values = [];
    $mapping_fields = [];
    if (class_exists('Drupal\exif\ExifHelper')) {
      try {
        $mapping_fields = \Drupal\exif\ExifHelper::fieldsForMapping($media->bundle());
      }
      catch (\Throwable) {
        $mapping_fields = [];
      }
    }
    foreach ($field_map as $field_name => $meta_name) {
      if (empty($meta_name) || !isset($mapping_fields[$field_name]) || !$media->hasField($field_name) || !$media->get($field_name)->isEmpty()) {
        continue;
      }
      $field = $mapping_fields[$field_name];
      [$group, $tag] = array_pad(explode(':', (string) $meta_name, 2), 2, '');
      $value = $metadata[$group][$tag] ?? NULL;
      if ($value === NULL || $value === '') {
        continue;
      }
      if (in_array($field->getType(), ['string', 'string_long', 'text', 'text_long', 'text_with_summary'], TRUE)) {
        $values[$field_name] = is_array($value) ? implode(' ', $value) : (string) $value;
      }
      else {
        $this->logger->debug('Skipping EXIF mapping @field of type @type for media @mid in deferred processing', [
          '@field' => $field_name,
          '@type' => $field->getType(),
          '@mid' => $media->id(),
        ]);
      }
    }
    return $values;
  }

  /**
   * Counts medias per processing status, across supported bundles.
   *
   * Used by operator surfaces (media_drop Manage page). Medias without
   * the field are not counted.
   *
   * @return array<string, int>
   */
  public function countByStatus(): array {
    $counts = [
      self::STATUS_PENDING => 0,
      self::STATUS_PROCESSING => 0,
      self::STATUS_READY => 0,
      self::STATUS_FAILED => 0,
      self::STATUS_CANCELLED => 0,
    ];
    foreach ($this->supportedBundles() as $bundle) {
      $field_name = $this->findStatusFieldName($bundle);
      $storage = $this->entityTypeManager->getStorage('media');
      foreach ([self::STATUS_PENDING, self::STATUS_PROCESSING, self::STATUS_FAILED, self::STATUS_CANCELLED] as $status) {
        $counts[$status] += (int) $storage->getQuery()
          ->accessCheck(FALSE)
          ->condition('bundle', $bundle)
          ->condition($field_name, $status)
          ->count()
          ->execute();
      }
      // "ready" also covers medias created before the field existed
      // (no field row): total minus the explicit non-ready statuses.
      $total = (int) $storage->getQuery()
        ->accessCheck(FALSE)
        ->condition('bundle', $bundle)
        ->count()
        ->execute();
      $counts[self::STATUS_READY] += max(0, $total - $counts[self::STATUS_PENDING] - $counts[self::STATUS_PROCESSING] - $counts[self::STATUS_FAILED] - $counts[self::STATUS_CANCELLED]);
    }
    return $counts;
  }

  /**
   * (Re)enqueues medias still pending or failed, up to a limit.
   *
   * Failed medias are reset to pending first. Returns the number of
   * items enqueued. This backs the manual "run processing" button: cron
   * remains the normal path, this is the operator fallback.
   */
  public function enqueuePendingAndFailed(int $limit = 50): int {
    $enqueued = 0;
    foreach ($this->findPendingOrFailedMids($limit) as $mid) {
      $media = $this->loadMedia($mid);
      if ($media === NULL) {
        continue;
      }
      if ($this->getStatus($media) === self::STATUS_FAILED) {
        $this->setStatus($media, self::STATUS_PENDING);
        try {
          $this->saveWithSuppressedHooks($media);
        }
        catch (\Throwable) {
          continue;
        }
      }
      if ($this->enqueue($media)) {
        $enqueued++;
      }
    }
    return $enqueued;
  }

  /**
   * Number of items waiting in the deferred-processing queue.
   */
  public function getQueueCount(): int {
    try {
      return (int) $this->queueFactory->get(self::QUEUE_ID)->numberOfItems();
    }
    catch (\Throwable) {
      return 0;
    }
  }

  /**
   * Drains the deferred-processing queue through its queue worker.
   *
   * Equivalent to `drush queue:run media_album_av_media_processing`,
   * bounded for a web request: items are claimed, handed to the regular
   * MediaProcessingWorker (status transitions, pHash option, thumbnail,
   * EXIF) and deleted only after successful processing. Failed claims are
   * released so the next run/cron retries them.
   *
   * @return array{processed: int, failed: int, remaining: int}
   */
  public function runQueue(int $time_budget = 25, int $max_items = 50): array {
    $queue = $this->queueFactory->get(self::QUEUE_ID);
    $worker = $this->queueWorkerManager->createInstance(self::QUEUE_ID);
    $deadline = time() + max(1, $time_budget);
    $processed = 0;
    $failed = 0;
    while ($processed + $failed < $max_items && time() < $deadline) {
      $item = $queue->claimItem(60);
      if (!$item) {
        break;
      }
      try {
        $worker->processItem($item->data);
        $queue->deleteItem($item);
        $processed++;
      }
      catch (\Throwable $e) {
        $queue->releaseItem($item);
        $failed++;
        $this->logger->error('Queue item @item for media @mid failed: @msg', [
          '@item' => $item->item_id ?? '?',
          '@mid' => is_array($item->data) ? ($item->data['media_id'] ?? '?') : '?',
          '@msg' => $e->getMessage(),
        ]);
      }
    }
    return [
      'processed' => $processed,
      'failed' => $failed,
      'remaining' => $this->getQueueCount(),
    ];
  }

  /**
   * Manual "launch treatment" action behind the Manage header button.
   *
   * enqueues pending/failed medias when the queue is empty (failed medias
   * have no queue item left after MAX_ATTEMPTS), then runs the real queue
   * worker exactly like drush queue:run.
   */
  public function runManualProcessing(int $time_budget = 25, int $max_items = 50): array {
    if ($this->getQueueCount() === 0) {
      $this->enqueuePendingAndFailed(50);
    }
    return $this->runQueue($time_budget, $max_items);
  }

  /**
   * Processes pending/failed medias synchronously, bounded.
   *
   * This is the "launch treatment" action behind the Manage buttons: it
   * actually runs processMedia() on each waiting media (thumbnail, EXIF,
   * faststart) within a time/item budget suitable for a web request,
   * instead of merely enqueueing them for a later cron pass. Anything
   * left over stays pending/failed for the next click or the cron worker.
   *
   * @return array{processed: int, failed: int, remaining: int}
   */
  public function processPendingAndFailed(int $time_budget = 25, int $max_items = 10, array $options = []): array {
    $processed = 0;
    $failed = 0;
    $deadline = time() + max(1, $time_budget);
    foreach ($this->findPendingOrFailedMids($max_items) as $mid) {
      if (time() >= $deadline) {
        break;
      }
      $status = $this->processMedia($mid, $options);
      if ($status === self::STATUS_READY) {
        $processed++;
      }
      elseif ($status === self::STATUS_FAILED) {
        $failed++;
      }
    }
    $counts = $this->countByStatus();
    return [
      'processed' => $processed,
      'failed' => $failed,
      'remaining' => (int) ($counts[self::STATUS_PENDING] ?? 0) + (int) ($counts[self::STATUS_FAILED] ?? 0),
    ];
  }

  /**
   * Media IDs currently pending or failed, across supported bundles.
   *
   * @return int[]
   */
  protected function findPendingOrFailedMids(int $limit): array {
    $mids = [];
    foreach ($this->supportedBundles() as $bundle) {
      if (count($mids) >= $limit) {
        break;
      }
      $field_name = $this->findStatusFieldName($bundle);
      $found = $this->entityTypeManager->getStorage('media')->getQuery()
        ->accessCheck(FALSE)
        ->condition('bundle', $bundle)
        ->condition($field_name, [self::STATUS_PENDING, self::STATUS_FAILED], 'IN')
        ->range(0, $limit - count($mids))
        ->execute();
      foreach ($found as $mid) {
        $mids[] = (int) $mid;
      }
    }
    return $mids;
  }

  /**
   * Bundles carrying the processing-status field.
   *
   * @return string[]
   */
  protected function supportedBundles(): array {
    $bundles = [];
    foreach ($this->entityTypeManager->getStorage('media_type')->loadMultiple() as $bundle => $type) {
      if ($this->findStatusFieldName($bundle) !== NULL) {
        $bundles[] = $bundle;
      }
    }
    return $bundles;
  }

}
