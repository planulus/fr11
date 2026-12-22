<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_api_explorer\Unit\Plugin\AiApiExplorer;

use Drupal\Tests\UnitTestCase;
use Drupal\ai_api_explorer\Plugin\AiApiExplorer\SpeechToTextGenerator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests which response_format Speech to text sends.
 */
#[Group('ai_api_explorer')]
final class SpeechToTextResponseFormatTest extends UnitTestCase {

  /**
   * Tests the response_format picked from the model's options.
   */
  #[DataProvider('responseFormatProvider')]
  public function testResponseFormat(array $options, string $format, ?string $expected): void {
    $explorer = (new \ReflectionClass(SpeechToTextGenerator::class))->newInstanceWithoutConstructor();
    $schema = ['response_format' => ['type' => 'string', 'constraints' => ['options' => $options]]];
    $this->assertSame($expected, (new \ReflectionMethod($explorer, 'responseFormat'))->invoke($explorer, $schema, $format));
  }

  /**
   * Provides model options, the asked output and the expected value.
   */
  public static function responseFormatProvider(): array {
    return [
      'list' => [['json', 'srt'], 'srt', 'srt'],
      'keyed' => [['json' => 'JSON', 'srt' => 'SubRip'], 'srt', 'srt'],
      'label is not a stored value' => [['subtitles' => 'srt'], 'srt', NULL],
    ];
  }

}
