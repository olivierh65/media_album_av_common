<?php

namespace Drupal\media_album_av_common\EventSubscriber;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Session\SessionConfigurationInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Adds LiteSpeed private-cache headers to media responses.
 *
 * Album medias are served by several routes (image style downloads,
 * private file downloads, S3-backed albumav:// stream wrapper): doing it
 * on the response covers all of them.
 *
 * The emitted headers make LSWS hold one private cache entry per user:
 *
 * - X-LiteSpeed-Cache-Control: private,max-age=N stores the response in
 *   the per-user private cache. Requires CacheLookup private on in the
 *   server configuration; the module only brings the responses under
 *   that contract.
 * - X-LiteSpeed-Vary: cookie=<session> keys each entry on the session
 *   cookie value, so two users hitting the same URL never share an
 *   entry. Response-header varies are self-sufficient on LiteSpeed (no
 *   rewrite rule needed). Gallery URLs already carry a per-user signed
 *   token (s_t, see \Drupal\media_album_av\Service\SecureTokenService),
 *   but the vary keeps the guarantee for URLs issued without one.
 *
 * LSWS never stores a response whose HTTP Cache-Control carries no-cache,
 * even when X-LiteSpeed-Cache-Control says otherwise: the no-cache /
 * max-age=0 emitted by the file download hooks is therefore relaxed to
 * private, max-age=<ttl>, must-revalidate. A deliberate longer lifetime
 * is preserved.
 *
 * Only complete (status 200) responses are cached: a partial-content
 * (206) answer to a range request must never become the stored entry for
 * a URL, and error responses have nothing worth caching.
 */
class LiteSpeedMediaCacheSubscriber implements EventSubscriberInterface {

  /**
   * Private cache TTL in seconds, for LSWS and the HTTP layer alike.
   */
  private const CACHE_TTL = 3600;

  /**
   * Constructs a LiteSpeedMediaCacheSubscriber object.
   */
  public function __construct(
    protected ConfigFactoryInterface $configFactory,
    protected SessionConfigurationInterface $sessionConfiguration,
    protected RequestStack $requestStack,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    // Late priority: the final Content-Type must already be set.
    return [KernelEvents::RESPONSE => ['onResponse', -100]];
  }

  /**
   * Caches served medias per user on LiteSpeed.
   *
   * @param \Symfony\Component\HttpKernel\Event\ResponseEvent $event
   *   The response event.
   */
  public function onResponse(ResponseEvent $event): void {
    if (!$event->isMainRequest()) {
      return;
    }

    $enabled = $this->configFactory->get('media_album_av.settings')->get('lscache_enabled') ?? TRUE;
    if (!$enabled) {
      return;
    }

    $response = $event->getResponse();
    if ($response->getStatusCode() !== 200) {
      // Range requests (206) and errors are never stored: see class
      // docblock.
      return;
    }

    $content_type = (string) $response->headers->get('Content-Type', '');
    if (!preg_match('#^(image|video|audio)/#', $content_type)) {
      return;
    }

    $cache_control = (string) $response->headers->get('Cache-Control');
    // LiteSpeed never stores a no-cache response, even when
    // X-LiteSpeed-Cache-Control asks for it. Private downloads are served
    // with max-age=0 by the file/image controllers: relax only those,
    // keep any deliberate longer cache.
    if ($cache_control === '' || str_contains($cache_control, 'no-cache') || str_contains($cache_control, 'max-age=0')) {
      $response->headers->set('Cache-Control', 'private, max-age=' . self::CACHE_TTL . ', must-revalidate');
      $response->headers->set('Expires', gmdate('D, d M Y H:i:s', time() + self::CACHE_TTL) . ' GMT');
    }

    $response->headers->set('X-LiteSpeed-Cache-Control', 'private,max-age=' . self::CACHE_TTL);
    // HTTP-level vary, for any shared cache sitting in front of LSWS.
    $response->setVary('Cookie', FALSE);

    $session_cookie = $this->sessionCookieName();
    if ($session_cookie !== '') {
      // One LSWS private entry per session value. Response-header cookie
      // varies are self-sufficient: no Cache-Vary rewrite rule required.
      $response->headers->set('X-LiteSpeed-Vary', 'cookie=' . $session_cookie);
    }
  }

  /**
   * Returns the site's session cookie name, or an empty string.
   *
   * Reads Drupal core's session configuration service, the canonical
   * source for the cookie name in use on this install. Returns an empty
   * string in deep CLI contexts, in which case no X-LiteSpeed-Vary is
   * emitted and the other headers behave as before.
   */
  protected function sessionCookieName(): string {
    $request = $this->requestStack->getCurrentRequest() ?? new Request();
    return (string) ($this->sessionConfiguration->getOptions($request)['name'] ?? '');
  }

}
