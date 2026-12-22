<?php

declare(strict_types=1);

namespace Drupal\ai_setup_data_test\Plugin\AiProvider;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ai\Attribute\AiProvider;
use Drupal\ai\Base\AiProviderClientBase;
use Drupal\ai\OperationType\Chat\ChatInput;
use Drupal\ai\OperationType\Chat\ChatInterface;
use Drupal\ai\OperationType\Chat\ChatMessage;
use Drupal\ai\OperationType\Chat\ChatOutput;

/**
 * A provider that recommends a different model once it has an API key.
 *
 * Like a provider that asks its API which models the key can use.
 */
#[AiProvider(
  id: 'setup_data_test',
  label: new TranslatableMarkup('Setup Data Test'),
)]
class SetupDataTestProvider extends AiProviderClientBase implements ChatInterface {

  /**
   * {@inheritdoc}
   */
  public function getSetupData(): array {
    $model = $this->getConfig()->get('api_key') ? 'model-for-key' : 'fallback-model';
    return [
      'key_config_name' => 'api_key',
      'default_models' => [
        'chat' => $model,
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
  public function isUsable(?string $operation_type = NULL, array $capabilities = []): bool {
    return (bool) $this->getConfig()->get('api_key');
  }

  /**
   * {@inheritdoc}
   */
  public function getSupportedOperationTypes(): array {
    return ['chat'];
  }

  /**
   * {@inheritdoc}
   */
  public function setAuthentication(mixed $authentication): void {
  }

  /**
   * {@inheritdoc}
   */
  public function chat(array|string|ChatInput $input, string $model_id, array $tags = []): ChatOutput {
    return new ChatOutput(new ChatMessage('assistant', 'Test'), [], []);
  }

}
