# Workflow Migration API

## Overview

Changing a node type's schema or ports does nothing to placed instances. Every
node-type evolution has historically been a bespoke migration — a one-off
`hook_update_N` rebuilt from scratch each time, and only ever able to heal
*config entities*: a workflow a site author built in the database, on their
own, had no healing path at all.

`WorkflowMigrationService` (service id `flowdrop_workflow.migrator`,
`@api`) is the reusable engine underneath that pattern. FlowDrop owns the
graph invariants, so it owns the safe primitives; only the module shipping the
schema change knows the intent, so that module writes the short
`hook_post_update_NAME` describing "every instance of X becomes Y with this map". The
service applies it uniformly whether the workflow shipped as config or was
authored entirely by a site user.

## When to use the migration service vs the workflow doctor

This is the one distinction that matters before writing any migration code —
`WorkflowDoctor` (see the workflow-doctor design record) solves an adjacent
but genuinely different problem, and reaching for the wrong one produces the
wrong failure mode.

| | `WorkflowMigrationService` | `WorkflowDoctor` |
|---|---|---|
| **When it runs** | Deploy time — typically a `hook_post_update_NAME` | Interactively — an editor opens the Doctor screen for one workflow |
| **Who drives it** | A module author describing "every instance of X becomes Y" | A site admin reviewing findings and picking remedies per issue |
| **Input assumption** | The stored workflow is presumed valid before the change | The stored workflow is already broken (missing plugin, bad config, drifted schema) |
| **On an invalid result** | **Refuses. Nothing is saved.** All-or-nothing | **Saves the partial fix anyway** — repairing an already-broken workflow must not be blocked by residual errors it doesn't yet know how to fix |
| **Scope** | Every stored workflow matching the consumer's criteria, batched | One workflow, one admin session |

Both sit on the same `WorkflowMutatorInterface` underneath, and neither
reimplements the other's contract. **Do not blend them**: a migration that
saved partial fixes would silently corrupt a graph believed valid; a doctor
that refused to save a partial repair would leave a stored workflow stuck
exactly as broken as it was found.

## The six primitives

Every primitive follows the same contract:

1. **Preflight refusal checks** run before anything is mutated. A refusal
   never touches the workflow.
2. The high-level op is translated into mutation records and applied via
   `WorkflowMutator` to the in-memory entity.
3. The full `WorkflowValidator::validate()` run on the result decides the
   rest: valid → save and return an `Applied` report; invalid → the
   pre-mutation snapshot is restored (**nothing saved**) and a `Refused`
   report carries the validator errors.
4. **Idempotent**: re-running an op against an already-migrated workflow is a
   detected `Noop` — nothing is mutated or saved. Safe to re-run in a
   `hook_post_update_NAME`.

```php
interface WorkflowMigrationServiceInterface {

  public function replaceNodeType(WorkflowDefinitionInterface $workflow, string $nodeId, string $newTypeId, array $portMap): MigrationReport;

  public function insertNodeBetween(WorkflowDefinitionInterface $workflow, string $edgeId, array $newNode, string $inPort, string $outPort): MigrationReport;

  public function renamePort(WorkflowDefinitionInterface $workflow, string $nodeId, string $side, string $from, string $to): MigrationReport;

  public function rewireEdge(WorkflowDefinitionInterface $workflow, string $edgeId, ?string $newSource = NULL, ?string $newSourceHandle = NULL, ?string $newTarget = NULL, ?string $newTargetHandle = NULL): MigrationReport;

  public function removeNodeReconnect(WorkflowDefinitionInterface $workflow, string $nodeId, array $throughMap): MigrationReport;

  public function migrate(WorkflowDefinitionInterface $workflow, callable $ops): MigrationReport;

}
```

### `replaceNodeType($workflow, $nodeId, $newTypeId, $portMap)`

