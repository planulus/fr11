<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_api_explorer\Unit\Plugin\AiApiExplorer;

use Drupal\Tests\UnitTestCase;
use Drupal\ai_api_explorer\Plugin\AiApiExplorer\AudioToAudioGenerator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests which model settings the Audio to Audio options take over.
 */
#[Group('ai_api_explorer')]
final class AudioToAudioOptionsTest extends UnitTestCase {

  /**
   * Returns the option keys of a model, as the explorer finds them.
   */
  private static function optionKeys(array $schema): array {
    return (new \ReflectionMethod(AudioToAudioGenerator::class, 'optionKeys'))->invoke(NULL, $schema);
  }

  /**
   * Returns the value an option sends to a field.
   */
  private static function optionValue(string $option, mixed $value, array $definition): mixed {
    $explorer = (new \ReflectionClass(AudioToAudioGenerator::class))->newInstanceWithoutConstructor();
    return (new \ReflectionMethod($explorer, 'optionValue'))->invoke($explorer, $option, $value, $definition);
  }

  /**
   * Tests that only fields the option can set become the option's.
   */
  #[DataProvider('optionKeysProvider')]
  public function testOptionKeys(array $schema, array $expected): void {
    $this->assertSame($expected, self::optionKeys($schema));
  }

  /**
   * Provides model settings and the option keys taken from them.
   */
  public static function optionKeysProvider(): array {
    return [
      'the test provider' => [
        [
          'strength' => ['type' => 'integer'],
          'keep_room_sound' => ['type' => 'boolean'],
          'sample_rate' => ['type' => 'integer', 'constraints' => ['options' => [16000, 24000, 48000]]],
          'stem' => ['type' => 'string', 'constraints' => ['options' => ['vocals', 'accompaniment']]],
          'target' => ['type' => 'string'],
          'output_format' => ['type' => 'string', 'constraints' => ['options' => ['mp3_44100_128', 'wav_24000']]],
        ],
        [
          'strength' => 'strength',
          'keep_room' => 'keep_room_sound',
          'sample_rate' => 'sample_rate',
          'keep' => 'stem',
          'format' => 'output_format',
        ],
      ],
      // A loudness target is no stem: it stays the model's own field.
      'target without stem' => [
        ['target' => ['type' => 'string']],
        [],
      ],
      'numeric target' => [
        ['target' => ['type' => 'float']],
        [],
      ],
      'target with stems' => [
        ['target' => ['type' => 'string', 'constraints' => ['options' => ['speech', 'music']]]],
        ['keep' => 'target'],
      ],
      'reverb as on and off' => [
        ['preserve_reverb' => ['type' => 'string', 'constraints' => ['options' => ['on', 'off']]]],
        ['keep_room' => 'preserve_reverb'],
      ],
      'reverb as an amount' => [
        ['preserve_reverb' => ['type' => 'string', 'constraints' => ['options' => ['low', 'high']]]],
        [],
      ],
      'strength as named levels' => [
        ['strength' => ['type' => 'string', 'constraints' => ['options' => ['low', 'high']]]],
        [],
      ],
      'later candidate that fits' => [
        [
          'keep' => ['type' => 'string', 'constraints' => ['options' => ['left', 'right']]],
          'target' => ['type' => 'string', 'constraints' => ['options' => ['vocals', 'drums']]],
        ],
        ['keep' => 'target'],
      ],
      'keyed options match on stored values' => [
        [
          'stem' => [
            'type' => 'string',
            'constraints' => ['options' => ['vocals' => 'Voice', 'accompaniment' => 'Music']],
          ],
          'output_format' => [
            'type' => 'string',
            'constraints' => ['options' => ['mp3_44100_128' => 'MP3', 'wav_24000' => 'WAV']],
          ],
        ],
        ['keep' => 'stem', 'format' => 'output_format'],
      ],
    ];
  }

  /**
   * Tests that keyed options send the stored value, not the label.
   */
  public function testKeyedOptionValues(): void {
    $definition = ['type' => 'string', 'constraints' => ['options' => ['on' => 'Keep', 'off' => 'Remove']]];
    $this->assertSame('on', self::optionValue('keep_room', TRUE, $definition));
    $this->assertSame('off', self::optionValue('keep_room', FALSE, $definition));
  }

  /**
   * Tests that room sound sets an on and off choice.
   */
  public function testKeepRoomChoices(): void {
    $definition = ['type' => 'string', 'constraints' => ['options' => ['on', 'off']]];
    $this->assertSame('on', self::optionValue('keep_room', TRUE, $definition));
    $this->assertSame('off', self::optionValue('keep_room', FALSE, $definition));
    $this->assertTrue(self::optionValue('keep_room', TRUE, ['type' => 'boolean']));
  }

}
