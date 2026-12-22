<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_api_explorer\Unit\Plugin\AiApiExplorer;

use Drupal\Tests\UnitTestCase;
use Drupal\ai_api_explorer\Plugin\AiApiExplorer\ImageToImageGenerator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests how Image to Image task choices become provider configuration.
 */
#[Group('ai_api_explorer')]
final class ImageToImageSettingsTest extends UnitTestCase {

  /**
   * Returns the applied and skipped settings, as the explorer resolves them.
   */
  private static function resolveSettings(array $schema, array $settings): array {
    $explorer = (new \ReflectionClass(ImageToImageGenerator::class))->newInstanceWithoutConstructor();
    return (new \ReflectionMethod($explorer, 'resolveSettings'))->invoke($explorer, $schema, $settings);
  }

  /**
   * Tests that choices match the model's options on stored values.
   */
  #[DataProvider('resolveSettingsProvider')]
  public function testResolveSettings(array $schema, array $settings, array $expected): void {
    $this->assertSame($expected, self::resolveSettings($schema, $settings));
  }

  /**
   * Provides model settings, choices and the resolved configuration.
   */
  public static function resolveSettingsProvider(): array {
    return [
      'list options' => [
        ['background' => ['type' => 'string', 'constraints' => ['options' => ['transparent', 'opaque']]]],
        ['background' => 'white'],
        [['background' => 'opaque'], []],
      ],
      'keyed options match on stored values' => [
        [
          'background' => [
            'type' => 'string',
            'constraints' => ['options' => ['transparent' => 'See-through', 'opaque' => 'Solid']],
          ],
        ],
        ['background' => 'white'],
        [['background' => 'opaque'], []],
      ],
      'keyed options do not match on labels' => [
        [
          'background' => [
            'type' => 'string',
            'constraints' => ['options' => ['bg_1' => 'transparent', 'bg_2' => 'white']],
          ],
        ],
        ['background' => 'transparent'],
        [[], ['background']],
      ],
      'setting the model lacks' => [
        [],
        ['background' => 'white'],
        [[], ['background']],
      ],
    ];
  }

}
