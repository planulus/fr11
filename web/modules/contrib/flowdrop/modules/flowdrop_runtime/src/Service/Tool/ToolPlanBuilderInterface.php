<?php

declare(strict_types=1);

namespace Drupal\flowdrop_runtime\Service\Tool;

use Drupal\flowdrop\DTO\Tool\ToolPlan;
use Drupal\flowdrop\DTO\Tool\ToolPlanBinding;
use Drupal\flowdrop_runtime\DTO\Compiler\DependencyGraph;

/**
 * Builds a run's {@see ToolPlan} from its dependency graph.
 *
 * The single place tool wiring is resolved and validated. Both execution
 * doors call it once per pipeline — the synchronous compiler at compile time,
 * the Job-mode launch paths right before job generation — so the two paths
 * apply the same rules and a run's tool sets are decided before its first
 * node executes.
 *
 * @internal
 *   Runtime wiring detail; not a stable API.
 */
interface ToolPlanBuilderInterface {

  /**
   * Builds the plan for a graph.
   *
   * Every node with incoming tool edges is resolved: its tool parents are
   * flattened through passthrough nodes (ToolBoxes) to the leaf tools, the
   * leaf names are checked for collisions, and the target is checked to be a
   * genuine consumer (ToolsAware) or a passthrough. Passthroughs get no entry
   * of their own — their set lands on the consumers they forward to.
   *
   * Tools a caller bound to an exposed tool port join the set of the node
   * behind that port as a leaf source: bound to a consumer they are its tools;
   * bound to a ToolBox they are forwarded to every consumer the box feeds. An
   * exposed tool port nobody bound runs empty and is recorded as
   * `bound_by: none` on the consumers it would have fed.
   *
   * @param \Drupal\flowdrop_runtime\DTO\Compiler\DependencyGraph $graph
   *   The dependency graph (all edges).
   * @param list<array<string, mixed>> $inputPorts
   *   The workflow's `input_ports` exposure entries ({name, node_id, port,
   *   ...}); only tool-typed ones matter here.
   * @param \Drupal\flowdrop\DTO\Tool\ToolPlanBinding|null $binding
   *   Tools the caller bound to one exposed tool port, or NULL.
   *
   * @return \Drupal\flowdrop\DTO\Tool\ToolPlan
   *   The plan; empty when the graph has no tool edges and no tool ports.
   *
   * @throws \Drupal\flowdrop_runtime\Exception\ToolWiringException
   *   On a passthrough cycle or excessive nesting, a leaf-name collision
   *   within one consumer's set, a tool edge into a node whose processor
   *   neither consumes nor forwards tools, a binding to a port that is not
   *   an exposed tool port, or a bound reference that does not resolve.
   */
  public function build(DependencyGraph $graph, array $inputPorts = [], ?ToolPlanBinding $binding = NULL): ToolPlan;

}
