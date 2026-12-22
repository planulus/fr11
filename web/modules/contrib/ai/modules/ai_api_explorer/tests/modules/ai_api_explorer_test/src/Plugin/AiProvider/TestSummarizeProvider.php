<?php

declare(strict_types=1);

namespace Drupal\ai_api_explorer_test\Plugin\AiProvider;

use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ai\Attribute\AiProvider;
use Drupal\ai\Base\AiProviderClientBase;
use Drupal\ai\OperationType\Summarization\SummarizationInput;
use Drupal\ai\OperationType\Summarization\SummarizationInterface;
use Drupal\ai\OperationType\Summarization\SummarizationOutput;

/**
 * Summarizes by keeping the first sentence, or bullets with instructions.
 *
 * Instructions that mention bullets give one bullet per sentence, up to
 * three. The text "empty" gives an empty summary and "fail" throws.
 */
#[AiProvider(
  id: 'ai_api_explorer_test_summarize',
  label: new TranslatableMarkup('Test summarizer'),
)]
final class TestSummarizeProvider extends AiProviderClientBase implements SummarizationInterface {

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
    return [];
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
    return ['first' => 'First sentence'];
  }

  /**
   * {@inheritdoc}
   */
  public function isUsable(?string $operation_type = NULL, array $capabilities = []): bool {
    return $operation_type === NULL || $operation_type === 'summarize';
  }

  /**
   * {@inheritdoc}
   */
  public function getSupportedOperationTypes(): array {
    return ['summarize'];
  }

  /**
   * {@inheritdoc}
   */
  public function setAuthentication(mixed $authentication): void {
  }

  /**
   * {@inheritdoc}
   */
  public function summarize(string|array|SummarizationInput $input, string $model_id, array $tags = []): SummarizationOutput {
    $input = $input instanceof SummarizationInput ? $input : new SummarizationInput(is_array($input) ? (string) reset($input) : $input);
    $text = trim($input->getText());
    if ($text === 'fail') {
      throw new \RuntimeException('The test summarizer is out of quota.');
    }
    $sentences = $text === 'empty' ? [''] : preg_split('/(?<=[.!?])\s+/u', $text);
    if (str_contains(strtolower((string) $input->getPrompt()), 'bullet')) {
      $summary = implode("\n", array_map(fn (string $sentence) => '• ' . $sentence, array_slice($sentences, 0, 3)));
    }
    else {
      $summary = $sentences[0];
    }
    return new SummarizationOutput($summary, ['summary' => $summary], []);
  }

}
