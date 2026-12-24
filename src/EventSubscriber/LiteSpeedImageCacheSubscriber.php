<?php

namespace Drupal\media_album_av_common\EventSubscriber;

use Drupal\Core\Config\ConfigFactoryInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Adds LiteSpeed cache headers to image responses.
 *
 * Album images are served by several routes (file proxy, image style proxy,
 * private file downloads): doing it on the response covers all of them.
 */
class LiteSpeedImageCacheSubscriber implements EventSubscriberInterface {

  /**
   * Constructs a LiteSpeedImageCacheSubscriber object.
   */
  public function __construct(
    protected ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    // Late priority: the final Content-Type must already be set.
    return [KernelEvents::RESPONSE => ['onResponse', -100]];
  }

  /**
   * Caches served images per user on LiteSpeed.
   *
   * @param \Symfony\Component\HttpKernel\Event\ResponseEvent $event
   *   The response event.
   */
  public function onResponse(ResponseEvent $event): void {
    $enabled = $this->configFactory->get('media_album_av.settings')->get('lscache_enabled') ?? TRUE;
    if (!$enabled) {
      return;
    }

    $response = $event->getResponse();
    $content_type = (string) $response->headers->get('Content-Type', '');
    if (!str_starts_with($content_type, 'image/')) {
      return;
    }

    $max_age = 3600;
    $cache_control = (string) $response->headers->get('Cache-Control');
    // LiteSpeed never stores a no-cache response, even when
    // X-LiteSpeed-Cache-Control asks for it. Private image downloads are
    // served with max-age=0 by the file/image controllers: relax only those,
    // keep any deliberate longer cache.
    if ($cache_control === '' || str_contains($cache_control, 'no-cache') || str_contains($cache_control, 'max-age=0')) {
      $response->headers->set('Cache-Control', 'private, max-age=' . $max_age . ', must-revalidate');
      $response->headers->set('Expires', gmdate('D, d M Y H:i:s', time() + $max_age) . ' GMT');
    }

    $response->headers->set('X-LiteSpeed-Cache-Control', 'private, max-age=' . $max_age);
    // Required so LiteSpeed keeps one cache entry per session instead of
    // sharing a private response between users.
    $response->setVary('Cookie', FALSE);
  }

}
