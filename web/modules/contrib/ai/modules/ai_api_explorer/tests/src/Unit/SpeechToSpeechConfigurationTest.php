<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_api_explorer\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\ai_api_explorer\Plugin\AiApiExplorer\SpeechToSpeechGenerator;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that Speech to speech sends only the setting of the chosen task.
 */
#[Group('ai_api_explorer')]
final class SpeechToSpeechConfigurationTest extends UnitTestCase {

  /**
   * The settings of a model that has a voice, a language and a format.
   */
  private const OPTIONS = [
    'voice_key' => 'voice',
    'voices' => [],
    'language_key' => 'target_language',
    'languages' => [],
    'format_key' => 'output_format',
    'formats' => [],
  ];

  /**
   * Builds the configuration of a run.
   */
  private function configuration(string $task): array {
    $method = new \ReflectionMethod(SpeechToSpeechGenerator::class, 'runConfiguration');
    // The hidden provider fields hold their defaults.
    $config = ['voice' => 'default-voice', 'target_language' => 'es', 'stability' => 0.5];
    $values = ['voice' => 'sarah', 'language' => 'nl', 'format' => 'wav'];
    return $method->invoke(NULL, $config, self::OPTIONS, $values, $task);
  }

  /**
   * Changing the voice sends no language, translating sends no voice.
   */
  public function testTaskLimitsConfiguration(): void {
    $this->assertSame(['voice' => 'sarah', 'stability' => 0.5, 'output_format' => 'wav'], $this->configuration('voice'));
    $this->assertSame(['target_language' => 'nl', 'stability' => 0.5, 'output_format' => 'wav'], $this->configuration('translate'));
  }

}
