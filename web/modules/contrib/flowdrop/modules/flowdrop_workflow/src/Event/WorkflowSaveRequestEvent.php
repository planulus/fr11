<?php

declare(strict_types=1);

namespace Drupal\flowdrop_workflow\Event;

use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * Dispatched when the workflow API applies a save request, before the save.
 *
 * The create and update routes dispatch it after the request's own keys
 * (name, nodes, edges, interface, ...) are applied to the entity and before
 * it is validated and saved once. A subscriber that owns a request key of its
 * own (flowdrop_playground owns `playground`) applies it to the entity here,
 * so it is stored in the same save and versioned with the workflow, and
 * reports what is wrong with it as problems, which refuse the whole save
 * with the same 422 shape the structural validator uses. A request without
 * the subscriber's key leaves what it stored untouched.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
final class WorkflowSaveRequestEvent extends Event {

  /**
   * The problems subscribers reported.
   *
   * @var list<array{code: string, message: string, locator: string}>
   */
  private array $problems = [];

  /**
   * Constructs the event.
   *
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The unsaved workflow, request already applied; mutate it to store.
   * @param array<string, mixed> $request
   *   The decoded request body.
   */
  public function __construct(
    public readonly WorkflowDefinitionInterface $workflow,
    public readonly array $request,
  ) {}

  /**
   * Reports a problem that refuses the save.
   *
   * @param string $code
   *   A stable machine code.
   * @param string $message
   *   One sentence for a person.
   * @param string $locator
   *   Where in the request the problem is (e.g. `playground.chat`).
   */
  public function addProblem(string $code, string $message, string $locator): void {
    $this->problems[] = ['code' => $code, 'message' => $message, 'locator' => $locator];
  }

  /**
   * The problems reported.
   *
   * @return list<array{code: string, message: string, locator: string}>
   *   The problems; [] when the save may go ahead.
   */
  public function problems(): array {
    return $this->problems;
  }

}
