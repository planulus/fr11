<?php

declare(strict_types=1);

namespace Drupal\flowdrop\Constants;

/**
 * Constants for reserved names in the FlowDrop system.
 *
 * These names are reserved for system functionality and cannot be used
 * by plugins for custom parameters or outputs. They are organized into
 * two groups:
 *
 * - Config keys: Reserved properties injected into configSchema by the
 *   API layer (NodesController). Plugins must not use these as regular
 *   parameter names unless implementing the corresponding feature.
 *
 * - Port names: Reserved port identifiers used by the orchestrator and
 *   the workflow editor for system-level ports.
 *
 * @see docs/development/reserved-names.md
 *
 * @api
 */
final class ReservedName {

  // --- Reserved config keys ---
  // These are intercepted by NodesController::deriveSchemas() and routed
  // to configSchema regardless of entity configuration.

  /**
   * Dynamic input port definitions config key.
   */
  public const DYNAMIC_INPUTS = 'dynamicInputs';

  /**
   * Dynamic output port definitions config key.
   */
  public const DYNAMIC_OUTPUTS = 'dynamicOutputs';

  /**
   * Gateway branch definitions config key.
   */
  public const BRANCHES = 'branches';

  /**
   * Per-instance title override config key.
   */
  public const INSTANCE_TITLE = 'instanceTitle';

  /**
   * Per-instance description override config key.
   */
  public const INSTANCE_DESCRIPTION = 'instanceDescription';

  /**
   * Per-instance visual type selection config key.
   */
  public const NODE_TYPE = 'nodeType';

  /**
   * Per-instance retry budget config key.
   *
   * An injected reserved config property (like {@see INSTANCE_TITLE}) present
   * on every executable node: how many times the engine retries the node on a
   * retryable failure before giving up. Defaults to 0 (no retry). Read at job
   * generation into the job's `max_retries` field; only consumed when the
   * node processor throws a
   * {@see \Drupal\flowdrop\Exception\RetryableExceptionInterface}.
   */
  public const MAX_RETRIES = 'maxRetries';

  /**
   * Per-instance port order + exposure config key.
   *
   * An injected reserved config property (like {@see MAX_RETRIES}) present on
   * every executable node: a per-direction ordered list of the node's ports,
   * shaped `{inputs: [{id, exposed?}], outputs: [{id, exposed?}]}`. Array index
   * encodes display order relative to the metadata default; the optional
   * `exposed` flag overrides the port's metadata `exposedByDefault` and is
   * stored only when it diverges. A node the author never touched stores no
   * `ports` key at all (pure metadata default order + exposure).
   *
   * Order is cosmetic (the engine never reads it); exposure is semantic in v2 —
   * a not-exposed port is hidden on the canvas, not wireable, and not
   * runtime-overridable — so the engine reads exposure from `data.config`, not
   * from an editor-only `extensions.ui` blob.
   */
  public const PORTS = 'ports';

  /**
   * Per-instance confirmation-gate choice — config key AND input port.
   *
   * As a config key (an injected reserved config property, like
   * {@see MAX_RETRIES}): the workflow author's `require`/`waive` choice
   * (2.1.x booleans still read), honored only when the node type's
   * ConfirmationSettings grant that author control — a stored choice whose
   * control was revoked is inert. Absent means "no opinion": the type
   * policy applies, and when that is also unset the gate derives from the
   * executor plugin's HasSideEffectsInterface at gate time.
   *
   * As a runtime input (a reserved port declared in metadata only when the
   * type grants the dynamic `require` control): a truthy value requires an
   * operator approval for that execution. Arm-only by design — a dynamic
   * value can add an approval, never remove one — and enforced at the gate,
   * so a wired value on an ungranted type is ignored.
   */
  public const REQUIRES_CONFIRMATION = 'requiresConfirmation';

