<?php

declare(strict_types=1);

namespace Drupal\flowdrop_workflow\Service;

use Drupal\flowdrop_workflow\Migration\MigrationReport;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;

/**
 * Deploy-time, all-or-nothing migration primitives for workflow instances.
 *
 * The seam this closes: changing a node type's schema or ports does nothing
 * to already-placed instances. `WorkflowDoctor` is the interactive,
 * per-workflow healing tool for an already-broken stored workflow, and it
 * deliberately saves partial fixes even when the result is still invalid.
 * This service is its opposite: a deploy-time consumer (typically a
 * `hook_post_update_NAME`) describes "every instance of X becomes Y" once,
 * and this service applies it uniformly across every stored workflow —
 * config-shipped or user-authored — refusing rather than saving anything
 * that would not validate. Both sit on the same
 * {@see WorkflowMutatorInterface}.
 *
 * Contract, every operation:
 * 1. Preflight refusal checks run before anything is mutated (e.g. a wired
 *    port with no mapping). A refusal never touches the workflow.
 * 2. The high-level op is translated into mutation records and applied via
 *    the mutator to the in-memory entity.
 * 3. The full {@see WorkflowValidatorInterface::validate()} run decides the
 *    rest: valid → save and return an `Applied` report; invalid → the
 *    pre-mutation snapshot is restored (nothing saved) and a `Refused` report
 *    carries the validator errors.
 * 4. Idempotent: re-running an op against an already-migrated workflow is a
 *    detected `Noop` — nothing is mutated or saved. Safe to re-run in a
 *    `hook_post_update_NAME`.
 *
 * All-or-nothing applies at the single-op granularity too: nodes, edges and
 * both exposure maps are snapshotted before mutating, and restored via the
 * setters on refusal (preflight or validation) — the entity is never left
 * partially mutated in memory, let alone saved that way.
 *
 * Every operation logs one notice (workflow id + op) when applied, and one
 * warning (workflow id + op + refusal codes) when refused. Nothing is logged
 * for a noop.
 *
 * @api
 */
interface WorkflowMigrationServiceInterface {

  /**
   * The node id given to an operation does not exist on the workflow.
   */
  public const UNKNOWN_NODE = 'unknown_node';

  /**
   * The target node type id does not exist.
   */
  public const UNKNOWN_NODE_TYPE = 'unknown_node_type';

  /**
   * The edge id given to an operation does not exist on the workflow.
   */
  public const UNKNOWN_EDGE = 'unknown_edge';

  /**
   * A wired port is neither mapped nor present under the same name.
   */
  public const UNMAPPED_WIRED_PORT = 'unmapped_wired_port';

  /**
   * An exposed port is neither mapped nor present under the same name.
   */
  public const UNMAPPED_EXPOSED_PORT = 'unmapped_exposed_port';

  /**
   * A rename target collides with an existing wired or exposed port name.
   */
  public const PORT_COLLISION = 'port_collision';

  /**
   * A caller-supplied node id already exists with a different node type.
   */
  public const NODE_ID_CONFLICT = 'node_id_conflict';

  /**
   * The caller did not supply a new node id where one is required.
   */
  public const MISSING_NODE_ID = 'missing_node_id';

  /**
   * A `$side` argument was neither 'input' nor 'output'.
   */
  public const INVALID_SIDE = 'invalid_side';

  /**
   * A wired incoming port has no entry in the reconnect map.
   */
  public const UNMAPPED_INCOMING_PORT = 'unmapped_incoming_port';

  /**
   * A wired outgoing port names no value in the reconnect map.
   */
  public const UNMAPPED_OUTGOING_PORT = 'unmapped_outgoing_port';

  /**
   * The mutated workflow failed the full structural validator.
   */
  public const VALIDATION_FAILED = 'validation_failed';

  /**
   * Re-anchors a node to a different node type, rewiring its mapped ports.
   *
   * Preserves the node's id, position and config; rewrites only
   * `data.metadata.node_type_id`. `$portMap` is per-direction — port names
   * are not unique across directions — and maps this node's *current* port
   * names to their names on `$newTypeId`. Every edge handle addressing a
   * mapped port, and every exposure entry targeting one, follows the map.
   *
   * Refuses (before mutating anything) when:
   * - `$nodeId` does not exist ({@see self::UNKNOWN_NODE}).
   * - `$newTypeId` does not exist ({@see self::UNKNOWN_NODE_TYPE}).
   * - a WIRED port of the node (source/target of some edge) is neither a key
   *   of `$portMap` for its direction nor present under the same name on
   *   `$newTypeId` ({@see self::UNMAPPED_WIRED_PORT}).
   * - an EXPOSED port of the node (referenced by an input/output exposure
   *   entry) is neither mapped nor present under the same name on
   *   `$newTypeId` ({@see self::UNMAPPED_EXPOSED_PORT}).
   *
   * Idempotent: when the node is already anchored to `$newTypeId` and no
   * edge or exposure entry still references any of `$portMap`'s *old* names,
   * the call is a `Noop`.
   *
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow to migrate.
   * @param string $nodeId
   *   The id of the node to re-anchor.
   * @param string $newTypeId
   *   The node type entity id to anchor to.
   * @param array{inputs?: array<string, string>, outputs?: array<string, string>} $portMap
   *   The port rename map, per direction: current port name => new port name.
   *
   * @return \Drupal\flowdrop_workflow\Migration\MigrationReport
   *   The migration report.
   */
  public function replaceNodeType(WorkflowDefinitionInterface $workflow, string $nodeId, string $newTypeId, array $portMap): MigrationReport;

