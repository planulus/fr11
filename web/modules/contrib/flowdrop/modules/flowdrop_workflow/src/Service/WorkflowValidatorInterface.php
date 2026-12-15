<?php

declare(strict_types=1);

namespace Drupal\flowdrop_workflow\Service;

use Drupal\flowdrop\DTO\ValidationResult;

/**
 * Validates a workflow definition's structural integrity.
 *
 * A single, transport-agnostic choke-point shared by every path that persists
 * a workflow (the entity form, the REST API) so they validate identically
 * rather than each re-implementing a subset. Operates on the raw structural
 * arrays — nodes, edges and exposure maps — so callers can validate a
 * prospective state before it is written, without an entity instance.
 *
 * The rules implemented here are the cheap, save-hot-path checks:
 * - R1: every node's declared executor plugin resolves to a real plugin.
 * - R2: node ids are unique. The read path indexes nodes by id, so a
 *   duplicate would silently collapse last-wins; the save boundary rejects it
 *   instead.
 * - R3: every edge carries a unique id. The read path
 *   ({@see \Drupal\flowdrop_workflow\DTO\WorkflowDTO::fromArray}) mints ids
 *   for legacy id-less edges so already-stored content still runs, but new
 *   saves must persist a stable edge identity — remedies, status maps and the
 *   editor all address edges by id.
 * - R4: exposure-map integrity (name format, per-side uniqueness, referenced
 *   node exists, referenced port is declared by the source plugin).
 * - R5: structural limits (node/edge counts, node id presence).
 * - R6: config validity — a node's user config (`data.config`) is validated
 *   per key against the config schema derived from the live node type + plugin
 *   (the single source of truth). Required config keys must be present; known
 *   keys must satisfy their type/enum/bound constraints (both block the save).
 *   Unknown keys are reported as warnings only — the runtime ignores any config
 *   key absent from the schema, so they cannot affect execution. This schema
 *   check (with R11 for expressions) is the one validation surface: plugins
 *   carry no per-processor validation hook.
 * - R7: every edge connects exposed ports only — a not-exposed port is not
 *   wireable, so an edge to/from one is rejected.
 * - R9: every node's node-type anchor (`data.metadata.node_type_id`) resolves
 *   to an existing node type entity. A node anchored to an unknown type has no
 *   schema, no ports and no executor — it can never run — so the save boundary
 *   rejects it while the author can still replace the type or remove the node.
 *   Legitimately anchor-less nodes (Notes and other non-executable nodes) are
 *   out of scope. Distinct from R1: R9 fires when the node type *entity* is
 *   missing; R1 fires when the entity exists but its declared processor
 *   *plugin* does not — the two never report the same defect twice.
 * - R8: every edge endpoint resolves to an existing node. The editor removes
 *   connected edges on node deletion and the swap flow drops incompatible
 *   edges, so dangling edges only arise from hand-edited JSON, imports or
 *   migrations; this rejects them at save/import time. The read path
 *   ({@see \Drupal\flowdrop_workflow\DTO\WorkflowDTO::fromArray}) repairs the
 *   same condition by pruning, so already-stored corruption still opens.
 * - R10: every exposure entry targets a port that is *exposed on the target
 *   node instance* — the exposure-map twin of R7. Hidden means hidden in both
 *   directions: a port the author hid on the canvas is not wireable (R7) and
 *   cannot be the source of a workflow-level input or output (R10). Effective
 *   exposure is resolved exactly as R7 resolves it (instance
 *   `config.ports[].exposed` override, else the port's metadata default).
 *   Ports the node type's metadata does not declare (dynamic/user-defined)
 *   carry no exposure default and are out of scope.
 * - R11: every expression configured on an expression-bearing node must pass
 *   its engine's `validate()`. A broken expression is mis-transcribed intent
 *   and would only surface as a runtime node failure; the save boundary is
 *   where the author can still fix it. Scoped to the known expression-bearing
 *   config keys of the in-tree processors (Data Extractor `path`, Data Mapper
 *   dynamic output values, Data Shaper `mapping` sources, Prompt Template
 *   `template`) — config carries no generic "this value is an expression"
 *   marker. Empty expressions are valid by every engine's contract, and an
 *   unknown engine id is left to R6's enum check rather than double-reported.
 * - R12: an edge must not connect a node to itself.
 * - R13: two edges must not connect the same source port to the same target
 *   port — the duplicate delivers nothing the first edge does not.
 * - R14: a non-empty string `data.edgeType` that
 *   {@see \Drupal\flowdrop\Constants\EdgeType::isKnown()} does not recognise
 *   is rejected at save. Left untreated, an unrecognised declaration falls
 *   through to the handle-based classifier ({@see
 *   \Drupal\flowdrop\Utility\EdgePortClassifier::edgeType()}) with no signal
 *   that the author's intent was lost — a typo like `loopbak` silently
 *   becomes an ordering edge, and if it was meant as a loopback it later
 *   hard-errors as a forward cycle with no hint of the real cause. An
 *   absent or empty declaration is not a typo — it keeps the handle
 *   fallback, which the classifier still needs for rows already stored with
 *   a bad value: R14 gates the save path only, never the read/compile path.
 * - R15: an exposure entry's optional chat-turn annotation (`turn`) is a
 *   value of the closed vocabulary
 *   ({@see \Drupal\flowdrop_workflow\Enum\InterfaceTurn}), on the side it
 *   belongs to, held by at most one input per value (`reply` is unbounded),
 *   on a port whose lane can carry it; `meta` is a mapping, and a `history`
 *   entry's `meta.limit` a positive integer. Save path only (see
 *   SAVE_ONLY_CODES).
 *
 * Schema-parity (comparing embedded node metadata against the live plugin
 * schema) is deliberately NOT done here — it instantiates plugins and walks
 * schemas, so it belongs to the import preflight and the diagnostics command,
 * not to every editor save.
 *
 * Errors and warnings are returned as a {@see ValidationResult}. Each item's
 * `parameter` is a locator the caller can route back to its own surface:
 * - `workflow` — a workflow-wide problem (R5 counts).
 * - `node.{id}` — a problem with a specific node (R1, missing id).
 * - `schema.{side}.{index}` — a problem with an exposure entry (R4, R10,
 *   R15), where
 *   `side` is `input` or `output` and `index` is the zero-based entry offset.
 * - `edge.{index}` — a problem with a specific edge (R7, R8, R14), where
 *   `index` is the zero-based edge offset.
 * Each item's `code` is a stable machine code (the `CODE_*` constants).
 *
 * @api
 */
