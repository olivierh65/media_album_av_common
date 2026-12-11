<?php

declare(strict_types=1);

namespace Drupal\Tests\media_album_av_common\Unit\Service;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\media_album_av_common\Service\MediaSaver;
use Drupal\media_album_av_common\Service\MediaUploadService;
use Drupal\Tests\UnitTestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Mime\MimeTypeGuesserInterface;

/**
 * Tests the shared upload transport path sanitisation.
 *
 * @group media_album_av_common
 * @coversDefaultClass \Drupal\media_album_av_common\Service\MediaUploadService
 */
class MediaUploadServiceTest extends UnitTestCase {

  /**
   * Builds the service with inert collaborators.
   */
  protected function buildService(): MediaUploadService {
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn(new NullLogger());

    $media_saver = $this->getMockBuilder(MediaSaver::class)
      ->disableOriginalConstructor()
      ->getMock();

    return new MediaUploadService(
      $this->createMock(EntityTypeManagerInterface::class),
      $this->createMock(FileSystemInterface::class),
      $media_saver,
      $this->createMock(MimeTypeGuesserInterface::class),
      $logger_factory,
    );
  }

  /**
   * @covers ::normalizePathSegments
   */
  public function testNormalizeDropsTraversalAndSanitizes(): void {
    $service = $this->buildService();
    $this->assertSame(
      ['day_1', 'dsc0001.jpg'],
      $service->normalizePathSegments('Day 1/../DSC0001.jpg')
    );
    $this->assertSame(
      ['a', 'b'],
      $service->normalizePathSegments('/a//./b/')
    );
    $this->assertSame([], $service->normalizePathSegments('../../..'));
    $this->assertSame([], $service->normalizePathSegments(NULL));
    $this->assertSame([], $service->normalizePathSegments(''));
  }

  /**
   * @covers ::normalizePathSegments
   */
  public function testNormalizeCapsDepth(): void {
    $service = $this->buildService();
    $segments = $service->normalizePathSegments(implode('/', array_map(static fn($i) => 'd' . $i, range(1, 40))));
    $this->assertCount(32, $segments);
  }

  /**
   * @covers ::getUploadFolderSegments
   */
  public function testFolderSegmentsMergeSubfolderAndRelativeDir(): void {
    $service = $this->buildService();
    $this->assertSame(
      ['sub', 'day_1'],
      $service->getUploadFolderSegments('Sub', 'Day 1/photo.jpg')
    );
    $this->assertSame(
      [],
      $service->getUploadFolderSegments('', 'photo.jpg')
    );
    $this->assertSame(
      ['day_1', 'matin'],
      $service->getUploadFolderSegments('', 'Day 1/Matin/photo.jpg')
    );
  }

}
