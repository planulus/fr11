# FlowDrop end-to-end tests

Playwright smoke tests that drive the FlowDrop playground UI against the local DDEV instance. The primary consumer is **Claude / an AI coding assistant**: after a refactor that could touch workflow execution or the playground, run this suite to confirm the happy path still works end-to-end.

## What's covered

A single smoke spec (`specs/calculator-smoke.spec.ts`) exercises the playground for `e2e_calculator_user`: it creates a session via `/admin/flowdrop/workflows/e2e_calculator_user/session/add` (redirects to `/session/{id}`, the chat page) and asserts:

1. The chat input becomes interactive on the new session page.
2. Sending `[3,1]` produces an assistant reply containing `4` (covers Chat Input → JSON to Data → sub-workflow `Run workflow: E2E Calculator` → Chat Output).
3. The downstream `Run workflow: E2E Ask Confirmation` sub-workflow raises a HITL interrupt, the user can click **Yes**, and the confirmation submission lands.

In a single ~5-second pass that hits: workflow executor derivatives, the sub-workflow `input_ports` exposure map, synchronous pipeline orchestration, the HITL interrupt cascade, session message persistence, and the Svelte playground UI.

## Prerequisites

- **DDEV running**, project URL `https://flowdrop.ddev.site` (override with `FLOWDROP_BASE_URL`).
- **Node.js** on the host (Playwright runs host-side, not inside DDEV).
- **Test module enabled** — `ddev drush en flowdrop_test -y`. The module is at `tests/modules/flowdrop_test/` and ships the `e2e_*` workflow fixtures the test depends on.
- **`extension_discovery_scan_tests = TRUE`** in `web/sites/default/settings.ddev.php` (or `settings.local.php`). Without this Drupal won't discover the test module under `tests/modules/`. The setting is local-only — `web/` is gitignored, so each clone enables it once:

  ```bash
  echo '$settings["extension_discovery_scan_tests"] = TRUE;' \
    >> web/sites/default/settings.ddev.php
  ddev drush cr
  ```

## Install & run

```bash
cd tests/e2e
npm install                   # one-time, installs @playwright/test
npx playwright install chromium  # one-time, downloads the browser
npx playwright test           # ~5 s
```

Other modes:

```bash
npx playwright test --ui       # Playwright UI inspector (headed)
npx playwright test --headed   # run headed without the inspector
npx playwright show-report     # open the HTML report from the last run
```

## How auth works

`global-setup.ts` runs once before the suite:

1. Deletes any leftover sessions for the test workflows so the playground starts in its first-visit state (otherwise the "Switch session" dropdown grows past the viewport and the test gets flaky).
2. Calls `ddev drush uli --uid=1` to mint a one-time login link.
3. Opens the link in a Playwright context, waits for the redirect to finish, and saves the resulting cookie jar to `.auth/admin.json`.

Every test then reuses `.auth/admin.json` via `playwright.config.ts → use.storageState`. No passwords are stored; the approach mirrors Drupal core's Nightwatch `drupalCreateUser` pattern.

## Adding a new test

1. Drop a new file under `specs/` named `*.spec.ts`.
2. If the scenario needs a workflow that doesn't exist yet, add a fixture (see "Adding a fixture" below) and reinstall the test module.
3. Use the existing spec as a template — the playground patterns (create session via `/session/add` → fill chat → click Send → poll) generalize.

Conventions used:

- **Stable hooks** — prefer `.message-bubble--user` / `.message-bubble--assistant` (Svelte component classes) and accessible role+name queries. Avoid relying on `[role="log"]` text alone — the log contains timing entries like `247ms` that match overly permissive substring checks.
- **Reload-poll for state** — see "Known quirks".

## Adding a fixture (new workflow)

The test module under `tests/modules/flowdrop_test/` ships workflow + node-type configs the suite depends on. To add another:

