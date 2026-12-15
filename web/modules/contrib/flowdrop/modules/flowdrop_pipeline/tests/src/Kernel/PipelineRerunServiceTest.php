<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_pipeline\Kernel;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Drupal\KernelTests\KernelTestBase;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface;
use Drupal\flowdrop_pipeline\Service\PipelineRerunService;

/**
 * Re-running a terminal pipeline creates a NEW run; the old one stays dead.
 *
 * @group flowdrop_pipeline
 */
#[Group('flowdrop_pipeline')]
#[RunTestsInSeparateProcesses]
class PipelineRerunServiceTest extends KernelTestBase {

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
    'flowdrop_workflow',
    'flowdrop_orchestration',
    'flowdrop_runtime',
    'flowdrop_pipeline',
    'flowdrop_job',
    'flowdrop_node_type',
  ];

  /**
   * The service under test.
   */
  protected PipelineRerunService $rerunService;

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

    $this->rerunService = $this->container->get(PipelineRerunService::class);
  }

  /**
   * A cancelled run is re-run as a NEW pipeline; the source stays cancelled.
   *
   * Covers spec-registry: INT-11 (re-running a terminal pipeline creates a
   * new run seeded with the source input; the dead run is not resurrected).
   */
  public function testRerunOfTerminalPipelineCreatesNewRun(): void {
    $workflowId = $this->createWorkflow();
    $source = $this->createPipeline($workflowId, PipelineStatus::Cancelled->value, ['answer' => 42]);

    $new = $this->rerunService->createRerun($source);

    $this->assertNotSame($source->id(), $new->id());
    $this->assertSame(PipelineStatus::Pending->value, $new->getStatus());
    $this->assertSame(['answer' => 42], $new->getInputData());
    $this->assertSame((int) $source->id(), $new->getExecutionContext()['rerun_of']);
    $this->assertNotEmpty($new->getJobs(), 'The new run has its jobs generated.');

    $sourceId = $source->id();
    $this->assertNotNull($sourceId);

    // The dead run keeps its terminal status — persisted, not just in memory.
    $reloaded = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_pipeline')
      ->load($sourceId);
    $this->assertInstanceOf(FlowDropPipelineInterface::class, $reloaded);
    $this->assertSame(PipelineStatus::Cancelled->value, $reloaded->getStatus());
  }

  /**
   * An active (non-terminal) pipeline cannot be re-run.
   *
   * Covers spec-registry: INT-11 (only terminal runs are re-runnable; an
   * active run is resumed, never duplicated).
   */
  public function testRerunOfActivePipelineIsRefused(): void {
    $workflowId = $this->createWorkflow();
    $source = $this->createPipeline($workflowId, PipelineStatus::Running->value, []);

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('still active');

    $this->rerunService->createRerun($source);
  }

  /**
   * Creates a minimal one-node workflow.
   *
   * @return string
   *   The workflow entity id.
   */
  private function createWorkflow(): string {
    $id = 'rerun_test_workflow_' . uniqid();
    $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_workflow')
      ->create([
        'id' => $id,
        'label' => 'Rerun Test Workflow',
        'nodes' => [
          [
            'id' => 'only_node',
            'type' => 'universalNode',
            'position' => ['x' => 0, 'y' => 0],
            'data' => [
              'label' => 'Only Node',
              'metadata' => ['node_type_id' => 'process', 'name' => 'Process', 'inputs' => [], 'outputs' => []],
            ],
          ],
        ],
        'edges' => [],
      ])->save();
    return $id;
  }

  /**
   * Creates a saved pipeline in the given status.
   *
   * @param string $workflowId
   *   The workflow to anchor the pipeline to.
   * @param string $status
   *   The pipeline status.
   * @param array<string, mixed> $inputData
   *   The input data to stamp on the pipeline.
   *
   * @return \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface
   *   The saved pipeline.
   */
  private function createPipeline(string $workflowId, string $status, array $inputData): FlowDropPipelineInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('flowdrop_pipeline');
    /** @var \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface $pipeline */
    $pipeline = $storage->create([
      'label' => 'Source Pipeline',
      'bundle' => 'default',
      'status' => $status,
      'workflow_id' => ['target_id' => $workflowId],
    ]);
    $pipeline->setInputData($inputData);
    $pipeline->save();
    return $pipeline;
  }

}
