<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Unit\Service\Orchestrator;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Tests\UnitTestCase;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Queue\QueueFactory;
use Drupal\flowdrop_orchestration\DTO\Orchestrator\OrchestrationRequest;
use Drupal\flowdrop_orchestration\DTO\Snapshot\WorkflowSnapshot;
use Drupal\flowdrop_pipeline\Service\JobGenerationService;
use Drupal\flowdrop_runtime\Exception\OrchestrationException;
use Drupal\flowdrop_runtime\Service\Orchestrator\AsynchronousOrchestrator;
use Drupal\flowdrop_runtime\Service\Orchestrator\SynchronousPipelineOrchestrator;
use Drupal\flowdrop_runtime\Service\Runtime\NodeRuntimeService;
use Drupal\flowdrop_runtime\Service\Storage\JobStorageInterface;
use Drupal\flowdrop_runtime\Service\Storage\PipelineStorageInterface;
use Drupal\flowdrop_runtime\Service\Storage\PipelineStorageRegistryInterface;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * A terminal snapshot is non-resumable on the async engine.
 *
 * The async engine consumes snapshots (it seeds completed nodes as injected
 * jobs), so an attached snapshot is legitimate — but a snapshot whose run
 * already finished (completed, failed, cancelled) has nothing left to
 * resume, and seeding a new pipeline from it would re-animate a dead run.
 *
 * @group flowdrop_runtime
 */
#[Group('flowdrop_runtime')]
#[CoversClass(AsynchronousOrchestrator::class)]
class AsynchronousOrchestratorTerminalSnapshotRefusalTest extends UnitTestCase {

  use ProphecyTrait;

  /**
   * The orchestrator under test.
   */
  private AsynchronousOrchestrator $orchestrator;

  /**
   * Mock pipeline storage.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\flowdrop_runtime\Service\Storage\PipelineStorageInterface>
   */
  private $pipelineStorage;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $logger = $this->prophesize(LoggerInterface::class);
    $logger->info(Argument::cetera());
    $logger->debug(Argument::cetera());
    $logger->error(Argument::cetera());
    $logger->warning(Argument::cetera());

    $this->pipelineStorage = $this->prophesize(PipelineStorageInterface::class);
    $registry = $this->prophesize(PipelineStorageRegistryInterface::class);
    $registry->getStorage(Argument::any())->willReturn($this->pipelineStorage->reveal());

    $eventDispatcher = $this->prophesize(EventDispatcherInterface::class);
    $eventDispatcher->dispatch(Argument::any(), Argument::any())->willReturnArgument(0);

    $this->orchestrator = new AsynchronousOrchestrator(
      $registry->reveal(),
      $this->prophesize(JobStorageInterface::class)->reveal(),
      $this->prophesize(NodeRuntimeService::class)->reveal(),
      $this->prophesize(JobGenerationService::class)->reveal(),
      $eventDispatcher->reveal(),
      $logger->reveal(),
      $this->prophesize(QueueFactory::class)->reveal(),
      $this->prophesize(SynchronousPipelineOrchestrator::class)->reveal(),
      $this->prophesize(LockBackendInterface::class)->reveal(),
    );
  }

  /**
   * Builds a request carrying a snapshot in the given status.
   */
  private static function requestWithSnapshotStatus(string $status): OrchestrationRequest {
    $snapshot = WorkflowSnapshot::create("wf_side_effects", "abcd1234abcd1234")
      ->withStatus($status);

    return OrchestrationRequest::fromSnapshot($snapshot, [
      "id" => "wf_side_effects",
      "nodes" => [],
      "edges" => [],
    ]);
  }

  /**
   * The three terminal statuses.
   *
   * @return array<string, array{string}>
   *   Terminal status cases.
   */
  public static function terminalStatusProvider(): array {
    return [
      'completed' => [WorkflowSnapshot::STATUS_COMPLETED],
      'failed' => [WorkflowSnapshot::STATUS_FAILED],
      'cancelled' => [WorkflowSnapshot::STATUS_CANCELLED],
    ];
  }

  /**
   * A terminal snapshot is refused before any pipeline is created.
   *
   * Covers spec-registry: INT-14 (a terminal snapshot is non-resumable;
   * the refusal names the snapshot and its status).
   */
  #[DataProvider('terminalStatusProvider')]
  public function testTerminalSnapshotIsRefused(string $status): void {
    $this->pipelineStorage->create(Argument::any())->shouldNotBeCalled();
    $this->pipelineStorage->save(Argument::any())->shouldNotBeCalled();

    $this->expectException(OrchestrationException::class);
    $this->expectExceptionMessage('its status "' . $status . '" is terminal');

    $this->orchestrator->orchestrate(self::requestWithSnapshotStatus($status));
  }

  /**
   * A non-terminal (paused) snapshot passes the terminal gate.
   *
   * The run proceeds into normal pipeline creation; the failure this test
   * then provokes is the ordinary creation failure, not a terminal refusal.
   *
   * Covers spec-registry: INT-14 (only a terminal snapshot is refused —
   * resumable snapshots keep flowing into the seeding path).
   */
  public function testPausedSnapshotPassesTheTerminalGate(): void {
    $this->pipelineStorage->create(Argument::any())
      ->willThrow(new \RuntimeException("storage unavailable"));

    try {
      $this->orchestrator->orchestrate(
        self::requestWithSnapshotStatus(WorkflowSnapshot::STATUS_PAUSED)
      );
      $this->fail("Expected the provoked pipeline-creation failure.");
    }
    catch (OrchestrationException $e) {
      $this->assertStringContainsString("Failed to create pipeline from workflow", $e->getMessage());
      $this->assertStringNotContainsString("terminal", $e->getMessage());
    }
  }

}