```bash
# 1. Export the workflow from your local Drupal site
ddev drush config:get flowdrop_workflow.flowdrop_workflow.<id> \
  > /tmp/source.yml

# 2. Rename IDs to e2e_<id> across the file. Pay attention to:
#    - top-level `id:`
#    - `executor_plugin: 'flowdrop_workflow_executor:flowdrop_workflow:<id>'`
#    - `flowdrop_workflow_executor_flowdrop_workflow_<id>` (node-type id)
#    Do NOT rename the inner `metadata.id` of nodes — those reference the
#    underlying processor plugin (e.g. `calculator`, `text_output`) which
#    must stay as-is.

# 3. Strip the `uuid:` line so Drupal regenerates on install.

# 4. Place at:
#    tests/modules/flowdrop_test/config/install/
#      flowdrop_workflow.flowdrop_workflow.e2e_<id>.yml

# 5. If the workflow is referenced by another via "Run workflow: ...",
#    you also need its derived node-type config. Export and rename it:
ddev drush config:get \
  flowdrop_node_type.flowdrop_node_type.flowdrop_workflow_executor_flowdrop_workflow_<id> \
  > /tmp/source-nt.yml

# 6. Update `global-setup.ts` so its session-cleanup step deletes sessions
#    for the new workflow ID too.

# 7. Reinstall the test module to pick up the new configs:
ddev drush pmu flowdrop_test -y
ddev drush en flowdrop_test -y
```

(Drupal's `config/install/` only fires on module install, so an enabled-and-then-updated module won't see new fixtures until reinstall.)

## Debugging a failure

Playwright writes artifacts to `test-results/` on failure. Useful files:

- **`test-failed-1.png`** — viewport at the moment of failure. Usually enough to see "ah, the wrong session was loaded" or "the modal blocked the click".
- **`video.webm`** — full test playback.
- **`trace.zip`** — open with `npx playwright show-trace test-results/<dir>/trace.zip` for a step-by-step inspector with DOM snapshots.

For failures that aren't UI-driven (e.g. the workflow returned the wrong value), cross-reference the DB:

```bash
# Find the most recent pipeline + its jobs
ddev drush sqlq "SELECT id, status FROM flowdrop_pipeline ORDER BY id DESC LIMIT 3"
ddev drush sqlq "SELECT id, label, status, error_message FROM flowdrop_job ORDER BY id DESC LIMIT 20"
# Read a specific job's input/output
ddev drush sqlq "SELECT input_data, output_data FROM flowdrop_job WHERE id = <id>"
```

## Known quirks

**Real-time log subscription doesn't always attach in headless Chromium.** When a session is created mid-page, the playground's SSE/poll subscription that streams "Pipeline started / Job completed / Assistant message" entries doesn't reliably bind in headless mode. The smoke test papers over this by reloading the page until the persisted state shows up. This means:

- Tests will appear slower than the workflow actually is — the workflow finishes in <300 ms, but the test may wait 1.5–3 s for a reload to pick it up.
- This is also a real UX bug for slow connections / refreshing users — worth fixing separately.

**Session cleanup is global.** `global-setup.ts` deletes *all* sessions for the test workflows, not just stale ones. If you have a session you want to inspect manually, do so before running the suite.

## When Claude should run this

Run the suite after changes to any of these:

| Change touches… | Why it matters |
|---|---|
| `modules/flowdrop_workflow_executor/` | `WorkflowNode` / `WorkflowExecutor` are dead-center in the path |
| `modules/flowdrop_runtime/` | Orchestrator changes can break sync pipeline behavior |
| `modules/flowdrop_session/` | `SessionExecutionService` is what the chat input talks to |
| `modules/flowdrop_interrupt/` | Confirmation step uses the interrupt/cascade machinery |
| `modules/flowdrop_node_processor/` | Calculator + JSON to Data + Chat Input/Output all live here |
| `modules/flowdrop_playground/` | The UI under test |
| `modules/flowdrop_ui_components/lib/flowdrop/` | Svelte chat input / message bubble |
| `modules/flowdrop_workflow/src/Service/WorkflowSchemaResolver*` | The bug this test was *born from* — `input_ports`/`output_ports` routing |

Quick command for the impatient:

```bash
(cd tests/e2e && npx playwright test)
```

It exits 0 on success and the smoke run takes about 15 seconds wall-clock including globalSetup.
