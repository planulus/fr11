<?php

declare(strict_types=1);

namespace Drupal\ai_api_explorer_test\Plugin\AiProvider;

use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ai\Attribute\AiProvider;
use Drupal\ai\Base\AiProviderClientBase;
use Drupal\ai\OperationType\Embeddings\EmbeddingsInput;
use Drupal\ai\OperationType\Embeddings\EmbeddingsInterface;
use Drupal\ai\OperationType\Embeddings\EmbeddingsOutput;

/**
 * Embeds text as the counts of the letters a, b and c, plus an image flag.
 *
 * So "a" and "ab" have a cosine similarity of 0.707, and "c" is unrelated
 * to both. The model "letters" reads text only; "pixels" also reads images.
 * The text "fail" throws and "empty" gives an empty vector.
 */
#[AiProvider(
  id: 'ai_api_explorer_test_embeddings',
  label: new TranslatableMarkup('Test embedder'),
)]
final class TestEmbeddingsProvider extends AiProviderClientBase implements EmbeddingsInterface {

  /**
   * The capability value of image embeddings, see #3584853.
   */
  private const IMAGE_CAPABILITY = 'embeddings_image';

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
    foreach ($capabilities as $capability) {
      if ((is_object($capability) ? $capability->value : $capability) === self::IMAGE_CAPABILITY) {
        return ['pixels' => 'Letters and pixels'];
      }
    }
    return ['letters' => 'Letters a, b & c', 'pixels' => 'Letters and pixels'];
  }

  /**
   * {@inheritdoc}
   */
  public function getModelInfo(string $operation_type, string $model_id): array {
    $models = $this->getConfiguredModels($operation_type);
    if (!isset($models[$model_id])) {
      return [];
    }
    return [
      'model_id' => $model_id,
      'label' => $models[$model_id],
      self::IMAGE_CAPABILITY => $model_id === 'pixels',
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function isUsable(?string $operation_type = NULL, array $capabilities = []): bool {
    return $operation_type === NULL || $operation_type === 'embeddings';
  }

  /**
   * {@inheritdoc}
   */
  public function getSupportedOperationTypes(): array {
    return ['embeddings'];
  }

  /**
   * {@inheritdoc}
   */
  public function setAuthentication(mixed $authentication): void {
  }

  /**
   * {@inheritdoc}
   */
  public function embeddings(string|EmbeddingsInput $input, string $model_id, array $tags = []): EmbeddingsOutput {
    $text = is_string($input) ? $input : $input->getPrompt();
    $image = $input instanceof EmbeddingsInput ? $input->getImage() : NULL;
    if ($text === 'fail') {
      throw new \RuntimeException('The test embedder is down.');
    }
    if ($text === 'empty') {
      return new EmbeddingsOutput([], [], []);
    }
    $counts = count_chars(strtolower($text), 1);
    $vector = [
      (float) ($counts[ord('a')] ?? 0),
      (float) ($counts[ord('b')] ?? 0),
      (float) ($counts[ord('c')] ?? 0),
      $image ? 1.0 : 0.0,
    ];
    $tokens = str_word_count($text) + ($image ? 1 : 0);
    return new EmbeddingsOutput($vector, ['data' => [['embedding' => $vector]], 'usage' => ['prompt_tokens' => $tokens]], []);
  }

  /**
   * {@inheritdoc}
   */
  public function maxEmbeddingsInput(string $model_id = ''): int {
    return 1024;
  }

  /**
   * {@inheritdoc}
   */
  public function embeddingsVectorSize(string $model_id): int {
    return 4;
  }

}
