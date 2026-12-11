<?php

declare(strict_types=1);

namespace Drupal\ai_eca_interceptor_test\Plugin\AiProvider;

use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ai\Attribute\AiProvider;
use Drupal\ai\Base\AiProviderClientBase;
use Drupal\ai\Exception\AiBadRequestException;
use Drupal\ai\Exception\AiMissingFeatureException;
use Drupal\ai\Exception\AiQuotaException;
use Drupal\ai\Exception\AiRateLimitException;
use Drupal\ai\Exception\AiRequestErrorException;
use Drupal\ai\Exception\AiResponseErrorException;
use Drupal\ai\Exception\AiUnsafePromptException;
use Drupal\ai\OperationType\Chat\ChatInput;
use Drupal\ai\OperationType\Chat\ChatInterface;
use Drupal\ai\OperationType\Chat\ChatMessage;
use Drupal\ai\OperationType\Chat\ChatOutput;

/**
 * Second spoof provider used to verify rerouting and config mutation.
 *
 * Always returns "ECA is the coolest product ever" and supports a simple
 * word-based max_tokens truncation (max_tokens = 4 returns "ECA is the
 * coolest"). Raw output carries provider/model/config/prompt metadata so that
 * kernel tests can make strong assertions.
 */
#[AiProvider(
  id: 'eca_spoof',
  label: new TranslatableMarkup('ECA Spoof'),
)]
class EcaSpoofProvider extends AiProviderClientBase implements ChatInterface {

  public const FIXED_OUTPUT = 'ECA is the coolest product ever';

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
    return [
      'eca-gpt' => 'ECA GPT',
      'eca-gpt-pro' => 'ECA GPT Pro',
      // Never honours THROW: prompts — used as a backup target in failover
      // tests so the same input that made the primary model throw succeeds.
      'eca-safe' => 'ECA Safe',
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function isUsable(?string $operation_type = NULL, array $capabilities = []): bool {
    return TRUE;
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
    $prompt = '';
    if ($input instanceof ChatInput) {
      $messages = $input->getMessages();
      if ($messages && $messages[0] instanceof ChatMessage) {
        $prompt = $messages[0]->getText();
      }
    }
    elseif (is_string($input)) {
      $prompt = $input;
    }

    // Magic prompts for deterministic failure-event testing.
    // A prompt of "THROW:<KIND>" makes the provider throw a specific AI
    // exception. Valid kinds: rate_limit, quota, unsafe, missing_feature,
    // bad_request, response_error, request_error, generic.
    if ($model_id !== 'eca-safe' && str_starts_with($prompt, 'THROW:')) {
      $kind = substr($prompt, strlen('THROW:'));
      match ($kind) {
        'rate_limit' => throw new AiRateLimitException('spoof rate limit'),
        'quota' => throw new AiQuotaException('spoof quota exceeded'),
        'unsafe' => throw new AiUnsafePromptException('spoof unsafe prompt'),
        'missing_feature' => throw new AiMissingFeatureException('spoof missing feature'),
        'bad_request' => throw new AiBadRequestException('spoof bad request'),
        'response_error' => throw new AiResponseErrorException('spoof response error'),
        'request_error' => throw new AiRequestErrorException('spoof request error'),
        default => throw new \RuntimeException('spoof generic failure: ' . $kind),
      };
    }

    $text = self::FIXED_OUTPUT;
    $maxTokens = $this->configuration['max_tokens'] ?? NULL;
    if (is_numeric($maxTokens) && (int) $maxTokens > 0) {
      $words = explode(' ', $text);
      $text = implode(' ', array_slice($words, 0, (int) $maxTokens));
    }

    $trace = [
      'provider_id' => 'eca_spoof',
      'model_id' => $model_id,
      'configuration' => $this->configuration,
      'prompt' => $prompt,
      'effective_text' => $text,
      // Recorded verbatim so tests can assert which tags actually reached the
      // provider after a reroute or failover normalized them.
      'tags' => $tags,
    ];
    return new ChatOutput(new ChatMessage('assistant', $text), $trace, $trace);
  }

}