  /**
   * Per-instance sub-workflow execution mode — config key AND input port.
   *
   * An instruction to the engine about how to run the node, not data flowing
   * into the sub-workflow — the same family as {@see MAX_RETRIES}. Values are
   * the cases of
   * {@see \Drupal\flowdrop_workflow_executor\Enum\WorkflowExecutionMode}:
   * wait for the child, dispatch it and pause, or fire and forget.
   *
   * Dual-surfaced for the same reason as {@see REQUIRES_CONFIRMATION}, and it
   * is deliberately NOT a `__`-prefixed internal name: an internal param
   * can never take a config value (CFG-5), and both are needed.
   *
   * - As a config key: the author's design-time choice for this node,
   *   answering "how does this child run" where it is visible on the canvas.
   * - As a runtime input: a parent whose business logic decides the mode per
   *   execution wires a value in, which wins over the stored config by the
   *   ordinary precedence chain (CFG-4/5/6).
   *
   * Both surfaces are opt-in: the node type must open the corresponding gate.
   * Where neither is open, resolution falls to CFG-6's unconditional default,
   * `WorkflowExecutionMode::Job` — the parent waits for the child, which is
   * how sub-workflows behaved before this parameter existed. Async is never
   * reached by accident, and no site needs migrating to stay correct.
   *
   * Injected by `WorkflowNode::getParameterSchema()`, whose properties are the
   * TARGET workflow's author-named input ports. Injection is skipped when the
   * sub-workflow already declares a port of this name — the author's
   * declaration wins, as with a plugin-declared `loop_back` (SCH-32) — and
   * the processor reads no mode rather than reinterpreting author data.
   */
  public const EXECUTION_MODE = 'executionMode';

  /**
   * Per-instance sub-workflow session sharing — config key AND input port.
   *
   * Same family as {@see EXECUTION_MODE}: an instruction to the engine about
   * how to run the node, not data for the sub-workflow. TRUE runs the child
   * in the parent run's session, so the rows it writes (its replies, its
   * questions to a person) appear in the parent's conversation; FALSE gives
   * the child a session of its own, and the parent's conversation shows none
   * of them. The child's declared outputs return to the parent either way.
   *
   * Only meaningful for a synchronous (`job`) child of a parent that runs in
   * a session; an asynchronous child never shares.
   *
   * When nothing supplies a value, the site default
   * `flowdrop_workflow_executor.settings:sub_workflow_share_session` decides
   * (TRUE as shipped, which is how sub-workflows behaved before the setting
   * existed). Injected by `WorkflowNode::getParameterSchema()` and skipped,
   * like EXECUTION_MODE, when the target workflow declares a port of this
   * name.
   */
  public const SHARE_SESSION = 'shareSession';

  /**
   * Internal parameter carrying a paused sub-workflow's interrupt id.
   *
   * Injected by `WorkflowNode::getParameterSchema()` into every sub-workflow
   * node's parameter schema so the runtime's parameter resolver forwards it
   * on resume invocations — the resolver only forwards declared property
   * keys, so an undeclared name is stripped on every real invocation
   * (CFG-13). Deliberately `__`-prefixed (unlike {@see EXECUTION_MODE}): it
   * is engine-internal and must never take a config value (CFG-5).
   *
   * Reserved so a workflow author cannot expose a port under this name —
   * doing so would collide with the injected value in the same property
   * namespace (R4.e).
   */
  public const INTERRUPT_ID = '__interrupt_id__';

  // --- Reserved port names ---
  // These are used by the orchestrator and workflow editor.

  /**
   * Unified input port (accepts all connectable params as JSON).
   */
  public const PORT_INPUT = 'input';

  /**
   * Unified output port (provides all exposed outputs as JSON).
   */
  public const PORT_OUTPUT = 'output';

  /**
   * Trigger port for flow control signals.
   */
  public const PORT_TRIGGER = 'trigger';

  /**
   * A trigger node's event input (spec SCH-47).
   *
   * Every trigger node type declares it: connectable, always exposed,
   * required with `when_missing: skip`, not configurable, no default. Only
   * the start of a run fills it (a firing, or a simulated one); no edge may
   * target it (R16). A trigger that did not fire has nothing on it and skips
   * itself (CFG-21).
   */
  public const PORT_EVENT = 'event';

  /**
   * Prefix of a workflow's reserved input names (spec MAN-26).
   *
   * Each trigger node gives the workflow one derived, never-stored input,
   * `event:<node-id>`, binding that node's PORT_EVENT. The colon is outside
   * the declared-input alphabet (R4.a), so no author input can clash.
   */
  public const RESERVED_INPUT_EVENT_PREFIX = 'event:';

  /**
   * Tool input port a tool-consuming node exposes to collect wired tools.
   *
   * A node that declares an input port named `tool` (data type `tool`, marked
   * connectable) receives the tools wired into it. The runtime classifies the
   * incoming edge by this port's handle ("{nodeId}-input-tool"), the same way
   * it classifies trigger/loopback ports.
   *
   * @see docs/development/tool-aware-node-processors.md
   */
  public const PORT_TOOL = 'tool';

  /**
   * Loopback input port that re-enters a node within an iteration/agent loop.
   *
   * The value is `loop_back` (not `loopback`) to match the runtime: ForEach's
   * loopback port, StateGraphOrchestrator's loop detection, and the editor all
   * use `loop_back`. The edge classifier must agree with them.
   */
  public const PORT_LOOPBACK = 'loop_back';