Re-anchors a node to a different node type, preserving its id, position and
config; rewrites only `data.metadata.node_type_id`. `$portMap` is
**per-direction** — port names are not unique across directions — mapping the
node's *current* port names to their names on `$newTypeId`:

```php
$migrator->replaceNodeType($workflow, 'my_node', 'new_node_type', [
  'inputs'  => ['old_input_name' => 'new_input_name'],
  'outputs' => ['old_output_name' => 'new_output_name'],
]);
```

Every edge handle addressing a mapped port, and every exposure entry
targeting one, follows the map.

**Refuses** when:

- `$nodeId` does not exist — `UNKNOWN_NODE`.
- `$newTypeId` does not exist — `UNKNOWN_NODE_TYPE`.
- a **wired** port of the node (source/target of some edge) is neither a key
  of `$portMap` for its direction nor present under the same name on
  `$newTypeId` — `UNMAPPED_WIRED_PORT`.
- an **exposed** port of the node (referenced by an input/output exposure
  entry) is neither mapped nor present under the same name on `$newTypeId` —
  `UNMAPPED_EXPOSED_PORT`.

Naturally idempotent: once the node is anchored to `$newTypeId` and no edge
or exposure entry still references any of the map's *old* names, the call is
a `Noop`.

### `insertNodeBetween($workflow, $edgeId, $newNode, $inPort, $outPort)`

Splits an edge in two through a newly inserted node: the original edge's
target becomes `$newNode`'s `$inPort`; a fresh edge carries `$newNode`'s
`$outPort` on to the original target.

**`$newNode` MUST carry a caller-supplied `'id'`.** There is no server-minted
fallback — the id is the deterministic anchor that makes a re-run detectable.
The new edge's own id is derived deterministically
(`"{$edgeId}__{$newNode['id']}__out"`) for the same reason.

**Refuses** when:

- `$newNode` carries no `'id'` — `MISSING_NODE_ID`.
- `$edgeId` does not exist — `UNKNOWN_EDGE`.
- `$newNode`'s id already exists on the workflow anchored to a **different**
  node type — `NODE_ID_CONFLICT`.

Idempotent: when `$newNode`'s id already exists anchored to the *same* node
type, the call is a `Noop`.

### `renamePort($workflow, $nodeId, $side, $from, $to)`

Rewrites every edge handle addressing `$nodeId`'s `$from` port on `$side`,
and every exposure entry (on the matching exposure side) targeting it.

**Refuses** when:

- `$nodeId` does not exist — `UNKNOWN_NODE`.
- `$side` is neither `'input'` nor `'output'` — `INVALID_SIDE`.
- `$to` already names an existing wired or exposed port on the same node +
  side — `PORT_COLLISION`.

Idempotent: when nothing on this node + side currently references `$from`
(wired or exposed), the call is a `Noop`. `$from === $to` is always a `Noop`.

### `rewireEdge($workflow, $edgeId, $newSource?, $newSourceHandle?, $newTarget?, $newTargetHandle?)`

A thin, validated re-anchoring of one edge. Each anchor argument is
**independently optional** — `NULL` leaves that field as stored, so a partial
rewire (e.g. only `$newTargetHandle`) touches nothing else.

**Refuses** when:

- `$edgeId` does not exist — `UNKNOWN_EDGE`.
- `$newSource` or `$newTarget` is given and does not name an existing node —
  `UNKNOWN_NODE`.

Note that `rewireEdge()`'s own preflight only checks that referenced nodes
exist — it does **not** pre-check every full-validator rule (e.g. the R13
duplicate-parallel-edge rule). Re-anchoring an edge onto an
already-occupied source/target/handle tuple therefore passes preflight but
is caught by the post-mutation validate step, and is reported as
`VALIDATION_FAILED` rather than a dedicated refusal code — same outcome
(nothing saved), different stage.

Idempotent: when every non-`NULL` argument already matches the edge's
current value, the call is a `Noop`.

### `removeNodeReconnect($workflow, $nodeId, $throughMap)`

