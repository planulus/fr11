<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Kernel;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Drupal\KernelTests\KernelTestBase;
use Drupal\flowdrop_runtime\Event\RealTimeBroadcastEvent;
use Drupal\Tests\flowdrop\Kernel\FlowDropKernelTestTrait;

/**
 * Integration tests for FlowDrop Runtime module.
 *
 * @group flowdrop_runtime
 */
#[Group('flowdrop_runtime')]
#[RunTestsInSeparateProcesses]
class FlowDropRuntimeIntegrationTest extends KernelTestBase {

  use FlowDropKernelTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'flowdrop',
    'flowdrop_orchestration',
    'flowdrop_runtime',
    'flowdrop_node_processor',
    'flowdrop_node_type',
    'flowdrop_workflow',
    'flowdrop_pipeline',
  ];

  /**
   * Test that runtime services can be instantiated.
   */
  public function testRuntimeServices(): void {
    // Test that services can be retrieved from container without exceptions.
    $this->container->get('flowdrop_runtime.real_time_manager');
    $this->container->get('flowdrop_runtime.node_runtime');
    $this->container->get('flowdrop_runtime.synchronous_orchestrator');
    // If we get here without exceptions, the test passes.
    // No assertion needed - if we get here, the services were instantiated
    // successfully.
    $this->expectNotToPerformAssertions();
  }

  /**
   * Test real-time update broadcasting.
   *
   * The manager broadcasts every update; it accumulates nothing for later
   * reading (the in-memory StatusTracker and its polling endpoints were
   * removed — the pipeline status API is the live polling contract).
   */
  public function testRealTimeUpdatesBroadcast(): void {
    $realTimeManager = $this->container->get('flowdrop_runtime.real_time_manager');

    $workflow = [
      'id' => 'test_workflow',
      'nodes' => [
        ['id' => 'node1', 'type' => 'test_node'],
        ['id' => 'node2', 'type' => 'test_node'],
      ],
    ];

    $executionId = 'test_execution_' . time();

    $seen = [];
    $this->container->get('event_dispatcher')->addListener(
      RealTimeBroadcastEvent::NAME,
      static function (object $event) use (&$seen): void {
        $seen[] = $event;
      },
    );

    $realTimeManager->startMonitoring($executionId, $workflow);
    $realTimeManager->updateNodeStatus($executionId, 'node1', 'running', ['test' => 'data']);
    $realTimeManager->updateNodeStatus($executionId, 'node1', 'completed', ['result' => 'success']);
    $realTimeManager->updateExecutionStatus($executionId, 'completed');

    $this->assertCount(4, $seen);
  }

  /**
   * Test the orchestrator services resolve with their namespaced types.
   *
   * The ids are the literal strings settings and trigger config are stored
   * with, so they are asserted verbatim rather than against the constants
   * they come from.
   *
   * Covers spec-registry: ORC-1 (strategies carry namespaced type ids).
   */
  public function testOrchestratorType(): void {
    $this->assertEquals(
      'flowdrop_runtime:synchronous',
      $this->container->get('flowdrop_runtime.synchronous_orchestrator')->getType(),
    );
    $this->assertEquals(
      'flowdrop_runtime:synchronous_pipeline',
      $this->container->get('flowdrop_runtime.synchronous_pipeline_orchestrator')->getType(),
    );
  }

}
