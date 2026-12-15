<?php

declare(strict_types=1);

namespace Drupal\flowdrop_workflow_executor\Service;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\flowdrop\DTO\Tool\ToolPlan;
use Drupal\flowdrop\DTO\Tool\ToolPlanBinding;
use Drupal\flowdrop\DTO\Tool\ToolRef;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use Drupal\flowdrop_workflow_executor\Exception\ToolBindingRefusedException;

/**
 * Default {@see ToolBindingAuthorizerInterface} implementation.
 *
 * Two kinds of caller exist. A **parent run** forwarding the tools wired to
 * its Run Workflow node needs no permission: the parent's author already had
 * edit access to wire them. But "I am a parent" is a claim any code can make,
 * so it is VERIFIED, not trusted: the provenance must name a parent pipeline
 * the caller's parent context also names, that pipeline must belong to the
 * workflow the provenance names, its stored plan must have an entry for the
 * forwarding node, and every forwarded reference must be one that entry
 * granted. A parent can forward exactly what its plan gave it, nothing else.
 *
 * Every **other caller** binds on the acting user's authority: the user holds
 * the permission and may view each workflow a bound reference points into.
 * The permission alone would let a caller execute any node of any workflow by
 * id; the access check keeps it to workflows the user could open anyway.
 *
 * @internal
 */
final class ToolBindingAuthorizer implements ToolBindingAuthorizerInterface {

  /**
   * Constructs a ToolBindingAuthorizer.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\Core\Session\AccountProxyInterface $currentUser
   *   The acting user.
   */
  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly AccountProxyInterface $currentUser,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function authorize(ToolPlanBinding $binding, array $parentContext = []): ToolPlanBinding {
    if ($binding->boundBy() === ToolPlan::BOUND_BY_PARENT) {
      $this->assertParentClaim($binding, $parentContext);
      return $binding;
    }

    if (!$this->currentUser->hasPermission(self::PERMISSION)) {
      throw new ToolBindingRefusedException(sprintf(
        'Binding tools to a workflow execution requires the "%s" permission.',
        self::PERMISSION,
      ));
    }
    foreach ($binding->refs as $ref) {
      if ($ref->isExternal()) {
        $this->assertMayViewWorkflow((string) $ref->workflowId, $ref);
      }
    }
    if ($binding->boundBy() === ToolPlan::BOUND_BY_API && !isset($binding->provenance['uid'])) {
      return $binding->withProvenance('uid', (int) $this->currentUser->id());
    }
    return $binding;
  }

  /**
   * Verifies a `parent` provenance against the parent run it names.
   *
   * @param \Drupal\flowdrop\DTO\Tool\ToolPlanBinding $binding
   *   The binding claiming parent provenance.
   * @param array<string, mixed> $parentContext
   *   The caller's parent context.
   *
   * @throws \Drupal\flowdrop_workflow_executor\Exception\ToolBindingRefusedException
   */
  private function assertParentClaim(ToolPlanBinding $binding, array $parentContext): void {
    $workflowId = $binding->provenance['workflow_id'] ?? NULL;
    $nodeId = $binding->provenance['node_id'] ?? NULL;
    $executionId = $binding->provenance['execution_id'] ?? NULL;
    if (!is_string($workflowId) || $workflowId === '' || !is_string($nodeId) || $nodeId === '' || !is_string($executionId) || $executionId === '') {
      throw new ToolBindingRefusedException('A parent tool binding must name the parent workflow, node and execution.');
    }
    $claimedParent = $parentContext['parent_pipeline_id'] ?? NULL;
    if (!is_scalar($claimedParent) || (string) $claimedParent !== $executionId) {
      throw new ToolBindingRefusedException('A parent tool binding must come from the parent run it names.');
    }
    $pipeline = $this->entityTypeManager->getStorage('flowdrop_pipeline')->load($executionId);
    if (!$pipeline instanceof FlowDropPipelineRuntimeInterface || $pipeline->getWorkflowId() !== $workflowId) {
      throw new ToolBindingRefusedException(sprintf('Parent run %s does not belong to workflow "%s".', $executionId, $workflowId));
    }
    $stored = $pipeline->getToolPlan();
    $granted = $stored === NULL ? [] : ToolPlan::fromArray($stored)->getRefs($nodeId);
    if ($granted === []) {
      throw new ToolBindingRefusedException(sprintf('Parent run %s granted node "%s" no tools to forward.', $executionId, $nodeId));
    }
    // What the parent's plan gave the forwarding node, in the form it
    // forwards: its own nodes become external refs into the parent workflow;
    // refs that were already external are forwarded as they are.
    $allowed = [];
    foreach ($granted as $ref) {
      $allowed[$ref->isExternal() ? $ref->invokerId() : $workflowId . '::' . $ref->nodeId] = TRUE;
    }
    foreach ($binding->refs as $ref) {
      if (!$ref->isExternal() || !isset($allowed[$ref->invokerId()])) {
        throw new ToolBindingRefusedException(sprintf(
          'Parent run %s did not grant node "%s" the tool "%s".',
          $executionId,
          $nodeId,
          $ref->invokerId(),
        ));
      }
    }
  }

  /**
   * Refuses a reference into a workflow the acting user may not view.
   *
   * @throws \Drupal\flowdrop_workflow_executor\Exception\ToolBindingRefusedException
   */
  private function assertMayViewWorkflow(string $workflowId, ToolRef $ref): void {
    $workflow = $this->entityTypeManager->getStorage('flowdrop_workflow')->load($workflowId);
    if (!$workflow instanceof WorkflowDefinitionInterface || !$workflow->access('view', $this->currentUser)) {
      throw new ToolBindingRefusedException(sprintf(
        'Bound tool "%s" points into workflow "%s", which you may not use.',
        $ref->nodeId,
        $workflowId,
      ));
    }
  }

}