Removes a node, **bridging its incoming edges directly to its outgoing
ones** — unlike the doctor-vocabulary `RemoveNode` mutation, which
cascade-deletes every connected edge and leaves nothing in their place.
`$throughMap` maps the removed node's incoming port names to its outgoing
port names — **bare names**, not qualified handles:

```php
$migrator->removeNodeReconnect($workflow, 'mid', [
  'values' => 'values',
]);
```

For each incoming edge whose target port (parsed bare from `targetHandle`)
is a key of `$throughMap`, and each outgoing edge whose source port (parsed
bare from `sourceHandle`) equals that key's mapped value, a bridging edge is
created directly from the incoming edge's source/sourceHandle to the
outgoing edge's target/targetHandle. Bridging edge ids are deterministic
(`"{incoming id}__{outgoing id}__bridge{n}"`). Every connected incoming and
outgoing edge is then explicitly removed — each shows up as its own
`RemoveEdge` line in the report's `changes`, alongside the bridges and the
final node removal — before the node itself is removed; the mutator's
node-removal cascade remains a backstop (e.g. for an id-less edge) but is
never the only record of an edge's disappearance.

**Refuses** when:

- any **wired incoming** port (the target port of some incoming edge) has no
  entry in `$throughMap` — `UNMAPPED_INCOMING_PORT`.
- any **wired outgoing** port (the source port of some outgoing edge) is not
  among `$throughMap`'s values — `UNMAPPED_OUTGOING_PORT`.

Idempotent: when `$nodeId` does not exist (already removed), the call is a
`Noop`.

### `migrate($workflow, $ops)` — the batch primitive

Applies a batch of primitive operations as **one all-or-nothing unit**.
`$ops` is invoked as `$ops($this, $workflow)`; inside it, call the service's
own primitive methods on `$workflow` exactly as you would outside a batch.

```php
$report = $migrator->migrate($workflow, function (WorkflowMigrationServiceInterface $svc, WorkflowDefinitionInterface $wf): void {
  $svc->replaceNodeType($wf, 'step_a', 'step_a_v2', ['inputs' => ['old' => 'new']]);
  $svc->renamePort($wf, 'step_b', 'output', 'legacy_result', 'result');
});
```

Inside a batch, a primitive's own preflight checks still run, but its *apply*
step differs from standalone behaviour in two ways: the mutation is applied
to the in-memory entity **immediately** (so a later op in the same batch sees
the effect of an earlier one), while **validation and save are deferred to
the end of the whole batch**.

- A refusal from any op inside the batch **aborts it immediately**: the
  pre-batch snapshot (nodes, edges, both exposure maps) is restored and
  `migrate()` returns that op's `Refused` report. Nothing from earlier ops in
  the same batch survives.
- If every op in the batch is individually a `Noop`, `migrate()` returns
  `Noop` and never saves.
- Otherwise, once the whole callable returns, the accumulated in-memory
  result is validated **once**: invalid → restore the pre-batch snapshot and
  return a `Refused` report (`VALIDATION_FAILED`); valid → save **once** and
  return an `Applied` report listing every op's changes in order.

Internally this is implemented with a `MigrationAbortException`
(`@internal`) that a batched primitive throws instead of returning a refusal
report; only `migrate()` catches it. Any *other* exception the callable lets
escape is handled the same way — the pre-batch snapshot is restored, batch
mode is exited, and the exception then propagates to the caller — so a bug
in `$ops` itself can never leave the service stuck mid-batch.

**Nested `migrate()` calls are not supported**: calling `migrate()` again
from inside `$ops` throws `\LogicException`, caught by the same
exception-safety path above (the outer batch's snapshot is still restored
correctly).

**Reports returned inside a batch are provisional.** Each primitive called
from within `$ops` still returns its own `MigrationReport`, reflecting an
immediately-applied in-memory mutation — but the batch as a whole may still
abort (another op refuses) or fail the final validation, discarding that
op's effect along with everything else. Only the report `migrate()` itself
returns, once the batch completes, is final.

