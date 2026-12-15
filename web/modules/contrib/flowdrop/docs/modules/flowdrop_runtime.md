# FlowDrop Runtime

> Execution engine for FlowDrop workflows with synchronous and asynchronous modes, real-time monitoring, snapshots, and JSONPath data extraction.

## Overview

The `flowdrop_runtime` module is the primary execution engine for FlowDrop workflows. It provides three orchestrators (synchronous, synchronous-pipeline, and asynchronous), a node runtime service for executing individual nodes, a workflow compiler for validation and optimization, and real-time monitoring capabilities.

The module also manages workflow snapshots — serialized execution state that enables orchestrator handover, resumption after interrupts, and audit trails. A built-in JSONPath service (RFC 9535 compliant) handles data extraction and mapping between nodes.

## Dependencies

- [flowdrop](flowdrop.md)
- [flowdrop_orchestration](flowdrop_orchestration.md) (orchestrator plugin system)
- [flowdrop_interrupt](flowdrop_interrupt.md) (human-in-loop support)
- [flowdrop_workflow](flowdrop_workflow.md) (workflow definitions)
- [flowdrop_pipeline](flowdrop_pipeline.md) (execution pipelines)
- [flowdrop_job](flowdrop_job.md) (job entities)
- [flowdrop_node_type](flowdrop_node_type.md) (node type definitions)

## Configuration

### Admin Pages

| Path | Description |
|------|-------------|
| `/admin/flowdrop/execute` | Execution overview |
| `/admin/flowdrop/execute/workflow` | Execute a workflow form |
| `/admin/flowdrop/execute/pipeline` | Execute a pipeline form |
| `/admin/flowdrop/execute/interact` | Pipeline interaction form |
| `/admin/flowdrop/snapshots/cleanup` | Cleanup old snapshots |
| `/admin/flowdrop/snapshots/{id}/view` | View a specific snapshot |

### Permissions

| Permission | Description |
|------------|-------------|
| `administer flowdrop_runtime` | Full access to runtime configuration and execution |

### Queue Configuration

The module creates two queues for background processing:

| Queue | Description |
|-------|-------------|
| `flowdrop_runtime_pipeline_execution` | Processes pipeline execution requests |
| `flowdrop_runtime_job_execution` | Processes individual job execution requests |

## Tips and Tricks

### Choosing an Orchestrator

| Orchestrator | Best For |
|-------------|----------|
| **Synchronous** | Quick workflows where you need immediate results (e.g., form processing, API responses) |
| **Synchronous Pipeline** | Workflows that need per-node tracking but run within a single request |
| **Asynchronous** | Long-running workflows, background processing, workflows with many nodes |

### JSONPath Data Extraction

The runtime includes an RFC 9535 compliant JSONPath service for extracting data from complex structures:

```php
$jsonPath = \Drupal::service('flowdrop_runtime.json_path');

// Extract a single value
$name = $jsonPath->extract($data, '$.users[0].name');

// Extract all matching values
$allNames = $jsonPath->extractAll($data, '$.users[*].name');

// Check if a path exists
if ($jsonPath->exists($data, '$.config.enabled')) {
  // ...
}

// Apply multiple mappings at once
$result = $jsonPath->applyMappings($sourceData, [
  'user_email' => '$.entity.email',
  'all_tags' => '$.entity.tags[*].name',
  'static_value' => 'literal:my_value',
]);
```

**Common JSONPath expressions:**

| Expression | Description |
|------------|-------------|
| `$.store.name` | Single value access |
| `$.users[*].email` | All elements of an array |
| `$.items[?(@.active)]` | Filter by condition |
| `$..name` | Recursive descent — all "name" fields |
| `$.books[-1]` | Last element |
| `$.items[0:5]` | Array slice |

### Multi-Source Input Ports (Fan-In)

When several edges target the **same** input port on a node, the engine keeps a
**single value** — it never aggregates the sources into an array. The value is
resolved by three rules:

1. **Only `COMPLETED` sources are candidates.** `FAILED` and `PENDING` sources
   contribute nothing — for the resolved value they are indistinguishable, since
   neither is in the pipeline's completed set.
2. **Last-executor-wins.** Among the completed candidates, the one with the
   highest `execution_order` (the source that finished *last*) takes the port.
   This flows naturally into loop order — each re-execution completes later, so
   it wins — and keeps error-recovery alternate paths easy to reason about.
3. **At least one completed source is required** for the port to populate at
   all. With zero completed sources the target node receives no input on that
   port.

#### Truth table

