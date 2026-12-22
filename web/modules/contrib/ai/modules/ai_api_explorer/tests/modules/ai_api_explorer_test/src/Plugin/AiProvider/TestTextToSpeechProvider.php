<?php

declare(strict_types=1);

namespace Drupal\ai_api_explorer_test\Plugin\AiProvider;

use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ai\Attribute\AiProvider;
use Drupal\ai\Base\AiProviderClientBase;
use Drupal\ai\Exception\AiResponseErrorException;
use Drupal\ai\OperationType\GenericType\AudioFile;
use Drupal\ai\OperationType\TextToSpeech\TextToSpeechInput;
use Drupal\ai\OperationType\TextToSpeech\TextToSpeechInterface;
use Drupal\ai\OperationType\TextToSpeech\TextToSpeechOutput;

/**
 * Speaks every text with a short sample, whatever voice is asked for.
 *
 * Like OpenAI, it lists one set of voices for both models, and calls every
 * format audio/mpeg. The text "fail" fails, the text "empty" returns no
 * audio, and the voice "verse" fails on the studio model.
 */
#[AiProvider(
  id: 'ai_api_explorer_test_text_to_speech',
  label: new TranslatableMarkup('Test speaker'),
)]
final class TestTextToSpeechProvider extends AiProviderClientBase implements TextToSpeechInterface {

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
      'text_to_speech' => [
        'configuration' => [
          'voice' => [
            'label' => 'Voice',
            'type' => 'string',
            'default' => 'alloy',
            'required' => TRUE,
            'constraints' => ['options' => ['alloy', 'ballad', 'nova', 'onyx', 'verse']],
          ],
          'response_format' => [
            'label' => 'Response Format',
            'type' => 'string',
            'default' => 'mp3',
            'required' => FALSE,
            'constraints' => ['options' => ['mp3', 'opus', 'aac', 'flac', 'wav', 'pcm']],
          ],
        ],
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getModelSettings(string $model_id, array $generalConfig = []): array {
    return $generalConfig;
  }

  /**
   * {@inheritdoc}
   */
  public function getConfiguredModels(?string $operation_type = NULL, array $capabilities = []): array {
    return ['tts-1' => 'tts-1', 'studio' => 'Studio'];
  }

  /**
   * {@inheritdoc}
   */
  public function isUsable(?string $operation_type = NULL, array $capabilities = []): bool {
    return $operation_type === NULL || $operation_type === 'text_to_speech';
  }

  /**
   * {@inheritdoc}
   */
  public function getSupportedOperationTypes(): array {
    return ['text_to_speech'];
  }

  /**
   * {@inheritdoc}
   */
  public function setAuthentication(mixed $authentication): void {
  }

  /**
   * {@inheritdoc}
   */
  public function textToSpeech(string|TextToSpeechInput $input, string $model_id, array $tags = []): TextToSpeechOutput {
    $text = $input instanceof TextToSpeechInput ? $input->getText() : $input;
    $voice = (string) ($this->configuration['voice'] ?? 'alloy');
    if ($text === 'fail') {
      throw new AiResponseErrorException('The test speaker failed.');
    }
    if ($voice === 'verse' && $model_id === 'studio') {
      throw new AiResponseErrorException('Verse is busy.');
    }
    if ($text === 'empty') {
      return new TextToSpeechOutput([], ['voice' => $voice], []);
    }
    $binary = (string) file_get_contents(dirname(__DIR__, 3) . '/assets/sample.wav');
    return new TextToSpeechOutput([new AudioFile($binary, 'audio/mpeg', 'test.mp3')], ['voice' => $voice], []);
  }

}
