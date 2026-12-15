# FlowDrop Orchestration Connector

Exposes FlowDrop workflows to external automation platforms (like Activepieces) via the [Orchestration](https://www.drupal.org/project/orchestration) module.

All PHP classes in this module are `@internal`. See the [BC Policy](../../docs/reference/api/bc-policy.md) for details.

## Overview

This module creates a bridge between FlowDrop's workflow system and external automation platforms. It introduces:

1. **Orchestration Invoke Trigger** - A new trigger type that fires when external platforms invoke a workflow
2. **Services Provider** - Exposes workflows as callable services via the Orchestration API
3. **Poll Support** - Allows external platforms to poll for workflow results

Results are retrieved by **polling only**. This module dispatches no outbound
HTTP and registers no webhooks: delivery semantics (timeouts, retry, dedup) are
not an adapter's job, and polling reads persisted pipeline state, so it cannot
stall a caller and survives changes to the execution engine.

## How It Works

### For Workflow Authors

1. Create a workflow in FlowDrop
2. Add an **Orchestration Trigger** node to start the workflow
3. Configure the trigger with:
   - Description (shown to external platform users)
   - Expected payload schema
   - Orchestrator settings (sync/async, retry policy, etc.)
4. The workflow is now available to external platforms

### For External Platforms

**Service Discovery:**
```
GET /orchestration/services
Authorization: Basic <credentials>
```

Returns list of available FlowDrop workflows with their configuration schemas.

**Execute Workflow:**
```
POST /orchestration/service/execute
Authorization: Basic <credentials>
Content-Type: application/json

{
  "id": "flowdrop::my_workflow__node_abc123",
  "config": {
    "payload": {
      "field1": "value1",
      "field2": "value2"
    }
  }
}
```

The response is immediate, and its `status` is one of three values:

| `status` | Meaning |
|---|---|
| `completed` | Final. `results` holds the workflow output |
| `interrupted` | The run paused (human decision, external call). `results` holds what completed so far; `metadata.interrupt.interrupt.id` identifies the interrupt |
| `queued` | Accepted for asynchronous execution; nothing has run yet |

For the last two, keep **`execution_id`** and poll for the result. It is the
pipeline entity id on every orchestrator, and it is the same identifier the
poll response returns as `pipeline_id`, so it is what correlates a call to its
eventual result.

**Poll for Results:**
```
POST /orchestration/poll
Authorization: Basic <credentials>
Content-Type: application/json

{
  "name": "flowdrop_pipelines",
  "timestamp": 1234567890
}
```

## Requirements

- Drupal 11.2+
- FlowDrop Workflow module
- FlowDrop Trigger module  
- FlowDrop Runtime module
- Orchestration module (drupal/orchestration)

## Installation

1. Enable the module:
   ```bash
   drush en flowdrop_orchestration_connector
   ```

2. Grant the Orchestration module's permission to the role your external
   platform authenticates as.

   > ⚠️ At `orchestration` 1.0.0 this cannot be done. The module's routes
   > require a permission named `use orchestration`, but `permissions.yml`
   > defines `use orchestration connect` — so the routes require a permission
   > nothing declares and only user 1 (who bypasses permission checks) can
   > reach the API. Reported upstream; until it is fixed there is no way to
   > provision a non-superuser service account.

3. Create workflows with Orchestration Trigger nodes

## Trigger Configuration

When you add an Orchestration Trigger node to a workflow, a trigger
configuration entity is created. Event-type-specific settings live under
`conditions.custom`:

- **Payload Schema**: JSON Schema describing the expected input. Published to
  the external platform so it can render typed fields
- **Required Fields**: Surfaced in discovery so the platform can mark them
  required in its own form

Plus the shared **Orchestrator Settings**:

- Type: `synchronous_pipeline` (default) or `asynchronous`
- Pipeline mode: new, reuse, or singleton
- Retry policy
- Timeout

## What this module deliberately does not do

It is an adapter. It translates between the Orchestration API and FlowDrop's
trigger system, and leaves everything else to the parties better placed to do
it. A narrow surface that always works is worth more here than a wide one that
sometimes does.

| Not supported | Who handles it instead |
|---|---|
| Webhook / push delivery | The platform polls. Delivery semantics — timeouts, retry, dedup — are not an adapter's job |
| Validating the payload | Nothing is enforced here. `payload_schema` and `required_fields` are declarative metadata; a payload violating them is passed through unmodified for the workflow to deal with |
| Nested payload schemas | Only top-level properties become typed fields; deeper structure rides inside `payload` as an object |
| The in-memory `flowdrop_runtime:synchronous` orchestrator | It persists no pipeline, so its runs could never be polled. A trigger configured this way is logged and run on `synchronous_pipeline` instead |

## Poll Response

Poll requests return **terminal** runs since the last poll — completed, failed
and cancelled — so a caller always sees an end state rather than waiting on a
run that quietly stopped.

Only externally invoked runs are returned. Pipelines started by cron, entity
or form triggers are never exposed here, even though they carry a
`trigger_config_id` too.

`pipeline_id` is the same identifier `execute` returned as `execution_id`:

```json
[
  {
    "timestamp": 1234567890,
    "data": {
      "pipeline_id": "123",
      "workflow_id": "my_workflow",
      "trigger_config_id": "my_workflow__node_abc",
      "status": "completed",
      "started": 1234567880,
      "completed": 1234567890,
      "input_data": { ... },
      "output_data": { ... },
      "error_message": null
    }
  }
]
```

## Architecture

```
External Platform (Activepieces, etc.)
        │
        ▼
┌───────────────────────────────────────┐
│     Orchestration Module API          │
│  /orchestration/service/execute       │
└───────────────────────────────────────┘
        │
        ▼
┌───────────────────────────────────────┐
│  flowdrop_orchestration_connector     │
│     ServicesProvider.execute()        │
└───────────────────────────────────────┘
        │
        ▼
┌───────────────────────────────────────┐
│     InvokeTriggerService.invoke()     │
│  - Loads trigger configuration        │
│  - Builds orchestration request       │
│  - Executes via orchestrator          │
└───────────────────────────────────────┘
        │
        ▼
┌───────────────────────────────────────┐
│     FlowDrop Pipeline/Job System      │
│  - Creates pipeline entity            │
│  - Generates jobs from workflow       │
│  - Executes nodes                     │
└───────────────────────────────────────┘

Results flow back the other way, on the platform's schedule:

External Platform
        │  POST /orchestration/poll
        ▼
┌───────────────────────────────────────┐
│       PollEventSubscriber             │
│  - Reads persisted pipeline entities  │
│  - Returns terminal runs              │
└───────────────────────────────────────┘
```

## Troubleshooting

**Workflows not appearing in service list:**
- Ensure the workflow has an Orchestration Trigger node
- Check that the trigger is enabled (status = true)
- Verify the workflow is enabled

**Authentication failures:**
- Ensure basic_auth module is enabled
- User must have "use orchestration" permission
- Check credentials are correct

**No results coming back:**
- Results are retrieved by polling `/orchestration/poll`, not pushed. This
  module registers no webhooks
- Only runs backed by a pipeline entity are visible. The in-memory
  `flowdrop_runtime:synchronous` orchestrator persists nothing, so its runs
  never appear
- Only terminal runs are returned; a run still executing or paused appears once
  it finishes

## License

GPL-2.0-or-later
