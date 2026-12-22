<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_api_explorer\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\ai_api_explorer\Plugin\AiApiExplorer\TranslationGenerator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests reading the detected source language of a translation.
 */
#[Group('ai_api_explorer')]
final class TranslationDetectedLanguageTest extends UnitTestCase {

  /**
   * Returns metadata values and the language read from them.
   */
  public static function providerDetectedLanguage(): array {
    return [
      'code' => ['en', 'en'],
      'padded code' => [' de ', 'de'],
      'list of codes' => [['fr', 'en'], 'fr'],
      'language and confidence' => [['language' => 'es', 'confidence' => 0.9], 'es'],
      'code key' => [['code' => 'it'], 'it'],
      'nested list' => [[['en']], ''],
      'empty list' => [[], ''],
      'object' => [new \stdClass(), ''],
      'missing' => [NULL, ''],
    ];
  }

  /**
   * Tests that arrays and objects never print as "Array".
   */
  #[DataProvider('providerDetectedLanguage')]
  public function testDetectedLanguage(mixed $value, string $expected): void {
    $this->assertSame($expected, TranslationGenerator::detectedLanguage($value));
  }

}
