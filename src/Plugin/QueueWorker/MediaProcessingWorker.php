<?php

namespace Drupal\media_album_av_common\Plugin\QueueWorker;

use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Queue\QueueWorkerBase;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\media_album_av_common\Service\MediaProcessingService;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Queue worker for deferred media enrichment (thumbnail, EXIF, pHash).
 *
 * @QueueWorker(
 *   id = "media_album_av_media_processing",
 *   title = @Translation("Media Album AV - Deferred media processing"),
 *   cron = {"time" = 240}
 * )
 */
class MediaProcessingWorker extends QueueWorkerBase implements ContainerFactoryPluginInterface {

  const MAX_ATTEMPTS = 3;

  protected $processingService;
  protected $logger;
  protected $stringTranslation;

  public function __construct(array $configuration, $plugin_id, $plugin_definition, MediaProcessingService $processing_service, LoggerInterface $logger, TranslationInterface $string_translation) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
    $this->processingService = $processing_service;
    $this->logger = $logger;
    $this->stringTranslation = $string_translation;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('media_album_av_common.media_processing'),
      $container->get('logger.factory')->get('media_album_av_common'),
      $container->get('string_translation'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function processItem($data) {
    $mid = (int) ($data['media_id'] ?? 0);
    $attempts = (int) ($data['attempts'] ?? 0);
    if ($mid <= 0) {
      return;
    }
    $status = $this->processingService->processMedia($mid, $data);
    if ($status === MediaProcessingService::STATUS_FAILED && $attempts + 1 < self::MAX_ATTEMPTS) {
      // Transient failure: reset to pending and requeue with the next
      // attempt carried in the payload. After MAX_ATTEMPTS the media is
      // left in 'failed' for the operator surfaces (Manage badge/button).
      if ($this->processingService->resetToPending($mid)) {
        $this->processingService->enqueue($mid, ['attempts' => $attempts + 1] + $data);
      }
    }
  }

}
