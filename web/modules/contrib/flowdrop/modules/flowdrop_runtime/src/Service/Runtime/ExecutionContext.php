<?php

declare(strict_types=1);

namespace Drupal\flowdrop_runtime\Service\Runtime;

use Psr\Log\LoggerInterface;
use Drupal\flowdrop\DTO\OutputInterface;
use Drupal\flowdrop_runtime\DTO\Runtime\NodeExecutionContext;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;

/**
 * Manages execution context for workflow runs.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
class ExecutionContext {

  /**
   * Logger channel for this service.
   *
   * @var \Psr\Log\LoggerInterface
   */
  private readonly LoggerInterface $logger;

  public function __construct(LoggerChannelFactoryInterface $loggerFactory) {
    $this->logger = $loggerFactory->get('flowdrop_runtime');
  }

  /**
   * Create a new execution context.
   *
   * @param string $workflowId
   *   The workflow ID.
   * @param string $pipelineId
   *   The pipeline ID.
   * @param array<string, mixed> $initialData
   *   The initial input data.
   *
   * @return \Drupal\flowdrop_runtime\DTO\Runtime\NodeExecutionContext
   *   The new execution context.
   */
  public function createContext(
    string $workflowId,
    string $pipelineId,
    array $initialData = [],
  ): NodeExecutionContext {
    return new NodeExecutionContext(
      workflowId: $workflowId,
      pipelineId: $pipelineId,
      initialData: $initialData,
    );
  }

  /**
   * Update context with node output.
   *
   * @param \Drupal\flowdrop_runtime\DTO\Runtime\NodeExecutionContext $context
   *   The execution context.
   * @param string $nodeId
   *   The node ID.
   * @param \Drupal\flowdrop\DTO\OutputInterface $output
   *   The node output.
   *
   * @return \Drupal\flowdrop_runtime\DTO\Runtime\NodeExecutionContext
   *   The updated context.
   */
  public function updateContext(
    NodeExecutionContext $context,
    string $nodeId,
    OutputInterface $output,
  ): NodeExecutionContext {
    $context->addNodeOutput($nodeId, $output);

    // Track execution order using an incrementing counter.
    // This counter is used for conflict resolution when multiple sources
    // target the same input port (latest execution = higher counter).
    $metadata = $context->getMetadata();
    $previousCounter = $metadata["execution_counter"] ?? 0;
    $executionCounter = (is_numeric($previousCounter) ? (int) $previousCounter : 0) + 1;
    $metadata["execution_counter"] = $executionCounter;
    $executionOrder = is_array($metadata["node_execution_order"] ?? NULL) ? $metadata["node_execution_order"] : [];
    $executionOrder[$nodeId] = $executionCounter;
    $metadata["node_execution_order"] = $executionOrder;
    $context->setMetadata($metadata);

    $this->logger->debug('Updated execution context for node @node_id (execution order: @order)', [
      '@node_id' => $nodeId,
      '@order' => $executionCounter,
    ]);

    return $context;
  }

  /**
   * Get input data for a node based on its dependencies.
   *
   * @param \Drupal\flowdrop_runtime\DTO\Runtime\NodeExecutionContext $context
   *   The execution context.
   * @param array<int, string> $nodeDependencies
   *   The IDs of the nodes this node depends on.
   *
   * @return array<string, mixed>
   *   The node input data.
   */
  public function getNodeInputData(
    NodeExecutionContext $context,
    array $nodeDependencies,
  ): array {
    $inputData = $context->getInitialData();

    // Add outputs from dependent nodes.
    foreach ($nodeDependencies as $dependencyNodeId) {
      $dependencyOutput = $context->getNodeOutput($dependencyNodeId);
      if ($dependencyOutput) {
        $inputData = array_merge($inputData, $dependencyOutput->toArray());
      }
    }

    return $inputData;
  }

  /**
   * Validate execution context.
   */
  public function validateContext(NodeExecutionContext $context): bool {
    if (empty($context->getWorkflowId())) {
      $this->logger->error('Execution context missing workflow ID');
      return FALSE;
    }

    if (empty($context->getPipelineId())) {
      $this->logger->error('Execution context missing pipeline ID');
      return FALSE;
    }

    return TRUE;
  }

  /**
   * Get execution summary.
   *
   * @param \Drupal\flowdrop_runtime\DTO\Runtime\NodeExecutionContext $context
   *   The execution context.
   *
   * @return array<string, mixed>
   *   The execution summary.
   */
  public function getExecutionSummary(NodeExecutionContext $context): array {
    return [
      'workflow_id' => $context->getWorkflowId(),
      'pipeline_id' => $context->getPipelineId(),
      'node_count' => count($context->getNodeOutputs()),
      'metadata' => $context->getMetadata(),
    ];
  }

}
