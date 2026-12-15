<?php

declare(strict_types=1);

namespace Drupal\flowdrop\Plugin\FlowDropNodeProcessor;

/**
 * A tool consumer that forwards its tools into a run it starts.
 *
 * An ordinary {@see ToolsAwareInterface} consumer invokes its tools itself,
 * while it runs, so a tool input wired from another node is resolved from
 * live run state at each call. A forwarding consumer (the Run Workflow node)
 * never invokes anything: it hands its tool set to a child run as a typed
 * argument of that run's execution, and SNAPSHOTS its tools' wired inputs
 * when it runs, since the child has no upstream to resolve them from.
 *
 * Scheduling is the same for both: every consumer waits for the nodes that
 * feed its tools' wired inputs (tool readiness, an implicit dependency the
 * canvas does not draw). What this marker adds is the plan-time check: the
 * tools only reach anything if the run being started can take them, so the
 * plan builder asks {@see acceptsForwardedTools()} and refuses wiring that
 * would otherwise be dropped silently.
 *
 * @api
 */
interface ToolForwardingConsumerInterface extends ToolsAwareInterface {

  /**
   * Whether the run this consumer starts can receive forwarded tools.
   *
   * For the Run Workflow node: whether the target workflow exposes a
   * tool-typed input port. Checked at plan time, so wiring tools into a
   * consumer whose target cannot take them is refused at launch instead of
   * running with the tools ignored.
   *
   * @return bool
   *   TRUE when forwarded tools have somewhere to land.
   */
  public function acceptsForwardedTools(): bool;

}
