# flowdrop_test

Test-only module that ships workflow fixtures consumed by the Playwright e2e suite at `tests/e2e/`. Not for production use — kept under `tests/modules/` (Drupal convention) and marked `hidden: true` / `package: Testing`.

## What it ships

`config/install/` contains five entries, all prefixed with `e2e_` so they never collide with workflows a developer might be editing locally:

| Config | Purpose |
|---|---|
| `flowdrop_workflow.flowdrop_workflow.e2e_calculator_user` | Parent workflow: chat input → JSON → sub-workflow calculator → confirmation |
| `flowdrop_workflow.flowdrop_workflow.e2e_calculator` | Sub-workflow that sums `values[]` (declares `input_ports` so `values` reaches the inner Calculator node) |
| `flowdrop_workflow.flowdrop_workflow.e2e_ask_confirmation` | Sub-workflow that raises a HITL confirmation interrupt |
| `flowdrop_node_type.flowdrop_node_type.flowdrop_workflow_executor_flowdrop_workflow_e2e_calculator` | Node-type wrapper for the calculator derivative (auto-generated in the editor; needed here as static install config) |
| `flowdrop_node_type.flowdrop_node_type.flowdrop_workflow_executor_flowdrop_workflow_e2e_ask_confirmation` | Same, for ask_confirmation |

## Prerequisite

The module lives under `tests/modules/`, so Drupal only discovers it when `extension_discovery_scan_tests` is `TRUE`. See `tests/e2e/README.md` ("Prerequisites") for the one-time settings change.

## Install / reinstall

```bash
ddev drush en flowdrop_test -y
```

Config in `config/install/` is only imported when the module is *installed* — editing a fixture in this directory does **not** propagate to an already-enabled site. Reinstall to pick up changes:

```bash
ddev drush pmu flowdrop_test -y
ddev drush en flowdrop_test -y
```

## Extending

To add a new fixture workflow, follow the "Adding a fixture" recipe in `tests/e2e/README.md`. Briefly: export the source workflow from your DB, rename IDs to `e2e_<id>`, strip the `uuid:` line, drop the file into `config/install/`, then reinstall.
