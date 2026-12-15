<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Kernel;

use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\flowdrop_job\Constants\JobStatus;
use Drupal\flowdrop_orchestration\Service\Orchestrator\OrchestratorHelperInterface;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface;
use Drupal\flowdrop_pipeline\Service\FailureRecorderInterface;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * A failure whose message cannot be stored still ends the run (#3592447).
 *
 * A node fails with an exception message that is not valid UTF-8 — a byte
 * cap split a multibyte character, exactly what Text Output did in the
 * report. Before the fix, `markAsFailed()` + save was rejected by the
 * database (MySQL 1366) on `error_message`, the status transition was lost
 * with it, and the pipeline and job stayed `running` forever while
 * `launch(wait: TRUE)` returned `running`. Every engine an inline wait can
 * run is covered: the direct synchronous orchestrator, the synchronous
 * pipeline orchestrator and StateGraph.
 *
 * Covers spec-registry: ERR-14 (a failure message is always storable)
 * Covers spec-registry: ERR-15 (failure recording is fail-safe)
 * Covers spec-registry: MAN-23 (an inline wait never reports a live status)
 *
 * @group flowdrop_runtime
 */
#[Group('flowdrop_runtime')]
#[RunTestsInSeparateProcesses]
class UnstorableFailureMessageTest extends WorkflowExecutionTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['flowdrop_runtime_test'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_node_type')
      ->create([
        'id' => 'failing_node',
        'label' => 'Failing Node',
        'category' => 'data',
        'enabled' => TRUE,
        'parameters' => [
          'message' => ['configurable' => TRUE, 'connectable' => FALSE, 'required' => FALSE],
          'cut_bytes' => ['configurable' => TRUE, 'connectable' => FALSE, 'required' => FALSE],
        ],
        'outputs' => [
          'ok' => ['exposed' => TRUE],
        ],
        'executor_plugin' => 'flowdrop_runtime_test:failing_node',
      ])->save();
  }

  /**
   * The recorder is a container service, so a site can decorate it.
   */
  public function testFailureRecorderIsDecoratableService(): void {
    $this->assertInstanceOf(
      FailureRecorderInterface::class,
      $this->container->get('flowdrop_pipeline.failure_recorder'),
    );
    $this->assertSame(
      $this->container->get('flowdrop_pipeline.failure_recorder'),
      $this->container->get(FailureRecorderInterface::class),
      'The interface alias resolves to the same service, so autowiring and decoration meet.',
    );
  }

  /**
   * Direct synchronous orchestrator: run ends failed, messages are storable.
   */
  public function testSynchronousRunEndsFailedWithStorableMessage(): void {
    $workflow = $this->createWorkflow('unstorable_sync', [$this->failingNode()], [], [
      'type' => OrchestratorHelperInterface::SYNCHRONOUS,
    ]);

    $this->assertRunEndsFailed($workflow);
  }

  /**
   * Synchronous pipeline orchestrator: same contract.
   */
  public function testSynchronousPipelineRunEndsFailedWithStorableMessage(): void {
    $workflow = $this->createWorkflow('unstorable_sync_pipeline', [$this->failingNode()], [], [
      'type' => OrchestratorHelperInterface::SYNCHRONOUS_PIPELINE,
    ]);

    $this->assertRunEndsFailed($workflow);
  }

  /**
   * StateGraph orchestrator: same contract.
   */
  public function testStateGraphRunEndsFailedWithStorableMessage(): void {
    $workflow = $this->createStateGraphWorkflow('unstorable_sg', [$this->failingNode()], []);

    $this->assertRunEndsFailed($workflow);
  }

  /**
   * A node whose exception message is "██" cut after four bytes.
   *
   * One whole U+2588 plus the lead byte of the next: not valid UTF-8, and
   * refused by a utf8mb4 column.
   *
   * @return array<string, mixed>
   *   The node definition.
   */
  private function failingNode(): array {
    return $this->node('boom', 'failing_node', [
      'message' => 'Answer: ██',
      'cut_bytes' => strlen('Answer: ') + 4,
    ], ['name' => 'Boom']);
  }

  /**
   * Launches with wait and asserts the terminal state of every record.
   */
  private function assertRunEndsFailed(WorkflowDefinitionInterface $workflow): void {
    $result = $this->launchAndWait($workflow);

    $this->assertSame(PipelineStatus::Failed->value, $result->status,
      'launch(wait: TRUE) reports the failure, not a live status.');

    $pipeline = $this->loadPipeline($result->pipelineId);
    $this->assertSame(PipelineStatus::Failed->value, $pipeline->getStatus(), $this->jobTrail($pipeline));
    $this->assertGreaterThan(0, $pipeline->getCompleted(), 'The pipeline carries a completion stamp.');
    $this->assertStorableFailureMessage($pipeline->getErrorMessage(), 'pipeline');

    $this->assertSame(JobStatus::Failed->value, $this->jobStatusForNode($pipeline, 'boom'), $this->jobTrail($pipeline));
    $this->assertStorableFailureMessage($this->jobErrorMessageForNode($pipeline, 'boom'), 'job');
  }

  /**
   * The stored message is present, valid UTF-8 and free of a query dump.
   */
  private function assertStorableFailureMessage(string $message, string $what): void {
    $this->assertNotSame('', $message, "The {$what} records an error message.");
    $this->assertTrue(mb_check_encoding($message, 'UTF-8'), "The {$what} error message is valid UTF-8.");
    $this->assertStringContainsString('Answer: █', $message, "The {$what} error message keeps the readable part of the node's failure.");
    $this->assertStringNotContainsString("Array\n(", $message, "The {$what} error message carries no query argument dump.");
  }

  /**
   * Returns the error message of the single job for a node.
   */
  private function jobErrorMessageForNode(FlowDropPipelineRuntimeInterface $pipeline, string $nodeId): string {
    foreach ($pipeline->getJobs() as $job) {
      if ($job->getNodeId() === $nodeId) {
        return $job->getErrorMessage();
      }
    }
    $this->fail("No job found for node {$nodeId}.");
  }

}
