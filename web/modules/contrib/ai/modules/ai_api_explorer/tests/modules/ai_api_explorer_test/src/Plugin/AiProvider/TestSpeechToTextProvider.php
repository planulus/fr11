<?php

declare(strict_types=1);

namespace Drupal\ai_api_explorer_test\Plugin\AiProvider;

use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ai\Attribute\AiProvider;
use Drupal\ai\Base\AiProviderClientBase;
use Drupal\ai\Exception\AiResponseErrorException;
use Drupal\ai\OperationType\SpeechToText\SpeechToTextInput;
use Drupal\ai\OperationType\SpeechToText\SpeechToTextInterface;
use Drupal\ai\OperationType\SpeechToText\SpeechToTextOutput;

/**
 * Transcribes every file as the same two sentences.
 *
 * The "scribe" model honours the response_format configuration like OpenAI
 * Whisper: json, text, verbose_json (with segments), srt and vtt. The "plain"
 * model has no response_format and always returns plain text. A file name
 * with "fail" throws, with "empty" gives no transcript, with "markup"
 * gives a transcript with HTML in it and with "xss" one with markup that
 * runs script. With "less" the first sentence has a "<" that starts no tag,
 * and with "cue" it has subtitle cue tags.
 */
#[AiProvider(
  id: 'ai_api_explorer_test_speech_to_text',
  label: new TranslatableMarkup('Test transcriber'),
)]
final class TestSpeechToTextProvider extends AiProviderClientBase implements SpeechToTextInterface {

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
      'speech_to_text' => [
        'configuration' => [
          'language' => [
            'label' => 'Language',
            'type' => 'string',
            'default' => '',
            'required' => FALSE,
          ],
          'response_format' => [
            'label' => 'Response Format',
            'type' => 'string',
            'default' => 'json',
            'required' => FALSE,
            'constraints' => [
              'options' => ['text', 'json', 'srt', 'verbose_json', 'vtt'],
            ],
          ],
        ],
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getModelSettings(string $model_id, array $generalConfig = []): array {
    if ($model_id === 'plain') {
      unset($generalConfig['response_format']);
    }
    return $generalConfig;
  }

  /**
   * {@inheritdoc}
   */
  public function getConfiguredModels(?string $operation_type = NULL, array $capabilities = []): array {
    return ['scribe' => 'Scribe', 'plain' => 'Plain'];
  }

  /**
   * {@inheritdoc}
   */
  public function isUsable(?string $operation_type = NULL, array $capabilities = []): bool {
    return $operation_type === NULL || $operation_type === 'speech_to_text';
  }

  /**
   * {@inheritdoc}
   */
  public function getSupportedOperationTypes(): array {
    return ['speech_to_text'];
  }

  /**
   * {@inheritdoc}
   */
  public function setAuthentication(mixed $authentication): void {
  }

  /**
   * {@inheritdoc}
   */
  public function speechToText(string|SpeechToTextInput $input, string $model_id, array $tags = []): SpeechToTextOutput {
    $name = $input instanceof SpeechToTextInput ? $input->getFile()->getFilename() : '';
    if (str_contains($name, 'fail')) {
      throw new AiResponseErrorException('The test transcriber could not read the file.');
    }
    $first = 'Welcome to the Drupal AI module.';
    $second = 'This explorer turns text into speech.';
    if (str_contains($name, 'markup')) {
      $first = '<em>Welcome</em> to the <script>alert(1)</script> module.';
    }
    if (str_contains($name, 'xss')) {
      $first = '<script>alert(1)</script> <img src=x onerror=alert(1)> "><svg onload=alert(1)> javascript:alert(1)';
    }
    if (str_contains($name, 'less')) {
      $first = 'Is 3<4 and a<b true?';
    }
    if (str_contains($name, 'cue')) {
      $first = '<v.loud Roger><i>Welcome</i> to the <00:00:01.000><c.yellow>Drupal</c> <font color="red">AI</font> module.</v>';
    }
    if (str_contains($name, 'empty')) {
      $first = $second = '';
    }
    $text = trim($first . ' ' . $second);
    $format = $model_id === 'plain' ? 'json' : ($this->configuration['response_format'] ?? 'json');
    return match ($format) {
      'verbose_json' => new SpeechToTextOutput($text, [
        'task' => 'transcribe',
        'language' => 'english',
        'duration' => 5.5,
        'text' => $text,
        'segments' => $text === '' ? [] : [
          ['id' => 0, 'start' => 0.0, 'end' => 2.0, 'text' => ' ' . $first],
          ['id' => 1, 'start' => 2.0, 'end' => 5.5, 'text' => ' ' . $second],
        ],
      ], []),
      'srt' => new SpeechToTextOutput($text === '' ? '' : "1\n00:00:00,000 --> 00:00:02,000\n$first\n\n2\n00:00:02,000 --> 00:00:05,500\n$second\n", [], []),
      'vtt' => new SpeechToTextOutput($text === '' ? '' : "WEBVTT\n\n00:00:00.000 --> 00:00:02.000\n$first\n\n00:00:02.000 --> 00:00:05.500\n$second\n", [], []),
      default => new SpeechToTextOutput($text, ['text' => $text], []),
    };
  }

}
