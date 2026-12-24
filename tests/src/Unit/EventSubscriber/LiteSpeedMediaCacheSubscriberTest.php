<?php

declare(strict_types=1);

namespace Drupal\Tests\media_album_av_common\Unit\EventSubscriber;

use Drupal\Core\Session\SessionConfigurationInterface;
use Drupal\media_album_av_common\EventSubscriber\LiteSpeedMediaCacheSubscriber;
use Drupal\Tests\UnitTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Tests the LiteSpeed media cache response subscriber.
 *
 * @group media_album_av_common
 * @coversDefaultClass \Drupal\media_album_av_common\EventSubscriber\LiteSpeedMediaCacheSubscriber
 */
class LiteSpeedMediaCacheSubscriberTest extends UnitTestCase {

  /**
   * Builds the subscriber with the given settings and session cookie.
   *
   * @param array $settings
   *   The media_album_av.settings values.
   * @param string $session_cookie
   *   The session cookie name the session configuration reports.
   */
  protected function buildSubscriber(array $settings = [], string $session_cookie = 'SSESStest'): LiteSpeedMediaCacheSubscriber {
    $session_configuration = $this->createMock(SessionConfigurationInterface::class);
    $session_configuration->method('getOptions')
      ->willReturn($session_cookie === '' ? [] : ['name' => $session_cookie]);

    $request_stack = new RequestStack();
    $request_stack->push(new Request());

    return new LiteSpeedMediaCacheSubscriber(
      $this->getConfigFactoryStub([
        'media_album_av.settings' => $settings,
      ]),
      $session_configuration,
      $request_stack
    );
  }

  /**
   * Dispatches a response through the subscriber.
   */
  protected function dispatchResponse(LiteSpeedMediaCacheSubscriber $subscriber, Response $response, int $request_type = HttpKernelInterface::MAIN_REQUEST): Response {
    $event = new ResponseEvent(
      $this->createMock(HttpKernelInterface::class),
      new Request(),
      $request_type,
      $response
    );
    $subscriber->onResponse($event);
    return $response;
  }

  /**
   * An enabled media response gets private LiteSpeed headers and varies.
   *
   * @covers ::onResponse
   */
  public function testImageResponseGetsLiteSpeedHeadersWhenEnabled(): void {
    $response = new Response('', 200, [
      'Content-Type' => 'image/jpeg',
      'Cache-Control' => 'private, max-age=0, must-revalidate',
    ]);

    $this->dispatchResponse($this->buildSubscriber(['lscache_enabled' => TRUE]), $response);

    $this->assertSame('private,max-age=3600', $response->headers->get('X-LiteSpeed-Cache-Control'));
    $this->assertSame('cookie=SSESStest', $response->headers->get('X-LiteSpeed-Vary'));
    $cache_control = (string) $response->headers->get('Cache-Control');
    $this->assertStringContainsString('private', $cache_control);
    $this->assertStringContainsString('max-age=3600', $cache_control);
    $this->assertStringContainsString('must-revalidate', $cache_control);
    $this->assertStringContainsString('Cookie', (string) $response->headers->get('Vary'));
  }

  /**
   * Video responses are cached like images.
   *
   * @covers ::onResponse
   */
  public function testVideoResponseGetsLiteSpeedHeaders(): void {
    $response = new Response('', 200, [
      'Content-Type' => 'video/mp4',
      'Cache-Control' => 'private, max-age=0, must-revalidate',
    ]);

    $this->dispatchResponse($this->buildSubscriber(['lscache_enabled' => TRUE]), $response);

    $this->assertSame('private,max-age=3600', $response->headers->get('X-LiteSpeed-Cache-Control'));
    $this->assertSame('cookie=SSESStest', $response->headers->get('X-LiteSpeed-Vary'));
    $this->assertStringContainsString('max-age=3600', (string) $response->headers->get('Cache-Control'));
  }

  /**
   * Audio responses are cached like images.
   *
   * @covers ::onResponse
   */
  public function testAudioResponseGetsLiteSpeedHeaders(): void {
    $response = new Response('', 200, [
      'Content-Type' => 'audio/mpeg',
      'Cache-Control' => 'no-cache, private',
    ]);

    $this->dispatchResponse($this->buildSubscriber(['lscache_enabled' => TRUE]), $response);

    $this->assertSame('private,max-age=3600', $response->headers->get('X-LiteSpeed-Cache-Control'));
    $this->assertStringContainsString('max-age=3600', (string) $response->headers->get('Cache-Control'));
  }

