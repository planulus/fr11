<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_interrupt\Kernel;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\flowdrop_interrupt\Entity\FlowDropInterruptInterface;
use Drupal\flowdrop_interrupt\Service\ConfirmationGate;
use Drupal\flowdrop_interrupt\Service\InterruptManagerInterface;
use Drupal\flowdrop_job\Constants\JobStatus;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;

/**
 * Pins the confirmation gate on the tool plane, end to end.
 *
 * The dominant use case of the gate: a side-effecting node invoked as a
 * tool by an agent's consumer node. The gate interrupt raised inside
 * ScopedToolInvoker's executeNode() call must escape the invoker (not be
 * flattened into ToolResult::error), bubble through the consumer's
 * process(), and pause the run through the ordinary HITL channel. On
 * approval the orchestrator re-fires the consumer, the SAME tool call is
 * re-issued from checkpointed graph inputs (resume determinism — the
 * design record's keystone assumption 1), the consent matches by args-hash
 * and the tool executes. On decline the tool returns a structured denial
 * result to the consumer and the run COMPLETES — a human saying "no" to
 * one tool call is model-recoverable, never run-fatal.
 *
 * Job-trail honesty: the pause finalizes the recorded tool job as
 * INTERRUPTED, never FAILED, so the trail shows no phantom failure.
 *
 * Covers spec-registry: RT-GATE-5 (declined tool call returns a structured
 * denial; the run continues), RT-GATE-6 (a gate interrupt escaping
 * invokeTool leaves the tool job trail without a phantom failure).
 *
 * @group flowdrop_interrupt
 */
