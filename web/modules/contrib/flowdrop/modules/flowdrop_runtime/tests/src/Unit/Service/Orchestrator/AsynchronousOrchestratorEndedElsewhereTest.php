<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Unit\Service\Orchestrator;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Queue\QueueFactory;
use Drupal\Core\Queue\QueueInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop_orchestration\DTO\Orchestrator\OrchestrationResponse;
use Drupal\flowdrop_orchestration\DTO\Snapshot\WorkflowSnapshot;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface;
use Drupal\flowdrop_pipeline\Service\JobGenerationService;
use Drupal\flowdrop_runtime\Service\Orchestrator\AbstractOrchestratorBase;
use Drupal\flowdrop_runtime\Service\Orchestrator\AsynchronousOrchestrator;
use Drupal\flowdrop_runtime\Service\Orchestrator\SynchronousPipelineOrchestrator;
use Drupal\flowdrop_runtime\Service\Runtime\NodeRuntimeServiceInterface;
use Drupal\flowdrop_runtime\Service\Storage\JobStorageInterface;
use Drupal\flowdrop_runtime\Service\Storage\PipelineStorageInterface;
use Drupal\flowdrop_runtime\Service\Storage\PipelineStorageRegistryInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * The worker leaves a run that another executor ended alone.
 *
 * The sync engine stops without saving when it finds the run already ended
 * elsewhere, and answers with the stored terminal status. When that status
 * is `completed`, completing the run again would announce it a second time,
 * with empty results.
 *
 * @group flowdrop_runtime
 */
#[Group('flowdrop_runtime')]
#[CoversClass(AsynchronousOrchestrator::class)]
class AsynchronousOrchestratorEndedElsewhereTest extends UnitTestCase {

  /**
   * The orchestrator under test.
   */
  private AsynchronousOrchestrator $orchestrator;

  /**
   * The mocked sync pipeline orchestrator the worker delegates to.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\flowdrop_runtime\Service\Orchestrator\SynchronousPipelineOrchestrator
   */
  private SynchronousPipelineOrchestrator $syncOrchestrator;

  /**
   * The mocked event dispatcher.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Symfony\Component\EventDispatcher\EventDispatcherInterface
   */
  private EventDispatcherInterface $eventDispatcher;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $registry = $this->createMock(PipelineStorageRegistryInterface::class);
    $registry->method('getStorage')->willReturn($this->createMock(PipelineStorageInterface::class));

    $queueFactory = $this->createMock(QueueFactory::class);
    $queueFactory->method('get')->willReturn($this->createMock(QueueInterface::class));

    $lock = $this->createMock(LockBackendInterface::class);
    $lock->method('acquire')->willReturn(TRUE);

    $this->syncOrchestrator = $this->createMock(SynchronousPipelineOrchestrator::class);
    $this->eventDispatcher = $this->createMock(EventDispatcherInterface::class);

    $this->orchestrator = new AsynchronousOrchestrator(
      $registry,
      $this->createMock(JobStorageInterface::class),
      $this->createMock(NodeRuntimeServiceInterface::class),
      $this->createMock(JobGenerationService::class),
      $this->eventDispatcher,
      $this->createMock(LoggerInterface::class),
      $queueFactory,
      $this->syncOrchestrator,
      $lock,
    );
  }

  /**
   * Builds a running pipeline mock.
   *
   * @return \PHPUnit\Framework\MockObject\MockObject&\Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface
   *   The pipeline mock.
   */
  private function runningPipeline(): FlowDropPipelineRuntimeInterface {
    $pipeline = $this->createMock(FlowDropPipelineRuntimeInterface::class);
    $pipeline->method('id')->willReturn('7');
    $pipeline->method('isRunning')->willReturn(TRUE);
    $pipeline->method('getJobs')->willReturn([]);
    return $pipeline;
  }

  /**
   * An ended-elsewhere `completed` answer is not completed again.
   *
   * Covers spec-registry: ORC-15 (a terminal outcome is announced once).
   */
  public function testEndedElsewhereCompletedIsNotCompletedAgain(): void {
    $pipeline = $this->runningPipeline();
    $pipeline->expects($this->never())->method('markAsCompleted');
    $this->eventDispatcher->expects($this->never())->method('dispatch');

    $this->syncOrchestrator->method('executePipeline')->willReturn(new OrchestrationResponse(
      '7',
      WorkflowSnapshot::STATUS_COMPLETED,
      [],
      0.1,
      [AbstractOrchestratorBase::ENDED_ELSEWHERE => TRUE],
    ));

    $this->orchestrator->executePipeline($pipeline);
  }

  /**
   * A `completed` answer from the chunk itself still completes the run.
   *
   * Covers spec-registry: ORC-15.
   */
  public function testCompletedChunkCompletesTheRun(): void {
    $pipeline = $this->runningPipeline();
    $pipeline->expects($this->once())->method('markAsCompleted');

    $this->syncOrchestrator->method('executePipeline')->willReturn(
      new OrchestrationResponse('7', WorkflowSnapshot::STATUS_COMPLETED, [], 0.1, []),
    );

    $this->orchestrator->executePipeline($pipeline);
  }

}