  /**
   * Splits an edge in two through a newly inserted node.
   *
   * The original edge's target becomes `$newNode`'s `$inPort`; a fresh edge
   * carries `$newNode`'s `$outPort` on to the original edge's original
   * target/targetHandle. The new edge's id is deterministic
   * (`"{$edgeId}__{$newNode['id']}__out"`), so a re-run is detectable.
   *
   * `$newNode` MUST carry a caller-supplied `'id'` — the deterministic id
   * that makes this op idempotent; there is no server-minted fallback.
   *
   * Refuses (before mutating anything) when:
   * - `$newNode` carries no `'id'` ({@see self::MISSING_NODE_ID}).
   * - `$edgeId` does not exist ({@see self::UNKNOWN_EDGE}).
   * - `$newNode`'s id already exists on the workflow anchored to a different
   *   node type ({@see self::NODE_ID_CONFLICT}).
   *
   * Idempotent: when `$newNode`'s id already exists anchored to the same
   * node type, the call is a `Noop`.
   *
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow to migrate.
   * @param string $edgeId
   *   The id of the edge to split.
   * @param array<string, mixed> $newNode
   *   The complete raw-shape node to insert, including its `id`.
   * @param string $inPort
   *   The new node's input port name that receives the original edge.
   * @param string $outPort
   *   The new node's output port name that feeds the original target.
   *
   * @return \Drupal\flowdrop_workflow\Migration\MigrationReport
   *   The migration report.
   */
  public function insertNodeBetween(WorkflowDefinitionInterface $workflow, string $edgeId, array $newNode, string $inPort, string $outPort): MigrationReport;

  /**
   * Renames one port of one node, everywhere it is referenced.
   *
   * Rewrites every edge handle addressing `$nodeId`'s `$from` port on
   * `$side`, and every exposure entry (on the matching exposure side)
   * targeting it.
   *
   * Refuses (before mutating anything) when:
   * - `$nodeId` does not exist ({@see self::UNKNOWN_NODE}).
   * - `$side` is neither `'input'` nor `'output'` ({@see self::INVALID_SIDE}).
   * - `$to` already names an existing wired or exposed port on the same
   *   node + side ({@see self::PORT_COLLISION}).
   *
   * Idempotent: when nothing on this node + side currently references
   * `$from` (wired or exposed), the call is a `Noop`. `$from === $to` is
   * always a `Noop`.
   *
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow to migrate.
   * @param string $nodeId
   *   The id of the node whose port is renamed.
   * @param string $side
   *   The port direction: `'input'` or `'output'`.
   * @param string $from
   *   The current port name.
   * @param string $to
   *   The new port name.
   *
   * @return \Drupal\flowdrop_workflow\Migration\MigrationReport
   *   The migration report.
   */
  public function renamePort(WorkflowDefinitionInterface $workflow, string $nodeId, string $side, string $from, string $to): MigrationReport;

  /**
   * Re-anchors one edge to a different source and/or target.
   *
   * Each anchor argument is independently optional: NULL leaves that field
   * as stored. Thin, validated wrapper around the mutator's `RewireEdge`.
   *
   * Refuses (before mutating anything) when:
   * - `$edgeId` does not exist ({@see self::UNKNOWN_EDGE}).
   * - `$newSource` or `$newTarget` is given and does not name an existing
   *   node ({@see self::UNKNOWN_NODE}).
   *
   * Idempotent: when every non-NULL argument already matches the edge's
   * current value, the call is a `Noop`.
   *
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow to migrate.
   * @param string $edgeId
   *   The id of the edge to re-anchor.
   * @param string|null $newSource
   *   The new source node id, or NULL to leave it unchanged.
   * @param string|null $newSourceHandle
   *   The new source handle, or NULL to leave it unchanged.
   * @param string|null $newTarget
   *   The new target node id, or NULL to leave it unchanged.
   * @param string|null $newTargetHandle
   *   The new target handle, or NULL to leave it unchanged.
   *
   * @return \Drupal\flowdrop_workflow\Migration\MigrationReport
   *   The migration report.
   */
  public function rewireEdge(WorkflowDefinitionInterface $workflow, string $edgeId, ?string $newSource = NULL, ?string $newSourceHandle = NULL, ?string $newTarget = NULL, ?string $newTargetHandle = NULL): MigrationReport;

