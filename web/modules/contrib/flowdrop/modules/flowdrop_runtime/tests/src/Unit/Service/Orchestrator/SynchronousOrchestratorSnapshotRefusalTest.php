<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Unit\Service\Orchestrator;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Tests\UnitTestCase;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\flowdrop_orchestration\DTO\Orchestrator\OrchestrationRequest;
use Drupal\flowdrop_orchestration\DTO\Snapshot\WorkflowSnapshot;
use Drupal\flowdrop_runtime\Exception\OrchestrationException;
use Drupal\flowdrop_runtime\Service\Compiler\WorkflowCompiler;
use Drupal\flowdrop_runtime\Service\Logging\ExecutionLoggerInterface;
use Drupal\flowdrop_runtime\Service\Orchestrator\SynchronousOrchestrator;
use Drupal\flowdrop_runtime\Service\RealTime\RealTimeManager;
use Drupal\flowdrop_runtime\Service\Runtime\ExecutionContext;
use Drupal\flowdrop_runtime\Service\Runtime\NodeRuntimeService;
use Drupal\flowdrop_runtime\Service\Storage\PipelineStorageInterface;
use Drupal\flowdrop_runtime\Service\Storage\PipelineStorageRegistryInterface;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * The direct sync engine refuses a snapshot it cannot consume.
 *
 * This engine has no mechanism to seed nodes a snapshot recorded as done.
 * It used to silently discard an attached snapshot and restart from
 * scratch — re-firing side-effecting nodes. It must throw instead.
 *
 * @group flowdrop_runtime
 */
#[Group('flowdrop_runtime')]
#[CoversClass(SynchronousOrchestrator::class)]
class SynchronousOrchestratorSnapshotRefusalTest extends UnitTestCase {

  use ProphecyTrait;

  /**
   * The orchestrator under test.
   */
  private SynchronousOrchestrator $orchestrator;

  /**
   * Mock pipeline storage, used to assert the run is never started.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\flowdrop_runtime\Service\Storage\PipelineStorageInterface>
   */
  private $pipelineStorage;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $logger = $this->prophesize(LoggerChannelInterface::class);
    $logger->info(Argument::cetera());
    $logger->debug(Argument::cetera());
    $logger->error(Argument::cetera());
    $logger->warning(Argument::cetera());
    $loggerFactory = $this->prophesize(LoggerChannelFactoryInterface::class);
    $loggerFactory->get("flowdrop_runtime")->willReturn($logger->reveal());

    $this->pipelineStorage = $this->prophesize(PipelineStorageInterface::class);
    $registry = $this->prophesize(PipelineStorageRegistryInterface::class);
    $registry->getStorage(Argument::any())->willReturn($this->pipelineStorage->reveal());

    $eventDispatcher = $this->prophesize(EventDispatcherInterface::class);
    $eventDispatcher->dispatch(Argument::any(), Argument::any())->willReturnArgument(0);

    $this->orchestrator = new SynchronousOrchestrator(
      $this->prophesize(NodeRuntimeService::class)->reveal(),
      $this->prophesize(ExecutionContext::class)->reveal(),
      $this->prophesize(RealTimeManager::class)->reveal(),
      $this->prophesize(WorkflowCompiler::class)->reveal(),
      $this->prophesize(ExecutionLoggerInterface::class)->reveal(),
      $eventDispatcher->reveal(),
      $loggerFactory->reveal(),
      $registry->reveal(),
    );
  }

  /**
   * An attached snapshot throws before any pipeline is created.
   *
   * Covers spec-registry: INT-15 (an engine that cannot consume a given
   * snapshot throws, never silently discards and restarts; the message
   * names the snapshot).
   */
  public function testAttachedSnapshotIsRefusedBeforeAnyWork(): void {
    $snapshot = WorkflowSnapshot::create("wf_side_effects", "abcd1234abcd1234")
      ->withStatus(WorkflowSnapshot::STATUS_PAUSED);

    $request = OrchestrationRequest::fromSnapshot($snapshot, [
      "id" => "wf_side_effects",
      "nodes" => [],
      "edges" => [],
    ]);

    // No restart may happen: nothing is created, nothing is saved.
    $this->pipelineStorage->create(Argument::any())->shouldNotBeCalled();
    $this->pipelineStorage->save(Argument::any())->shouldNotBeCalled();

    $this->expectException(OrchestrationException::class);
    $this->expectExceptionMessage('cannot resume from snapshot "' . $snapshot->executionId . '"');

    $this->orchestrator->orchestrate($request);
  }

}
