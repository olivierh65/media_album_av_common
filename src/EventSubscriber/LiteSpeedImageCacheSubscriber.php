<?php

namespace Drupal\media_album_av_common\EventSubscriber;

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
    $response = $event->getResponse();
    $content_type = (string) $response->headers->get('Content-Type', '');
    if (!str_starts_with($content_type, 'image/')) {
      return;
    }
    $response->headers->set('X-LiteSpeed-Cache-Control', 'private, max-age=3600');
    // Required so LiteSpeed keeps one cache entry per session instead of
    // sharing a private response between users.
    $response->setVary('Cookie', FALSE);
  }

}
