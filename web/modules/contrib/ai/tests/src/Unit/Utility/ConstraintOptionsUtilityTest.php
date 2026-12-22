<?php

declare(strict_types=1);

namespace Drupal\Tests\ai\Unit\Utility;

use Drupal\Tests\UnitTestCase;
use Drupal\ai\Utility\ConstraintOptionsUtility;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the constraint options utility.
 */
#[CoversClass(ConstraintOptionsUtility::class)]
#[Group('ai')]
class ConstraintOptionsUtilityTest extends UnitTestCase {

  /**
   * Tests normalizing constraint options to value => label pairs.
   *
   * @param array $options
   *   The constraint options as defined by the provider.
   * @param array $expected
   *   The expected normalized options.
   */
  #[DataProvider('normalizeProvider')]
  public function testNormalizeConstraintOptions(array $options, array $expected): void {
    $this->assertSame($expected, ConstraintOptionsUtility::normalizeConstraintOptions($options));
  }

  /**
   * Provides options and expected normalized options.
   *
   * @return array
   *   Options and expected normalized options.
   */
  public static function normalizeProvider(): array {
    return [
      'list' => [
        ['alloy', 'ash'],
        ['alloy' => 'alloy', 'ash' => 'ash'],
      ],
      'keyed' => [
        ['edmund_32' => 'Edmund', 'nova_07' => 'Nova'],
        ['edmund_32' => 'Edmund', 'nova_07' => 'Nova'],
      ],
      'keyed with numeric keys' => [
        [101 => 'Edmund', 205 => 'Nova'],
        [101 => 'Edmund', 205 => 'Nova'],
      ],
      'empty' => [
        [],
        [],
      ],
    ];
  }

  /**
   * Tests getting the allowed stored values from constraint options.
   *
   * @param array $options
   *   The constraint options as defined by the provider.
   * @param string|null $type
   *   The configuration type.
   * @param array $expected
   *   The expected allowed values.
   */
  #[DataProvider('allowedValuesProvider')]
  public function testGetAllowedValues(array $options, ?string $type, array $expected): void {
    $this->assertSame($expected, ConstraintOptionsUtility::getAllowedValues($options, $type));
  }

  /**
   * Provides options, types and expected allowed values.
   *
   * @return array
   *   Options, types and expected allowed values.
   */
  public static function allowedValuesProvider(): array {
    return [
      'list' => [['alloy', 'ash'], 'string', ['alloy', 'ash']],
      'list of integers' => [[1, 2], 'integer', [1, 2]],
      'keyed' => [['edmund_32' => 'Edmund', 'nova_07' => 'Nova'], 'string', ['edmund_32', 'nova_07']],
      'keyed numeric string type' => [[101 => 'Edmund', 205 => 'Nova'], 'string', ['101', '205']],
      'keyed numeric no type' => [[101 => 'Edmund'], NULL, ['101']],
      'keyed numeric integer type' => [[101 => 'Edmund', 205 => 'Nova'], 'integer', [101, 205]],
    ];
  }

}
