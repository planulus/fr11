<?php

declare(strict_types=1);

namespace Drupal\flowdrop_ai_provider\Service;

use Drupal\ai\Dto\TokenUsageDto;
use Drupal\ai\OperationType\Chat\ChatOutput;
use Drupal\flowdrop_ai_provider\Cost\CostCalculatorInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Builds the usage array that the AI node outputs expose.
 *
 * @internal
 *   Used by the AI node processors of this module. Read the usage from the
 *   node output; to price it, replace flowdrop_ai_provider.cost_calculator.
 */
final class TokenUsageBuilder {

  public function __construct(
    protected readonly CostCalculatorInterface $costCalculator,
    protected readonly LoggerInterface $logger = new NullLogger(),
  ) {
  }

  /**
   * Builds the usage of a chat response.
   *
   * @param \Drupal\ai\OperationType\Chat\ChatOutput $output
   *   The chat response.
   * @param string $provider_id
   *   The AI provider plugin ID.
   * @param string $model_id
   *   The model ID.
   *
   * @return array
   *   The usage, see ::fromTokenUsage().
   */
  public function fromChatOutput(ChatOutput $output, string $provider_id, string $model_id): array {
    return $this->fromTokenUsage($output->getTokenUsage(), $provider_id, $model_id);
  }

  /**
   * Builds the usage from a token usage DTO.
   *
   * @param \Drupal\ai\Dto\TokenUsageDto $token_usage
   *   The token usage reported by the provider.
   * @param string $provider_id
   *   The AI provider plugin ID.
   * @param string $model_id
   *   The model ID.
   *
   * @return array{input: ?int, output: ?int, total: ?int, reasoning: ?int, cached: ?int, cache_write: ?int, cost?: array{input: float, output: float, cached: float, cache_write: float, total: float, currency: string}}
   *   The keys input, output, total, reasoning, cached and cache_write, each
   *   an integer or NULL, plus cost when the cost calculator returns one. The
   *   tool use count of the DTO is not part of the usage.
   */
  public function fromTokenUsage(TokenUsageDto $token_usage, string $provider_id, string $model_id): array {
    return $this->withCost([
      'input' => $token_usage->input,
      'output' => $token_usage->output,
      'total' => $token_usage->total,
      'reasoning' => $token_usage->reasoning,
      'cached' => $token_usage->cached,
      'cache_write' => $token_usage->cachedWrite,
    ], $provider_id, $model_id);
  }

  /**
   * Adds the cost to a usage array.
   *
   * @param array{input: ?int, output: ?int, total: ?int, reasoning: ?int, cached: ?int, cache_write: ?int} $usage
   *   The usage, see ::fromTokenUsage().
   * @param string $provider_id
   *   The AI provider plugin ID.
   * @param string $model_id
   *   The model ID.
   *
   * @return array{input: ?int, output: ?int, total: ?int, reasoning: ?int, cached: ?int, cache_write: ?int, cost?: array{input: float, output: float, cached: float, cache_write: float, total: float, currency: string}}
   *   The usage, with a cost key when the cost calculator returns one. A
   *   usage that reports neither input nor output tokens is not priced, and
   *   a pricing error leaves the cost out.
   */
  private function withCost(array $usage, string $provider_id, string $model_id): array {
    if ($usage['input'] === NULL && $usage['output'] === NULL) {
      return $usage;
    }
    try {
      $cost = $this->costCalculator->calculate($provider_id, $model_id, $usage);
    }
    catch (\Throwable $e) {
      // The AI call has already succeeded and been paid for. The cost is
      // secondary output, so a pricing error must not fail the node.
      $this->logger->error('Could not price the usage of @provider/@model: @message', [
        '@provider' => $provider_id,
        '@model' => $model_id,
        '@message' => $e->getMessage(),
      ]);
      return $usage;
    }
    if (is_array($cost)) {
      $usage['cost'] = $cost;
    }
    return $usage;
  }

  /**
   * Returns the schema of the usage output property.
   *
   * @return array
   *   The JSON schema fragment for the usage key of a node output.
   */
  public static function getOutputSchema(): array {
    $count = ['type' => ['integer', 'null']];
    return [
      'type' => 'object',
      'description' => 'Token usage reported by the AI provider. Each count is null when the provider does not report it. The cost key is present only when a cost calculator prices the call.',
      'properties' => [
        'input' => $count,
        'output' => $count,
        'total' => $count,
        'reasoning' => $count,
        'cached' => $count,
        'cache_write' => $count,
        'cost' => [
          'type' => 'object',
          'description' => 'Estimated cost of the call, in the currency named in the currency key.',
          'properties' => [
            'input' => ['type' => 'number'],
            'output' => ['type' => 'number'],
            'cached' => ['type' => 'number'],
            'cache_write' => ['type' => 'number'],
            'total' => ['type' => 'number'],
            'currency' => ['type' => 'string'],
          ],
        ],
      ],
    ];
  }

}