For four sources A, B, C, D wiring into one port, finishing in the order
A→B→C→D (so D, if completed, carries the highest `execution_order`), the port
resolves as follows. `✓` = completed, `—` = failed *or* pending:

| A | B | C | D | Port resolves to |
|---|---|---|---|------------------|
| — | — | — | — | *(nothing — node receives no input)* |
| ✓ | — | — | — | A |
| — | ✓ | — | — | B |
| — | — | ✓ | — | C |
| — | — | — | ✓ | D |
| ✓ | ✓ | — | — | B |
| ✓ | — | ✓ | — | C |
| ✓ | — | — | ✓ | D |
| — | ✓ | ✓ | — | C |
| — | ✓ | — | ✓ | D |
| — | — | ✓ | ✓ | D |
| ✓ | ✓ | ✓ | — | C |
| ✓ | ✓ | — | ✓ | D |
| ✓ | — | ✓ | ✓ | D |
| — | ✓ | ✓ | ✓ | D |
| ✓ | ✓ | ✓ | ✓ | D |

The winner is always the **last completed source to finish**, identified by
`execution_order` — *not* by node name or edge order. The A→B→C→D labelling is
only a concrete instantiation; if the real finish order differs, so does the
winner. When no source carries an `execution_order`, the tiebreak falls back to
ascending source-node-ID order (deterministic but arbitrary).

#### Timing: which row you land on

The table gives the value for a *given set of completed sources at the moment
the target resolves*. **When** that moment occurs decides which row is even
reachable, and that is governed separately by readiness in
`JobGenerationService::areJobDependenciesMet()`:

- **Continuous execution** uses **OR-within-port** readiness — the target fires
  the instant the *first* source completes. So in practice you usually land on a
  single-`✓` row; later-finishing sources are discarded because the node already
  ran.
- **Gated activation** (a HITL/approval node upstream, another input port, or a
  resume trigger) lets sources accumulate before the target is released. On
  resume the orchestrator re-scans readiness for the whole pipeline, so a
  half-filled fan-in (e.g. A completed, D still pending) resolves to whatever has
  completed — **it does not wait for pending siblings.**

> **Footgun:** a single input port is *first-completed-source-wins with no
> barrier*. If a workflow needs "wait for *all* sources, including a
> human-approved one, then combine," the native port will not do that — it
> surfaces one winner. Use a **Merge node** (distinct `in_1…in_N` ports) to
> collect multiple sources into an array or object.