  /**
   * Reserved output port a node emits on when its execution fails.
   *
   * An edge drawn from this port ("{nodeId}-output-error") defines the node's
   * error path: when the node fails terminally (after any retries) the engine
   * routes the error payload down it instead of failing the run. A node with
   * no error edge keeps the default behaviour — the failure fails the run.
   */
  public const PORT_ERROR = 'error';

  /**
   * Gateway output indicating which branches are active.
   *
   * A list of branch names, each naming one of the gateway's configured
   * branches — and so one of its output ports. A bare string is read as the
   * one-branch spelling for processors written before the list shape; see
   * BranchActivation::parse(), which is the only thing that interprets it.
   */
  public const ACTIVE_BRANCHES = 'active_branches';

  /**
   * Output carrying a node's update to the graph state.
   *
   * StateGraphOrchestrator reads this off the node's output and folds it into
   * GraphState — it is how ForEach advances its iterator. Engine channel, not
   * author-facing data: see self::CONTROL_OUTPUTS.
   */
  public const STATE_UPDATE = 'state_update';

  /**
   * Output carrying typed artifacts produced by a tool node's execution.
   *
   * A list of `{type, payload}` maps. When a tool node invoked via
   * {@see \Drupal\flowdrop\Service\Tool\ToolInvokerInterface::invokeTool()}
   * emits this key in its output, the invoker lifts it out of the data map
   * and attaches each valid entry to the returned
   * {@see \Drupal\flowdrop\DTO\Tool\ToolResultInterface} via
   * `withArtifact()`, so it survives independently of the prose message fed
   * back to the model. Engine channel, not wireable graph data: see
   * self::CONTROL_OUTPUTS.
   */
  public const ARTIFACTS = 'artifacts';

  /**
   * Reserved outputs the engine consumes as control signals.
   *
   * These carry flow-control state (branch decisions, graph-state updates)
   * or tool-call artifacts lifted by the tool invoker — never data a normal
   * data edge wires between nodes — so port exposure does not govern them:
   * exposure decides what is wireable and what gets persisted, while these
   * are read by the engine (or the tool invoker) directly off the node's raw
   * output. Filtering them by exposure silently severs the channel — a
   * hidden `state_update` stalls every ForEach loop, which then runs away
   * until max_iterations; a hidden `artifacts` would silently drop tool
   * artifacts depending on whether the author happened to expose the port.
   */
  public const CONTROL_OUTPUTS = [
    self::ACTIVE_BRANCHES,
    self::STATE_UPDATE,
    self::ARTIFACTS,
  ];

  /**
   * Parameter names that bypass entity config and route to configSchema.
   *
   * Used by NodesController::deriveSchemas() to detect parameters that
   * should always appear in the config form, never as input ports,
   * regardless of entity-level connectable/configurable flags.
   *
   * @return array<int, string>
   *   Parameter names that are always routed to configSchema.
   */
  public static function configSchemaOnlyParams(): array {
    return [
      self::DYNAMIC_INPUTS,
      self::DYNAMIC_OUTPUTS,
      self::BRANCHES,
    ];
  }

  /**
   * Names that are forbidden for use as dynamic port names.
   *
   * Used by DynamicPortTrait::validatePortNames() to reject user-defined
   * port names that would collide with system functionality.
   *
   * @return array<int, string>
   *   Names that cannot be used for dynamic ports.
   */
  public static function forbiddenPortNames(): array {
    return [
      self::PORT_INPUT,
      self::PORT_OUTPUT,
      self::PORT_TRIGGER,
      self::PORT_TOOL,
      self::PORT_LOOPBACK,
      self::PORT_ERROR,
      self::ACTIVE_BRANCHES,
      self::ARTIFACTS,
      self::BRANCHES,
      self::NODE_TYPE,
      self::INSTANCE_TITLE,
      self::INSTANCE_DESCRIPTION,
      self::MAX_RETRIES,
      self::PORTS,
      self::DYNAMIC_INPUTS,
      self::DYNAMIC_OUTPUTS,
    ];
  }

  /**
   * Names forbidden as a workflow's port-exposure entry `name`.
   *
   * These are internal parameter names the runtime injects into a
   * sub-workflow's parameter schema (see {@see INTERRUPT_ID}). An
   * author-chosen exposure name that collides with one would be shadowed by
   * the injected value. Used by `WorkflowValidator::checkExposure()` (R4.e).
   *
   * @return array<int, string>
   *   Names that cannot be used as an exposure entry's `name`.
   */
  public static function reservedExposureNames(): array {
    return [
      self::INTERRUPT_ID,
    ];
  }

}
