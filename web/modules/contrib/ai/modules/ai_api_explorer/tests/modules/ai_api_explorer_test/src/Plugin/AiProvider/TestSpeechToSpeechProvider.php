<?php

declare(strict_types=1);

namespace Drupal\ai_api_explorer_test\Plugin\AiProvider;

use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ai\Attribute\AiProvider;
use Drupal\ai\Base\AiProviderClientBase;
use Drupal\ai\Exception\AiResponseErrorException;
use Drupal\ai\OperationType\GenericType\AudioFile;
use Drupal\ai\OperationType\SpeechToSpeech\SpeechToSpeechInput;
use Drupal\ai\OperationType\SpeechToSpeech\SpeechToSpeechInterface;
use Drupal\ai\OperationType\SpeechToSpeech\SpeechToSpeechOutput;

/**
 * Answers every recording with a short generated tone.
 *
 * The "changer" model has voices, like ElevenLabs, and calls its audio
 * audio/mpeg although it is WAV. The "dubber" model translates into a target
 * language, honours an output format (mp3 or wav) and reports both texts in
 * the metadata. A file name with "fail" throws, with "empty" gives no audio
 * and with "markup" gives a transcript with HTML in it.
 */
#[AiProvider(
  id: 'ai_api_explorer_test_speech_to_speech',
  label: new TranslatableMarkup('Test speech changer'),
)]
final class TestSpeechToSpeechProvider extends AiProviderClientBase implements SpeechToSpeechInterface {

  /**
   * What the dubber hears in every recording.
   */
  public const TRANSCRIPT = 'Welcome to the Drupal AI module.';

  /**
   * What the dubber says, by language.
   */
  public const TRANSLATIONS = [
    // cspell:ignore Bienvenido módulo Welkom Willkommen beim Modul
    'es' => 'Bienvenido al módulo de IA de Drupal.',
    'nl' => 'Welkom bij de AI-module van Drupal.',
    'de' => 'Willkommen beim KI-Modul von Drupal.',
  ];

  /**
   * {@inheritdoc}
   */
  public function getConfig(): ImmutableConfig {
    return $this->configFactory->get('system.site');
  }

  /**
   * {@inheritdoc}
   */
  public function getApiDefinition(): array {
    return [
      'speech_to_speech' => [
        'configuration' => [
          'voice' => [
            'label' => 'Voice',
            'type' => 'string',
            'default' => 'Roger :: roger-id',
            'required' => TRUE,
            'constraints' => ['options' => ['Aria :: aria-id', 'Roger :: roger-id', 'Sarah :: sarah-id']],
          ],
          'target_language' => [
            'label' => 'Target language',
            'type' => 'string',
            'default' => 'es',
            'required' => TRUE,
            'constraints' => ['options' => array_keys(self::TRANSLATIONS)],
          ],
          'output_format' => [
            'label' => 'Output format',
            'type' => 'string',
            'default' => 'mp3',
            'required' => FALSE,
            'constraints' => ['options' => ['mp3', 'wav']],
          ],
          'stability' => [
            'label' => 'Stability',
            'type' => 'float',
            'default' => 0.5,
            'required' => FALSE,
          ],
        ],
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getModelSettings(string $model_id, array $generalConfig = []): array {
    $keys = $model_id === 'dubber' ? ['target_language', 'output_format'] : ['voice', 'stability'];
    return array_intersect_key($generalConfig, array_flip($keys));
  }

  /**
   * {@inheritdoc}
   */
  public function getConfiguredModels(?string $operation_type = NULL, array $capabilities = []): array {
    return ['changer' => 'Voice changer', 'dubber' => 'Dubber'];
  }

  /**
   * {@inheritdoc}
   */
  public function isUsable(?string $operation_type = NULL, array $capabilities = []): bool {
    return $operation_type === NULL || $operation_type === 'speech_to_speech';
  }

  /**
   * {@inheritdoc}
   */
  public function getSupportedOperationTypes(): array {
    return ['speech_to_speech'];
  }

  /**
   * {@inheritdoc}
   */
  public function setAuthentication(mixed $authentication): void {
  }

  /**
   * {@inheritdoc}
   */
  public function speechToSpeech(string|array|SpeechToSpeechInput $input, string $model_id, array $tags = []): SpeechToSpeechOutput {
    $name = $input instanceof SpeechToSpeechInput ? $input->getAudioFile()->getFilename() : '';
    if (str_contains($name, 'fail')) {
      throw new AiResponseErrorException('The test speech changer failed.');
    }
    if (str_contains($name, 'empty')) {
      return new SpeechToSpeechOutput([], [], []);
    }
    if ($model_id !== 'dubber') {
      // The explorer moves the voice out of the configuration form; this
      // makes sure it still arrives.
      if (empty($this->configuration['voice'])) {
        throw new AiResponseErrorException('No voice given.');
      }
      return new SpeechToSpeechOutput([new AudioFile(self::wav(), 'audio/mpeg', 'converted.mp3')], ['voice' => $this->configuration['voice']], []);
    }

    $language = (string) ($this->configuration['target_language'] ?? '');
    if (!isset(self::TRANSLATIONS[$language])) {
      throw new AiResponseErrorException('No target language given.');
    }
    $audio = ($this->configuration['output_format'] ?? 'mp3') === 'wav'
      ? new AudioFile(self::wav(), 'audio/wav', 'dubbed.wav')
      : new AudioFile(self::mp3(), 'audio/mpeg', 'dubbed.mp3');
    return new SpeechToSpeechOutput([$audio], ['language' => $language], [
      'source_language' => 'en',
      'target_language' => $language,
      'transcript' => str_contains($name, 'markup') ? 'Welcome to <b>Drupal</b>.' : self::TRANSCRIPT,
      'translation' => self::TRANSLATIONS[$language],
    ]);
  }

  /**
   * Generates a quarter second of a 440 Hz tone as WAV.
   *
   * @return string
   *   The WAV file.
   */
  public static function wav(): string {
    $rate = 8000;
    $data = '';
    for ($i = 0; $i < $rate / 4; $i++) {
      $data .= pack('v', (int) round(sin(2 * M_PI * 440 * $i / $rate) * 8000) & 0xFFFF);
    }
    // The RIFF header: 16-bit mono PCM.
    $size = strlen($data);
    return pack('A4VA4A4VvvVVvvA4V', 'RIFF', 36 + $size, 'WAVE', 'fmt ', 16, 1, 1, $rate, $rate * 2, 2, 16, 'data', $size) . $data;
  }

  /**
   * Generates a quarter second of silence as MP3.
   *
   * @return string
   *   Ten MPEG-1 Layer III frames: 128 kb/s, 44.1 kHz, mono, all zero.
   */
  public static function mp3(): string {
    return str_repeat("\xFF\xFB\x90\xC0" . str_repeat("\0", 413), 10);
  }

}