interface WorkflowValidatorInterface {

  /**
   * Maximum number of nodes a workflow may contain.
   */
  public const MAX_NODES = 500;

  /**
   * Maximum number of edges a workflow may contain.
   */
  public const MAX_EDGES = 1000;

  /**
   * R1: a node declares an executor plugin that does not resolve.
   */
  public const CODE_PLUGIN_MISSING = 'R1_PLUGIN_MISSING';

  /**
   * R2: a node id is used by more than one node.
   */
  public const CODE_NODE_DUPLICATE_ID = 'R2_NODE_DUPLICATE_ID';

  /**
   * R3: an edge has no identifier.
   */
  public const CODE_EDGE_MISSING_ID = 'R3_EDGE_MISSING_ID';

  /**
   * R3: an edge id is used by more than one edge.
   */
  public const CODE_EDGE_DUPLICATE_ID = 'R3_EDGE_DUPLICATE_ID';

  /**
   * R9: a node's node-type anchor resolves to no existing node type.
   */
  public const CODE_NODE_TYPE_UNKNOWN = 'R9_NODE_TYPE_UNKNOWN';

  /**
   * R10: an exposure entry targets a port not exposed on the instance.
   */
  public const CODE_EXPOSURE_HIDDEN_PORT = 'R10_EXPOSURE_HIDDEN_PORT';

  /**
   * R11: a configured expression fails its engine's syntax validation.
   */
  public const CODE_EXPRESSION_INVALID = 'R11_EXPRESSION_INVALID';