#[Group('flowdrop_interrupt')]
#[RunTestsInSeparateProcesses]
class ConfirmationGateToolPlaneTest extends WorkflowExecutionTestBase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // The gated tool is a logger, and logger now SHIPS `policy: skip`
    // (RT-GATE-15). These cases are about the derivation, so the fixture
    // puts the node type back in the undecided state a pre-2.3 site is in.
    $this->undecideConfirmationPolicy('logger');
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
   * Builds the fixture: a ToolCaller invoking a gated logger tool.
   *
   * The logger tool node carries NO gate override, so its confirmation
   * requirement derives from the plugin's HasSideEffectsInterface.
   *
   * @param string $id
   *   The workflow id.
   */
  private function toolWorkflow(string $id): WorkflowDefinitionInterface {
    $toolNode = $this->node('log_tool', 'logger', ['level' => 'info'], ['name' => 'Logger']);
    // The tool's model-facing name derives from the node label.
    $toolNodeData = is_array($toolNode['data'] ?? NULL) ? $toolNode['data'] : [];
    $toolNodeData['label'] = 'log_tool';
    $toolNode['data'] = $toolNodeData;

    return $this->createStateGraphWorkflow($id, [
      $this->node('caller', 'tool_caller', [
        'tool_name' => 'log_tool',
        'arguments' => ['message' => 'external action via tool'],
      ], ['name' => 'Tool Caller']),
      $toolNode,
    ], [
      $this->edge('log_tool', 'logged', 'caller', 'tool'),
    ]);
  }

  /**
   * Launches the fixture and asserts it paused pre-execution on the gate.
   *
   * Covers spec-registry: RT-GATE-6 — the recorded tool job is INTERRUPTED,
   * never FAILED, and the tool never produced output.
   *
   * @return array{0: \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface, 1: \Drupal\flowdrop_interrupt\Entity\FlowDropInterruptInterface}
   *   The paused pipeline and the pending gate interrupt.
   */
  private function launchToPause(string $workflowId): array {
    $result = $this->launchAndWait($this->toolWorkflow($workflowId));
    $pipeline = $this->loadPipeline($result->pipelineId);
    $this->assertSame(PipelineStatus::Paused->value, $pipeline->getStatus(), $this->jobTrail($pipeline));

    // The consumer's job is the interrupted one — that is what the resume
    // path correlates against.
    $this->assertSame(JobStatus::Interrupted->value, $this->jobStatusForNode($pipeline, 'caller'));

    // Job-trail honesty: the recorded tool-call job is interrupted, not
    // failed, and the tool produced nothing (the gate fired pre-side-effect).
    $toolJob = $this->toolJob($pipeline);
    $this->assertSame(JobStatus::Interrupted->value, $toolJob['status']);
    $this->assertSame([], $toolJob['output']);
    foreach ($pipeline->getJobs() as $job) {
      $this->assertNotSame(JobStatus::Failed->value, $job->getStatus(),
        'No phantom failure anywhere in the trail: ' . $this->jobTrail($pipeline));
    }

    // Exactly ONE gate interrupt exists (the nested catch sites must not
    // persist duplicates), raised for the TOOL node.
    $gates = $this->gateInterrupts();
    $this->assertCount(1, $gates, 'Exactly one gate interrupt for one tool call.');
    $this->assertSame('log_tool', $gates[0]->getNodeId());
    return [$pipeline, $gates[0]];
  }

  /**
   * Approval re-issues the same call; the tool executes and the run ends.
   */
  public function testApprovalResumesAndExecutesTheTool(): void {
    [, $gate] = $this->launchToPause('tool_gate_approve');

    $this->interruptManager()->resolveInterrupt((string) $gate->uuid(), TRUE);

    $pipeline = $this->loadPipeline((string) $gate->getPipelineId());
    $this->assertSame(PipelineStatus::Completed->value, $pipeline->getStatus(), $this->jobTrail($pipeline));

    // The consumer got a successful tool result back.
    $callerOutput = $this->jobOutputForNode($pipeline, 'caller');
    $this->assertSame('log_tool', $callerOutput['called'] ?? NULL);
    $this->assertTrue($callerOutput['success'] ?? FALSE, $this->jobTrail($pipeline));
    $callerResult = $callerOutput['result'] ?? [];
    $this->assertIsArray($callerResult);
    $this->assertTrue((bool) ($callerResult['logged'] ?? FALSE),
      'The resumed call re-issued the SAME tool invocation and it executed.');

    // Trail reconciliation: the paused first attempt was closed out as
    // cancelled (superseded by the re-issued call); the resumed call is its
    // own completed job; nothing is failed or still interrupted.
    $statuses = [];
    foreach ($pipeline->getJobs() as $job) {
      if ($job->getNodeId() === 'log_tool') {
        $statuses[] = $job->getStatus();
      }
    }
    sort($statuses);
    $this->assertSame([JobStatus::Cancelled->value, JobStatus::Completed->value], $statuses, $this->jobTrail($pipeline));
  }

  /**
   * Decline returns a structured denial to the model; the run continues.
   *
   * Covers spec-registry: RT-GATE-5 (declined tool call returns a
   * structured denial ToolResult to the consumer; the run continues).
   */
  public function testDeclineReturnsDenialToTheConsumerAndTheRunContinues(): void {
    [, $gate] = $this->launchToPause('tool_gate_decline');

    $this->interruptManager()->resolveInterrupt((string) $gate->uuid(), FALSE);

    $pipeline = $this->loadPipeline((string) $gate->getPipelineId());
    // Decline is model-recoverable, not run-fatal: the consumer completed.
    $this->assertSame(PipelineStatus::Completed->value, $pipeline->getStatus(), $this->jobTrail($pipeline));
    $this->assertSame(JobStatus::Completed->value, $this->jobStatusForNode($pipeline, 'caller'));

    // The denial came back to the consumer as a structured error result.
    $callerOutput = $this->jobOutputForNode($pipeline, 'caller');
    $this->assertSame('log_tool', $callerOutput['called'] ?? NULL);
    $this->assertFalse($callerOutput['success'] ?? TRUE);
    $callerError = $callerOutput['error'] ?? '';
    $this->assertIsString($callerError);
    $this->assertStringContainsString('declined', $callerError);

    // The tool itself never executed.
    $this->assertEmpty($callerOutput['result'] ?? NULL);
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
   * Finds the recorded tool-invocation job for the log_tool node.
   *
   * @return array{status: string, output: array<string, mixed>}
   *   The tool job's status and output.
   */
  private function toolJob(FlowDropPipelineRuntimeInterface $pipeline): array {
    foreach ($pipeline->getJobs() as $job) {
      if ($job->getNodeId() === 'log_tool' && ($job->getMetadata()['tool_invocation'] ?? FALSE) === TRUE) {
        return ['status' => $job->getStatus(), 'output' => $job->getOutputData()];
      }
    }
    $this->fail('No recorded tool-invocation job for log_tool. Trail: ' . $this->jobTrail($pipeline));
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
