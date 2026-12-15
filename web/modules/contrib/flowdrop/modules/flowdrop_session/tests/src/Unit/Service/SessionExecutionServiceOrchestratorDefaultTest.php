<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_session\Unit\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\flowdrop_orchestration\Plugin\Orchestrator\OrchestratorPluginInterface;
use Drupal\flowdrop_orchestration\Service\Orchestrator\OrchestratorHelperInterface;
use Drupal\flowdrop_runtime\Service\Storage\PipelineStorageRegistryInterface;
use Drupal\flowdrop_session\Service\SessionExecutionService;
use Drupal\flowdrop_session\Room\RoomWriterInterface;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Sessions default to the stategraph engine — locally, not globally.
 *
 * Interactive chat runs need the stateful engine (checkpoints, HITL
 * interrupts that resume in a later request), so the session service passes
 * STATEGRAPH as its *caller* default. The site-wide default resolution chain
 * is untouched: a trigger-driven or REST-driven run still resolves through
 * trigger/FlowDrop settings and lands on async or sync. The distinction
 * matters because a global stategraph default would put every workflow on
 * the checkpointing engine.
 *
 * @group flowdrop_session
 */
#[Group('flowdrop_session')]
#[CoversClass(SessionExecutionService::class)]
class SessionExecutionServiceOrchestratorDefaultTest extends UnitTestCase {

  use ProphecyTrait;

  /**
   * The default type the service handed to the helper.
   *
   * Written from inside a Prophecy callback, which rebinds scope, so the
   * property is captured by reference rather than assigned through $this.
   */
  private mixed $requestedDefault = NULL;

  /**
   * The settings array the service handed to the helper.
   */
  private mixed $requestedSettings = NULL;

  /**
   * Resolves an orchestrator through the service's protected accessor.
   *
   * @param array<string, mixed> $settings
   *   The orchestrator settings to resolve from.
   */
  private function resolve(array $settings): void {
    $loggerFactory = $this->prophesize(LoggerChannelFactoryInterface::class);
    $loggerFactory->get('flowdrop_session')
      ->willReturn($this->prophesize(LoggerChannelInterface::class)->reveal());

    $plugin = $this->prophesize(OrchestratorPluginInterface::class)->reveal();
    $capturedDefault = &$this->requestedDefault;
    $capturedSettings = &$this->requestedSettings;
    $helper = $this->prophesize(OrchestratorHelperInterface::class);
    $helper->getInstanceFromSettings(Argument::type('array'), Argument::any())
      ->will(function (array $args) use ($plugin, &$capturedDefault, &$capturedSettings) {
        $capturedSettings = $args[0];
        $capturedDefault = $args[1];
        return $plugin;
      });

    $service = new SessionExecutionService(
      $this->prophesize(EntityTypeManagerInterface::class)->reveal(),
      $loggerFactory->reveal(),
      $helper->reveal(),
      $this->prophesize(RoomWriterInterface::class)->reveal(),
      $this->prophesize(PipelineStorageRegistryInterface::class)->reveal(),
      $this->prophesize(TimeInterface::class)->reveal(),
      $this->prophesize(EventDispatcherInterface::class)->reveal(),
    );

    $ref = new \ReflectionMethod(SessionExecutionService::class, 'getOrchestrator');
    $ref->invoke($service, $settings);
  }

  /**
   * A session run with no declared orchestrator asks for stategraph.
   *
   * Covers spec-registry: ORC-4 (STATEGRAPH is the session/playground
   * default: the service supplies it as the caller default rather than
   * letting the global chain decide).
   */
  public function testSessionDefaultIsStateGraph(): void {
    $this->resolve([]);

    $this->assertSame(OrchestratorHelperInterface::STATEGRAPH, $this->requestedDefault);
    $this->assertSame([], $this->requestedSettings);
  }

  /**
   * A declared orchestrator is passed through; the default stays the fallback.
   *
   * Covers spec-registry: ORC-4 (the session default only applies when the
   * session/workflow declared nothing — a declared engine still wins).
   */
  public function testDeclaredOrchestratorIsForwardedWithStateGraphAsFallback(): void {
    $this->resolve(['type' => OrchestratorHelperInterface::ASYNCHRONOUS]);

    $this->assertSame(OrchestratorHelperInterface::STATEGRAPH, $this->requestedDefault);
    $this->assertSame(
      ['type' => OrchestratorHelperInterface::ASYNCHRONOUS],
      $this->requestedSettings,
    );
  }

}
