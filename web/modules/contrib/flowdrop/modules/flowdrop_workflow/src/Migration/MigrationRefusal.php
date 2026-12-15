<?php

declare(strict_types=1);

namespace Drupal\flowdrop_workflow\Migration;

/**
 * A single machine-readable reason a migration operation was refused.
 *
 * @api
 */
final readonly class MigrationRefusal {

  /**
   * Constructs a MigrationRefusal.
   *
   * @param string $code
   *   The stable snake_case reason code — one of the
   *   `WorkflowMigrationServiceInterface::*` constants.
   * @param string $message
   *   A human-readable explanation.
   * @param array<string, mixed> $context
   *   Machine-readable context (e.g. `node_id`, `side`, `port`) a caller can
   *   use without parsing the message.
   */
  public function __construct(
    public string $code,
    public string $message,
    public array $context = [],
  ) {}

}
