<?php

declare(strict_types=1);

namespace Drupal\Tests\media_album_av_common\Unit\Service;

use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\media_album_av_common\Service\AlbumStorageResolver;
use Drupal\node\NodeInterface;
use Drupal\Tests\UnitTestCase;

/**
 * Tests the per-album storage policy resolution.
 *
 * @group media_album_av_common
 * @coversDefaultClass \Drupal\media_album_av_common\Service\AlbumStorageResolver
 */
class AlbumStorageResolverTest extends UnitTestCase {

  /**
   * Builds a resolver with the given config and module availability.
   */
  protected function buildResolver(array $settings = [], bool $has_s3 = TRUE): AlbumStorageResolver {
    $config_factory = $this->getConfigFactoryStub([
      'media_album_av.settings' => $settings + [
        'prefered_storage_location' => 'private',
        'prefered_thumbnail_storage' => 'local',
      ],
    ]);

    $module_handler = $this->createMock(ModuleHandlerInterface::class);
    $module_handler->method('moduleExists')
      ->with('media_album_s3')
      ->willReturn($has_s3);

    return new AlbumStorageResolver(
      $config_factory,
      $this->createMock(EntityTypeManagerInterface::class),
      $module_handler,
    );
  }

  /**
   * Builds a fake album node exposing the given field values.
   */
  protected function buildAlbum(?string $storage, ?string $thumbnail, ?int $directory_tid): NodeInterface {
    $values = [
      'field_media_album_av_storage' => $storage === NULL ? [] : [['value' => $storage]],
      'field_mav_thumbnail_storage' => $thumbnail === NULL ? [] : [['value' => $thumbnail]],
      'field_media_album_av_directory' => $directory_tid === NULL ? [] : [['target_id' => $directory_tid]],
    ];

    $node = $this->createMock(NodeInterface::class);
    $node->method('id')->willReturn(42);
    $node->method('hasField')->willReturnCallback(
      static fn (string $field) => array_key_exists($field, $values)
    );
    $node->method('get')->willReturnCallback(function (string $field) use ($values) {
      $list = $this->createMock(FieldItemListInterface::class);
      $list->method('isEmpty')->willReturn($values[$field] === []);
      $list->method('getValue')->willReturn($values[$field]);
      return $list;
    });

    return $node;
  }

  /**
   * Tests the fallbacks when no album context is provided.
   *
   * @covers ::resolve
   */
  public function testResolveWithoutAlbum(): void {
    $resolver = $this->buildResolver();

    $this->assertSame([
      'album_id' => NULL,
      'scheme' => 'private',
      'thumbnail_storage' => 'local',
      'directory_tid' => NULL,
    ], $resolver->resolve());
  }

  /**
   * Tests the per-album values override the global defaults.
   *
   * @covers ::resolve
   */
  public function testResolveWithAlbumOverrides(): void {
    $resolver = $this->buildResolver(['prefered_storage_location' => 'public']);
    $album = $this->buildAlbum('albumav', 's3', 12);

    $this->assertSame([
      'album_id' => 42,
      'scheme' => 'albumav',
      'thumbnail_storage' => 's3',
      'directory_tid' => 12,
    ], $resolver->resolve($album));
  }

  /**
   * Tests empty album fields fall back to the global settings.
   *
   * @covers ::resolve
   */
  public function testResolveWithEmptyAlbumFallsBack(): void {
    $resolver = $this->buildResolver([
      'prefered_storage_location' => 'public',
      'prefered_thumbnail_storage' => 's3',
    ]);
    $album = $this->buildAlbum(NULL, NULL, NULL);

    $this->assertSame('public', $resolver->resolve($album)['scheme']);
    $this->assertSame('s3', $resolver->resolve($album)['thumbnail_storage']);
    $this->assertNull($resolver->resolve($album)['directory_tid']);
  }

  /**
   * Tests an unknown scheme is normalized to private.
   *
   * @covers ::normalizeScheme
   */
  public function testInvalidSchemeFallsBackToPrivate(): void {
    $resolver = $this->buildResolver();
    $album = $this->buildAlbum('ftp', NULL, NULL);

    $this->assertSame('private', $resolver->resolve($album)['scheme']);
  }

  /**
   * Tests albumav falls back to private when the S3 module is missing.
   *
   * @covers ::normalizeScheme
   */
  public function testAlbumavRequiresS3Module(): void {
    $resolver = $this->buildResolver([], FALSE);
    $album = $this->buildAlbum('albumav', NULL, NULL);

    $this->assertSame('private', $resolver->resolve($album)['scheme']);
  }

  /**
   * Tests resolving from an album node id.
   *
   * @covers ::resolve
   */
  public function testResolveByAlbumId(): void {
    $album = $this->buildAlbum('public', 'local', 7);

    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method('load')->with(42)->willReturn($album);

    $entity_type_manager = $this->createMock(EntityTypeManagerInterface::class);
    $entity_type_manager->method('getStorage')->with('node')->willReturn($storage);

    $resolver = new AlbumStorageResolver(
      $this->getConfigFactoryStub([
        'media_album_av.settings' => [
          'prefered_storage_location' => 'private',
          'prefered_thumbnail_storage' => 'local',
        ],
      ]),
      $entity_type_manager,
      $this->createMock(ModuleHandlerInterface::class),
    );

    $this->assertSame(42, $resolver->resolve('42')['album_id']);
    $this->assertSame('public', $resolver->resolve('42')['scheme']);
  }

  /**
   * Tests the field names can be overridden in settings.
   *
   * @covers ::getStorageField
   * @covers ::getThumbnailStorageField
   */
  public function testConfigurableFieldNames(): void {
    $resolver = $this->buildResolver([
      'storage_field' => 'field_custom_storage',
      'thumbnail_storage_field' => 'field_custom_thumb',
    ]);

    $this->assertSame('field_custom_storage', $resolver->getStorageField());
    $this->assertSame('field_custom_thumb', $resolver->getThumbnailStorageField());
  }

}
