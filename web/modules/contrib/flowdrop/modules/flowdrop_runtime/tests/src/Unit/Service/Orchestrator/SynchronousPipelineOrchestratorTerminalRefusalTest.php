<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Unit\Service\Orchestrator;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface;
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
 * A terminal pipeline refuses re-entry instead of being resurrected.
 *
 * Cancellation (and completion) must be durable: re-running a finished
 * pipeline would re-fire its side-effecting nodes. The sync pipeline
 * orchestrator therefore throws before touching the pipeline; re-running
 * is a NEW pipeline created by PipelineRerunService.
 *
 * @group flowdrop_runtime
 */
#[Group('flowdrop_runtime')]
#[CoversClass(SynchronousPipelineOrchestrator::class)]
class SynchronousPipelineOrchestratorTerminalRefusalTest extends UnitTestCase {

  use ProphecyTrait;

  /**
   * The orchestrator under test.
   */
  private SynchronousPipelineOrchestrator $orchestrator;

  /**
   * Mock pipeline storage, used to assert nothing gets saved on refusal.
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

    $this->orchestrator = new SynchronousPipelineOrchestrator(
      $registry->reveal(),
      $this->prophesize(JobStorageInterface::class)->reveal(),
      $this->prophesize(NodeRuntimeService::class)->reveal(),
      $this->prophesize(JobGenerationService::class)->reveal(),
      $eventDispatcher->reveal(),
      $logger->reveal(),
    );
  }

  /**
   * The three terminal statuses.
   *
   * @return array<string, array{string}>
   *   Terminal status cases.
   */
  public static function terminalStatusProvider(): array {
    return [
      'completed' => [PipelineStatus::Completed->value],
      'failed' => [PipelineStatus::Failed->value],
      'cancelled' => [PipelineStatus::Cancelled->value],
    ];
  }

  /**
   * Re-running a terminal pipeline throws instead of restarting it.
   *
   * Covers spec-registry: INT-11 (a terminal pipeline refuses re-entry;
   * the pipeline is never marked started or saved).
   */
  #[DataProvider('terminalStatusProvider')]
  public function testTerminalPipelineRefusesReRun(string $status): void {
    $pipeline = $this->prophesize(FlowDropPipelineRuntimeInterface::class);
    $pipeline->id()->willReturn('42');
    $pipeline->getStatus()->willReturn($status);

    // The dead run must stay untouched: never restarted, never saved.
    $pipeline->markAsStarted()->shouldNotBeCalled();
    $this->pipelineStorage->save(Argument::any())->shouldNotBeCalled();

    $this->expectException(OrchestrationException::class);
    $this->expectExceptionMessage('terminal state "' . $status . '"');

    $this->orchestrator->executePipeline($pipeline->reveal());
  }

}
