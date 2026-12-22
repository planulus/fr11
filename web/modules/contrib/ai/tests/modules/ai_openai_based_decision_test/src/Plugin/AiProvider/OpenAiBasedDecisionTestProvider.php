<?php

declare(strict_types=1);

namespace Drupal\ai_openai_based_decision_test\Plugin\AiProvider;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ai\Attribute\AiProvider;
use Drupal\ai\Base\OpenAiBasedProviderClientBase;
use Drupal\ai\Enum\AiModelCapability;
use Drupal\ai\OperationType\Decision\DecisionInterface;

/**
 * An OpenAI-based provider that opts in to the decision operation.
 *
 * It adds nothing to the decision operation of the base class, so the
 * Decision provider contract runs against the base class itself.
 */
#[AiProvider(
  id: 'openai_based_decision_test',
  label: new TranslatableMarkup('OpenAI-based Decision test'),
)]
final class OpenAiBasedDecisionTestProvider extends OpenAiBasedProviderClientBase implements DecisionInterface {

  /**
   * The model that supports the decision operation.
   */
  public const MODEL_ID = 'test-decision-model';

  /**
   * {@inheritdoc}
   */
  public function getSupportedOperationTypes(): array {
    return ['decision'];
  }

  /**
   * {@inheritdoc}
   */
  public function isUsable(?string $operation_type = NULL, array $capabilities = []): bool {
    if (!parent::isUsable($operation_type, $capabilities)) {
      return FALSE;
    }
    return $capabilities === [] || $this->getConfiguredModels($operation_type, $capabilities) !== [];
  }

  /**
   * {@inheritdoc}
   */
  public function getConfiguredModels(?string $operation_type = NULL, array $capabilities = []): array {
    if ($operation_type !== NULL && $operation_type !== 'decision') {
      return [];
    }
    // Unknown capabilities are features no model has.
    foreach ($capabilities as $capability) {
      if (!$capability instanceof AiModelCapability) {
        return [];
      }
    }
    return $this->getDecisionModels($capabilities);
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
  protected function getDecisionModelIds(): array {
    return [self::MODEL_ID];
  }

}
