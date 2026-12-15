<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_workflow_executor\Kernel;

use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\flowdrop\DTO\Tool\ToolPlan;
use Drupal\flowdrop\DTO\Tool\ToolPlanBinding;
use Drupal\flowdrop\DTO\Tool\ToolRef;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use Drupal\flowdrop_workflow_executor\Enum\WorkflowExecutionMode;
use Drupal\flowdrop_workflow_executor\Enum\WorkflowExecutionStatus;
use Drupal\flowdrop_workflow_executor\Service\WorkflowExecutionService;
use Drupal\flowdrop_workflow_executor\Service\WorkflowExecutionServiceInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Pins "a workflow takes tools": execute() binds tools to an exposed port.
 *
 * The mirror of WorkflowAsToolTest. There a workflow IS a tool; here a
 * workflow exposes a tool port and receives its tools from the caller — a
 * PHP caller through WorkflowExecutionService::execute(), the door the
 * permission guards. The tool is a node of ANOTHER workflow, referenced by
 * id, and executes inside the child's own pipeline.
 *
 * @group flowdrop_workflow_executor
 */
#[Group('flowdrop_workflow_executor')]
#[RunTestsInSeparateProcesses]
class ToolBindingExecutionTest extends WorkflowExecutionTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   *
   * Same known gap as WorkflowAsToolTest: the calculator's per-property
   * `required: bool` fragments trip the strict config schema checker.
   */
  protected $strictConfigSchema = FALSE;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['user']);
    // The ToolCaller reference processor ships without a node type entity;
    // create one for the fixture (same shape as WorkflowAsToolTest).
    $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_node_type')
      ->create([
        'id' => 'tool_caller',
        'label' => 'Tool Caller',
        'category' => 'tools',
        'enabled' => TRUE,
        'parameters' => [
          'tool' => ['configurable' => FALSE, 'connectable' => TRUE, 'required' => FALSE],
          'tool_name' => ['configurable' => TRUE, 'connectable' => TRUE, 'required' => FALSE],
          'arguments' => ['configurable' => TRUE, 'connectable' => TRUE, 'required' => FALSE],
        ],
        'outputs' => [
          'available_tools' => ['exposed' => TRUE],
          'called' => ['exposed' => TRUE],
          'success' => ['exposed' => TRUE],
          'result' => ['exposed' => TRUE],
          'error' => ['exposed' => TRUE],
        ],
        'executor_plugin' => 'flowdrop_node_processor:tool_caller',
      ])->save();

    // The workflow that OWNS the tool node. It is never run; the child only
    // references its node.
    $toolNode = $this->node('add_a', 'calculator', ['operation' => 'add', 'precision' => 2], [
      'name' => 'Calculator',
      'category' => 'tools',
      'executor_plugin' => 'flowdrop_node_processor:calculator',
    ]);
    $data = is_array($toolNode['data'] ?? NULL) ? $toolNode['data'] : [];
    // The tool's model-facing name derives from the node label.
    $data['label'] = 'add_a';
    $toolNode['data'] = $data;
    $this->createWorkflow('tool_source', [$toolNode], []);
  }

  /**
   * A child that exposes its consumer's tool port as `tools`, unwired.
   *
   * @param string $id
   *   The workflow id.
   * @param string $toolName
   *   The tool the caller asks for.
   */
  private function childWorkflow(string $id, string $toolName = 'add_a'): WorkflowDefinitionInterface {
    $child = $this->createStateGraphWorkflow($id, [
      $this->node('caller', 'tool_caller', [
        'tool_name' => $toolName,
        'arguments' => ['values' => [2, 3]],
      ], ['name' => 'Tool Caller']),
    ], []);
    $child->setInputPorts([
      ['name' => 'tools', 'node_id' => 'caller', 'port' => 'tool'],
    ]);
    $child->save();
    return $child;
  }

  /**
   * The execution service.
   */
  private function executionService(): WorkflowExecutionServiceInterface {
    $service = $this->container->get('flowdrop_workflow_executor.service');
    $this->assertInstanceOf(WorkflowExecutionServiceInterface::class, $service);
    return $service;
  }

  /**
   * A binding of the external calculator to the child's `tools` port.
   */
  private function binding(): ToolPlanBinding {
    return new ToolPlanBinding('tools', [ToolRef::externalNode('tool_source', 'add_a')], [
      'bound_by' => ToolPlan::BOUND_BY_API,
    ]);
  }

  /**
   * A permissioned caller's tools reach the child and run in its pipeline.
   *
   * Covers spec-registry: RT-TOOL-13 (execute() binds tools to an exposed
   * tool port; the external tool executes in the child's pipeline; the run
   * records api provenance with the acting uid).
   */
  public function testBoundExternalToolRunsInsideTheChild(): void {
    // The permission alone is not enough: a bound reference may point only
    // into a workflow the acting user may view.
    $account = $this->setUpCurrentUser([], [WorkflowExecutionService::BIND_TOOLS_PERMISSION, 'view flowdrop_workflow']);
    $child = $this->childWorkflow('child_bound');

    $result = $this->executionService()->execute($child, [], WorkflowExecutionMode::Job, 300, 2000, [], $this->binding());

    $this->assertTrue($result->isSuccess(), (string) $result->getErrorMessage());
    $pipeline = $this->loadPipeline($result->getPipelineId());
    $this->assertSame(PipelineStatus::Completed->value, $pipeline->getStatus(), $this->jobTrail($pipeline));

    // The run record: the consumer got exactly the bound tool, from the API,
    // by this user.
    $stored = $pipeline->getToolPlan();
    $this->assertNotNull($stored);
    $plan = ToolPlan::fromArray($stored);
    $this->assertSame(['tool_source::add_a'], array_map(static fn ($ref): string => $ref->invokerId(), $plan->getRefs('caller')));
    $provenance = $plan->getProvenance('caller');
    $this->assertCount(1, $provenance);
    $this->assertSame(ToolPlan::BOUND_BY_API, $provenance[0]['bound_by']);
    $this->assertSame('tools', $provenance[0]['port']);
    $this->assertSame((int) $account->id(), $provenance[0]['uid']);

    // The consumer saw the tool under its own label and the call returned the
    // calculator's result.
    $output = $this->jobOutputForNode($pipeline, 'caller');
    $this->assertSame('add_a', $output['called'] ?? NULL);
    $this->assertTrue($output['success'] ?? FALSE, json_encode($output) ?: '');
    $resultPayload = $output['result'] ?? NULL;
    $this->assertIsArray($resultPayload);
    $this->assertEquals(5, $resultPayload['result'] ?? NULL);

    // The tool executed INSIDE the child's pipeline: recorded as exactly one
    // tool-invocation job there, under its qualified id.
    $toolJobs = array_filter(
      $pipeline->getJobs(),
      static fn ($job) => $job->getNodeId() === 'tool_source::add_a',
    );
    $this->assertCount(1, $toolJobs);
    foreach ($toolJobs as $job) {
      $this->assertTrue($job->getMetadata()['tool_invocation'] ?? FALSE);
    }
  }

  /**
   * Without the permission the binding is refused and nothing runs.
   *
   * Covers spec-registry: RT-TOOL-13 (the bind-tools permission guards the
   * API door).
   */
  public function testBindingWithoutThePermissionIsRefused(): void {
    $this->setUpCurrentUser();
    $child = $this->childWorkflow('child_denied');

    $result = $this->executionService()->execute($child, [], WorkflowExecutionMode::Job, 300, 2000, [], $this->binding());

    $this->assertSame(WorkflowExecutionStatus::Failed, $result->getStatus());
    $this->assertStringContainsString(WorkflowExecutionService::BIND_TOOLS_PERMISSION, (string) $result->getErrorMessage());
    $pipelines = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_pipeline')
      ->getQuery()->accessCheck(FALSE)->count()->execute();
    $this->assertSame(0, (int) $pipelines, 'A refused binding creates no run.');
  }

  /**
   * Claiming parent provenance without a parent run behind it is refused.
   *
   * "I am a parent" is a claim any code can make, so it is verified against
   * the parent run it names, not trusted: with no permission and no real
   * parent, the binding is refused and nothing runs.
   *
   * Covers spec-registry: RT-TOOL-13 (parent provenance is verified, not
   * trusted).
   */
  public function testForgedParentClaimIsRefused(): void {
    $this->setUpCurrentUser();
    $child = $this->childWorkflow('child_forged');
    $forged = new ToolPlanBinding('tools', [ToolRef::externalNode('tool_source', 'add_a')], [
      'bound_by' => ToolPlan::BOUND_BY_PARENT,
      'workflow_id' => 'tool_source',
      'node_id' => 'caller',
      'execution_id' => '999999',
    ]);

    $result = $this->executionService()->execute($child, [], WorkflowExecutionMode::Job, 300, 2000, [], $forged);

    $this->assertSame(WorkflowExecutionStatus::Failed, $result->getStatus());
    $this->assertStringContainsString('parent', (string) $result->getErrorMessage());
    $pipelines = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_pipeline')
      ->getQuery()->accessCheck(FALSE)->count()->execute();
    $this->assertSame(0, (int) $pipelines, 'A refused claim creates no run.');
  }

  /**
   * An exposed tool port nobody bound runs with an empty tool set.
   *
   * DF9 D3: the component stays runnable from the editor and by direct
   * callers; the run record says `bound_by: none` for the port.
   *
   * Covers spec-registry: RT-TOOL-14 (unbound tool port runs empty).
   */
  public function testUnboundToolPortRunsEmpty(): void {
    $this->setUpCurrentUser();
    $child = $this->childWorkflow('child_unbound');

    $result = $this->executionService()->execute($child);

    $this->assertTrue($result->isSuccess(), (string) $result->getErrorMessage());
    $pipeline = $this->loadPipeline($result->getPipelineId());
    $stored = $pipeline->getToolPlan();
    $this->assertNotNull($stored);
    $plan = ToolPlan::fromArray($stored);
    $this->assertSame([], $plan->getRefs('caller'));
    $this->assertSame([['bound_by' => ToolPlan::BOUND_BY_NONE, 'port' => 'tools']], $plan->getProvenance('caller'));

    $output = $this->jobOutputForNode($pipeline, 'caller');
    $this->assertSame([], $output['available_tools'] ?? NULL);
    $this->assertFalse($output['success'] ?? TRUE, 'No tool to call: the caller reports the unknown tool, the run still completes.');
  }

  /**
   * A binding to a port the child does not expose as a tool port fails the run.
   *
   * Covers spec-registry: RT-TOOL-13 (binding to a non-tool port refused).
   */
  public function testBindingToAnUnknownPortFailsTheRun(): void {
    $this->setUpCurrentUser([], [WorkflowExecutionService::BIND_TOOLS_PERMISSION, 'view flowdrop_workflow']);
    $child = $this->childWorkflow('child_badport');
    $binding = new ToolPlanBinding('nope', [ToolRef::externalNode('tool_source', 'add_a')], ['bound_by' => ToolPlan::BOUND_BY_API]);

    $result = $this->executionService()->execute($child, [], WorkflowExecutionMode::Job, 300, 2000, [], $binding);

    $this->assertSame(WorkflowExecutionStatus::Failed, $result->getStatus());
  }

}
