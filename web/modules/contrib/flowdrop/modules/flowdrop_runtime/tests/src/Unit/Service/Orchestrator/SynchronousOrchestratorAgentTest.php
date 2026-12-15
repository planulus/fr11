<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Unit\Service\Orchestrator;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\flowdrop_runtime\DTO\Compiler\ExecutionNode;
use Drupal\flowdrop\Service\FlowDropNodeProcessorPluginManager;
use Drupal\flowdrop_runtime\Service\Compiler\WorkflowCompiler;
use Drupal\flowdrop_runtime\Service\Logging\ExecutionLoggerInterface;
use Drupal\flowdrop_runtime\Service\Orchestrator\SynchronousOrchestrator;
use Drupal\flowdrop_runtime\Service\RealTime\RealTimeManager;
use Drupal\flowdrop_runtime\Service\Runtime\ExecutionContext;
use Drupal\flowdrop_runtime\Service\Runtime\NodeRuntimeService;
use Drupal\flowdrop_runtime\Service\Storage\PipelineStorageRegistryInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * Tests for SynchronousOrchestrator agent node handling.
 *
 * Agent detection is done via ExecutionNode::isAgent(). This test validates
 * the orchestrator configuration and ExecutionNode special type detection.
 *
 * @group flowdrop_runtime
 */
#[Group('flowdrop_runtime')]
#[CoversClass(SynchronousOrchestrator::class)]
class SynchronousOrchestratorAgentTest extends TestCase {

  /**
   * The orchestrator under test.
   *
   * @var \Drupal\flowdrop_runtime\Service\Orchestrator\SynchronousOrchestrator
   */
  protected SynchronousOrchestrator $orchestrator;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $nodeRuntime = $this->createMock(NodeRuntimeService::class);
    $executionContext = $this->createMock(ExecutionContext::class);
    $realTimeManager = $this->createMock(RealTimeManager::class);
    $workflowCompiler = $this->createMock(WorkflowCompiler::class);
    $executionLogger = $this->createMock(ExecutionLoggerInterface::class);
    $eventDispatcher = $this->createMock(EventDispatcherInterface::class);
    $nodeProcessorManager = $this->createMock(FlowDropNodeProcessorPluginManager::class);

    $logger = $this->createMock(LoggerChannelInterface::class);
    $loggerFactory = $this->createMock(LoggerChannelFactoryInterface::class);
    $loggerFactory->method("get")->willReturn($logger);

    $pipelineStorageRegistry = $this->createMock(PipelineStorageRegistryInterface::class);

    $this->orchestrator = new SynchronousOrchestrator(
      $nodeRuntime,
      $executionContext,
      $realTimeManager,
      $workflowCompiler,
      $executionLogger,
      $eventDispatcher,
      $loggerFactory,
      $pipelineStorageRegistry,
    );
  }

  /**
   * Test that ExecutionNode correctly detects agent nodes via special type.
   *
   * Agent detection is done on ExecutionNode with SPECIAL_TYPE_AGENT.
   */
  public function testExecutionNodeAgentDetection(): void {
    // Create an agent execution node.
    $agentNode = new ExecutionNode(
      id: "agent_1",
      typeId: "agent",
      config: [],
      triggerDependencies: [],
      dataDependencies: [],
      isRoot: TRUE,
      isLeaf: TRUE,
      specialType: ExecutionNode::SPECIAL_TYPE_AGENT,
      metadata: [],
    );

    $this->assertTrue($agentNode->isAgent());
    $this->assertTrue($agentNode->requiresSpecialHandling());
    $this->assertEquals(ExecutionNode::SPECIAL_TYPE_AGENT, $agentNode->getSpecialType());
  }

  /**
   * Test that regular nodes don't have special types.
   */
  public function testRegularNodeHasNoSpecialType(): void {
    // Create a regular execution node.
    $regularNode = new ExecutionNode(
      id: "http_request_1",
      typeId: "http_request",
      config: [],
      triggerDependencies: [],
      dataDependencies: [],
      isRoot: TRUE,
      isLeaf: TRUE,
      specialType: NULL,
      metadata: [],
    );

    $this->assertFalse($regularNode->isAgent());
    $this->assertFalse($regularNode->requiresSpecialHandling());
    $this->assertNull($regularNode->getSpecialType());
  }

  /**
   * Test orchestrator type.
   */
  public function testGetType(): void {
    $this->assertSame("flowdrop_runtime:synchronous", $this->orchestrator->getType());
  }

}
