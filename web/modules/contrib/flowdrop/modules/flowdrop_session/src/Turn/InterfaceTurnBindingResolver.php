<?php

declare(strict_types=1);

namespace Drupal\flowdrop_session\Turn;

use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use Psr\Log\LoggerInterface;

/**
 * The shipped binding: the deprecated interface `turn` annotations.
 *
 * A workflow whose interface declares `turn` ports binds through them, with
 * one deprecation notice per workflow and request; any other workflow has
 * no chat. flowdrop_playground decorates this resolver with the workflow's
 * Playground settings, which win whenever they are stored.
 *
 * @internal
 */
final class InterfaceTurnBindingResolver implements TurnBindingResolverInterface {

  /**
   * Workflows the deprecation notice was logged for in this request.
   *
   * @var array<string, true>
   */
  private array $noticed = [];

  /**
   * Constructs the resolver.
   *
   * @param \Psr\Log\LoggerInterface $logger
   *   Takes the deprecation notice.
   */
  public function __construct(
    private readonly LoggerInterface $logger,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function resolve(FlowDropSessionInterface $session, WorkflowDefinitionInterface $workflow): TurnBinding {
    $binding = TurnBinding::fromInterfaceTurn($workflow);
    if (!$binding->isNone()) {
      $this->notice($workflow);
    }
    return $binding;
  }

  /**
   * Logs, once per workflow and request, that `turn` is deprecated.
   *
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow that still declares `turn`.
   */
  private function notice(WorkflowDefinitionInterface $workflow): void {
    $id = (string) $workflow->id();
    if (isset($this->noticed[$id])) {
      return;
    }
    $this->noticed[$id] = TRUE;
    $this->logger->notice('Workflow @workflow binds its chat through `turn` on the workflow interface. That is deprecated in flowdrop:2.7.0 and removed from flowdrop:3.0.0: set the chat up in the workflow\'s Playground settings, or apply the workflow doctor\'s remedy that moves it there. See https://www.drupal.org/project/flowdrop/issues/3592465', [
      '@workflow' => $id,
    ]);
  }

}
