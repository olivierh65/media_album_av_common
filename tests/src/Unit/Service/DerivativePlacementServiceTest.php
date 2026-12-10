<?php

namespace Drupal\Tests\media_album_av_common\Unit\Service;

use Drupal\image\ImageStyleInterface;
use Drupal\media_album_av_common\Service\AlbumLookup;
use Drupal\media_album_av_common\Service\AlbumStorageResolver;
use Drupal\media_album_av_common\Service\DerivativePlacementService;
use Drupal\Tests\UnitTestCase;

/**
 * Tests the derivative placement service (pure URI policy, no S3 IO).
 *
 * @coversDefaultClass \Drupal\media_album_av_common\Service\DerivativePlacementService
 * @group media_album_av_common
 */
class DerivativePlacementServiceTest extends UnitTestCase {

  /**
   * Builds the service with a fixed thumbnail storage mode.
   */
  protected function createService(string $mode = 'local'): DerivativePlacementService {
    $resolver = $this->createMock(AlbumStorageResolver::class);
    $resolver->method('resolve')->willReturn(['thumbnail_storage' => $mode]);
    $lookup = $this->createMock(AlbumLookup::class);
    $lookup->method('findAlbumIdForUri')->willReturn(42);
    return new DerivativePlacementService($resolver, $lookup);
  }

  /**
   * @covers ::getVideoThumbnailUri
   */
  public function testGetVideoThumbnailUriModes(): void {
    $source = 'albumav://Media_Album/Club/video.mp4';
    $filename = 'video-' . substr(hash('sha256', $source), 0, 16) . '.png';

    $local = $this->createService('local');
    $this->assertSame(
      'private://albumav_thumbnails/video/Media_Album/Club/' . $filename,
      $local->getVideoThumbnailUri($source, 42)
    );
    $this->assertTrue($local->isLocal(42));
    $this->assertFalse($local->isS3(42));

    $s3 = $this->createService('s3');
    $this->assertSame(
      'albumav://thumbnails/video/Media_Album/Club/' . $filename,
      $s3->getVideoThumbnailUri($source, 42)
    );
    $this->assertTrue($s3->isS3(42));
  }

  /**
   * @covers ::getDerivativeUri
   */
  public function testGetDerivativeUriRelocatesAlbumavOnly(): void {
    $style = $this->createMock(ImageStyleInterface::class);
    $style->method('buildUri')->willReturnMap([
      ['albumav://a/b.jpg', 'albumav://styles/medium/albumav/a/b.jpg'],
      ['private://a/b.jpg', 'private://styles/medium/private/a/b.jpg'],
    ]);

    $local = $this->createService('local');
    $this->assertSame(
      'private://albumav_thumbnails/styles/medium/albumav/a/b.jpg',
      $local->getDerivativeUri($style, 'albumav://a/b.jpg', 42)
    );
    // Non-albumav sources keep the core derivative path.
    $this->assertSame(
      'private://styles/medium/private/a/b.jpg',
      $local->getDerivativeUri($style, 'private://a/b.jpg', 42)
    );

    $s3 = $this->createService('s3');
    $this->assertSame(
      'albumav://thumbnails/styles/medium/albumav/a/b.jpg',
      $s3->getDerivativeUri($style, 'albumav://a/b.jpg', 42)
    );
  }

}
