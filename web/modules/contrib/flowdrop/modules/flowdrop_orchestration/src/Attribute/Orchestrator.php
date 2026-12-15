<?php

declare(strict_types=1);

namespace Drupal\flowdrop_orchestration\Attribute;

use Drupal\Component\Plugin\Attribute\Plugin;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Attribute for Orchestrator plugins.
 *
 * This attribute provides plugin discovery metadata for FlowDrop orchestrators.
 * Orchestrators handle how workflows are executed (synchronously,
 * asynchronously, with state management, etc.).
 *
 * Example usage:
 * @code
 * #[Orchestrator(
 *   id: "my_orchestrator",
 *   label: new TranslatableMarkup("My Orchestrator"),
 *   description: "Custom orchestrator with special features",
 *   capabilities: ["synchronous_execution", "retry_support"],
 * )]
 * class MyOrchestrator extends OrchestratorPluginBase {
 *   // ...
 * }
 * @endcode
 *
 * @see \Drupal\flowdrop_orchestration\Plugin\Orchestrator\OrchestratorPluginInterface
 * @see \Drupal\flowdrop_orchestration\Plugin\Orchestrator\OrchestratorPluginBase
 *
 * @api
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class Orchestrator extends Plugin {

  /**
   * Constructs a new Orchestrator attribute.
   *
   * @param string $id
   *   The plugin ID (e.g., "synchronous", "asynchronous", "stategraph").
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup $label
   *   The human-readable label for the orchestrator.
   * @param string $description
   *   A description of what this orchestrator does.
   * @param array<int, string> $capabilities
   *   List of capability names this orchestrator supports. Read from the
   *   plugin definition by OrchestratorHelper::hasCapability() — notably
   *   "stateful" (isStateGraph) and "synchronous_execution" (isSynchronous),
   *   which drive engine-dependent behavior such as checkpoint storage
   *   selection. There is no runtime method API for these flags; the
   *   definition list is the single source.
   * @param class-string|null $deriver
   *   (optional) The deriver class for dynamic plugin definitions.
   */
  public function __construct(
    public readonly string $id,
    public readonly TranslatableMarkup $label,
    public readonly string $description = "",
    public readonly array $capabilities = [],
    public readonly ?string $deriver = NULL,
  ) {}

}