  /**
   * A range request (partial content) is never stored as a cache entry.
   *
   * @covers ::onResponse
   */
  public function testPartialContentResponseIsIgnored(): void {
    $response = new Response('', 206, [
      'Content-Type' => 'video/mp4',
      'Cache-Control' => 'private, max-age=0, must-revalidate',
      'Content-Range' => 'bytes 0-1/141473',
    ]);

    $this->dispatchResponse($this->buildSubscriber(['lscache_enabled' => TRUE]), $response);

    $this->assertFalse($response->headers->has('X-LiteSpeed-Cache-Control'));
    $this->assertFalse($response->headers->has('X-LiteSpeed-Vary'));
    // Symfony's ResponseHeaderBag reorders Cache-Control directives.
    $this->assertSame('max-age=0, must-revalidate, private', $response->headers->get('Cache-Control'));
  }

  /**
   * Sub-requests never receive the headers.
   *
   * @covers ::onResponse
   */
  public function testSubRequestIsIgnored(): void {
    $response = new Response('', 200, ['Content-Type' => 'image/png']);

    $this->dispatchResponse($this->buildSubscriber(['lscache_enabled' => TRUE]), $response, HttpKernelInterface::SUB_REQUEST);

    $this->assertFalse($response->headers->has('X-LiteSpeed-Cache-Control'));
  }

  /**
   * A missing session cookie name omits only the LiteSpeed vary.
   *
   * @covers ::onResponse
   */
  public function testMissingSessionCookieNameOmitsVaryOnly(): void {
    $response = new Response('', 200, ['Content-Type' => 'image/png']);

    $this->dispatchResponse($this->buildSubscriber(['lscache_enabled' => TRUE], ''), $response);

    $this->assertSame('private,max-age=3600', $response->headers->get('X-LiteSpeed-Cache-Control'));
    $this->assertFalse($response->headers->has('X-LiteSpeed-Vary'));
  }

  /**
   * Missing setting keeps the historical enabled behavior.
   *
   * @covers ::onResponse
   */
  public function testMissingSettingDefaultsToEnabled(): void {
    $response = new Response('', 200, ['Content-Type' => 'image/png']);

    $this->dispatchResponse($this->buildSubscriber([]), $response);

    $this->assertSame('private,max-age=3600', $response->headers->get('X-LiteSpeed-Cache-Control'));
  }

  /**
   * A deliberate longer cache lifetime is preserved.
   *
   * @covers ::onResponse
   */
  public function testExistingLongerCacheControlIsPreserved(): void {
    $response = new Response('', 200, [
      'Content-Type' => 'image/png',
      'Cache-Control' => 'private, max-age=86400',
    ]);

    $this->dispatchResponse($this->buildSubscriber(['lscache_enabled' => TRUE]), $response);

    $cache_control = (string) $response->headers->get('Cache-Control');
    $this->assertStringContainsString('private', $cache_control);
    $this->assertStringContainsString('max-age=86400', $cache_control);
    $this->assertStringNotContainsString('max-age=3600', $cache_control);
    $this->assertSame('private,max-age=3600', $response->headers->get('X-LiteSpeed-Cache-Control'));
  }

  /**
   * Disabling the setting leaves media responses untouched.
   *
   * @covers ::onResponse
   */
  public function testDisabledSettingSkipsMediaResponse(): void {
    $response = new Response('', 200, [
      'Content-Type' => 'image/jpeg',
      'Cache-Control' => 'private, max-age=0, must-revalidate',
    ]);
    $original_cache_control = $response->headers->get('Cache-Control');

    $this->dispatchResponse($this->buildSubscriber(['lscache_enabled' => FALSE]), $response);

    $this->assertFalse($response->headers->has('X-LiteSpeed-Cache-Control'));
    $this->assertSame($original_cache_control, $response->headers->get('Cache-Control'));
    $this->assertFalse($response->headers->has('Vary'));
  }

  /**
   * Non-media responses never receive LiteSpeed headers.
   *
   * @covers ::onResponse
   */
  public function testNonMediaResponseIsIgnored(): void {
    $response = new Response('{}', 200, [
      'Content-Type' => 'application/json',
      'Cache-Control' => 'no-cache, private',
    ]);

    $this->dispatchResponse($this->buildSubscriber(['lscache_enabled' => TRUE]), $response);

    $this->assertFalse($response->headers->has('X-LiteSpeed-Cache-Control'));
    $this->assertSame('no-cache, private', $response->headers->get('Cache-Control'));
    $this->assertFalse($response->headers->has('Vary'));
  }

}
