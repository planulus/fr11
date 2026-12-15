<?php

declare(strict_types=1);

namespace Drupal\flowdrop_runtime\Service\Runtime;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\flowdrop\DTO\Tool\ToolCollectionInterface;
use Drupal\flowdrop\Service\FlowDropNodeProcessorPluginManager;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface;
use Drupal\flowdrop_runtime\DTO\Compiler\DependencyGraph;
use Drupal\flowdrop_runtime\DTO\Runtime\NodeExecutionContext;
use Drupal\flowdrop_runtime\Service\Observer\JobObserverRegistryInterface;
use Drupal\flowdrop_runtime\Service\Tool\ToolCollectionFactory;
use Drupal\flowdrop_runtime\Service\Tool\ToolGraphFlattenerInterface;
use Drupal\flowdrop_runtime\Service\Tool\ToolPlanBuilder;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Default {@see ToolProjectorInterface} implementation.
 *
 * A thin adapter over the two halves that replaced it: it builds a
 * {@see \Drupal\flowdrop\DTO\Tool\ToolPlan} for the graph with
 * {@see ToolPlanBuilder} and hydrates the consumer's entry with
 * {@see ToolCollectionFactory}. Orchestrators no longer call it — they build
 * the plan once per pipeline and hydrate per node — so a projection here
 * re-derives the plan on every call, which is exactly the per-node cost the
 * split removed.
 *
 * @deprecated in flowdrop:2.5.1 and is removed from flowdrop:3.0.0. Build
 *   the plan once with ToolPlanBuilderInterface and hydrate per consumer
 *   with ToolCollectionFactoryInterface.
 *
 * @see https://www.drupal.org/project/flowdrop/issues/3592439
 *
 * @internal
 */
final class ToolProjector implements ToolProjectorInterface {

  /**
   * Builds the plan the projection is hydrated from.
   */
  private readonly ToolPlanBuilder $planBuilder;

  /**
   * Hydrates the consumer's plan entry.
   */
  private readonly ToolCollectionFactory $factory;

  /**
   * Constructs a ToolProjector.
   *
   * @param \Drupal\flowdrop\Service\FlowDropNodeProcessorPluginManager $nodeProcessorManager
   *   The node processor plugin manager.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\flowdrop_runtime\Service\Runtime\NodeRuntimeServiceInterface $nodeRuntime
   *   The node runtime, passed to the scoped invoker for tool execution.
   * @param \Psr\Log\LoggerInterface $logger
   *   The logger.
   * @param \Drupal\flowdrop_runtime\Service\Tool\ToolGraphFlattenerInterface $toolGraphFlattener
   *   The tool-graph flattener resolving passthrough (ToolBox) wiring.
   * @param \Symfony\Contracts\EventDispatcher\EventDispatcherInterface|null $eventDispatcher
   *   The event dispatcher the scoped invoker uses for JobCompletedEvent when
   *   tool calls are recorded as pipeline jobs.
   * @param \Drupal\flowdrop_runtime\Service\Observer\JobObserverRegistryInterface|null $observerRegistry
   *   The request-scoped job-completion observer registry, passed to the
   *   scoped invoker so tool-plane job completions reach a waited turn's
   *   observer exactly like orchestrated node completions (optional).
   */
  public function __construct(
    FlowDropNodeProcessorPluginManager $nodeProcessorManager,
    EntityTypeManagerInterface $entityTypeManager,
    NodeRuntimeServiceInterface $nodeRuntime,
    LoggerInterface $logger,
    ToolGraphFlattenerInterface $toolGraphFlattener,
    ?EventDispatcherInterface $eventDispatcher = NULL,
    ?JobObserverRegistryInterface $observerRegistry = NULL,
  ) {
    @trigger_error('The ' . __CLASS__ . ' class is deprecated in flowdrop:2.5.1 and is removed from flowdrop:3.0.0. Build the plan once with ToolPlanBuilderInterface and hydrate per consumer with ToolCollectionFactoryInterface. See https://www.drupal.org/project/flowdrop/issues/3592439', E_USER_DEPRECATED);
    $this->planBuilder = new ToolPlanBuilder($toolGraphFlattener);
    $this->factory = new ToolCollectionFactory(
      $nodeProcessorManager,
      $entityTypeManager,
      $nodeRuntime,
      $logger,
      $eventDispatcher,
      $observerRegistry,
    );
  }

  /**
   * {@inheritdoc}
   */
  public function project(
    string $consumerNodeId,
    DependencyGraph $graph,
    NodeExecutionContext $context,
    string $executionId,
    ?FlowDropPipelineRuntimeInterface $pipeline = NULL,
  ): ToolCollectionInterface {
    return $this->factory->hydrate(
      $this->planBuilder->build($graph),
      $consumerNodeId,
      $graph,
      $context,
      $executionId,
      $pipeline,
    );
  }

}
