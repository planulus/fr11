<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_workflow_executor\Kernel;

use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\flowdrop\Constants\ReservedName;
use Drupal\flowdrop\DTO\Tool\ToolPlan;
use Drupal\flowdrop_interrupt\Entity\FlowDropInterruptInterface;
use Drupal\flowdrop_interrupt\Service\ConfirmationGate;
use Drupal\flowdrop_interrupt\Service\InterruptManagerInterface;
use Drupal\flowdrop_job\Constants\JobStatus;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use Drupal\flowdrop_workflow_executor\Exception\WorkflowLaunchException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Pins "a workflow takes tools" from the canvas: a parent wires tools in.
 *
 * The mirror of WorkflowAsToolTest. There a workflow IS a tool; here the
 * parent places a Run Workflow node for a child that exposes a tool port and
 * wires its own tool nodes into that port. The Run Workflow node forwards the
 * wired set as the child's tool binding; the tools execute inside the child's
 * pipeline; a tool input wired from another parent node is snapshotted at
 * bind time and the child sees the pinned value, never a model-supplied one.
 *
 * @group flowdrop_workflow_executor
 */
#[Group('flowdrop_workflow_executor')]
#[RunTestsInSeparateProcesses]
class ToolsIntoWorkflowTest extends WorkflowExecutionTestBase {

