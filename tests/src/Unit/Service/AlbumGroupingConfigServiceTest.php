<?php

declare(strict_types=1);

namespace Drupal\Tests\media_album_av_common\Unit\Service;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\media_album_av_common\Service\AlbumGroupingConfigService;
use Drupal\media_album_av_common\Service\AlbumGroupingFieldsService;
use Drupal\Tests\UnitTestCase;

/**
 * Tests the pure helpers of AlbumGroupingConfigService.
 *
 * @group media_album_av_common
 * @coversDefaultClass \Drupal\media_album_av_common\Service\AlbumGroupingConfigService
 */
class AlbumGroupingConfigServiceTest extends UnitTestCase {

  /**
   * Builds the service with a mocked field-source resolver.
   */
  protected function buildService(array $field_sources = []): AlbumGroupingConfigService {
    $fields = $this->createMock(AlbumGroupingFieldsService::class);
    $fields->method('getFieldSource')
      ->willReturnCallback(static fn ($name) => $field_sources[$name] ?? NULL);

    return new AlbumGroupingConfigService(
      $this->createMock(EntityTypeManagerInterface::class),
      $fields,
    );
  }

  /**
   * Tests parsing of prefixed field names and legacy fallback.
   *
   * @covers ::parseFieldName
   */
  public function testParseFieldName(): void {
    $service = $this->buildService(['field_legacy' => 'media']);

    $this->assertSame(
      ['source' => 'node', 'field_name' => 'field_event'],
      $service->parseFieldName('node:field_event')
    );
    $this->assertSame(
      ['source' => 'media', 'field_name' => 'field_author'],
      $service->parseFieldName('media:field_author')
    );
    // Legacy (no prefix) resolved through the fields service.
    $this->assertSame(
      ['source' => 'media', 'field_name' => 'field_legacy'],
      $service->parseFieldName('field_legacy')
    );
    // Unknown field.
    $this->assertNull($service->parseFieldName('unknown_field'));
  }

  /**
   * Tests conversion to the Views grouping format.
   *
   * @covers ::convertFieldsToViewGrouping
   */
  public function testConvertFieldsToViewGrouping(): void {
    $service = $this->buildService();

    $input = [
      ['field' => 'node:field_event', 'terms' => [1 => 0]],
      ['field' => 'media:field_author', 'terms' => []],
      // Legacy plain string.
      'field_plain',
    ];

    $expected = [
      0 => ['field' => 'field_event', 'rendered' => FALSE, 'rendered_strip' => FALSE],
      1 => ['field' => 'field_author', 'rendered' => FALSE, 'rendered_strip' => FALSE],
      2 => ['field' => 'field_plain', 'rendered' => FALSE, 'rendered_strip' => FALSE],
    ];

    $this->assertSame($expected, $service->convertFieldsToViewGrouping($input, FALSE));

    $rendered = $service->convertFieldsToViewGrouping($input, TRUE);
    $this->assertTrue($rendered[0]['rendered']);
  }

}