## Refusal codes, at a glance

| Code | Raised by |
|---|---|
| `unknown_node` | `replaceNodeType`, `renamePort`, `rewireEdge` |
| `unknown_node_type` | `replaceNodeType` |
| `unknown_edge` | `insertNodeBetween`, `rewireEdge` |
| `unmapped_wired_port` | `replaceNodeType` |
| `unmapped_exposed_port` | `replaceNodeType` |
| `port_collision` | `renamePort` |
| `node_id_conflict` | `insertNodeBetween` |
| `missing_node_id` | `insertNodeBetween` |
| `invalid_side` | `renamePort` |
| `unmapped_incoming_port` | `removeNodeReconnect` |
| `unmapped_outgoing_port` | `removeNodeReconnect` |
| `validation_failed` | any primitive, and `migrate()` |

Every code is a `WorkflowMigrationServiceInterface::*` constant — match on
the constant, never the string literal.

## The idempotency contract

Every primitive is safe to call twice with the same arguments against the
same (or an already-migrated) workflow — this is what makes the API usable
from a `hook_post_update_NAME`, which must tolerate being re-run.

Most primitives detect idempotency **structurally**: `replaceNodeType`
checks whether the node is already anchored to the target type with no old
port names still referenced; `renamePort` checks whether anything still
references the `$from` name; `rewireEdge` checks whether every requested
field already matches; `removeNodeReconnect` checks whether the node is
already gone.

**`insertNodeBetween` is the one exception**, and it is a *load-bearing*
one: nothing about "insert a new node here" is naturally repeatable, because
a server-minted id would mint a different node on every call. Idempotency is
achieved entirely because **the caller supplies the new node's id**, and
supplies it *deterministically* (e.g. derived from the edge id and the
schema-change identity, not `uniqid()`). A re-run that finds that id already
present, anchored to the same node type, is a `Noop`; anchored to a
*different* type, it is a refusal (`NODE_ID_CONFLICT`) rather than a silent
overwrite.

## The raw-stored-shape boundary

`WorkflowMigrationService` reads and writes exactly what is in storage —
`WorkflowDefinitionInterface::getNodes()` / `getEdges()` / `getInputPorts()`
/ `getOutputPorts()` and their setters — and never routes through
`WorkflowDTO::fromArray()`. That factory is a **read/execution-path**
normalizer: it merges node-type config defaults into `data.config`, prunes
edges whose source or target no longer resolves, and mints ids for
edge-less-id entries. All three of those are exactly the kind of silent
rewrite the save/validate/mutate boundary must never perform — a migration
that "helpfully" filled in a default while re-anchoring a node type would be
writing config the author never set, and a migration that silently dropped a
dangling edge would be doing repair work that belongs to the workflow
doctor, not to a deploy-time type migration.

Concretely: `replaceNodeType()` changing a node's type never touches that
node's `data.config` at all, and a dangling edge already present before a
migration survives it untouched — because the DTO never runs in this path.

## The handle-qualification nuance

Edges and exposure entries name a node's ports in two different shapes
internally — an edge handle is qualified (`"{nodeId}-{direction}-{port}"`,
e.g. `my_node-output-result`), while an exposure entry carries the bare port
name directly under its `port` key. **Consumers always pass bare port
names** — in a `$portMap`, as `$from`/`$to`, or in `removeNodeReconnect()`'s
`$throughMap` — never a qualified handle string. The engine (`WorkflowMutator`
and `WorkflowMigrationService` together) is what translates to and from the
qualified handle form wherever an edge is touched; no consumer needs to know
the difference.

## A complete example: `hook_post_update_NAME`

