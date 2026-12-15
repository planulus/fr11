<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Kernel;

use Drupal\Component\Serialization\Json;
use Drupal\KernelTests\KernelTestBase;
use Drupal\flowdrop_job\FlowDropJobInterface;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface;
use Drupal\flowdrop_runtime\Entity\FlowDropWorkflowSnapshotInterface;
use Drupal\flowdrop_runtime\Service\SnapshotPresenter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Pins how the snapshot page finds a snapshot's run and the run's nodes.
 *
 * Only the two recorded links count (decision 6): the pipeline holding the
 * snapshot in `snapshot_id`, then `snapshot_metadata.pipeline_id`. A thread
 * ID such as `playground_session_1072` is never parsed.
 *
 * @group flowdrop_runtime
 */
#[Group('flowdrop_runtime')]
#[RunTestsInSeparateProcesses]
#[CoversClass(SnapshotPresenter::class)]
class SnapshotPresenterRunTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'options',
    'text',
    'flowdrop',
    'flowdrop_ui_components',
    'flowdrop_workflow',
    'flowdrop_orchestration',
    'flowdrop_runtime',
    'flowdrop_pipeline',
    'flowdrop_job',
    'flowdrop_node_type',
  ];

  /**
   * The presenter under test.
   */
  protected SnapshotPresenter $presenter;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('flowdrop_workflow');
    $this->installEntitySchema('flowdrop_workflow_snapshot');
    $this->installEntitySchema('flowdrop_pipeline');
    $this->installEntitySchema('flowdrop_job');
    $this->installEntitySchema('flowdrop_node_type');
    $presenter = $this->container->get('flowdrop_runtime.snapshot_presenter');
    $this->assertInstanceOf(SnapshotPresenter::class, $presenter);
    $this->presenter = $presenter;
  }

  /**
   * A pipeline holding the snapshot wins over the metadata.
   */
  public function testRunFromSnapshotIdFirst(): void {
    $named = $this->createPipeline();
    $snapshot = $this->createSnapshot(['pipeline_id' => (string) $named->id()]);
    $holder = $this->createPipeline();
    $holder->set('snapshot_id', $snapshot->id())->save();

    $this->assertSame($holder->id(), $this->presenter->resolveRun($snapshot)?->id());
  }

  /**
   * Without a holder, the run named in the metadata is used.
   */
  public function testRunFromMetadata(): void {
    $named = $this->createPipeline();
    $snapshot = $this->createSnapshot(['pipeline_id' => (string) $named->id()]);

    $this->assertSame($named->id(), $this->presenter->resolveRun($snapshot)?->id());
  }

  /**
   * No link, a missing pipeline, or only a thread ID gives no run.
   */
  public function testNoRun(): void {
    $this->createPipeline();
    $this->assertNull($this->presenter->resolveRun($this->createSnapshot([])));
    $this->assertNull($this->presenter->resolveRun($this->createSnapshot(['pipeline_id' => '99999'])));
    $this->assertNull($this->presenter->resolveRun($this->createSnapshot(['pipeline_id' => 'playground_session_1'])));
    $threaded = $this->createSnapshot([], ['thread_id' => 'playground_session_1', 'execution_id' => '1']);
    $this->assertNull($this->presenter->resolveRun($threaded), 'The thread and execution IDs are not links.');
  }

  /**
   * The run's nodes carry the label without " #n" and every job ID.
   */
  public function testRunNodes(): void {
    $first = $this->createJob('conversation_buffer.1', 'Conversation Buffer #1');
    $second = $this->createJob('conversation_buffer.1', 'Conversation Buffer #2');
    $final = $this->createJob('text_output.1', 'Final Message');
    $run = $this->createPipeline([$first, $second, $final]);

    $nodes = $this->presenter->runNodes($run);

    $this->assertSame('Conversation Buffer', $nodes['conversation_buffer.1']['label']);
    $this->assertSame([(int) $first->id(), (int) $second->id()], $nodes['conversation_buffer.1']['job_ids']);
    $this->assertSame('Final Message', $nodes['text_output.1']['label']);
    $this->assertSame([], $this->presenter->runNodes(NULL));
  }

  /**
   * Creates and saves a snapshot.
   *
   * @param array<string, mixed> $metadata
   *   The snapshot metadata.
   * @param array<string, mixed> $values
   *   Other field values.
   */
  private function createSnapshot(array $metadata, array $values = []): FlowDropWorkflowSnapshotInterface {
    $snapshot = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_workflow_snapshot')
      ->create($values + [
        'label' => 'Snapshot',
        'workflow_id' => 'test_workflow',
        'workflow_version' => '1.0',
        'snapshot_status' => 'completed',
        'execution_id' => 'exec_presenter',
        'snapshot_metadata' => Json::encode($metadata + ['orchestrator_type' => 'test']),
        'uid' => 0,
      ]);
    $this->assertInstanceOf(FlowDropWorkflowSnapshotInterface::class, $snapshot);
    $snapshot->save();
    return $snapshot;
  }

  /**
   * Creates and saves a job for a node.
   */
  private function createJob(string $node_id, string $label): FlowDropJobInterface {
    $job = $this->container->get('entity_type.manager')->getStorage('flowdrop_job')->create([
      'bundle' => 'default',
      'label' => $label,
      'node_type_id' => 'text_output',
      'status' => 'completed',
      'metadata' => Json::encode(['node_id' => $node_id]),
    ]);
    $this->assertInstanceOf(FlowDropJobInterface::class, $job);
    $job->save();
    return $job;
  }

  /**
   * Creates and saves a pipeline.
   *
   * @param \Drupal\flowdrop_job\FlowDropJobInterface[] $jobs
   *   Its jobs.
   */
  private function createPipeline(array $jobs = []): FlowDropPipelineInterface {
    $pipeline = $this->container->get('entity_type.manager')->getStorage('flowdrop_pipeline')->create([
      'label' => 'Run',
      'bundle' => 'default',
      'status' => 'completed',
      'job_id' => array_map(static fn (FlowDropJobInterface $job) => $job->id(), $jobs),
    ]);
    $this->assertInstanceOf(FlowDropPipelineInterface::class, $pipeline);
    $pipeline->save();
    return $pipeline;
  }

}
