<?php

namespace Drupal\ai\OperationType\Decision;

use Drupal\ai\Dto\TokenUsageDto;
use Drupal\ai\OperationType\OutputInterface;

/**
 * The output of a decision request.
 */
class DecisionOutput implements OutputInterface {

  /**
   * Constructs a decision output.
   *
   * @param \Drupal\ai\OperationType\Decision\DecisionResponse $normalized
   *   The normalized response.
   * @param mixed $rawOutput
   *   The raw decoded API response.
   * @param mixed $metadata
   *   Metadata such as the resolved model and token usage.
   */
  public function __construct(
    private readonly DecisionResponse $normalized,
    private readonly mixed $rawOutput,
    private readonly mixed $metadata,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getNormalized(): DecisionResponse {
    return $this->normalized;
  }

  /**
   * {@inheritdoc}
   */
  public function getRawOutput(): mixed {
    return $this->rawOutput;
  }

  /**
   * {@inheritdoc}
   */
  public function getMetadata(): mixed {
    return $this->metadata;
  }

  /**
   * Returns usage in the format consumed by AI Logging.
   */
  public function getTokenUsage(): TokenUsageDto {
    return $this->normalized->getUsage();
  }

  /**
   * {@inheritdoc}
   */
  public function toArray(): array {
    return [
      'normalized' => $this->normalized->toArray(),
      'rawOutput' => $this->rawOutput,
      'metadata' => $this->metadata,
    ];
  }

}
