<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Unit\Service\Orchestrator;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop_orchestration\DTO\Orchestrator\OrchestrationRequest;
use Drupal\flowdrop_orchestration\DTO\Snapshot\WorkflowSnapshot;
use Drupal\flowdrop_pipeline\Service\JobGenerationService;
use Drupal\flowdrop_runtime\Exception\OrchestrationException;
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
 * The sync pipeline engine refuses a snapshot it cannot consume.
 *
 * This engine has no mechanism to seed jobs a snapshot recorded as done.
 * It used to silently discard an attached snapshot and restart from
 * scratch — re-firing side-effecting nodes. It must throw instead, while a
 * genuinely fresh start (no snapshot) stays untouched.
 *
 * @group flowdrop_runtime
 */
#[Group('flowdrop_runtime')]
#[CoversClass(SynchronousPipelineOrchestrator::class)]
class SynchronousPipelineOrchestratorSnapshotRefusalTest extends UnitTestCase {

  use ProphecyTrait;

  /**
   * The orchestrator under test.
   */
  private SynchronousPipelineOrchestrator $orchestrator;

  /**
   * Mock pipeline storage.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\flowdrop_runtime\Service\Storage\PipelineStorageInterface>
   */
  private $pipelineStorage;

  /**
   * Mock job generation service.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\flowdrop_pipeline\Service\JobGenerationService>
   */
  private $jobGenerationService;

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

    $this->jobGenerationService = $this->prophesize(JobGenerationService::class);

    $eventDispatcher = $this->prophesize(EventDispatcherInterface::class);
    $eventDispatcher->dispatch(Argument::any(), Argument::any())->willReturnArgument(0);

    $this->orchestrator = new SynchronousPipelineOrchestrator(
      $registry->reveal(),
      $this->prophesize(JobStorageInterface::class)->reveal(),
      $this->prophesize(NodeRuntimeService::class)->reveal(),
      $this->jobGenerationService->reveal(),
      $eventDispatcher->reveal(),
      $logger->reveal(),
    );
  }

  /**
   * Builds a minimal workflow array.
   *
   * @return array<string, mixed>
   *   The workflow definition.
   */
  private static function workflow(): array {
    return [
      "id" => "wf_side_effects",
      "nodes" => [],
      "edges" => [],
    ];
  }

  /**
   * An attached snapshot throws before any pipeline or job is created.
   *
   * Covers spec-registry: INT-15 (an engine that cannot consume a given
   * snapshot throws, never silently discards and restarts; the message
   * names the snapshot).
   */
  public function testAttachedSnapshotIsRefusedBeforeAnyWork(): void {
    $snapshot = WorkflowSnapshot::create("wf_side_effects", "abcd1234abcd1234")
      ->withStatus(WorkflowSnapshot::STATUS_PAUSED);

    $request = OrchestrationRequest::fromSnapshot($snapshot, self::workflow());

    // No restart may happen: nothing created, nothing saved, no jobs.
    $this->pipelineStorage->create(Argument::any())->shouldNotBeCalled();
    $this->pipelineStorage->save(Argument::any())->shouldNotBeCalled();
    $this->jobGenerationService->generateJobs(Argument::any())->shouldNotBeCalled();

    $this->expectException(OrchestrationException::class);
    $this->expectExceptionMessage('cannot resume from snapshot "' . $snapshot->executionId . '"');

    $this->orchestrator->orchestrate($request);
  }

  /**
   * A fresh start without a snapshot passes the guard untouched.
   *
   * The run proceeds into normal pipeline creation; the failure this test
   * then provokes is the ordinary creation failure, not a snapshot refusal.
   *
   * Covers spec-registry: INT-15 (only a present-but-unconsumable snapshot
   * throws; "no snapshot" is a plain fresh start).
   */
  public function testFreshStartWithoutSnapshotPassesTheGuard(): void {
    $this->pipelineStorage->create(Argument::any())
      ->willThrow(new \RuntimeException("storage unavailable"));

    $request = new OrchestrationRequest(
      workflowId: "wf_side_effects",
      pipelineId: "pipeline_test",
      workflow: self::workflow(),
      initialData: [],
      options: [],
    );

    try {
      $this->orchestrator->orchestrate($request);
      $this->fail("Expected the provoked pipeline-creation failure.");
    }
    catch (OrchestrationException $e) {
      $this->assertStringContainsString("Failed to create pipeline from workflow", $e->getMessage());
      $this->assertStringNotContainsString("snapshot", $e->getMessage());
    }
  }

}