  /**
   * R12: an edge connects a node to itself.
   */
  public const CODE_EDGE_SELF = 'R12_EDGE_SELF';

  /**
   * R13: an edge duplicates another edge's source and target ports.
   */
  public const CODE_EDGE_PARALLEL_DUPLICATE = 'R13_EDGE_PARALLEL_DUPLICATE';

  /**
   * R4: an exposed name does not match the allowed pattern.
   */
  public const CODE_NAME_FORMAT = 'R4_NAME_FORMAT';

  /**
   * R4: an exposed name is used more than once on the same side.
   */
  public const CODE_NAME_DUPLICATE = 'R4_NAME_DUPLICATE';

  /**
   * R4: an exposure references a node that does not exist.
   */
  public const CODE_NODE_MISSING = 'R4_NODE_MISSING';

  /**
   * R4: an exposure references a port the source plugin does not declare.
   */
  public const CODE_PORT_MISSING = 'R4_PORT_MISSING';

  /**
   * R4: an exposed name collides with a runtime-reserved parameter name.
   */
  public const CODE_NAME_RESERVED = 'R4_NAME_RESERVED';

  /**
   * R5: the workflow exceeds the maximum node count.
   */
  public const CODE_TOO_MANY_NODES = 'R5_TOO_MANY_NODES';

  /**
   * R5: the workflow exceeds the maximum edge count.
   */
  public const CODE_TOO_MANY_EDGES = 'R5_TOO_MANY_EDGES';

  /**
   * R5: a node has no identifier.
   */
  public const CODE_NODE_MISSING_ID = 'R5_NODE_MISSING_ID';

  /**
   * R6: a required config key is missing from a node's config.
   */
  public const CODE_CONFIG_REQUIRED = 'R6_CONFIG_REQUIRED';

  /**
   * R6: a config value violates its schema constraint (type/enum/bound).
   */
  public const CODE_CONFIG_INVALID = 'R6_CONFIG_INVALID';

  /**
   * R7: an edge lands on an input port that is not exposed on its target node.
   */
  public const CODE_EDGE_TARGET_NOT_EXPOSED = 'R7_EDGE_TARGET_NOT_EXPOSED';

  /**
   * R7: an edge emits from an output port that is not exposed on its source.
   */
  public const CODE_EDGE_SOURCE_NOT_EXPOSED = 'R7_EDGE_SOURCE_NOT_EXPOSED';

  /**
   * R8: an edge references a source node that no longer exists.
   */
  public const CODE_EDGE_SOURCE_MISSING = 'R8_EDGE_SOURCE_MISSING';

  /**
   * R8: an edge references a target node that no longer exists.
   */
  public const CODE_EDGE_TARGET_MISSING = 'R8_EDGE_TARGET_MISSING';

  /**
   * R14: an edge declares an unrecognised, non-empty `data.edgeType` string.
   *
   * See {@see \Drupal\flowdrop\Constants\EdgeType::isKnown()}.
   */
  public const CODE_EDGE_TYPE_UNKNOWN = 'R14_EDGE_TYPE_UNKNOWN';

  /**
   * R16: an edge targets a trigger node's reserved `event` input (SCH-47).
   *
   * A trigger's event comes from whatever started the run, never from
   * another node; a delivered edge value would outrank it (DATA-6).
   */
  public const CODE_EDGE_EVENT_INPUT = 'R16_EDGE_EVENT_INPUT';

  /**
   * R15.a: an exposure entry's `turn` is not in the chat-turn vocabulary.
   *
   * See {@see \Drupal\flowdrop_workflow\Enum\InterfaceTurn}.
   */
  public const CODE_TURN_UNKNOWN = 'R15_TURN_UNKNOWN';

  /**
   * R15.b: a `turn` value sits on the wrong side (an input value on an output).
   */
  public const CODE_TURN_DIRECTION = 'R15_TURN_DIRECTION';

