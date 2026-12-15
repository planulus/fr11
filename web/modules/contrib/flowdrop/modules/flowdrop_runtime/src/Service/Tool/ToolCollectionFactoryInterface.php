<?php

declare(strict_types=1);

namespace Drupal\flowdrop_runtime\Service\Tool;

use Drupal\flowdrop\DTO\Tool\ToolCollectionInterface;
use Drupal\flowdrop\DTO\Tool\ToolPlan;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface;
use Drupal\flowdrop_runtime\DTO\Compiler\DependencyGraph;
use Drupal\flowdrop_runtime\DTO\Runtime\NodeExecutionContext;

/**
 * Hydrates one consumer's {@see ToolPlan} entry into live tool bindings.
 *
 * This is the seam where a serialised tool reference becomes an invoker: the
 * one place that knows how each reference source (a node of this graph, a
 * node of another workflow) is described to the model and executed inside
 * this run. Orchestrators call it right before a tool-consuming node runs,
 * with the plan the pipeline was created with — never re-deriving the set
 * from the canvas.
 *
 * @internal
 *   Runtime wiring detail invoked by orchestrators; not a stable API.
 */
interface ToolCollectionFactoryInterface {

  /**
   * Hydrates the tools available to a consumer node.
   *
   * @param \Drupal\flowdrop\DTO\Tool\ToolPlan $plan
   *   The run's tool plan.
   * @param string $consumerNodeId
   *   The node whose tools to hydrate.
   * @param \Drupal\flowdrop_runtime\DTO\Compiler\DependencyGraph $graph
   *   The run's dependency graph, used to resolve `node` references and
   *   their wired inputs.
   * @param \Drupal\flowdrop_runtime\DTO\Runtime\NodeExecutionContext $context
   *   The current execution context.
   * @param string $executionId
   *   The execution ID, needed to run tool nodes on demand.
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface|null $pipeline
   *   The LIVE pipeline instance of the current run. When given, every tool
   *   invocation is recorded as a normal pipeline job item; when NULL, tool
   *   calls run unrecorded.
   *
   * @return \Drupal\flowdrop\DTO\Tool\ToolCollectionInterface
   *   The available tools (empty when the plan has no entry for the node).
   */
  public function hydrate(
    ToolPlan $plan,
    string $consumerNodeId,
    DependencyGraph $graph,
    NodeExecutionContext $context,
    string $executionId,
    ?FlowDropPipelineRuntimeInterface $pipeline = NULL,
  ): ToolCollectionInterface;

}
