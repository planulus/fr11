# Orchestrator/runtime conformance fixtures

Each YAML file in this directory is one **executable truth-table row**: a
workflow topology, the node-type/port configuration it runs under, the runtime
stimulus, and the expected observable outcome. A shared PHPUnit harness loads
every file, runs the scenario against each orchestrator, and asserts the
`expect` block. The fixtures — not the prose docs — are the source of truth
for engine behavior; `docs/development/execution-dependency-rules.md` and
`docs/development/parameter-resolution-truth-table.md` must agree with them,
not the other way around.

When a harness run goes red, there are exactly two moves:

1. **It's a bug** — fix the engine; the fixture stays.
2. **It's an intended contract change** — update the fixture in the same
   commit; the fixture diff is the change record.

New axis, new orchestrator, or newly discovered edge case = new fixture file.
The harness never needs to change for new cases.

## Naming

- `topology-*` — when does a node execute (dependency rules, edge kinds,
  branch skipping, multi-source resolution).
- `ports-*` — what value does a parameter see and from which source
  (flag cascade, exposure, defaults, output filtering).

## File schema

```yaml
description: >
  One paragraph: which truth-table row this pins and why it matters.

covers:
  # Pointers back to the rule(s) this fixture pins. Free-form strings,
  # used for doc cross-checking, not by the harness. Specification-registry
  # rule ids bind as "spec-registry: <ID> (<hint>)".
  - "execution-dependency-rules: Rule 1 (trigger OR)"
  - "spec-registry: DATA-4 (same-port readiness = OR)"

node_types:
  # Node-type config as the runtime reads it (the E source). Keys mirror
  # flowdrop_node_type config: parameters carry the gate flags, outputs
  # carry exposure. Omitted flags get their real system defaults —
  # fixtures may omit keys precisely to pin the default polarity.
  probe:
    parameter_schema:
      # Plugin schema `properties` (the P source): type, default, etc.
      message:
        type: string
        default: null
    parameters:
      # Entity config (the E source): connectable / configurable /
      # required (absent => FALSE), exposed_by_default (absent => TRUE),
      # default (overrides schema default via `??`).
      message:
        connectable: true
        configurable: true
    outputs:
      result:
        exposed: true
        # exposed_by_default absent => TRUE (kept).

workflow:
  id: fixture_workflow
  nodes:
    - id: node_a
      type: probe
      data:
        config: {}          # Instance config (the I source), incl. the
                            # reserved `ports` exposure override.
  edges:
    - source: node_a
      target: node_b
      sourceHandle: node_a-output-result
      targetHandle: node_b-input-message
      # Handle grammar decides edge kind:
      #   *-input-trigger    => trigger edge
      #   *-input-loop_back  => loopback edge (never blocks, never a cycle)
      #   anything else      => data edge

runtime:
  initial_data: {}
  node_outputs:
    # What the stub processor returns per node (the R source for
    # downstream nodes). Nodes absent here return {}.
    node_a: { result: alpha }
  active_outputs:
    # Gateway semantics: which output port(s) a branching node activates
    # this run. Trigger/data edges leaving a listed node fire only from
    # the listed port; its other outputs are dead this run.
    gateway: a
  completion_order:
    # Optional explicit completion order (execution_order stamping), for
    # latest-executor-wins cases. Default: topological order.
    - node_a
    - node_b

expect:
  launch:
    # Optional. Full-stack expectation at the WorkflowLauncher boundary.
    # When refused: true, a full-stack harness asserts the launch is
    # rejected (naming the rule/ports) and goes no further; the keys below
    # then describe the BELOW-the-launcher contract (orchestrator/resolver
    # layer), i.e. the defense-in-depth behavior for callers that bypass
    # validation. Fixtures without this block launch cleanly.
    refused: true
    rule: R7
    ports: [node_id.port_name]
    rules_absent: []       # Optional: rules that must NOT have fired.
  status: completed         # Orchestration response status.
  executed: [node_a, node_b] # Set semantics unless executed_order given.
  executed_order: []        # Optional: exact order assertion.
  skipped: []               # Nodes that must NOT have executed.
  skipped_with:             # Optional: job status is `skipped`, and the
    node_c: { cause: input_missing, parameter: event }  # CFG-21 cause it
    node_d: {}              # records (none for an ordinary BR-7 skip).
  resolution:
    # Per node, per parameter: the resolved value AND which cascade
    # source supplied it. source: runtime | config | default | absent
    node_b:
      message: { value: alpha, source: runtime }
  outputs_after_filter:
    # Pins filterUnexposedOutputs: which declared outputs survive.
    node_a:
      kept: [result]
      stripped: []
  error: null
  # Or, for throwing rows:
  # error: { type: MissingParameterException, parameter: message }
```

