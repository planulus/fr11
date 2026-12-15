<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Unit\Service\Runtime;

use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\FlowDropNodeProcessorInterface;
use Drupal\flowdrop\Service\FlowDropNodeProcessorPluginManager;
use Drupal\flowdrop_node_type\FlowDropNodeTypeInterface;
use Drupal\flowdrop_runtime\DTO\Runtime\NodeExecutionContext;
use Drupal\flowdrop_runtime\DTO\Runtime\NodeExecutionResult;
use Drupal\flowdrop_runtime\Exception\ParameterMissingSkipException;
use Drupal\flowdrop_runtime\Service\Logging\ExecutionLoggerInterface;
use Drupal\flowdrop_runtime\Service\ParameterResolverInterface;
use Drupal\flowdrop_runtime\Service\RealTime\RealTimeManagerInterface;
use Drupal\flowdrop_runtime\Service\Runtime\NodeRuntimeService;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * Pins that a resolver skip becomes a skipped result, not a failure.
 *
 * When a required `when_missing: skip` parameter has nothing to resolve the
 * resolver throws ParameterMissingSkipException. executeNode() must hand the
 * orchestrator a skipped result carrying the reason and the parameter, with
 * no processor run, no output, and no completion or failure announced: the
 * orchestrator records the skip as BR-7 records one.
 *
 * Covers spec-registry: CFG-21
 *
 * @group flowdrop_runtime
 */
#[Group('flowdrop_runtime')]
#[CoversClass(NodeRuntimeService::class)]
class NodeRuntimeServiceSkipTest extends UnitTestCase {

  use ProphecyTrait;

  /**
   * A skip from the resolver returns a skipped result.
   */
  public function testResolverSkipReturnsSkippedResult(): void {
    $emptySchema = ['type' => 'object', 'properties' => []];
    $processor = $this->prophesize(FlowDropNodeProcessorInterface::class);
    $processor->getParameterSchema()->willReturn($emptySchema);
    $processor->getOutputSchema()->willReturn($emptySchema);
    $processor->process(Argument::any())->shouldNotBeCalled();

    $nodeType = $this->prophesize(FlowDropNodeTypeInterface::class);
    $nodeType->getExecutorPlugin()->willReturn('probe_plugin');
    $nodeType->getParameters()->willReturn([]);

    $storage = $this->prophesize(EntityStorageInterface::class);
    $storage->load('probe_type')->willReturn($nodeType->reveal());
    $entityTypeManager = $this->prophesize(EntityTypeManagerInterface::class);
    $entityTypeManager->getStorage('flowdrop_node_type')->willReturn($storage->reveal());

    $pluginManager = $this->prophesize(FlowDropNodeProcessorPluginManager::class);
    $pluginManager->createInstance('probe_plugin')->willReturn($processor->reveal());

    $parameterResolver = $this->prophesize(ParameterResolverInterface::class);
    $parameterResolver->resolve(Argument::cetera())->willThrow(new ParameterMissingSkipException('event'));

    // Neither completion nor failure is announced; the orchestrator owns the
    // skip announcements.
    $dispatcher = $this->prophesize(EventDispatcherInterface::class);
    $dispatcher->dispatch(Argument::cetera())->shouldNotBeCalled();
    $logger = $this->prophesize(ExecutionLoggerInterface::class);
    $logger->logNodeStart(Argument::cetera())->shouldBeCalledOnce();
    $logger->logNodeComplete(Argument::cetera())->shouldNotBeCalled();
    $logger->logNodeFailure(Argument::cetera())->shouldNotBeCalled();

    $service = new NodeRuntimeService(
      $logger->reveal(),
      $dispatcher->reveal(),
      $pluginManager->reveal(),
      $this->prophesize(RealTimeManagerInterface::class)->reveal(),
      $parameterResolver->reveal(),
      $entityTypeManager->reveal(),
    );

    $result = $service->executeNode(
      'execution-1',
      'on_insert',
      'probe_type',
      [],
      [],
      new NodeExecutionContext('workflow-1', 'pipeline-1', []),
    );

    $this->assertTrue($result->isSkipped());
    $this->assertSame(NodeExecutionResult::STATUS_SKIPPED, $result->getStatus());
    $this->assertSame('on_insert', $result->getNodeId());
    $this->assertFalse($result->getOutput()->hasOutputData());
    $this->assertSame(NodeExecutionResult::SKIP_REASON_INPUT_MISSING, $result->getMetadataValue(NodeExecutionResult::SKIP_REASON_KEY));
    $this->assertSame('event', $result->getMetadataValue(NodeExecutionResult::SKIP_PARAMETER_KEY));
  }

}