  /**
   * Removes a node, bridging its incoming edges directly to its outgoing ones.
   *
   * Unlike the mutator's `RemoveNode` (which cascade-deletes every connected
   * edge and leaves nothing in their place), this reconnects the graph around
   * the gap: for each incoming edge whose target port (parsed bare from its
   * `targetHandle`) is a key of `$throughMap`, and each outgoing edge whose
   * source port (parsed bare from its `sourceHandle`) equals that key's
   * mapped value, a bridging edge is created directly from the incoming
   * edge's source/sourceHandle to the outgoing edge's target/targetHandle.
   * Every connected incoming and outgoing edge is then explicitly removed
   * (disclosed in the report's changes, one `RemoveEdge` per edge), and
   * finally the node itself — the mutator's node-removal cascade remains a
   * backstop (e.g. for an id-less edge), but never the only record of an
   * edge's disappearance. Bridging edge ids are deterministic
   * (`"{incoming id}__{outgoing id}__bridge{n}"`).
   *
   * Refuses (before mutating anything) when:
   * - any WIRED incoming port (i.e. the target port of some incoming edge)
   *   has no entry in `$throughMap` ({@see self::UNMAPPED_INCOMING_PORT}).
   * - any WIRED outgoing port (i.e. the source port of some outgoing edge)
   *   is not among `$throughMap`'s values
   *   ({@see self::UNMAPPED_OUTGOING_PORT}).
   *
   * Idempotent: when `$nodeId` does not exist (already removed), the call is
   * a `Noop`.
   *
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow to migrate.
   * @param string $nodeId
   *   The id of the node to remove.
   * @param array<string, string> $throughMap
   *   Maps the removed node's incoming port names to its outgoing port
   *   names — BARE names, not qualified handles: an edge landing on a mapped
   *   incoming port is bridged to every edge leaving the corresponding
   *   outgoing port.
   *
   * @return \Drupal\flowdrop_workflow\Migration\MigrationReport
   *   The migration report.
   */
  public function removeNodeReconnect(WorkflowDefinitionInterface $workflow, string $nodeId, array $throughMap): MigrationReport;

  /**
   * Applies a batch of primitive operations as a single all-or-nothing unit.
   *
   * Design: `$ops` is invoked as `$ops($this, $workflow)`. Inside that
   * callable, the caller calls this service's own primitive methods
   * (`replaceNodeType()`, `renamePort()`, ...) on `$workflow` exactly as it
   * would outside a batch. While a batch is running, those primitive calls
   * still run their own preflight checks, but their apply step differs from
   * their standalone behaviour in two ways: the mutation is applied to the
   * in-memory entity immediately (so a later op in the same batch sees the
   * effect of an earlier one), but validation and save are deferred to the
   * end of the whole batch rather than run per op.
   *
   * A refusal from any op inside the batch aborts it immediately: the
   * pre-batch snapshot (nodes, edges, both exposure maps) is restored and
   * `migrate()` returns that op's `Refused` report. Nothing from earlier ops
   * in the same batch survives. If every op in the batch is individually a
   * `Noop`, `migrate()` returns `Noop` and never saves. Otherwise, once the
   * whole callable returns, the accumulated in-memory result is validated
   * once; invalid → restore the pre-batch snapshot and return a `Refused`
   * report ({@see self::VALIDATION_FAILED}); valid → save once and return an
   * `Applied` report listing every op's changes in order.
   *
   * Any exception the callable lets escape other than the internal batch-abort
   * signal — including one thrown by application code, not just a refusal —
   * is treated the same way: the pre-batch snapshot is restored, batch mode is
   * exited, and the exception propagates to the caller. The service is never
   * left stuck in batch mode by a callable that throws.
   *
   * Nested `migrate()` calls are not supported: calling `migrate()` again from
   * inside `$ops` throws `\LogicException` (caught by the exception-safety
   * path above, so the outer batch's state is still correctly restored).
   *
   * An individual primitive's `MigrationReport` returned while inside a batch
   * (i.e. to the batch's own `$ops` callable) is provisional: it reflects an
   * immediately-applied in-memory mutation, but the batch as a whole may
   * still abort or fail validation, in which case that op's effect is
   * discarded along with everything else in the batch. Only the report
   * `migrate()` itself returns is final.
   *
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow to migrate.
   * @param callable(self, \Drupal\flowdrop_workflow\WorkflowDefinitionInterface): void $ops
   *   Invokes this service's primitives, in batch mode, against $workflow.
   *
   * @return \Drupal\flowdrop_workflow\Migration\MigrationReport
   *   The migration report for the whole batch.
   */
  public function migrate(WorkflowDefinitionInterface $workflow, callable $ops): MigrationReport;

}
