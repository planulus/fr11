<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_workflow_executor\Unit\Service;

use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop\DTO\Tool\ToolPlan;
use Drupal\flowdrop\DTO\Tool\ToolPlanBinding;
use Drupal\flowdrop\DTO\Tool\ToolRef;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use Drupal\flowdrop_workflow_executor\Exception\ToolBindingRefusedException;
use Drupal\flowdrop_workflow_executor\Service\ToolBindingAuthorizer;
use Drupal\flowdrop_workflow_executor\Service\ToolBindingAuthorizerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Prophecy\Prophecy\ObjectProphecy;

/**
 * Pins who may bind tools: a verified parent, or a permissioned viewer.
 *
 * @group flowdrop_workflow_executor
 */
#[Group('flowdrop_workflow_executor')]
#[CoversClass(ToolBindingAuthorizer::class)]
class ToolBindingAuthorizerTest extends UnitTestCase {

  use ProphecyTrait;

  /**
   * The pipeline storage double.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\Core\Entity\EntityStorageInterface>
   */
  private ObjectProphecy $pipelines;

  /**
   * The workflow storage double.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\Core\Entity\EntityStorageInterface>
   */
  private ObjectProphecy $workflows;

  /**
   * The acting user double.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\Core\Session\AccountProxyInterface>
   */
  private ObjectProphecy $user;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->pipelines = $this->prophesize(EntityStorageInterface::class);
    $this->pipelines->load(Argument::any())->willReturn(NULL);
    $this->workflows = $this->prophesize(EntityStorageInterface::class);
    $this->workflows->load(Argument::any())->willReturn(NULL);
    $this->user = $this->prophesize(AccountProxyInterface::class);
    $this->user->id()->willReturn(7);
    $this->user->hasPermission(Argument::any())->willReturn(FALSE);
  }

  /**
   * The authorizer under test.
   */
  private function authorizer(): ToolBindingAuthorizer {
    $etm = $this->prophesize(EntityTypeManagerInterface::class);
    $etm->getStorage('flowdrop_pipeline')->willReturn($this->pipelines->reveal());
    $etm->getStorage('flowdrop_workflow')->willReturn($this->workflows->reveal());
    return new ToolBindingAuthorizer($etm->reveal(), $this->user->reveal());
  }

  /**
   * A parent run whose plan granted the forwarding node exactly these tools.
   *
   * @param string $id
   *   The parent pipeline id.
   * @param string $workflowId
   *   The parent workflow id.
   * @param string $nodeId
   *   The forwarding node id.
   * @param list<string> $grantedNodeIds
   *   The parent-graph nodes the plan granted it.
   */
  private function parentRun(string $id, string $workflowId, string $nodeId, array $grantedNodeIds): void {
    $refs = [];
    foreach ($grantedNodeIds as $grantedNodeId) {
      $refs[] = ToolRef::node($grantedNodeId);
    }
    $plan = (new ToolPlan())->withConsumer($nodeId, $refs, [['bound_by' => ToolPlan::BOUND_BY_EDGES]]);
    $pipeline = $this->prophesize(FlowDropPipelineRuntimeInterface::class);
    $pipeline->getWorkflowId()->willReturn($workflowId);
    $pipeline->getToolPlan()->willReturn($plan->toArray());
    $this->pipelines->load($id)->willReturn($pipeline->reveal());
  }

  /**
   * A parent binding as WorkflowNode forwards it.
   *
   * @param list<\Drupal\flowdrop\DTO\Tool\ToolRef> $refs
   *   The forwarded refs.
   * @param string $executionId
   *   The claimed parent pipeline id.
   * @param string $workflowId
   *   The claimed parent workflow id.
   * @param string $nodeId
   *   The claimed forwarding node id.
   */
  private function parentBinding(array $refs, string $executionId = '11', string $workflowId = 'parent_wf', string $nodeId = 'child'): ToolPlanBinding {
    return new ToolPlanBinding('tools', $refs, [
      'bound_by' => ToolPlan::BOUND_BY_PARENT,
      'workflow_id' => $workflowId,
      'node_id' => $nodeId,
      'execution_id' => $executionId,
    ]);
  }

  /**
   * Without the permission an API binding is refused, and nothing is stamped.
   *
   * Covers spec-registry: RT-TOOL-13 (the bind-tools permission guards the
   * API door).
   */
  public function testApiBindingNeedsThePermission(): void {
    $binding = new ToolPlanBinding('tools', [], ['bound_by' => ToolPlan::BOUND_BY_API]);

    $this->expectException(ToolBindingRefusedException::class);
    $this->expectExceptionMessage(ToolBindingAuthorizerInterface::PERMISSION);
    $this->authorizer()->authorize($binding);
  }

  /**
   * A permissioned API binding is stamped with the acting uid.
   */
  public function testApiBindingIsStampedWithTheActingUser(): void {
    $this->user->hasPermission(ToolBindingAuthorizerInterface::PERMISSION)->willReturn(TRUE);
    $binding = new ToolPlanBinding('tools', [ToolRef::node('local_1')], ['bound_by' => ToolPlan::BOUND_BY_API]);

    $authorized = $this->authorizer()->authorize($binding);

    $this->assertSame(7, $authorized->provenance['uid']);
  }

  /**
   * An external ref into a workflow the user may not view is refused.
   *
   * Covers spec-registry: RT-TOOL-13 (a bound reference is limited to
   * workflows the acting user may view).
   */
  public function testExternalRefNeedsViewAccessToItsWorkflow(): void {
    $this->user->hasPermission(ToolBindingAuthorizerInterface::PERMISSION)->willReturn(TRUE);
    $hidden = $this->prophesize(WorkflowDefinitionInterface::class);
    $hidden->access('view', Argument::any())->willReturn(FALSE);
    $this->workflows->load('secret_wf')->willReturn($hidden->reveal());
    $binding = new ToolPlanBinding('tools', [ToolRef::externalNode('secret_wf', 'n')], ['bound_by' => ToolPlan::BOUND_BY_API]);

    $this->expectException(ToolBindingRefusedException::class);
    $this->expectExceptionMessage('secret_wf');
    $this->authorizer()->authorize($binding);
  }

  /**
   * A viewable external ref passes.
   */
  public function testExternalRefIntoViewableWorkflowPasses(): void {
    $this->user->hasPermission(ToolBindingAuthorizerInterface::PERMISSION)->willReturn(TRUE);
    $open = $this->prophesize(WorkflowDefinitionInterface::class);
    $open->access('view', Argument::any())->willReturn(TRUE);
    $this->workflows->load('open_wf')->willReturn($open->reveal());
    $binding = new ToolPlanBinding('tools', [ToolRef::externalNode('open_wf', 'n')], ['bound_by' => ToolPlan::BOUND_BY_API]);

    $this->assertSame(7, $this->authorizer()->authorize($binding)->provenance['uid']);
  }

  /**
   * A parent claim with no parent context behind it is refused.
   *
   * "I am a parent" is a claim any code can make; without the permission
   * and without a parent run to verify against, it buys nothing.
   *
   * Covers spec-registry: RT-TOOL-13 (parent provenance is verified, not
   * trusted).
   */
  public function testParentClaimWithoutParentContextIsRefused(): void {
    $this->parentRun('11', 'parent_wf', 'child', ['log_tool']);
    $binding = $this->parentBinding([ToolRef::externalNode('parent_wf', 'log_tool')]);

    $this->expectException(ToolBindingRefusedException::class);
    $this->expectExceptionMessage('must come from the parent run it names');
    $this->authorizer()->authorize($binding, []);
  }

  /**
   * A parent claim naming a different run than the caller's context is refused.
   */
  public function testParentClaimMustMatchTheCallersParentRun(): void {
    $this->parentRun('11', 'parent_wf', 'child', ['log_tool']);
    $binding = $this->parentBinding([ToolRef::externalNode('parent_wf', 'log_tool')]);

    $this->expectException(ToolBindingRefusedException::class);
    $this->authorizer()->authorize($binding, ['parent_pipeline_id' => '12']);
  }

  /**
   * A parent may forward exactly what its plan granted the node.
   */
  public function testParentForwardsWhatItsPlanGranted(): void {
    $this->parentRun('11', 'parent_wf', 'child', ['log_tool', 'calc_tool']);
    $binding = $this->parentBinding([
      ToolRef::externalNode('parent_wf', 'log_tool', ['message' => 'pinned']),
      ToolRef::externalNode('parent_wf', 'calc_tool'),
    ]);

    $authorized = $this->authorizer()->authorize($binding, ['parent_pipeline_id' => '11']);

    $this->assertSame($binding, $authorized, 'A verified parent binding is carried as is, no permission needed.');
  }

  /**
   * A parent forwarding a tool its plan did not grant is refused.
   */
  public function testParentCannotForwardAnUngrantedTool(): void {
    $this->parentRun('11', 'parent_wf', 'child', ['log_tool']);
    $binding = $this->parentBinding([
      ToolRef::externalNode('parent_wf', 'log_tool'),
      ToolRef::externalNode('parent_wf', 'delete_everything'),
    ]);

    $this->expectException(ToolBindingRefusedException::class);
    $this->expectExceptionMessage('did not grant node "child" the tool "parent_wf::delete_everything"');
    $this->authorizer()->authorize($binding, ['parent_pipeline_id' => '11']);
  }

  /**
   * A parent claim naming a run of another workflow is refused.
   */
  public function testParentClaimMustNameTheRunsOwnWorkflow(): void {
    $this->parentRun('11', 'other_wf', 'child', ['log_tool']);
    $binding = $this->parentBinding([ToolRef::externalNode('parent_wf', 'log_tool')]);

    $this->expectException(ToolBindingRefusedException::class);
    $this->expectExceptionMessage('does not belong to workflow "parent_wf"');
    $this->authorizer()->authorize($binding, ['parent_pipeline_id' => '11']);
  }

}