This is the pattern every deploy-time consumer follows: fetch the service,
batch over stored workflows at a fixed page size (mirroring
`flowdrop_workflow_post_update_legalize_loopback_edges`'s batching),
migrate every instance of the node type your module just changed, and
tolerate — never abort on — a per-workflow refusal.

```php
/**
 * Migrates every "legacy_extractor" instance to "data_extractor".
 *
 * Batched 25 workflows per pass; a refused workflow is logged and skipped
 * rather than aborting the whole run. Safe to re-run: replaceNodeType()'s
 * own idempotency makes an already-migrated workflow a no-op.
 *
 * @param array<string, mixed>|null $sandbox
 *   The batch sandbox.
 *
 * @param-out array<string, mixed> $sandbox
 */
function my_module_post_update_replace_legacy_fetch(?array &$sandbox = NULL): void {
  $storage = \Drupal::entityTypeManager()->getStorage('flowdrop_workflow');
  /** @var \Drupal\flowdrop_workflow\Service\WorkflowMigrationServiceInterface $migrator */
  $migrator = \Drupal::service('flowdrop_workflow.migrator');

  if (!isset($sandbox['ids'])) {
    $sandbox['ids'] = $storage->getQuery()->accessCheck(FALSE)->execute();
    $sandbox['total'] = count($sandbox['ids']);
    $sandbox['progress'] = 0;
    $sandbox['migrated'] = 0;
    $sandbox['refused'] = [];
  }

  $ids = is_array($sandbox['ids']) ? $sandbox['ids'] : [];
  $batch = array_splice($ids, 0, 25);
  $sandbox['ids'] = $ids;

  foreach ($batch as $id) {
    $sandbox['progress']++;
    $workflow = $storage->load($id);
    if (!$workflow instanceof \Drupal\flowdrop_workflow\FlowDropWorkflowInterface) {
      continue;
    }

    foreach ($workflow->getNodes() as $node) {
      $nodeId = $node['id'] ?? NULL;
      $typeId = $node['data']['metadata']['node_type_id'] ?? NULL;
      if (!is_string($nodeId) || $typeId !== 'legacy_extractor') {
        continue;
      }

      $report = $migrator->replaceNodeType($workflow, $nodeId, 'data_extractor', [
        'inputs' => ['source' => 'data'],
        'outputs' => ['extracted' => 'data'],
      ]);

      if ($report->isRefused()) {
        $sandbox['refused'][] = $id . ':' . $nodeId . ' (' . implode(',', $report->refusalCodes()) . ')';
      }
      elseif ($report->isApplied()) {
        $sandbox['migrated']++;
      }
      // A Noop needs no bookkeeping: nothing changed, nothing to report.
    }
  }

  $sandbox['#finished'] = ($ids === []) ? 1 : $sandbox['progress'] / max($sandbox['total'], 1);

  if ($sandbox['#finished'] === 1) {
    \Drupal::messenger()->addStatus(t('Migrated @count workflow node(s) to data_extractor.', [
      '@count' => $sandbox['migrated'],
    ]));
    if ($sandbox['refused'] !== []) {
      \Drupal::messenger()->addWarning(t('@count instance(s) could not be migrated automatically: @list', [
        '@count' => count($sandbox['refused']),
        '@list' => implode('; ', $sandbox['refused']),
      ]));
    }
  }
}
```

A batch version of the same hook, migrating two related node types in one
atomic step per workflow, replaces the inner `replaceNodeType()` call with
`migrate()`:

```php
$report = $migrator->migrate($workflow, function ($svc, $wf) use ($nodeId, $siblingId): void {
  $svc->replaceNodeType($wf, $nodeId, 'data_extractor', ['inputs' => ['source' => 'data']]);
  $svc->renamePort($wf, $siblingId, 'input', 'legacy_source', 'data');
});
```

If either op refuses, neither survives — the workflow keeps its pre-update
shape and the refusal is reported once, for the whole pair.

## See also

- `docs/development/specification-registry.md`, section `RT-MIG`, for the
  rules this API guarantees and the tests that pin them.
- The workflow-doctor design record (`.claude/plans/workflow-doctor.md`) for
  the interactive counterpart's own contract.