  /**
   * {@inheritdoc}
   *
   * Same known gap as WorkflowAsToolTest: per-property `required: bool`
   * fragments in plugin schemas trip the strict config schema checker.
   */
  protected $strictConfigSchema = FALSE;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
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
  }

  /**
   * A child agent: one ToolCaller whose tool port is exposed as `tools`.
   *
   * @param string $id
   *   The workflow id.
   * @param string $toolName
   *   The tool the caller invokes.
   * @param array<string, mixed> $arguments
   *   The (model-supplied) arguments.
   * @param bool $exposeToolPort
   *   Whether to expose the tool port at all.
   */
  private function childAgent(string $id, string $toolName, array $arguments, bool $exposeToolPort = TRUE): WorkflowDefinitionInterface {
    $child = $this->createStateGraphWorkflow($id, [
      $this->node('caller', 'tool_caller', [
        'tool_name' => $toolName,
        'arguments' => $arguments,
      ], ['name' => 'Tool Caller']),
    ], []);
    if ($exposeToolPort) {
      $child->setInputPorts([
        ['name' => 'tools', 'node_id' => 'caller', 'port' => 'tool'],
      ]);
    }
    $child->setOutputPorts([
      ['name' => 'called', 'node_id' => 'caller', 'port' => 'called'],
      ['name' => 'success', 'node_id' => 'caller', 'port' => 'success'],
    ]);
    $child->save();

    // The node type that makes the child placeable on a canvas — today this
    // is the manual step (no auto-sync from workflow save yet). Its `tool`
    // parameter is the reserved tool port the Run Workflow node publishes for
    // a tool-typed exposure.
    $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_node_type')
      ->create([
        'id' => 'workflow_' . $id,
        'label' => 'Run ' . $id,
        'category' => 'tools',
        'enabled' => TRUE,
        'parameters' => [
          'tool' => ['configurable' => FALSE, 'connectable' => TRUE, 'required' => FALSE],
        ],
        'outputs' => [
          'called' => ['exposed' => TRUE],
          'success' => ['exposed' => TRUE],
        ],
        'executor_plugin' => 'flowdrop_workflow_executor:flowdrop_workflow:' . $id,
      ])->save();
    return $child;
  }

  /**
   * A node relabelled so its model-facing tool name is its id.
   *
   * @param array<string, mixed> $node
   *   The node array.
   *
   * @return array<string, mixed>
   *   The relabelled node.
   */
  private function labelled(array $node): array {
    $data = is_array($node['data'] ?? NULL) ? $node['data'] : [];
    $data['label'] = is_string($node['id'] ?? NULL) ? $node['id'] : '';
    $node['data'] = $data;
    return $node;
  }

  /**
   * The child pipeline a parent run spawned.
   */
  private function childPipelineOf(FlowDropPipelineRuntimeInterface $parent): FlowDropPipelineRuntimeInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('flowdrop_pipeline');
    $ids = $storage->getQuery()->accessCheck(FALSE)
      ->condition('parent_pipeline_id', (int) $parent->id())
      ->execute();
    $this->assertCount(1, $ids, 'Exactly one child pipeline was spawned.');
    $storage->resetCache(array_values($ids));
    $child = $storage->load((string) reset($ids));
    $this->assertInstanceOf(FlowDropPipelineRuntimeInterface::class, $child);
    return $child;
  }

  /**
   * The parent's wired tools reach the child; a wired input arrives pinned.
   *
   * Parent: `feeder` (text_input, "ground truth") -> `log_tool.message`
   * (data), `log_tool` and `calc_tool` -> `child.tool` (tool edges). The
   * child's ToolCaller asks for `log_tool` with a model-supplied message.
   *
   * Covers spec-registry: RT-TOOL-13 (a Run Workflow node forwards its wired
   * set as the child's binding, with parent provenance; the tools execute in
   * the child's pipeline; a parent-wired tool input is pinned and wins over
   * the model; the feeding node is scheduled before the forwarding node).
   */
  public function testParentWiredToolsReachTheChildWithPinnedInputs(): void {
    $this->childAgent('agent_child', 'log_tool', ['message' => 'model-supplied']);

    $parent = $this->createStateGraphWorkflow('agent_parent', [
      $this->node('feeder', 'text_input', ['defaultValue' => 'ground truth'], ['name' => 'Text Input']),
      $this->labelled($this->node('log_tool', 'logger', [
        'level' => 'info',
        ReservedName::REQUIRES_CONFIRMATION => FALSE,
      ], ['name' => 'Logger'])),
      $this->labelled($this->node('calc_tool', 'calculator', ['operation' => 'add', 'precision' => 2], ['name' => 'Calculator'])),
      $this->node('child', 'workflow_agent_child', [], ['name' => 'Run agent']),
    ], [
      $this->edge('feeder', 'text', 'log_tool', 'message'),
      $this->edge('log_tool', 'logged', 'child', 'tool'),
      $this->edge('calc_tool', 'result', 'child', 'tool'),
    ]);

    $result = $this->launchAndWait($parent);
    $parentPipeline = $this->loadPipeline($result->pipelineId);
    $this->assertSame(PipelineStatus::Completed->value, $result->status, $this->jobTrail($parentPipeline));

    // The parent's plan: the Run Workflow node is the consumer of both tools,
    // and log_tool's `message` is recorded as fed by feeder.text.
    $parentPlan = ToolPlan::fromArray($parentPipeline->getToolPlan() ?? []);
    $this->assertSame(['log_tool', 'calc_tool'], array_map(static fn ($ref): string => $ref->invokerId(), $parentPlan->getRefs('child')));
    $this->assertSame(['message' => [['node_id' => 'feeder', 'port' => 'text']]], $parentPlan->getRefs('child')[0]->connected);

    // D9 scheduling: the forwarding node depends on the node feeding its
    // tool's wired input, although no authored edge connects them.
    $childJob = NULL;
    foreach ($parentPipeline->getJobs() as $job) {
      if ($job->getNodeId() === 'child') {
        $childJob = $job;
      }
    }
    $this->assertNotNull($childJob);
    $dependencyNodeIds = array_map(static fn ($job) => $job->getNodeId(), $childJob->getDependentJobs());
    $this->assertContains('feeder', $dependencyNodeIds, 'The Run Workflow node waits for the node feeding its tool\'s wired input.');

    // The child run: bound by the parent, exactly these two tools, external.
    $childPipeline = $this->childPipelineOf($parentPipeline);
    $this->assertSame(PipelineStatus::Completed->value, $childPipeline->getStatus(), $this->jobTrail($childPipeline));
    $childPlan = ToolPlan::fromArray($childPipeline->getToolPlan() ?? []);
    $this->assertSame(
      ['agent_parent::log_tool', 'agent_parent::calc_tool'],
      array_map(static fn ($ref): string => $ref->invokerId(), $childPlan->getRefs('caller')),
    );
    $provenance = $childPlan->getProvenance('caller');
    $this->assertCount(1, $provenance);
    $this->assertSame(ToolPlan::BOUND_BY_PARENT, $provenance[0]['bound_by']);
    $this->assertSame('agent_parent', $provenance[0]['workflow_id']);
    $this->assertSame('child', $provenance[0]['node_id']);
    $this->assertSame((string) $parentPipeline->id(), $provenance[0]['execution_id']);
    // The snapshot: the pinned value rides on the forwarded ref.
    $this->assertSame(['message' => 'ground truth'], $childPlan->getRefs('caller')[0]->pinnedArgs);

    // The child's consumer saw exactly the two tools and the call succeeded.
    $output = $this->jobOutputForNode($childPipeline, 'caller');
    $names = [];
    foreach (is_array($output['available_tools'] ?? NULL) ? $output['available_tools'] : [] as $tool) {
      $names[] = is_array($tool) && is_string($tool['name'] ?? NULL) ? $tool['name'] : '';
    }
    sort($names);
    $this->assertSame(['calc_tool', 'log_tool'], $names);
    $this->assertTrue($output['success'] ?? FALSE, json_encode($output) ?: '');

    // The pinned `message` is what the tool ran with — never the model's —
    // and the tool ran INSIDE the child's pipeline, recorded there.
    $toolJobs = array_values(array_filter(
      $childPipeline->getJobs(),
      static fn ($job) => $job->getNodeId() === 'agent_parent::log_tool',
    ));
    $this->assertCount(1, $toolJobs);
    $this->assertTrue($toolJobs[0]->getMetadata()['tool_invocation'] ?? FALSE);
    $this->assertSame('ground truth', $toolJobs[0]->getInputData()['message'] ?? NULL);
    // And the model never saw `message` as something it could fill.
    $definition = NULL;
    foreach (is_array($output['available_tools'] ?? NULL) ? $output['available_tools'] : [] as $tool) {
      if (is_array($tool) && ($tool['name'] ?? '') === 'log_tool') {
        $definition = $tool;
      }
    }
    $this->assertNotNull($definition);
    $schema = is_array($definition['input_schema'] ?? NULL) ? $definition['input_schema'] : [];
    $schemaProperties = $schema['properties'] ?? [];
    $this->assertIsArray($schemaProperties);
    $this->assertArrayNotHasKey('message', $schemaProperties, 'A pinned input is withheld from the model.');

    // The parent's job trail links to the child's run.
    $this->assertInstanceOf(FlowDropPipelineInterface::class, $childPipeline);
    $this->assertSame((string) $parentPipeline->id(), $childPipeline->getParentPipelineId());
  }

  /**
   * A gated forwarded tool pauses the CHILD run, and approval resumes it.
   *
   * The logger tool's confirmation policy is undecided, so the gate derives
   * from its side-effect marker. The pause belongs to the run that invokes
   * the tool — the child — never to the parent's pipeline (DF9 D4).
   *
   * Covers spec-registry: RT-TOOL-13 (a forwarded gated tool pauses the
   * child; the ledger's claim-after-return still lets the approved call run).
   */
  public function testGatedForwardedToolPausesTheChildAndResumes(): void {
    $this->undecideConfirmationPolicy('logger');
    $this->childAgent('gated_child', 'log_tool', ['message' => 'external action']);

    $parent = $this->createStateGraphWorkflow('gated_parent', [
      $this->labelled($this->node('log_tool', 'logger', ['level' => 'info'], ['name' => 'Logger'])),
      $this->node('child', 'workflow_gated_child', [], ['name' => 'Run agent']),
    ], [
      $this->edge('log_tool', 'logged', 'child', 'tool'),
    ]);

    $result = $this->launchAndWait($parent);
    $parentPipeline = $this->loadPipeline($result->pipelineId);
    $this->assertSame(PipelineStatus::Paused->value, $parentPipeline->getStatus(), $this->jobTrail($parentPipeline));

    // The child paused on the gate: its consumer job is interrupted and the
    // recorded tool job is interrupted, never failed, with no output.
    $childPipeline = $this->childPipelineOf($parentPipeline);
    $this->assertSame(PipelineStatus::Paused->value, $childPipeline->getStatus(), $this->jobTrail($childPipeline));
    $this->assertSame(JobStatus::Interrupted->value, $this->jobStatusForNode($childPipeline, 'caller'));

    $gates = $this->gateInterrupts();
    $this->assertCount(1, $gates, 'Exactly one gate interrupt for one forwarded tool call.');
    $this->assertSame('gated_parent::log_tool', $gates[0]->getNodeId());
    $this->assertSame((string) $childPipeline->id(), (string) $gates[0]->getPipelineId(), 'The gate belongs to the child run.');

    // Approve: the child resumes, re-issues the SAME call, and completes.
    $this->interruptManager()->resolveInterrupt((string) $gates[0]->uuid(), TRUE);

    $childPipeline = $this->loadPipeline((string) $childPipeline->id());
    $this->assertSame(PipelineStatus::Completed->value, $childPipeline->getStatus(), $this->jobTrail($childPipeline));
    $statuses = [];
    foreach ($childPipeline->getJobs() as $job) {
      if ($job->getNodeId() === 'gated_parent::log_tool') {
        $statuses[] = $job->getStatus();
      }
    }
    sort($statuses);
    $this->assertSame([JobStatus::Cancelled->value, JobStatus::Completed->value], $statuses,
      'The paused attempt is closed out as cancelled and the approved call completed.');
    $output = $this->jobOutputForNode($childPipeline, 'caller');
    $this->assertTrue($output['success'] ?? FALSE, json_encode($output) ?: '');
  }

  /**
   * Tools wired into a child that exposes no tool port are refused at launch.
   *
   * Covers spec-registry: RT-TOOL-13 (forwarding into a portless child is
   * refused).
   */
  public function testToolsIntoChildWithoutToolPortAreRefusedAtLaunch(): void {
    $this->childAgent('portless_child', '', [], FALSE);

    $parent = $this->createStateGraphWorkflow('portless_parent', [
      $this->labelled($this->node('calc_tool', 'calculator', ['operation' => 'add', 'precision' => 2], ['name' => 'Calculator'])),
      $this->node('child', 'workflow_portless_child', [], ['name' => 'Run agent']),
    ], [
      $this->edge('calc_tool', 'result', 'child', 'tool'),
    ]);

    $this->expectException(WorkflowLaunchException::class);
    $this->expectExceptionMessage('exposes no tool port');
    $this->launchAndWait($parent);
  }

  /**
   * Returns all gate interrupts in storage.
   *
   * @return list<\Drupal\flowdrop_interrupt\Entity\FlowDropInterruptInterface>
   *   The gate interrupts.
   */
  private function gateInterrupts(): array {
    $storage = $this->container->get('entity_type.manager')->getStorage('flowdrop_interrupt');
    $ids = $storage->getQuery()->accessCheck(FALSE)->execute();
    $storage->resetCache($ids);
    return array_values(array_filter(
      $storage->loadMultiple($ids),
      fn ($interrupt): bool => $interrupt instanceof FlowDropInterruptInterface
        && isset($interrupt->getContext()[ConfirmationGate::CONTEXT_KEY]),
    ));
  }

  /**
   * Returns the interrupt manager.
   */
  private function interruptManager(): InterruptManagerInterface {
    $manager = $this->container->get('flowdrop_interrupt.manager');
    $this->assertInstanceOf(InterruptManagerInterface::class, $manager);
    return $manager;
  }

}