  /**
   * R15.c: a second input carries an input `turn` value another input holds.
   */
  public const CODE_TURN_DUPLICATE = 'R15_TURN_DUPLICATE';

  /**
   * R15.d: the exposed port's lane cannot carry the entry's `turn` value.
   */
  public const CODE_TURN_TYPE = 'R15_TURN_TYPE';

  /**
   * R15.e: `meta` is not a mapping, or a history `meta.limit` is invalid.
   *
   * A history entry's `meta.limit`, when given, must be a positive integer.
   */
  public const CODE_TURN_META_INVALID = 'R15_TURN_META_INVALID';

  /**
   * R15.g: an exposure entry carries `turn`, which is deprecated.
   *
   * A WARNING (carried on ValidationWarning::getCode()), never an error: the
   * chat binding now lives in the workflow's Playground settings, and `turn`
   * is still read until flowdrop:3.0.0. Raised once per entry that carries
   * one, whatever its value. It goes away with `turn` in flowdrop:3.0.0.
   *
   * @see https://www.drupal.org/project/flowdrop/issues/3592465
   */
  public const CODE_TURN_DEPRECATED = 'R15_TURN_DEPRECATED';

  /**
   * Error codes that gate a WRITE boundary only, never execution.
   *
   * A code in this set means: the defect is real and worth refusing when the
   * definition is about to be persisted (an editor save, a bundle import, a
   * migration), but a definition that already reached storage carrying it
   * must still be allowed to run. The rule exists to stop the defect from
   * being written *again*, not to retroactively brick every workflow that
   * predates the rule — those are exactly the rows {@see
   * \Drupal\flowdrop_workflow_executor\Service\WorkflowLauncherInterface::launch()}
   * re-validates against on every call (a workflow written before the rule
   * existed, or through the entity API directly, never passed through this
   * validator at all). A caller re-running {@see self::validate()} at a write
   * boundary must treat every code as blocking, as always; only the launch
   * path drops the codes in this set from the result before deciding whether
   * to refuse.
   *
   * Currently: R14 ({@see self::CODE_EDGE_TYPE_UNKNOWN}) — the read/compile
   * path ({@see \Drupal\flowdrop\Utility\EdgePortClassifier::edgeType()})
   * tolerates an unrecognised `edgeType` unconditionally, so refusing it at
   * launch would contradict the read path's own contract instead of
   * enforcing anything. And R15 (the five `CODE_TURN_*` codes): `turn` and
   * `meta` describe how a chat session fills and reads the interface, not
   * whether the graph can run, so a stored annotation that predates the rule
   * (or reached storage through config import or the entity API) must not
   * stop a launch that does not involve a session at all.
   *
   * @var list<string>
   */
  public const SAVE_ONLY_CODES = [
    self::CODE_EDGE_TYPE_UNKNOWN,
    self::CODE_TURN_UNKNOWN,
    self::CODE_TURN_DIRECTION,
    self::CODE_TURN_DUPLICATE,
    self::CODE_TURN_TYPE,
    self::CODE_TURN_META_INVALID,
  ];

  /**
   * Validates a prospective workflow definition.
   *
   * @param array<int, array<string, mixed>> $nodes
   *   The workflow nodes, as stored on the entity.
   * @param array<int, array<string, mixed>> $edges
   *   The workflow edges, as stored on the entity.
   * @param array<int, array<string, mixed>> $inputPorts
   *   The input exposure map. Entries may carry author metadata
   *   (title/description/examples); the validator ignores it.
   * @param array<int, array<string, mixed>> $outputPorts
   *   The output exposure map.
   *
   * @phpstan-param list<array{name?: string, node_id?: string, port?: string, ...<string, mixed>}> $inputPorts
   * @phpstan-param list<array{name?: string, node_id?: string, port?: string, ...<string, mixed>}> $outputPorts
   *
   * @return \Drupal\flowdrop\DTO\ValidationResult
   *   The validation result. Valid when there are no errors; warnings never
   *   block.
   */
  public function validate(array $nodes, array $edges, array $inputPorts, array $outputPorts): ValidationResult;

}
