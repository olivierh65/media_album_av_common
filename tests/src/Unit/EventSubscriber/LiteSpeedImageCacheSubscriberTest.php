<?php

declare(strict_types=1);

namespace Drupal\Tests\media_album_av_common\Unit\EventSubscriber;

use Drupal\media_album_av_common\EventSubscriber\LiteSpeedImageCacheSubscriber;
use Drupal\Tests\UnitTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Tests the LiteSpeed image cache response subscriber.
 *
 * @group media_album_av_common
 * @coversDefaultClass \Drupal\media_album_av_common\EventSubscriber\LiteSpeedImageCacheSubscriber
 */
class LiteSpeedImageCacheSubscriberTest extends UnitTestCase {

  /**
   * Builds the subscriber with the given lscache_enabled setting.
   *
   * @param array $settings
   *   The media_album_av.settings values.
   */
  protected function buildSubscriber(array $settings = []): LiteSpeedImageCacheSubscriber {
    return new LiteSpeedImageCacheSubscriber(
      $this->getConfigFactoryStub([
        'media_album_av.settings' => $settings,
      ])
    );
  }

  /**
   * Dispatches a response through the subscriber.
   */
  protected function dispatchResponse(LiteSpeedImageCacheSubscriber $subscriber, Response $response): Response {
    $event = new ResponseEvent(
      $this->createMock(HttpKernelInterface::class),
      new Request(),
      HttpKernelInterface::MAIN_REQUEST,
      $response
    );
    $subscriber->onResponse($event);
    return $response;
  }

  /**
   * An enabled image response gets private LiteSpeed headers and Cookie vary.
   *
   * @covers ::onResponse
   */
  public function testImageResponseGetsLiteSpeedHeadersWhenEnabled(): void {
    $response = new Response('', 200, [
      'Content-Type' => 'image/jpeg',
      'Cache-Control' => 'private, max-age=0, must-revalidate',
    ]);

    $this->dispatchResponse($this->buildSubscriber(['lscache_enabled' => TRUE]), $response);

    $this->assertSame('private, max-age=3600', $response->headers->get('X-LiteSpeed-Cache-Control'));
    $cache_control = (string) $response->headers->get('Cache-Control');
    $this->assertStringContainsString('private', $cache_control);
    $this->assertStringContainsString('max-age=3600', $cache_control);
    $this->assertStringContainsString('must-revalidate', $cache_control);
    $this->assertStringContainsString('Cookie', (string) $response->headers->get('Vary'));
  }

  /**
   * Missing setting keeps the historical enabled behavior.
   *
   * @covers ::onResponse
   */
  public function testMissingSettingDefaultsToEnabled(): void {
    $response = new Response('', 200, ['Content-Type' => 'image/png']);

    $this->dispatchResponse($this->buildSubscriber([]), $response);

    $this->assertSame('private, max-age=3600', $response->headers->get('X-LiteSpeed-Cache-Control'));
  }

  /**
   * A deliberate longer image cache lifetime is preserved.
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
    $this->assertSame('private, max-age=3600', $response->headers->get('X-LiteSpeed-Cache-Control'));
  }

  /**
   * Disabling the setting leaves image responses untouched.
   *
   * @covers ::onResponse
   */
  public function testDisabledSettingSkipsImageResponse(): void {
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
   * Non-image responses never receive LiteSpeed image headers.
   *
   * @covers ::onResponse
   */
  public function testNonImageResponseIsIgnored(): void {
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
