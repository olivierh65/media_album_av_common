<?php

namespace Drupal\Tests\media_album_av_common\Unit\Service;

use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\media_album_av_common\Service\CaptionFieldsProvider;
use Drupal\Tests\UnitTestCase;

/**
 * Tests for the shared caption-fields provider.
 *
 * Regression coverage: the edition widget used to ignore the custom
 * 'media_album_media_reference' field type, leaving the "Media caption
 * field" select empty on node edition while creation worked.
 *
 * @coversDefaultClass \Drupal\media_album_av_common\Service\CaptionFieldsProvider
 * @group media_album_av_common
 */
class CaptionFieldsProviderTest extends UnitTestCase {

  protected function fieldDef(string $type, string $label, array $settings = []): FieldDefinitionInterface {
    $def = $this->createMock(FieldDefinitionInterface::class);
    $def->method('getType')->willReturn($type);
    $def->method('getLabel')->willReturn($label);
    $def->method('getSetting')->willReturnCallback(static fn($name) => $settings[$name] ?? NULL);
    return $def;
  }

  protected function provider(array $definitions_by_entity_bundle): CaptionFieldsProvider {
    $manager = $this->createMock(EntityFieldManagerInterface::class);
    $manager->method('getFieldDefinitions')
      ->willReturnCallback(static fn($entity_type, $bundle) => $definitions_by_entity_bundle[$entity_type][$bundle] ?? []);
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($this->createMock(LoggerChannelInterface::class));
    return new CaptionFieldsProvider($manager, $logger_factory);
  }

  protected function mediaFields(): array {
    return [
      'field_description' => $this->fieldDef('text_long', 'Description'),
      'field_date' => $this->fieldDef('datetime', 'Date'),
      'field_event' => $this->fieldDef('entity_reference', 'Event', ['target_type' => 'taxonomy_term']),
      'field_file' => $this->fieldDef('file', 'File'),
      'field_weight' => $this->fieldDef('integer', 'Weight'),
    ];
  }

  /**
   * @covers ::getMediaCaptionFieldOptions
   */
  public function testMediaOptionsFromCustomMediaReferenceType(): void {
    // Node 144 case: the album media field is the custom
    // media_album_media_reference type, not a plain entity_reference.
    $provider = $this->provider([
      'node' => [
        'media_album_av' => [
          'field_media' => $this->fieldDef('media_album_media_reference', 'Media', [
            'target_type' => 'media',
            'handler_settings' => ['target_bundles' => ['photo' => 'photo']],
          ]),
          'field_description' => $this->fieldDef('text_with_summary', 'Description'),
        ],
      ],
      'media' => ['photo' => $this->mediaFields()],
    ]);

    // Labels are prefixed "[M] " (media) and sorted alphabetically.
    $this->assertSame([
      'datetime|field_date' => '[M] Date',
      'text_long|field_description' => '[M] Description',
      'entity_reference|field_event' => '[M] Event',
    ], $provider->getMediaCaptionFieldOptions('media_album_av'));
  }

  /**
   * @covers ::getMediaCaptionFieldOptions
   */
  public function testMediaOptionsFromPlainEntityReferenceAndDeduplicated(): void {
    $provider = $this->provider([
      'node' => [
        'media_album_av' => [
          'field_media' => $this->fieldDef('entity_reference', 'Media', [
            'target_type' => 'media',
            'handler_settings' => ['target_bundles' => ['photo' => 'photo', 'video' => 'video']],
          ]),
        ],
      ],
      'media' => [
        'photo' => $this->mediaFields(),
        'video' => $this->mediaFields(),
      ],
    ]);

    $options = $provider->getMediaCaptionFieldOptions('media_album_av');
    $this->assertCount(3, $options);
    $this->assertArrayHasKey('text_long|field_description', $options);
    $this->assertSame('[M] Description', $options['text_long|field_description']);
  }

  /**
   * @covers ::getMediaCaptionFieldOptions
   */
  public function testMediaOptionsEmptyWithoutMediaReference(): void {
    $provider = $this->provider([
      'node' => [
        'media_album_av' => [
          'field_description' => $this->fieldDef('text_long', 'Description'),
        ],
      ],
    ]);
    $this->assertSame([], $provider->getMediaCaptionFieldOptions('media_album_av'));
  }

  /**
   * @covers ::getCoverCaptionFieldOptions
   */
  public function testCoverOptions(): void {
    $provider = $this->provider([
      'node' => [
        'media_album_av' => [
          'field_description' => $this->fieldDef('text_with_summary', 'Description'),
          'field_event' => $this->fieldDef('entity_reference', 'Event', ['target_type' => 'taxonomy_term']),
          // Media references are not cover captions.
          'field_media' => $this->fieldDef('media_album_media_reference', 'Media', ['target_type' => 'media']),
          'field_other_ref' => $this->fieldDef('entity_reference', 'Other', ['target_type' => 'node']),
          'field_image_style' => $this->fieldDef('list_string', 'Image style'),
        ],
      ],
    ]);

    // Labels are prefixed "[A] " (album) and sorted alphabetically.
    $this->assertSame([
      'text_with_summary|field_description' => '[A] Description',
      'entity_reference|field_event' => '[A] Event',
    ], $provider->getCoverCaptionFieldOptions('media_album_av'));
  }

  /**
   * @covers ::resolveCaptionFieldKey
   */
  public function testResolveCaptionFieldKey(): void {
    $provider = $this->provider([]);
    $options = [
      'text_with_summary|field_description' => 'Description',
      'entity_reference|field_event' => 'Event',
    ];
    // Current format.
    $this->assertSame('text_with_summary|field_description', $provider->resolveCaptionFieldKey($options, 'text_with_summary|field_description'));
    // Legacy format (field name only).
    $this->assertSame('entity_reference|field_event', $provider->resolveCaptionFieldKey($options, 'field_event'));
    // Unknown / empty.
    $this->assertSame('', $provider->resolveCaptionFieldKey($options, 'field_missing'));
    $this->assertSame('', $provider->resolveCaptionFieldKey($options, ''));
    $this->assertSame('', $provider->resolveCaptionFieldKey($options, NULL));
  }

}