This contract is pinned by the characterization test
`MultiSourcePortResolutionTest` (`testFanInResolvesToLatestCompletedSource`,
one assertion per truth-table row). A future opt-in array fan-in (upstream
request #1) must update that test on purpose.

### Processing Queues

For asynchronous workflows, process the queues with drush:

```bash
drush queue:run flowdrop_runtime_pipeline_execution
drush queue:run flowdrop_runtime_job_execution
```

### Snapshot Cleanup

Snapshots accumulate over time. Use the cleanup form at `/admin/flowdrop/snapshots/cleanup` or schedule periodic cleanup via cron to manage storage.

### Pipeline vs WorkflowSnapshot

The runtime uses two complementary tracking systems:

- **Pipeline + Jobs** (user-facing) — Content entities for admin UI progress tracking, queue management, retry mechanics. Each node gets its own job entity.
- **WorkflowSnapshot** (internal) — Single entity with embedded node states for state serialization, orchestrator handover, and debugging. Includes an `injected` flag to track whether node state was actually executed or pre-loaded from a handover.

## Developer API

> All PHP classes in this module are `@internal` and not part of the stable public API. They may change without notice in any release. See the [BC Policy](../reference/api/bc-policy.md) for details.

### Services

**Core Runtime:**

| Service ID | Class | Description |
|-----------|-------|-------------|
| `flowdrop_runtime.node_runtime` | `NodeRuntime` | Executes individual workflow nodes |
| `flowdrop_runtime.execution_context` | `ExecutionContext` | Manages execution state and data flow |
| `flowdrop_runtime.workflow_compiler` | `WorkflowCompiler` | Validates and optimizes workflow definitions |

**Real-Time Monitoring:**

| Service ID | Class | Description |
|-----------|-------|-------------|
| `flowdrop_runtime.real_time_manager` | `RealTimeManager` | Manages real-time event streams |
| `flowdrop_runtime.event_broadcaster` | `EventBroadcaster` | Broadcasts execution events |

**Storage:**

| Service ID | Class | Description |
|-----------|-------|-------------|
| `flowdrop_runtime.storage.drupal_pipeline` | `DrupalPipelineStorage` | Entity-based pipeline storage |
| `flowdrop_runtime.storage.drupal_job` | `DrupalJobStorage` | Entity-based job storage |
| `flowdrop_runtime.storage.inmemory_pipeline` | `InMemoryPipelineStorage` | In-memory pipeline storage for testing |

**Orchestrators:**

| Service ID | Class | Description |
|-----------|-------|-------------|
| `flowdrop_runtime.synchronous_orchestrator` | `SynchronousOrchestrator` | Direct node execution |
| `flowdrop_runtime.synchronous_pipeline_orchestrator` | `SynchronousPipelineOrchestrator` | Pipeline-based synchronous execution |
| `flowdrop_runtime.asynchronous_orchestrator` | `AsynchronousOrchestrator` | Queue-based background execution |

**Utilities:**

| Service ID | Class | Description |
|-----------|-------|-------------|
| `flowdrop_runtime.json_path` | `JsonPathService` | RFC 9535 JSONPath querying |
| `flowdrop_runtime.parameter_resolver` | `ParameterResolver` | Resolves node parameters |
| `flowdrop_runtime.data_flow_manager` | `DataFlowManager` | Manages data flow between nodes |
| `flowdrop_runtime.workflow_state_manager` | `WorkflowStateManager` | Unified state representation |
| `flowdrop_runtime.entity_snapshot_storage` | `EntitySnapshotStorage` | Persistent snapshot storage |
| `flowdrop_runtime.error_handler` | `ErrorHandler` | Error handling and recovery |

### Entities

#### FlowDropWorkflowSnapshot (Content Entity)

Stores serialized execution state for resumption, handover, and audit.

### Events

| Event | Description |
|-------|-------------|
| `flowdrop.pipeline.created` | Pipeline created |
| `flowdrop.pipeline.started` | Pipeline execution started |
| `flowdrop.pipeline.completed` | Pipeline completed successfully |
| `flowdrop.pipeline.failed` | Pipeline execution failed |
| `flowdrop.pipeline.paused` | Pipeline paused (e.g., for interrupt) |
| `flowdrop.pipeline.cancelled` | Pipeline cancelled |
| `flowdrop.job.created` | Job created |
| `flowdrop.job.started` | Job execution started |
| `flowdrop.job.completed` | Job completed successfully |
| `flowdrop.job.failed` | Job execution failed |

### Key DTOs

| DTO | Description |
|-----|-------------|
| `OrchestrationRequest` | Request object containing workflow, pipeline, and input data |
| `OrchestrationResponse` | Response with execution results |
| `NodeExecutionContext` | Context passed to node processors during execution |
| `NodeExecutionResult` | Result from individual node execution |
| `WorkflowSnapshot` | Complete serialized workflow execution state |
| `NodeSnapshot` | Individual node execution state within a snapshot |

### API Endpoints

Live run status is served by the pipeline status API
(`/api/flowdrop/pipeline/{id}`, [flowdrop_pipeline](flowdrop_pipeline.md)),
which reads persisted entity state. The former `/api/flowdrop/status/*`
polling endpoints (plus `/health` and `/metrics`) read a request-scoped
in-memory tracker that no cross-request poll could ever see populated; they
were removed in 2.x.

**Snapshots:**

> These paths moved from `/api/flowdrop-runtime/…` in 2.x (#3592420). The old
> paths still answer as deprecated aliases until 3.0, but a refusal thrown
> before the controller runs there (a 403, an invalid `execution_id`) is not
> JSON and carries no `error_code`. Use the paths in the table.

| Method | Path | Description |
|--------|------|-------------|
| GET | `/api/flowdrop/snapshot/{execution_id}` | Get snapshot |
| POST | `/api/flowdrop/snapshot` | Save snapshot |
| DELETE | `/api/flowdrop/snapshot/{execution_id}` | Delete snapshot |
| GET | `/api/flowdrop/snapshots` | List snapshots |

## References

- [flowdrop_orchestration](flowdrop_orchestration.md) — orchestrator plugin system
- [flowdrop_stategraph](flowdrop_stategraph.md) — alternative stateful graph orchestrator
- [flowdrop_pipeline](flowdrop_pipeline.md) — pipeline entities
- [flowdrop_job](flowdrop_job.md) — job entities
- [Workflow Snapshots and Orchestrators](../development/workflow-snapshots-and-orchestrators.md)
- [Execution Dependency Rules](../development/execution-dependency-rules.md)
