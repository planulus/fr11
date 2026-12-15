<?php

declare(strict_types=1);

namespace Drupal\flowdrop_workflow\Event;

use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * Dispatched when a workflow payload is built for the editor or the API.
 *
 * The editor page and the workflow API read surfaces dispatch it after they
 * assemble the keys they own, so another module can publish a key of its own
 * (flowdrop_playground adds `playground`) without flowdrop_workflow knowing
 * the module. Subscribers add keys only: a key the payload already has is
 * never replaced, so the core contract cannot be shadowed.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
final class WorkflowPayloadEvent extends Event {

  /**
   * The keys subscribers added.
   *
   * @var array<string, mixed>
   */
  private array $extras = [];

  public function __construct(
    public readonly WorkflowDefinitionInterface $workflow,
  ) {}

  /**
   * Adds a key to the payload.
   *
   * @param string $key
   *   The payload key.
   * @param mixed $value
   *   Its JSON-encodable value.
   */
  public function add(string $key, mixed $value): void {
    $this->extras[$key] = $value;
  }

  /**
   * Merges the added keys into a payload; the payload's own keys win.
   *
   * @param array<string, mixed> $payload
   *   The payload.
   *
   * @return array<string, mixed>
   *   The payload with the added keys.
   */
  public function applyTo(array $payload): array {
    return $payload + $this->extras;
  }

}