Only `description`, `node_types`, `workflow`, and `expect` are required.
Every other key is optional; the harness applies the documented default.
Keep each fixture **minimal** — only the nodes, flags, and expectations the
row under test needs. If you find yourself asserting three unrelated things,
split the file.

## Harness notes (learned from running, not from the docs)

- **`runtime.initial_data` must name declared workflow inputs.** The
  launcher refuses unknown launch inputs (InvalidLaunchInputException) —
  you cannot smuggle a runtime value to an arbitrary parameter this way.
- **`expect.launch.refused` asserts the rule and the locators, not just the
  refusal.** `rule:` names the R-code; the validator's codes are
  `R<n>_<REASON>`, so `rule: R8` matches either `R8_EDGE_SOURCE_MISSING` or
  `R8_EDGE_TARGET_MISSING` but no other rule's. Each entry in `ports:` must be
  named by some error message — `node_id.port_name`, or a bare `node_id`
  where the rule's message names only the node. A refusal by the *wrong* rule
  is a different bug wearing the right exception, so both keys fail the
  fixture rather than decorating it. `rules_absent: [R6]` asserts a rule did
  **not** fire — the only way to pin a rule whose claim is that another rule's
  checks are skipped, since naming the rule that did fire says nothing about
  the one that should have stayed quiet.
- **`rule:` may be a list, and may name one reason code.** `rule: R4` matches
  any of R4's five codes; `rule: R4_NAME_FORMAT` matches that code only, which
  is how a fixture tells R4.a from R4.b. A list (`rule: [R8_EDGE_SOURCE_MISSING,
  R7_EDGE_TARGET_NOT_EXPOSED]`) asserts that every entry fired — for a graph
  refused by two rules at once. `rules_absent` takes codes or rule prefixes the
  same way.
- **`workflow.input_ports` / `workflow.output_ports` declare workflow-level
  exposure entries** (`name`, `node_id`, `port`), written to the workflow
  entity before launch. They exist for the R4 rules, which judge those
  entries; a fixture declaring neither is untouched.
- **`generate: N` on a node or edge entry stamps out N copies**, replacing
  `{i}` in every string value with the zero-based copy index. It exists for
  the size limits (R5.a: 500 nodes, R5.b: 1000 edges), which no hand-written
  fixture can reach.
- **`expect.resolution` asserts values only.** The `source` key is
  documentation for readers; encode the source in distinct sentinel values
  (`runtime_wins`, `config_wins`, …) so a wrong source shows up as a wrong
  value. The one structural exception: `{ absent: true }` asserts the key
  does NOT exist in the resolved bag at all (vs. present-as-NULL).
- **Branching types** are inferred: a node type is materialized on the
  branching stub when one of its nodes appears in `runtime.active_outputs`.
  Declare `branching: true` on the type to force it explicitly.
- The harness runs fixtures under the **synchronous pipeline orchestrator**
  by default (the site default queues for cron). Subclass
  ConformanceTestBase and override orchestratorSettings() to replay the
  same fixtures on another orchestrator.

## Conventions for stub node types

Fixtures reuse a small vocabulary so scenarios stay comparable:

- `emitter` — source node, no inputs; its `runtime.node_outputs` entry is
  the data it emits.
- `gateway` — branching node; `runtime.active_outputs` picks the live
  branch for this run.
- `probe` — the observed node; `expect.resolution` asserts what its
  parameters resolved to. Its parameter flags are the row under test.
