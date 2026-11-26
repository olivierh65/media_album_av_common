<?php

declare(strict_types=1);

namespace Drupal\Tests\media_album_av_common\Unit\Traits;

use Drupal\Core\Entity\EntityInterface;
use Drupal\media_album_av_common\Traits\TaxonomyTrait;
use Drupal\Tests\UnitTestCase;

/**
 * Tests the term-value parsing of TaxonomyTrait::resolveTermValue().
 *
 * This helper accepts many legacy widget formats. A regression silently
 * drops taxonomy assignments on album import / bulk edit.
 *
 * @group media_album_av_common
 * @coversDefaultClass \Drupal\media_album_av_common\Traits\TaxonomyTrait
 */
class TaxonomyTraitTest extends UnitTestCase {

  /**
   * Builds the object under test.
   */
  protected function buildSubject(): object {
    return new class {
      use TaxonomyTrait;

      /**
       * Exposes the resolver.
       */
      public function resolve($value, string $vocabulary_id = 'tags'): ?int {
        return $this->resolveTermValue($value, $vocabulary_id);
      }

    };
  }

  /**
   * Tests the "Label (123)" format.
   *
   * @covers ::resolveTermValue
   */
  public function testLabelWithIdSuffix(): void {
    $this->assertSame(123, $this->buildSubject()->resolve('Nature (123)'));
  }

  /**
   * Tests the "123|Label" format.
   *
   * @covers ::resolveTermValue
   */
  public function testIdWithLabelSuffix(): void {
    $this->assertSame(456, $this->buildSubject()->resolve('456|Nature'));
  }

  /**
   * Tests a raw numeric id.
   *
   * @covers ::resolveTermValue
   */
  public function testNumericId(): void {
    $this->assertSame(789, $this->buildSubject()->resolve('789'));
    $this->assertSame(789, $this->buildSubject()->resolve(789));
  }

  /**
   * Tests the array item carrying a target_id.
   *
   * @covers ::resolveTermValue
   */
  public function testArrayWithTargetId(): void {
    $this->assertSame(12, $this->buildSubject()->resolve([['target_id' => '12']]));
  }

  /**
   * Tests that empty values resolve to NULL.
   *
   * @covers ::resolveTermValue
   */
  public function testEmptyValue(): void {
    $this->assertNull($this->buildSubject()->resolve(''));
    $this->assertNull($this->buildSubject()->resolve('   '));
    $this->assertNull($this->buildSubject()->resolve([['target_id' => '']]));
  }

  /**
   * Tests that a saved entity is resolved to its id.
   *
   * @covers ::resolveTermValue
   */
  public function testEntityValue(): void {
    $term = $this->createMock(EntityInterface::class);
    $term->method('isNew')->willReturn(FALSE);
    $term->method('id')->willReturn('55');

    $this->assertSame(55, $this->buildSubject()->resolve($term));
  }

}
