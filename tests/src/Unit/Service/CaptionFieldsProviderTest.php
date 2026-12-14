<?php

namespace Drupal\Tests\media_album_av_common\Unit\Service;

use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\FieldableEntityInterface;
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

    // Both selects propose album ([A]) AND media ([M]) fields, grouped
    // album-first then media, alphabetical within each group, keys
    // carrying the source so same-named fields stay distinct.
    $expected = [
      'a|text_with_summary|field_description' => '[A] Description',
      'm|datetime|field_date' => '[M] Date',
      'm|text_long|field_description' => '[M] Description',
      'm|entity_reference|field_event' => '[M] Event',
    ];
    $this->assertSame($expected, $provider->getMediaCaptionFieldOptions('media_album_av'));
    $this->assertSame($expected, $provider->getCoverCaptionFieldOptions('media_album_av'));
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
    $this->assertArrayHasKey('m|text_long|field_description', $options);
    $this->assertSame('[M] Description', $options['m|text_long|field_description']);
  }

  /**
   * @covers ::getMediaCaptionFieldOptions
   */
  public function testOptionsWithoutMediaReferenceStillProposeAlbumFields(): void {
    $provider = $this->provider([
      'node' => [
        'media_album_av' => [
          'field_description' => $this->fieldDef('text_long', 'Description'),
        ],
      ],
    ]);
    $expected = ['a|text_long|field_description' => '[A] Description'];
    $this->assertSame($expected, $provider->getMediaCaptionFieldOptions('media_album_av'));
    $this->assertSame($expected, $provider->getCoverCaptionFieldOptions('media_album_av'));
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
          'field_media' => $this->fieldDef('media_album_media_reference', 'Media', [
            'target_type' => 'media',
            'handler_settings' => ['target_bundles' => ['photo' => 'photo']],
          ]),
          'field_other_ref' => $this->fieldDef('entity_reference', 'Other', ['target_type' => 'node']),
          'field_image_style' => $this->fieldDef('list_string', 'Image style'),
        ],
      ],
      'media' => [
        'photo' => [
          'field_description' => $this->fieldDef('text_long', 'Description'),
        ],
      ],
    ]);

    // Cover select also presents media fields ([M]), after the album ones.
    $this->assertSame([
      'a|text_with_summary|field_description' => '[A] Description',
      'a|entity_reference|field_event' => '[A] Event',
      'm|text_long|field_description' => '[M] Description',
    ], $provider->getCoverCaptionFieldOptions('media_album_av'));
  }

  /**
   * @covers ::resolveCaptionFieldKey
   */
  public function testResolveCaptionFieldKey(): void {
    $provider = $this->provider([]);
    $options = [
      'a|text_with_summary|field_description' => '[A] Description',
      'm|text_long|field_description' => '[M] Description',
      'a|entity_reference|field_event' => '[A] Event',
      'm|entity_reference|field_event' => '[M] Event',
    ];
    // Current sourced format: exact match, source preserved.
    $this->assertSame('m|entity_reference|field_event', $provider->resolveCaptionFieldKey($options, 'm|entity_reference|field_event'));
    $this->assertSame('a|entity_reference|field_event', $provider->resolveCaptionFieldKey($options, 'a|entity_reference|field_event', CaptionFieldsProvider::SOURCE_MEDIA));
    // Sourced but unknown key: no guessing across sources.
    $this->assertSame('', $provider->resolveCaptionFieldKey($options, 'a|text_long|field_description'));
    // Legacy "type|field_name": preferred source disambiguates.
    $this->assertSame('m|entity_reference|field_event', $provider->resolveCaptionFieldKey($options, 'entity_reference|field_event', CaptionFieldsProvider::SOURCE_MEDIA));
    $this->assertSame('a|entity_reference|field_event', $provider->resolveCaptionFieldKey($options, 'entity_reference|field_event', CaptionFieldsProvider::SOURCE_ALBUM));
    // Legacy plain field name.
    $this->assertSame('m|text_long|field_description', $provider->resolveCaptionFieldKey($options, 'field_description', CaptionFieldsProvider::SOURCE_MEDIA));
    $this->assertSame('a|text_with_summary|field_description', $provider->resolveCaptionFieldKey($options, 'field_description', CaptionFieldsProvider::SOURCE_ALBUM));
    // No preference: first group (album) wins.
    $this->assertSame('a|entity_reference|field_event', $provider->resolveCaptionFieldKey($options, 'entity_reference|field_event'));
    // Unknown / empty.
    $this->assertSame('', $provider->resolveCaptionFieldKey($options, 'field_missing'));
    $this->assertSame('', $provider->resolveCaptionFieldKey($options, ''));
    $this->assertSame('', $provider->resolveCaptionFieldKey($options, NULL));
  }

  /**
   * @covers ::resolveCaptionValue
   */
  public function testResolveCaptionValueSourceMismatch(): void {
    $provider = $this->provider([]);
    $media = $this->createMock(EntityInterface::class);
    $media->method('getEntityTypeId')->willReturn('media');
    // An album-sourced config never resolves on a media (and vice versa):
    // callers fall back to the other entity.
    $this->assertSame('', $provider->resolveCaptionValue($media, 'a|entity_reference|field_event'));
    $node = $this->createMock(FieldableEntityInterface::class);
    $node->method('getEntityTypeId')->willReturn('node');
    $this->assertSame('', $provider->resolveCaptionValue($node, 'm|entity_reference|field_event'));
    // Matching source but field absent / empty config.
    $node->method('hasField')->willReturn(FALSE);
    $this->assertSame('', $provider->resolveCaptionValue($node, 'a|entity_reference|field_event'));
    $this->assertSame('', $provider->resolveCaptionValue($node, ''));
  }

}
