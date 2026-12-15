# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

> **Older releases (1.x).** This file covers the **2.x** line. The 1.x release history — including **1.6.0**, the mandatory security release you upgrade through — lives in **[CHANGELOG-1.x.md](CHANGELOG-1.x.md)**.

## [2.7.3] - 2026-11-09

A **patch**: upgrading from 2.5.x or earlier no longer spends up to an hour
in `drush updb` on MariaDB. **No new database updates**: one existing
post-update, shipped in 2.6.0, does the same work faster. Read the 2.7.2 to
2.7.3 section of [UPGRADE.md](UPGRADE.md) for who it affects.

### Fixed

- **The job `pipeline_id` backfill is fast on MariaDB before 11.1.**
  `flowdrop_pipeline_post_update_backfill_job_pipeline_id()` wrote each
  pipeline's jobs with an `UPDATE … WHERE id IN (SELECT …)`. MariaDB before
  11.1 runs that subquery once per job row, so every statement walked the
  whole job table: on a site with about 7,000 pipelines the backfill took 52
  minutes. It now reads the job ids first and updates them by primary key,
  500 per statement. On a 7,407-pipeline MariaDB 10.11 database the whole
  `drush updb` went from 213 s to 11 s, with the same result row for row
  ([#3592505](https://git.drupalcode.org/project/flowdrop/-/work_items/3592505)).

## [2.7.2] - 2026-10-18

A **patch**: the bundled editor is `@flowdrop/flowdrop` 2.15.2. **No database
updates**; clear caches after updating.

### Fixed

- **A config section you open stays open while you type in it.** In a node's
  config panel, a collapsed section such as General folded shut again after
  the first letter typed into its Title or Description field. The section now
  starts open or closed as before, and after that stays the way you left it
  (fixed in `@flowdrop/flowdrop` 2.15.2).

### Changed

- **CI hygiene.** The cspell job on the 2.7.1 tag failed on a British
  spelling in a test comment; the comment now uses the American one.

## [2.7.1] - 2026-10-18

A **patch**: a run ends once, the way it was ended. A cancel written on the
run is no longer overwritten by `completed`, a finished run refuses to be
driven again, a question stays open across Pause and Resume, an answered
question is not resumed a second time, and resolving a budget signal no
longer runs a run in the request while its queued continuation waits.
Asynchronous runs with `flowdrop_interrupt` enabled no longer stall at every
execution budget pause. Each fix restores a rule FlowDrop for Drupal already
claims and has a test that fails on 2.7.0. **No database updates**; clear
caches after updating. Read the 2.7.0 to 2.7.1 section of
[UPGRADE.md](UPGRADE.md) for the behaviour notes.

### Fixed

- **A cancel written on the run is not lost.** Session Stop, admin Cancel,
  overlap Terminate and the expiry reaper write `cancelled` straight onto the
  pipeline. The running loop kept its in-memory copy and ended by saving
  `completed` over the cancel, announced a second time. The synchronous
  pipeline and StateGraph loops now re-read the stored status before each job
  and before the final status write, and stop without saving or announcing
  when the run already ended. Their interrupt and failure catches do the same,
  so a cancel that lands while a job raises a question, or just before an
  error escapes the loop, also stays. The question such a job raised is
  cancelled with its job instead of staying answerable in the inbox
  ([#3592486](https://git.drupalcode.org/project/flowdrop/-/work_items/3592486);
  INT-5, INT-11, ORC-15).
- **A finished StateGraph run is refused re-entry.** A late resume of a
  cancelled StateGraph or Playground run (a resolved interrupt, a reply) ran
  whatever was still ready and could complete the run. It is now refused with
  an `OrchestrationException` before anything is saved, as the synchronous
  engine already did (INT-11).
- **A duplicate queue item does not complete a finished run again.** The
  queue worker loaded the run before taking its execution claim. It now
  re-reads the run once it holds the claim and leaves a finished run alone,
  so a second item no longer marks it completed with empty results and
  announces it again. Nor does a chunk that finds its run completed by
  another executor (INT-11, ORC-15).
- **Pause then Resume keeps an open question open.** A run waiting on a
  person that got a Pause and then a Resume ended as `completed` on the
  synchronous pipeline engine, with the question still open. An interrupted
  job now pauses the run, as on StateGraph (ORC-11).
- **A timer sweep no longer resumes an answered question.** The scheduled
  interrupt sweep decided "still pending" on a copy loaded before it took the
  resolution lock; a person who answered in between had their run resumed
  twice. The interrupt is re-read after the lock is taken (INT-3).
- **One executor per run after a budget pause.** An asynchronous run that
  reaches its execution budget queues its continuation and raises an
  "Execution budget reached" Pause signal. Resolving that signal from the
  inbox resumed the run inline, in the request and without the per-run claim
  the queue worker takes, so both could execute the same job. Resolving it
  on a run whose worker queued the continuation now leaves the run to that
  item and adds none of its own, however the run was started; other
  synchronous and StateGraph runs still resume inline, under the claim. A
  worker that finds the claim held puts the item back with a delay instead
  of consuming it (ORC-14).
- **An answer given while the run is busy is not lost.** When another
  executor held the run, resolving its question reset the job and left the
  run to a worker that never picked it up: the run sat paused with nothing to
  answer. The job now stays interrupted until the resume holds the run, and a
  `resume` queue item takes over: the worker resets the job and runs the run,
  unless another question is still open. A `resume` item retried after a
  database error keeps the answer it carries (ORC-14, INT-3).
- **An answer given while a resume starts is seen.** The synchronous loop
  read its jobs once, so a question answered by another process during a
  Pause then Resume still looked open, and the run was left paused with
  nothing to answer. The loop reads the jobs afresh on every pass (ORC-11).
- **An error after a run is saved does not rewrite it.** A failing
  `PipelineCompletedEvent` subscriber, or a failing snapshot or final
  checkpoint, came after the engine had saved the run's outcome; the engine
  then answered as if another process had ended the run, with no results.
  The error is logged and the run keeps its outcome and results (ORC-15).
- **Asynchronous runs no longer stall at a budget pause.** With
  `flowdrop_interrupt` enabled, the queued continuation found the pending
  "Execution budget reached" signal and paused the run again before running a
  job, so the run only advanced once a person resolved the signal. A running
  continuation now retires that system-raised signal at its first check and
  honours whatever signal comes next, so a Pause or Cancel from a person stops
  it as before. The retirement is decided under the signal's resolve lock, so
  a resolve from the inbox at the same moment is never overwritten
  (INT-3, INT-5, INT-16).

### Changed

- **CI hygiene.** The drupal.org pipeline's cspell, phpstan (for the newer
  `phpstan-drupal` CI installs), phpcs and eslint jobs are green
  again; they are allowed to fail, so the 2.7.0 pipeline reported success
  over them. One test method was renamed for phpcs:
  `testStoredFalseForATriggerPortIsIgnored` is now
  `testStoredFalseForTriggerPortIsIgnored`. No runtime behaviour changed.

## [2.7.0] - 2026-10-17

**Highlights since 2.6.0.** A chat turn reads the workflow interface instead of
guessing which node takes the message (#3592465), and a workflow's chat moves
into its Playground settings: a workflow has no chat until somebody sets one up.
The editor gains Test mode (the Playground docked into the canvas), a Runs list,
an in-editor Doctor, Tidy up, caption nodes and a canvas right-click menu, and
Graphite becomes its default theme. The run, session, snapshot and list pages are
rebuilt for reading a run, and every list shows only the rows the viewer may
view. A required parameter can say that a missing value skips its node, so a
trigger that did not fire skips itself; trigger ports are always shown. The
session gets its own API and contracts (`SessionService` is deprecated), the
remaining API refusals carry an `error_code`, and the bundled editor is the
released `@flowdrop/flowdrop` 2.15.1. **Database updates and post-updates in
several modules: run `drush updatedb`, then clear caches.** Coming from 2.6.0,
read the 2.6.0 to 2.7.0 section of [UPGRADE.md](UPGRADE.md); it links every
detail. The alpha and beta sections below stay as they were released.

Since 2.7.0-beta1 only the bundled library moved (below). **No database
updates**; clear caches after updating.

### Changed

- **Bundled `@flowdrop/flowdrop` 2.14.0 → 2.15.0**
  (`flowdrop_ui_components/lib/flowdrop`, `package.json` now `^2.15.0`). The
  library adds `runCommand` to the mounted app, the `onExternalEdit` event
  handler and a `workflowSettingsSchema` mount option. FlowDrop for Drupal
  uses none of them, so the editor behaves as with 2.14.0: a node's external
  edit link still opens its URL. No new keys, settings or hooks.
- **Bundled `@flowdrop/flowdrop` 2.15.0 → 2.15.1** (`package.json` now
  `^2.15.1`), a fix release for autocomplete fields in node config forms. A
  filled field shows its label when the form opens instead of the stored
  value, when its schema sets `fetchOnFocus: true` and `minChars: 0`: the
  field sends that empty query once when the form opens, so the endpoint gets
  one more request per filled field. A list that opens above its field stays
  next to it, a search that times out says so and offers a retry, and
  requests that get a `401` at the same time share one auth refresh. FlowDrop
  for Drupal's own forms configure no such field; node types whose config
  schema does get the new behaviour.

## [2.7.0-beta1] - 2026-10-16

The first beta of 2.7.0. The 2.7.0 API is now frozen: from here to the stable
release only bug fixes go in. It bundles `@flowdrop/flowdrop` 2.14.0, trigger
ports are always shown, cached node type responses follow a renamed
sub-workflow, and form events no longer fire on an AJAX change or stop an AJAX
form from being cached. **No database updates**; clear caches after updating.
Read the 2.7.0-alpha4 to 2.7.0-beta1 section of [UPGRADE.md](UPGRADE.md).

### Changed

- **Trigger ports are always shown.** Every node that has a `trigger` input or
  output shows it. Neither an instance's `ports` override nor the node type's
  `reserved_port_exposure.trigger_input`/`trigger_output` can hide it: the
  stored values are ignored, not rewritten, so a workflow that wired a trigger
  its node type hid by default keeps working, and validation, parameter
  resolution, output stripping and the canvas agree. The port is served with
  `exposureLocked: true` (omitted when FALSE) and never with
  `exposedByDefault: false`, and `FlowDropNodeTypeInterface::isReservedPortExposedByDefault()`
  returns TRUE for the two trigger keys. The node type form shows the trigger
  rows' Exposed checkbox ticked and read-only. The lock goes by port name, so
  a `trigger` port a plugin declares itself is locked too. `loop_back` stays
  the author's to toggle. A FlowDrop for Drupal rule (EXPO-20), not a language
  rule.
- **Bundled `@flowdrop/flowdrop` 2.13.0 → 2.14.0**
  (`flowdrop_ui_components/lib/flowdrop`, `package.json` now `^2.14.0`). It
  reads `exposureLocked`: a locked port shows its "on" eye with a lock badge
  and no toggle. In the Ports tab, a port that still has connections, or is on
  the workflow interface, cannot be hidden and says why. Console `clear` keeps
  the interface (its entries stay, bindings dropped) and `clear --all` also
  removes the interface and the Playground chat settings. Deleting a node
  drops the Playground replies that named it, so the workflow saves. The
  library's "Default" theme is now called "Classic" (id `'classic'`); the old
  id still loads until 3.0.
- **The theme select says "Classic".** The UI settings form and
  `UiConfigBuilder::THEMES` label the `default` theme "Classic", the library's
  name for it since 2.14.0. The stored value stays `default`, which the
  library still loads.

### Fixed

- **One FlowDrop entry in the admin menu** (#3592484). The duplicate
  "FlowDrop" link under Configuration, which pointed at the dashboard already
  linked from Structure, is gone. `flowdrop.info.yml` names
  `configure: flowdrop.settings`, so the Extend page links to the FlowDrop
  settings.
- **Form events cost nothing on forms that cannot use them** (#3592482, parts
  a and b). `FormHooks::formAlter()` attaches the submit and validate handlers
  only when the event is enabled in `flowdrop_trigger.settings.form` and the
  form ID passes the allow and exclude lists (a config read through
  `EventFilterService::isFormEventAllowed()`), and adds that config's cache
  tag to the form. Form events are off by default, so most sites no longer
  build a form context on every form. `TriggerManager` keeps its run-time
  check. `handleFormValidate()` returns early on a partial validation pass, as
  core decides it (`FormStateInterface::getLimitValidationErrors()` is not
  NULL: an AJAX change on a select or checkbox, "Add another item", Cancel); a
  full validation, including a failing one, still fires. The handlers are
  attached as `Drupal\flowdrop_trigger\Hook\FormHooks:handleFormSubmit` (and
  `:handleFormValidate`) strings instead of `[$object, $method]` pairs, so a
  form stored in the form cache (an AJAX form) no longer carries the hook
  object and its services. In a kernel test, storing such a form failed with
  "Serialization of 'Closure' is not allowed".
  The default orchestrator is unchanged (part c).
- **A sub-workflow node's config-edit link names its target** (#3592475).
  `ExternalEditLink` has an optional `targetName`, emitted only when non-empty
  so existing payloads do not change. `WorkflowNode::getConfigEdit()` sets it
  to the target workflow's label (omitted when the workflow cannot be loaded)
  and no longer sends the filler `description`. `WorkflowNode` implements
  `CacheableDependencyInterface` with the target workflow's cache tags (the
  workflow list tag when it cannot be loaded), and
  `NodeMetadataResolver::buildForNodeType()` adds any processor that is a
  cache dependency to the cache metadata it collects. The cached node type
  responses (`/api/flowdrop/nodes`, by category, and a single node's
  metadata) are rebuilt when the target workflow is renamed or its interface
  changes, instead of serving the old name and ports.
- **Calculator fails on bad input instead of returning 0 or INF** (#3592483).
  An entry that is not an int, a float or a numeric string, a wrong number of
  values (`sqrt` takes exactly one, `power` exactly two, every other operation
  at least one), division by zero, the square root of a negative number and a
  non-finite result now throw `InvalidNodeConfigurationException`, so the run
  takes the error edge. Nothing is dropped silently, and `add` of `[7]` is 7.
  An unknown operation is reported as such before the values are checked.

## [2.7.0-alpha4] - 2026-10-15

The fourth alpha of 2.7.0. It bundles `@flowdrop/flowdrop` 2.13.0, which lets
Test mode and the Playground stop polling a finished session, and it fixes
what testing alpha3 turned up: **Load library defaults** loads the current
library defaults (Graphite, light) instead of a stale copy, a workflow's
Interface can expose a node's dynamic port, drift detection ignores key order,
and the loop doctor warns less. **No database updates**; clear caches after
updating. Read the 2.7.0-alpha3 to 2.7.0-alpha4 section of
[UPGRADE.md](UPGRADE.md).

### Changed

- **Bundled `@flowdrop/flowdrop` 2.12.0 → 2.13.0**
  (`flowdrop_ui_components/lib/flowdrop`, `package.json` now `^2.13.0`). 2.13.0
  adds one mount option, `playground`, which lets the editor tell Test mode's
  docked Playground when to stop polling (fdnpm#46). Nothing else changes.

### Fixed

- **Drift detection ignores key order in schema fragments**
  ([#3592469](https://www.drupal.org/project/flowdrop/issues/3592469)). A
  workflow whose stored schema snapshot held the same fragment with its keys in
  another order was reported as drifted. Keys are now compared sorted,
  recursively, and the `required` list of a schema object is sorted, because
  it is a set. `enum` order still counts.
- **`entity.presave` and `form.validate` say they only observe the event**
  ([#3592476](https://www.drupal.org/project/flowdrop/issues/3592476)). Nothing
  applies a run's result back to the entity about to be saved or to the form
  being validated, so a workflow cannot change the entity or reject the
  submission. The event type descriptions and a note on the trigger form said
  otherwise. They now say what happens. The note on the form comes from the
  event type's own description (a new optional `observeOnly` attribute
  parameter), so the text and the types that carry it have one source.
- **The library default settings come from the library build, not a hand-kept copy**
  ([#3592481](https://www.drupal.org/project/flowdrop/issues/3592481)). The old
  snapshot still held the 1.10.0 defaults, so **Load library defaults** loaded a
  dark preference and the Default theme. It now loads the current defaults
  (unchanged from 2.12.0 to 2.13.0): Graphite, the light colour scheme, the
  layout gaps, sidebar widths and the other keys added since 1.10.0. The bundle
  build in `modules/flowdrop_ui_components/lib/flowdrop` writes
  `build/library-defaults.json` from the library's `DEFAULT_SETTINGS`, and
  `LibraryDefaultSettings` reads that file, so a library bump needs no
  re-sync. The form shows an error when the file is missing.
- **Test mode and the Playground stop polling a completed or failed session**
  (fdnpm#46). FlowDrop leaves a finished session in `completed` or `failed`,
  and the library stopped polling only on `idle`, so a finished session was
  polled every 1.5 seconds for as long as the page stayed open. The editor now
  passes `playground.shouldStopPolling` (library 2.13.0) to Test mode, and the
  standalone Playground passes the same hook. Polling starts again on the next
  turn.
- **The loop doctor no longer warns about a skip it does not fail**
  ([#3592479](https://www.drupal.org/project/flowdrop/issues/3592479)).
  `LOOP_PORT_BEHIND_GATEWAY` claimed a consumer fed only from behind a gateway
  branch would fail on a round the gateway routes the other way. It does not
  when nothing else starts it that round: it gets no job and is skipped, so a
  save step behind an approval branch in a ForEach no longer shows a problem.
  The warning is kept for a consumer another input still starts on that round,
  which does fail with "cannot be satisfied", and its text now says what
  starts it.
- **A workflow's Interface can expose a node's dynamic port**
  ([#3592466](https://www.drupal.org/project/flowdrop/issues/3592466)). A
  port a node defines in its own `dynamicInputs` / `dynamicOutputs` (a Prompt
  Template's named inputs, a Data Mapper's outputs) was offered by the
  Interface tab and then refused on save with `R4_PORT_MISSING`. It is now
  accepted when the node type opts in to dynamic ports for that side, and the
  schema snapshot a parent's Run Workflow node reads keeps it. Nothing that
  validated before validates differently: a port the plugin declares wins over
  a dynamic one of the same name, an input definition is not an output port,
  and a malformed definition is still refused with `R4_PORT_MISSING`. A dynamic
  port's snapshot fragment carries its lane (`mixed` when it names none) and no
  JSON `type`, so it is unconstrained at the launch boundary; the definition's
  own `required` is ignored, and only the entry-level `required` counts.
- Development tooling only, no runtime change: `scripts/spec-coverage.php`
  reads every id in a `spec-registry:` list instead of only the first
  ([#3592413](https://www.drupal.org/project/flowdrop/issues/3592413)), so
  bindings that name several ids are all counted.

## [2.7.0-alpha3] - 2026-10-14

The third alpha of 2.7.0. It bundles the published `@flowdrop/flowdrop` 2.12.0
in place of the development build that 2.7.0-alpha2 shipped, so the editor is
now a release you can match against the library's own changelog. **No database
updates**; clear caches after updating. Read the 2.7.0-alpha2 to
2.7.0-alpha3 section of [UPGRADE.md](UPGRADE.md).

### Changed

- **Bundled `@flowdrop/flowdrop` 2.11.0-dev-9ecc00d6 → 2.12.0**
  (`flowdrop_ui_components/lib/flowdrop`, `package.json` now `^2.12.0`). On top
  of what the development build already had, 2.12.0 brings:
  - **Tidy up**: a broom in the canvas controls and **Tidy up** (⇧⌥T) in the
    pane menu lay out the graph as one undo step, and **Tidy node** (⇧S) tidies
    one node. A layout that would not improve is left alone; graphs over 120
    nodes are refused. The Console's `layout beautify` and the WebMCP
    `beautify_layout` tool now run the same sweep, and the new
    `layout node inspect` / `layout node beautify` commands (WebMCP
    `inspect_node_layout`, `beautify_node`) work on one node.
  - **Loopbacks draw as return lanes** (out of the source, under the loop body,
    back along a lane) instead of a curve through the cards, and layout keeps
    those lanes free. A card's interface tags count as part of the card.
  - **Layout gaps** (`editor.layoutGapX` / `layoutGapY`, defaults 120 / 40 px)
    sit on the 20 px layout grid: a stored value rounds to it, and a
    `--gap-x` / `--gap-y` or WebMCP gap off the grid is refused.
  - **Restored as deprecated** what the development build had removed outright:
    the `<html data-theme>` mirror of the editor's colour scheme (removed in
    3.0), and the WorkflowEditor console props, `FormToggle.hideLabel`,
    `ControlPanel.notice`, `NodeStatusOverlay` `size` / `position` /
    `showDetails` and the `chat.tools` message keys (accepted, no effect).
  - Accessibility fixes across ports, menus, toasts, the port picker and the
    node config gear; the Playground and the editor release the host colour
    scheme and stop polling a host run when they unmount.

  `getStatusColor()`, `getStatusBackgroundColor()` and `getStatusTextColor()`
  return `var(--fd-status-*)` instead of hex (already so in the development
  build); site JavaScript that parses the hex breaks.
- Development tooling only, no runtime change: the DDEV project runs the test
  suites against a RAM-backed MariaDB service (`db-test`), not the dev site's
  database. A full `ddev phpunit-parallel` drops from about 13.5 to 8 minutes,
  and an aborted run leaves no tables behind in the dev database. CI is
  unaffected.
- Development tooling only: the Playwright e2e suite follows the Playground's
  collapsed confirmation step, and skips a run page the dev site does not have
  without failing on the 404's console error.

## [2.7.0-alpha2] - 2026-10-10

The second alpha of 2.7.0. A workflow's chat moves out of the interface and into
its Playground settings, and a workflow has no chat until somebody sets one up
(headline below). The editor gains Test mode (the Playground docked into the
canvas), a Runs list and an in-editor Doctor, and Graphite becomes its default
theme. A required parameter can say that a missing value skips its node, and
triggers use it: a trigger that did not fire skips itself. Sites get a default
theme select and white-label branding. The bundled editor is a development
build of the next `@flowdrop/flowdrop` release (see Changed). **Database updates
and post-updates in six modules (among them a `third_party_settings` field on
sessions, a `started_by` field on pipelines, the chat binding written into the
Playground settings of every workflow that chats today, and a reserved `event`
input on every trigger node type) — run `drush updatedb`, then clear caches, and
run `drush flowdrop:playground:mark-sessions` if the update says sessions were
not checked.** Read the 2.7.0-alpha1 to 2.7.0-alpha2 section of
[UPGRADE.md](UPGRADE.md) first. Coming from 2.6.0, read the 2.6.0 to
2.7.0-alpha1 section too: two of its chat parts are replaced by this release.

> **Headline: a workflow has no chat until somebody sets it up (#3592465).** A session no longer guesses which node takes the person's message (the first node whose id contains `chat_input.` or `text_input.`) or which results are replies (every node whose type contains one of seven substrings). A workflow's chat binding is stored with the workflow as `third_party_settings.flowdrop_playground.chat`: which interface input receives the message, which the history, the session id and the message id, and which node ports print as replies. A turn reads those settings, else the deprecated interface `turn` annotations, else nothing; a message sent to a workflow with no bound `message` input is refused with a 400 (`MESSAGE_NOT_ACCEPTED`), and the Playground shows no chat box for it. **The upgrade writes the settings for every workflow that chats today** (from its interface `turn`, or from its `chat_input` / `chat_output` nodes by node type), so no site loses a working chat; a workflow of `text_input` / `text_output` nodes only gets nothing and has no chat until set up, and the workflow doctor lists it. **The deliberate behaviour change:** a sub-workflow running in its parent's session is never filled from the parent's turn, and posts its replies only when the parent's settings set `sub_workflow_replies`. For the shipped chat example the settings are:
>
> ```yaml
> third_party_settings:
>   flowdrop_playground:
>     chat:
>       message: message
>       replies:
>         - { node_id: chat_output.2, port: message }
>         - { node_id: chat_output.3, port: message }
> ```
>
> See UPGRADE.md, "Chat binding lives in Playground settings".

> **For a site on 2.7.0-alpha1:** alpha1's upgrade wrote `turn` annotations into the interface of stored chat workflows, and a turn read them. The Playground post-update moves those annotations into the Playground settings and removes them from the interface; a workflow you annotated by hand is moved the same way.

### Added

- **A workflow's chat binding is its Playground settings (#3592465)** (`flowdrop_playground`, `flowdrop_session`, `flowdrop_workflow`). `third_party_settings.flowdrop_playground.chat` on a workflow holds `message`, `history` (`{input, limit}`, limit 1 to 500, default 10), `session_id` and `message_id` (interface input names) and `replies` (`{node_id, port}`, a reply need not be on the interface), plus `sub_workflow_replies` (boolean). Saved with the workflow, so it is versioned, exported and imported with it; it is in the config schema and makes the workflow depend on `flowdrop_playground`.
    - **`TurnBindingResolverInterface`** (`flowdrop_session`, `@api`, service `flowdrop_session.turn_binding_resolver`) resolves a `TurnBinding` (`@internal`) for a session and a workflow; the turn, deferred and queued turns, interrupt resumes and a child in its parent's session all ask it. The shipped resolver reads the deprecated interface `turn`; `flowdrop_playground` decorates it: stored settings win, else the interface `turn`, else no chat. `SessionTurnService` refuses a message when the binding has no `message` input (`TurnMessageRefusedException`).
    - **The workflow API** carries `playground: {chat, resolved, source}` on every workflow payload (the editor page included) and takes `playground.chat` on a create or update (`null` clears; a bad value is a 422, `invalid_playground_chat`, nothing saved). `WorkflowPayloadEvent` and `WorkflowSaveRequestEvent` (`flowdrop_workflow`, `@internal`) are the seams `flowdrop_playground` uses for it.
    - **A save that strands the settings is refused:** a workflow API save whose settings point at an input, reply node or reply port it no longer has fails with a 422 and `PLAYGROUND_INPUT_MISSING`, `PLAYGROUND_REPLY_NODE_MISSING` or `PLAYGROUND_REPLY_PORT_MISSING`. Only a problem the save introduces refuses it; settings that already dangled do not block a save.
    - **Upgrade:** `flowdrop_playground_post_update_move_interface_turn_ports()` writes the settings for every workflow that chats today, from its interface `turn` (then removed) or from its `chat_input` / `chat_output` nodes by node type, and logs a warning where that differs from the 2.6 guess. For the shipped chat example the interface and settings are what the YAML in the headline shows. See UPGRADE.md for what is moved, what is left without chat and how to set it up.
    - **The workflow doctor** gains `playground_chat`: the interface still declares `turn` (`PLAYGROUND_TURN_DECLARED`, remedy moves it), settings half-set (`PLAYGROUND_CHAT_HALF_SET`), a stale input, reply node or reply port (the three `PLAYGROUND_*_MISSING` codes, remedy drops them), and chat-shaped nodes with no settings (info, `PLAYGROUND_CHAT_NOT_SET_UP`, remedy "Set up the chat from the chat nodes"). New mutation primitive `SetThirdPartySetting` (`@api`) and `ClearExposureTurn` (`@internal`).
    - **The Playground page** shows the chat box only when a `message` input is bound; `auto_run` still never starts a chat.
- **The editor opens in Test mode: `?mode=test`, a `test_mode_enabled` switch, and the editor's Playground task (#3592465)** (`flowdrop_ui_components`, `flowdrop_workflow`, `flowdrop_playground`). `/admin/flowdrop/workflows/{id}/editor?mode=test` opens the editor in Test mode, the Playground docked into the canvas. The page carries the mode as `data-editor-mode` on the editor container, `editor.js` passes it to the library as the `editorMode` mount option, and the library holds it back unless the canvas is editable and the workflow saved. A new setting, `test_mode_enabled` (on the UI settings form under "Editor surfaces", default on, a missing key counts as on), is sent as `features.testMode` and as `surfaces.testMode` in `data-ui-config`; switched off, `?mode=test` is ignored. In the editor's navbar the "Playground Sessions" task now reads **Test mode** and opens that URL; on every other page of the workflow it stays the sessions-list tab. `consolePlacement: sidebar` stays as shipped and no update flips it. The bundled library build has Test mode. `EditorMode` and `TestModeLink` are `@internal`.
- **A session's runs know the workflow version they ran (#3592465)** (`flowdrop_session`, `flowdrop_pipeline`). Every run a session starts is stamped, in its execution context, with the workflow as it was: a version (16 hex characters over every node's type, config and metadata, the edges, the declared interface ports and the workflow's third-party settings, so a saved Playground chat binding counts; moving or renaming a node does not) and a per-node fingerprint, so "which nodes were edited since" can be answered later. `GET /api/flowdrop/sessions/{uuid}/runs` (needs `view` on the session) publishes the runs oldest first: `{workflowVersion, runs: [{id, startedAt, completedAt, status, workflowVersion, message, inputs, inputsTruncated}]}`. `workflowVersion` at the top is the workflow as it is now; a run's own is null for a run started before this release. `inputs` is the turn's named inputs and `message` the person's message, both bounded with every cut marked. The message row is unchanged. The session row gains one key, `thirdPartySettings` (module name → keys, `{}` when none; the Playground's `flowdrop_playground.created` mark is in it), so a client can tell the sessions its Playground made. `endpoints.sessions` lists the door as `runs`. `WorkflowStamp` and `SessionRunReader` are `@internal`; the Assistant's run tools (below) read the same model.
- **The Assistant can read a run: `site_get_run` and `site_get_node_run` (#3592465)** (`flowdrop_chat`). The first server tools on the `flowdrop_chat.server_tool` registry. `site_get_run` answers a run's status, its named inputs, the workflow version it ran on and the nodes edited since (`changedSince`), the failing node and its error, the nodes that ran, the outputs and the last chat turns; `site_get_node_run` one node's input, output and error (`occurrence` picks the pass of a node in a loop). Both read the session run read model above, cut long values and mark every cut. The chat request may carry `attachedRunId` (digits; a malformed one is a 400), which names the run in the turn's prompt. Each tool needs the current user's `view` access to the pipeline and a run of the workflow being edited; a missing, foreign or hidden run all get the same refusal. **New setting `run_tools` (on by default, "Run tools" on the chat settings form): run data goes to the model provider, so a site can switch both tools off;** a post-update stamps `true` on existing sites. New `@api` `ConditionalServerToolInterface` lets any server tool be switched off per request. See [UPGRADE.md](UPGRADE.md).
- **Third-party settings on sessions (#3592465)** (`flowdrop_session`). A `third_party_settings` map field on `flowdrop_session` (`flowdrop_session_update_10007()`) with core's accessors (`getThirdPartySetting()`, `setThirdPartySetting()`, `unsetThirdPartySetting()`, `getThirdPartyProviders()`); a creator stamps it through `RoomSpec::thirdPartySetting()` and `RoomRepository::create()`.
- **Playground sessions are marked (#3592465)** (`flowdrop_playground`). The Playground's API door and add form stamp `flowdrop_playground: {created: true}` on the sessions they create; `flowdrop_playground_post_update_mark_playground_sessions()` marks existing sessions that hold a Playground message. **`drush flowdrop:playground:mark-sessions`** (`fd:pg:mark-sessions`, `PlaygroundSessionMarker`) runs the same pass again after `drush updatedb`, for sessions the update skipped because their message origins were not backfilled yet; it warns when origins are still missing and is safe to repeat. `flowdrop_playground` adds "Open in Playground" (operation and a button in the session page's new `header_actions` slot) only for marked sessions.
- **Bundles carry a workflow's third-party settings (#3592465)** (`flowdrop_workflow`). Export writes `third_party_settings` per workflow; import restores the settings of every provider, installed or not, so nothing is lost, and adds a notice (`BUNDLE_THIRD_PARTY_PROVIDER_MISSING`) naming the providers the site lacks. A bundle with chat-shaped nodes and no Playground chat settings imports without a chat and says so (`BUNDLE_CHAT_NOT_SET_UP`, one notice per workflow).
- **The workflow Doctor for the editor** (`flowdrop_workflow`).
  `POST /api/flowdrop/workflow/{id}/diagnose` runs the Doctor's diagnostics
  (structural validation, loops, Playground chat) on the editor's unsaved
  draft in the body and answers `{problems: [...]}` with code, severity,
  message, node/port/edge and the remedies on offer.
  `POST /api/flowdrop/workflow/{id}/remedy` rebuilds the chosen remedy on the
  draft server-side and answers it as editor operations (`removeEdge`,
  `removeNode`, `updateNodeConfig`, `setInterface`, ...), so the editor can
  apply it as an undoable edit. Neither route saves; both take the update
  route's permission and CSRF token. The interface mapping the update route
  used moved to `InterfaceRequestMapper`, unchanged.
- **`POST /api/flowdrop/pipeline/{pipeline_id}/rerun`** (`flowdrop_pipeline`).
  The JSON counterpart of the admin Re-run form: same permission, update access
  on the pipeline, `PipelineRerunService::createRerun()` and the same queueing.
  Answers 202 `{pipeline_id, status}` for the new run; 404 unknown id, 403 no
  access, 409 when the run is still active or its workflow is gone. CSRF header
  required.
- **A missing required value can skip its node: `when_missing` (#3592477)**
  (`flowdrop_node_type`, `flowdrop_runtime`). A required parameter of a node
  type may carry `when_missing: skip` in `parameter_config`, beside `required`
  (the node type form offers it as **If missing**, enabled once **Req'd** is
  ticked). `fail`, the default and what an absent key means, keeps today's
  behaviour. When such a parameter gets nothing from the run or the saved
  config and has no default, the node is skipped instead of failing: the
  processor does not run, and every orchestrator announces the skip as it
  announces an inactive branch (log, real-time `SKIPPED`, `NodeSkippedEvent`,
  reason `branch_not_active`), with the finer cause beside it (`skip_reason:
  input_missing` and `skip_parameter` on the job, `skip_cause` and
  `skip_parameter` on the snapshot node and the real-time update). Nodes fed
  only by a skipped node skip with it. An explicit `null` still fails. A node
  used as a tool reports the missing input as an error.
- **A trigger that did not fire skips itself (#3592477)** (`flowdrop_trigger`).
  Every trigger node type declares a reserved `event` input (connectable,
  always exposed, required, `when_missing: skip`, not configurable). A firing
  delivers its event to the trigger that fired; the other triggers of the
  workflow have nothing to resolve and skip with their branches.
  `flowdrop_trigger_post_update_trigger_event_input()` adds the input to
  existing trigger node types. Validator rule R16 refuses an edge into a
  trigger's `event` input, and a launch that names a reserved input
  (`event:<node id>`) is refused as an undeclared key. Runs queued before the
  upgrade still fire. See UPGRADE.md.
- **Trigger payloads are plain data with a declared shape (#3592477)**
  (`flowdrop_trigger`). `extractTriggerData()` of every event type returns plain
  data, and the new `EventPayloadSchemaInterface` declares its shape per event
  family. Entity events carry `ref`, `original`, `changed_fields` and `actor`;
  user events a reference, the name and the roles; form events the form id, the
  processed values, the submitting element's name and the actor, and on entity
  forms a reference and a serialized snapshot; cron adds `fired_at` and
  `run_count`. The trigger publishes `entity`, `original`, `ref`,
  `changed_fields`, `is_new` and `actor` on ports of their own, hidden by
  default; `flowdrop_trigger_post_update_trigger_payload_ports()` declares them
  on existing trigger node types.
- **A pipeline records who started it** (`flowdrop_pipeline`, `flowdrop_trigger`,
  #3592477). New `started_by` field (`flowdrop_pipeline_update_10009()`):
  `{kind: call}` for a run started by a call, `{kind: trigger,
  trigger_config_id, trigger_node_id, event}` for a firing, each with the
  acting user id. A fired run now starts through the workflow launcher, like a
  call: the same definition check, tool plan, pipeline creation, job generation
  and dispatch, under the orchestrator the trigger config chose, and with the
  trigger's pipeline scheduling settings applied. Without
  `flowdrop_workflow_executor` the trigger still orchestrates directly.

### Changed

- **Bundled `@flowdrop/flowdrop` 2.10.1 → 2.11.0-dev-9ecc00d6**
  (`flowdrop_ui_components/lib/flowdrop`). 2.11.0 brings the Playground tab in
  the workflow settings (the chat binding above) and host-page isolation (a
  skin's tokens and the styles reset stay inside the editor). On top of it this
  alpha bundles a development build of the next library release, not published
  on npm: Test mode with the Edit | Test switch and a Runs list, the in-editor
  Doctor (Problems indicator, node badges, remedies as one undoable edit), the
  Graphite theme as the default, redrawn node cards with fixed port rows,
  configurable zoom tiers, inspector tabs, workflow settings as a resizable
  sheet behind a navbar Workflow button, a terminal-style Command Console,
  hiding and showing ports from the node menu, wire alignment and "Straighten
  wires", and row lists for small arrays in forms. `package.json` still names
  `^2.11.0`; the next alpha bundles the released library.
- **A chat turn reads the chat binding, not node ids (#3592465)** (`flowdrop_session`, `flowdrop_interrupt`, `flowdrop_playground`): the headline above.
    - **In:** `TurnInputBuilder` resolves the named inputs and fills the inputs the binding names through `TurnPortFillerInterface`; nothing is injected anywhere else. The 300 s history cache in `session.metadata.message_history` is no longer written. The `history` input's window is counted after the conversation filter (it used to be ten rows of the room, then filtered).
    - **Out:** `TurnReplyMapper` writes one assistant row per bound reply value (per entry, per loop iteration), text as the value itself or JSON for a structure, `metadata.output` naming the interface entry when there is one, `meta.display` honoured. It is the one end of a stop: the interrupt resume no longer has its own copy, binds through the resolver like the turn does, maps the replies of the pipeline's own workflow (a nested pipeline's child, not the session's), answers the turn's message, and stamps `node_type_id` and `workflow_id` like a turn's rows.
    - **A resumed top-level run fires `SessionTurnCompletedEvent`** again, under the turn id of its first message, with the stop's status; it never did.
    - **No message input, no message:** a workflow whose binding has no `message` input refuses a non-empty message with a 400 (`error_code: MESSAGE_NOT_ACCEPTED`, the message naming the fix) on `POST /api/flowdrop/sessions/{uuid}/turn`, `POST /api/flowdrop/session/{id}/turn` and `POST /api/flowdrop/playground/sessions/{uuid}/messages`. That is the case for a workflow nobody set a chat up for, and also for a form-only one. Both doors accept a turn with `inputs` and no `content`.
    - **Playground page:** the workflow data carries `playground` (as the workflow API does); `show_chat_input` is true only when a `message` input is bound, and `auto_run` follows config for a workflow that takes no message.
    - **Session lists:** a session's name links to its session page; `flowdrop_session` no longer knows the Playground route (see Added for "Open in Playground"). The "Started in Playground" chip on the session page now comes from `flowdrop_playground` and shows only for sessions it marked; `flowdrop_session` shows "Started by" only for a session a workflow call started.
- **A sub-workflow's replies follow its parent's settings (#3592465)**
  (`flowdrop_workflow_executor`, `flowdrop_session`). 2.7.0-alpha1 posted a
  child's declared `reply` ports to the shared conversation always. A child
  running in its parent's session is now never bound by the parent's chat
  settings, and its replies are posted only when the parent's Playground
  settings set `sub_workflow_replies`, then as the child's own settings name
  them. See UPGRADE.md.
- **`GET /api/flowdrop/workflow/{id}/pipelines` can be paged** (`flowdrop_pipeline`).
  `?limit=N` (1-100) returns the newest N runs first and `?offset=M` skips M;
  without `limit` the response is exactly as before (all runs, id order). The
  entries are unchanged.
- **The editor colour scheme follows Drupal by default** (`flowdrop_ui_components`).
  `editor.js` passes the library's generic `colorScheme.host` option, resolved
  from Gin's `drupalSettings.gin.darkmode` (`0` light, `1` dark, `auto` auto;
  light without Gin) and labelled "Match Drupal". The shipped
  `theme.preference` default changes from `auto` to `host`; `hook_update_10009`
  migrates a stored `auto` and leaves an explicit `light` or `dark`. A library
  build without the option ignores it. The bare editor page, which skips
  the admin theme's page attachments, publishes Gin's setting itself, so
  "Match Drupal" resolves there too.
- **No "Test mode" entry in the editor's Tasks group** (`flowdrop_playground`).
  Where Test mode is offered the Edit | Test switch is the way in, so the
  Playground task no longer appears (as "Test mode") in the editor's own task
  set. The "Playground Sessions" tab on the workflow's Drupal pages and the
  task where Test mode is off are unchanged.
- **The design tokens are no longer a hand-synced copy** (`flowdrop_ui_components`).
  The library build now copies the bundled `@flowdrop/flowdrop`'s `tokens.css` to
  `build/tokens.css` (with `.gin--dark-mode` added to its dark selector), and the
  `design-tokens` library serves that file plus the new
  `css/design-tokens-drupal.css`, which holds only what the library does not
  define (the `--fd-space-*` scale, `--fd-border-width`, `--fd-font-weight-*`,
  `--fd-font-family-*`, `--fd-line-height-normal`, `--fd-letter-spacing-wide`,
  `--fd-toolbar-tray-height`). `css/design-tokens.css` is deleted. Drupal pages
  now see the library's values: `--fd-navbar-height` 60px to 48px,
  `--fd-node-icon-bg-opacity` 40% to 20% and `-hover` 60% to 50%, plus the
  library tokens the copy lacked. The unused `--fd-space-10`, `--fd-space-16` and
  `--fd-header-height` are gone. See UPGRADE.md.
- **Default editor theme and white-label branding** (`flowdrop_ui_components`).
  The UI settings form (`/admin/flowdrop/config/ui-settings`) gains an
  **Appearance** group: a **Default theme** select (Default, Minimal, Drafter,
  Graphite, or "Let the editor decide") stored in the new `theme` config key,
  and **Branding** (`branding.logo`, `branding.name`, `branding.link`) that
  replaces the FlowDrop wordmark in the editor and Playground navbar and names
  the product in the page title. The theme select wins over a `ui.theme` entry
  of the default settings JSON; both are merged in `UiConfigBuilder`, which also
  adds a `branding` member to `data-ui-config` only when a logo or name is set.
  The bundled library build now copies the opt-in Inter font that Graphite names
  to `build/fonts/`, served by the new `flowdrop_ui_components/inter` library
  that the editor and Playground libraries depend on. Needs a bundled library
  that has the Graphite theme and the `branding` mount option; an older one
  ignores both. `flowdrop_ui_components_update_10008()` adds the empty keys. See
  UPGRADE.md.
- **The Command Console opens as a bottom drawer by default** (`flowdrop_ui_components`).
  `flowdrop_ui_components.settings` now ships `ui.consolePlacement: below` (it was
  `sidebar`). `flowdrop_ui_components_update_10007()` moves a site that still stores
  the old default; a site that chose `below` or `modal` keeps its choice. See
  UPGRADE.md.
- **Stop also stops a session that waits for input** (`flowdrop_session`).
  `POST /api/flowdrop/sessions/{uuid}/stop` answered 409 `EXECUTION_NOT_RUNNING`
  for anything but `running`. It now accepts `awaiting_input` too, and is still
  409 for a session with nothing to stop. The response is unchanged.
- **A node's visual type is derived from what it is** (`flowdrop_node_type`).
  Branching processors render as `gateway`; a node with a tool output renders
  as `default` with a per-instance tool toggle; everything else as `default`.
  Note and Caption keep their stored shape. A node type's `visual_type` and
  `supported_visual_types` are ignored (left untouched in config) and are no
  longer on the node type form; the Visual Types settings page loses its menu
  link and dashboard card. A stored per-instance `nodeType` outside the derived
  set is dropped on read.
- **Switch branches in the editor** (`flowdrop_node_processor`). The Switch
  `branches` items are titled "Branch", so the editor offers "Add branch", and
  `default_branch` carries an `x-item-ref` hint naming the branch, so the
  editor marks the default on the branch row instead of a free-text field.
  Stored config and runtime are unchanged.
- **Editor zoom tiers** (`flowdrop_ui_components`). The shipped default settings
  set `editor.zoomTiers` to the full card down to 45%, an outline down to 25%
  and a map below. `flowdrop_ui_components_update_10010()` adds the value to a
  stored `default_settings` only where it is absent, and leaves a document that
  is not JSON alone. A library build without zoom tiers ignores it.
- **The editor's own task set is shorter** (`flowdrop_workflow`,
  `flowdrop_pipeline`, `flowdrop_ui_components`). Doctor leaves it (the editor
  diagnoses in place); Pipelines leaves it where Test mode is on (the Runs list
  replaces it) and stays where Test mode is off; the "Workflow settings" menu
  item leaves it for the library's Workflow button; Dashboard and Back move to
  the wordmark menu. Every tab stays on the workflow's other Drupal pages. The
  editor's endpoint config now names the Doctor's `diagnose` and `remedy`
  routes and the pipelines `rerun` and `cancel` routes, with admin link
  templates for the Runs list.

### Deprecated

- **The standalone Playground page (#3592465)** (`flowdrop_playground`): deprecated in flowdrop:2.7.0 and removed in flowdrop:3.0.0, where `/admin/flowdrop/workflows/{id}/session/{id}` becomes a redirect to the editor's Test mode. Test workflows in the editor's Test mode instead. The page stays until then (shared links, sessions that did not start in the editor) and shows a notice with an **Open in the editor** button. "Open in Playground" (the session row operation and the session page button) now opens the editor in Test mode for a user who may open the editor, and the standalone page for everyone else.
- **`turn` on the workflow interface (#3592465)** (`flowdrop_workflow`): deprecated in flowdrop:2.7.0 and removed from flowdrop:3.0.0. The chat binding is the workflow's Playground settings. Until 3.0 a workflow without Playground settings is still bound by its `turn` annotations. Validating a workflow that carries one adds the warning `R15_TURN_DEPRECATED` (`ValidationWarning` gains an optional code; a save is never blocked), a workflow API save that sends `turn` answers with a `deprecations` notice, and the workflow doctor offers to move it (`PLAYGROUND_TURN_DECLARED`). `SetExposureTurn` and `WorkflowTurnPorts` are deprecated with it, in prose rather than as a tag, because the module still reads `turn`. `InterfaceTurn` stays. The 2.7.0-alpha1 `flowdrop_workflow_post_update_derive_interface_turn_ports()` and the `turn_ports` diagnostic with its "Declare the chat turn ports" remedy are removed; the Playground's post-update and doctor diagnostic replace them.
- **`LegacyChatInputLocator` and `LegacyReplyMatcher` (#3592465)** (`flowdrop_session`, both `@internal`): deprecated in flowdrop:2.7.0 and removed from flowdrop:3.0.0. They were the 2.6 chat guess (the first node whose id contains `chat_input.` or `text_input.` receives the message; replies from nodes whose type contains one of seven substrings). Nothing calls them any more: a workflow has no chat until its Playground settings say so.
- **`SessionService::findChatInputNode()` and `::hasChatInputNode()`**
  (`flowdrop_session`) now point at `TurnBindingResolverInterface`
  (`->hasMessage()`) instead of the interface's turn ports. The rest of the
  2.7.0-alpha1 deprecation is unchanged.

### Removed

- **2.7.0-alpha1's turn-port upgrade and diagnostic (#3592465)**
  (`flowdrop_workflow`). `flowdrop_workflow_post_update_derive_interface_turn_ports()`,
  the doctor's `turn_ports` diagnostic (`TURN_MESSAGE_UNDECLARED`,
  `TURN_REPLY_UNDECLARED`) and its "Declare the chat turn ports" remedy are
  gone. On a site that ran the post-update, the Playground post-update moves
  the annotations it wrote into the Playground settings. The Playground's own
  diagnostic, `playground_chat`, replaces the diagnostic.

### Fixed

- **A run-only workflow could not be run from Test mode** (`flowdrop_session`,
  #3592465). `POST /api/flowdrop/session/{id}/turn` answered 400 `"content" is
  required and must be a non-empty string` to `{}` or `{"inputs": {}}` before it
  looked at the workflow, so a workflow that takes no message and declares no
  inputs could not start. That workflow now runs on an empty turn. A workflow that
  takes a message still answers 400 `INVALID_REQUEST_BODY` to a turn with neither
  content nor inputs (new `TurnContentRequiredException`, `@api`).
- **A session waiting for input could not be stopped** (`flowdrop_session`). A
  session paused on a human-in-the-loop interrupt kept waiting after Stop: the
  API refused it, and the session has no current pipeline to cancel (the hand-off
  to `awaiting_input` sets none). Stop now cancels every unfinished pipeline
  bound to the session (a parent paused on a sub-workflow included) like a
  running one, clears their pending-interrupt slots, cancels the rows awaiting input, and the
  announced cancellation ends the pending interrupts through the existing
  terminal-pipeline reaper. The session returns to idle.

## [2.7.0-alpha1] - 2026-10-07

The first alpha of 2.7.0. A chat turn reads the workflow interface instead of
guessing (headline below), the session gets its own API and contracts with
`SessionService` deprecated, the run, session, snapshot and list pages are
rebuilt for reading a run, every list shows only the rows the viewer may view,
the remaining API refusals carry an `error_code`, and the bundled editor moves
to 2.10.1 with a canvas right-click menu and caption nodes. **Database updates
in several modules (including a new `origin` column on session messages and
turn ports declared on stored chat workflows) — run `drush updatedb`, then
clear caches.** Read the 2.6.0 to 2.7.0-alpha1 section of
[UPGRADE.md](UPGRADE.md) first: it lists the deprecated routes and services and
the behaviour changes for sub-workflows and chat turns.

> **Headline: a chat turn reads the workflow interface (#3592465).** A session no longer guesses which node takes the person's message (the first node whose id contains `chat_input.` or `text_input.`) or which results are replies (every node whose type contains one of seven substrings). It reads the interface: the `message`, `history`, `session_id` and `message_id` turn ports receive the turn, and every `reply` output becomes one assistant row. Stored chat workflows were given those ports by the upgrade (by node type); a workflow that declares none keeps the old guess as a deprecated fallback until 3.0, with a warning in the `flowdrop_session` log. **The deliberate behaviour change:** a sub-workflow running in its parent's session is never filled from the parent's turn and never falls back, so a child that relied on silently receiving `message`/`history`, or on its `chat_output` being printed, must declare those ports. A workflow with turn ports but no `message` port is form-only and refuses a message. For the shipped chat example the interface goes from nothing to:
>
> ```yaml
> input_ports:
>   - { name: message, node_id: chat_input.1, port: message, turn: message }
> output_ports:
>   - { name: reply, node_id: chat_output.2, port: message, turn: reply }
>   - { name: reply_2, node_id: chat_output.3, port: message, turn: reply }
> ```
>
> See UPGRADE.md, "Behavior change: a chat turn reads the workflow interface".

### Added

- **One session's HTTP surface under `/api/flowdrop/sessions/{uuid}` (#3592465)** (`flowdrop_session`, D19). `GET`/`DELETE /sessions/{uuid}`, `GET /sessions/{uuid}/messages` (the same `since`/`before`/`latest`/`limit` and `{success, data, hasMore, hasOlder, sessionStatus}` page as the Playground's poll), `POST /sessions/{uuid}/turn` (202 + the turn result; `{content?, inputs?}`, inputs alone being a turn on a form-only workflow), `POST /sessions/{uuid}/stop` and `/reset`, whichever client created the session; `flowdrop_interrupt` adds `GET /sessions/{uuid}/interrupts`. Access is `_entity_access` on the session (view / delete / update), plus `execute session workflow` for turn, stop and reset; an unknown UUID is a 404 `NOT_FOUND`. `FlowDropEndpointConfigService` declares the matching `endpoints.sessions` group (`get`, `delete`, `messages`, `turn`, `stop`, `reset`), which `@flowdrop/flowdrop` reads from its next release on; older library versions ignore it and keep the Playground paths. `EXECUTION_NOT_RUNNING` moves to `SessionErrorCode`, same wire value.

- **`TurnPortFillerInterface`, the turn's input seam (#3592465)** (`flowdrop_session`, `@api`). One tagged service (`flowdrop_session.turn_port_filler`) per `turn` value fills the declared port from the turn (`TurnPortContext`: the room, the turn's row, the workflow); returning NULL leaves it empty, a later service replaces a shipped one for its value. The shipped fillers: `message` (the person's message), `history` (the newest `meta.limit` user and assistant rows written by a person or a workflow, default 10, counted after that filter), `session_id`, `message_id`. `flowdrop_node_session`'s `entity_context` is meant to land on this seam once the vocabulary carries the value.
- **`TurnResult::outputs` (#3592465)** (`flowdrop_session`, `@api`, D25): every output the workflow interface declares, name → value, on a waited turn that completed; the same map `SessionTurnResultsEvent` carries. The `/api/flowdrop/session/{id}/turn` response gains the `outputs` key (empty there: that door never waits).

- **Playground reporting settings: `persist_job_logs` and `notice_level` (#3592465)** (`flowdrop_playground`). Two keys in `flowdrop_playground.settings`, edited with `auto_run` on the Playground settings form, decide which reporting rows the Playground's observers post into a session. `persist_job_logs` (boolean, default `true`) is the per-job log row; turning it off stops the rows being written, which hiding them in the client never did. `notice_level` is `full` (every notice, the default), `outcome_only` (all but "started": the run outcome notice or card, "no output", the stop and reset notices stay) or `none`. Error rows are never filtered: the cron timeout notice, "Execution failed" and the stuck-session recovery notice are posted at every level. A post-update seeds both keys on existing sites with today's behaviour. Nothing outside the Playground reads them.

- **`shareSession` on the Run Workflow node and a site default (#3592465)** (`flowdrop_workflow_executor`). Whether a synchronous sub-workflow runs in its parent's session, so its rows appear in the parent's conversation, is now a node setting: `shareSession` (boolean, configurable and connectable where the node type opens those gates). Unset, it follows the new `flowdrop_workflow_executor.settings:sub_workflow_share_session`, shipped `true` — what every such node did before; a post-update stamps `true` on existing sites. `false` gives the child a session of its own; its declared outputs still return to the parent. `MessageProcessorInterface::runNested()` (`flowdrop_session`, `@internal`) is the entry point for a child in its parent's room.

- **`SessionTurnResultsEvent` and the session state events (#3592465)** (`flowdrop_session`, `@internal`). `SessionTurnResultsEvent` (`flowdrop_session.turn.results`) fires on every stop of a run on a session, nested shared-session runs and interrupt resumes included, before the session is released; it carries the executing workflow, the workflow interface's declared outputs (name → value, from a completed stop), the raw node-keyed results, the status and whether the run was nested or resumed. `SessionStoppedEvent`, `SessionResetEvent` and `SessionTurnFailedEvent` announce what `SessionRunControl`, cron and the interrupt resume did: cron gave up on a turn (`timeout`), resuming after an answered interrupt threw (`resume_error`, with the interrupt), cron released a session stuck without a run (`stuck`, with the status it was stuck in). A failed stop of a turn's run names the class of what was thrown (`errorType`) (#3592467). The `@api` turn events are unchanged.

- **New SDC components for reading runs** (`flowdrop_ui_components`)
    - `data-inspector` shows JSON in tabs, as a lazy tree, a text view or highlighted raw JSON. It has search, copy path and copy value, and value hints (`*_us` durations, timestamps in the viewer's time zone, repeated subtrees folded). Long strings render as escape-first Markdown. It uses no third-party JS, and without JS every tab shows as pretty-printed JSON.
    - `run-header`, `fact-strip`, `lineage-trail`, `dependency-chain` and `run-timeline` make up the new job and pipeline pages (see **Changed**). Every value is printed with autoescape.
- **`RunTimelineBuilder`** (`flowdrop_pipeline`, service `flowdrop_pipeline.run_timeline`, `@internal`) turns a run's jobs into the grouped timeline model. It reads job metadata and execution order only, never a label.
- **`RunTime::format()`, `InspectorData` and `RunPresenter`** (`flowdrop`, `@internal`) give run times with seconds and the time zone, the inspector's JSON, and status, priority and workflow labels.
- **New SDC components for sessions and snapshots** (`flowdrop_ui_components`)
    - `session-transcript` draws a session's turns. Each turn shows the user message with its inputs, each run as a run card with the tools it called, the run log folded, notices, and errors (the error type only). The reply is escape-first Markdown, with "Show all" and "Copy text".
    - `node-state-list` draws a snapshot's node states in execution order, grouped by loop iteration. It marks the state the run stopped at and links a job where one is recorded. It draws no bars: a snapshot records no durations.
    - **Shared pieces:**
        - `run-rows`: the row and group styles of `run-timeline` and `node-state-list`.
        - `record-details`: the folded Record details of the job, snapshot and session pages.
        - `markdown`: the escape-first renderer, `Drupal.flowdropMarkdown`, now shared by `data-inspector` and the transcript. It renders headings as `h4`–`h6`, so they don't break the page outline.
    - `run-header` chips and `fact-strip` facts take an optional `mono`, and chips an optional `error`.
- **`SnapshotPresenter` and `SessionTranscriptBuilder`** (`@internal`; services `flowdrop_runtime.snapshot_presenter` and `flowdrop_session.transcript_builder`) build the two pages' models from plain arrays.
    - The presenter finds a snapshot's run from the recorded links only: `pipeline.snapshot_id`, then `snapshot_metadata.pipeline_id`.
    - The builder groups messages into turns by `sequence_number`, then `id`, and matches runs by `execution_id` within the session.
    - It pages by turn, 20 per page. Besides the user messages, a page loads at most 400 messages; one session on a test site had 21,466 in a single turn.

- **Five more validator rules gained a second witness that is not a mock: the R4 exposure rules** (`flowdrop_runtime`, tests)
    - R4.a–R4.e (workflow exposure names: format, uniqueness, reserved names, missing node, undeclared port) now also run through real `flowdrop_node_type` entities and real processor plugins, as refusal fixtures under `modules/flowdrop_runtime/tests/fixtures/validator/`. The conformance harness learned two things to carry them: workflow-level `input_ports` / `output_ports` entries, and `rule:` as a list or a single reason code, so R4.a can be told from R4.b (`R4` alone matches all five of R4's codes). GR-VAL's mock-only population falls from 20 rules to 15.
- **Six more validator rules gained a second witness that is not a mock: the limits and the edge-exposure skips** (`flowdrop_runtime`, tests)
    - R5.a–R5.c (the 500-node and 1000-edge limits, the id-less node) and R7.b, R7.d and R7.e/f (hidden output, undeclared port, the skip arms) now also run through real node types and plugins. The two limits cannot be written by hand, so the harness gained `generate: N` (copies of a node or edge entry, `{i}` replaced by the index). R7.d and the skip arms are claims about what R7 does *not* refuse, so they rest on `ports_absent` and on a fixture that launches. GR-VAL's mock-only population falls from 15 rules to 9.
- **The thrown refusals on the workflow and trigger doors now carry an
  `error_code` (#3592420).** `WorkflowsController`'s name and `interface`
  body-shape 400s and `TriggerConfigApiController`'s missing `workflow_id` /
  `node_id` now throw `ApiBadRequestException` with `INVALID_REQUEST_BODY`, and
  an unknown event type on trigger create or update publishes the new
  door-specific `UNKNOWN_EVENT_TYPE`; the unknown-id 404s already published
  `NOT_FOUND`. Messages are unchanged and nothing that existed moves, so no
  consumer has to change.
- **The pipeline-scoped job endpoints' refusals now carry an `error_code`
  (#3592420).** `/api/flowdrop/pipeline/{id}/jobs` and `.../job-status` keep
  their own `{error, message}` envelope and gain `error_code` beside it: a
  missing pipeline is `NOT_FOUND`, the 500 backstop is `INTERNAL_ERROR`, and a
  denied pipeline (refused at the route) was already rendered as
  `ACCESS_DENIED`. Statuses and messages are unchanged and the key is
  additive, so fdnpm's parsing of this envelope is untouched.
- **The last hand-built refusals now carry an `error_code` too (#3592420).**
  Each keeps its own envelope and only gains the key:
  `/api/flowdrop/job/{id}` answers `NOT_FOUND` on its 404 and `INTERNAL_ERROR`
  on its 500 in the same `{error, message}` shape; the workflow schema
  endpoint's 404 is `{error, error_code: NOT_FOUND}` (still no `success`, and
  no `message` added); clearing the chat history answers `INTERNAL_ERROR` on
  its 500; and a launch refused for an invalid stored definition publishes
  `VALIDATION_FAILED` beside its `details[]`, matching the save path. Statuses
  and messages are unchanged.
- **The categories and node-type endpoints' refusals carry an `error_code`
  (#3592420).** Their `{success, error}` envelope gains `error_code`: the
  unknown node type's 404 on `/api/flowdrop/nodes/{id}/metadata` is
  `NOT_FOUND`, and the five 500 backstops on `/api/flowdrop/categories` and
  `/api/flowdrop/nodes*` are `INTERNAL_ERROR`. Statuses, messages and the
  responses' cacheability are unchanged. For code using the `@internal`
  `ApiResponseTrait`: `cacheableErrorResponse()` takes an optional
  `?string $errorCode` as its new fourth, last argument, after
  `$cacheMetadata`; see **Deprecated**.
- **Another module can publish its own execution-context key (#3592400).**
  `hook_flowdrop_pipeline_published_context_keys_alter(array &$keys)`
  receives the keys `execution_data.context` serves
  (`ExecutionContextKeys::PUBLISHED`) and may add to them, so an orchestrator
  plugin from another module keeps a key pollers read now that the context is
  an allow-list (see **Changed**). It cannot widen the nested narrowing of
  `playground` and `stategraph_config`, and a key in
  `ExecutionContextKeys::INTERNAL` (`loop_map`) is never served. Documented
  in `flowdrop_pipeline.api.php`.
- **A waited chat turn can watch its own run, job by job (#3592387).**
  `TurnOptions::$onJobCompleted` takes a `callable(JobCompletedEvent): void`
  that `executeTurn()` calls right after the global
  `flowdrop_runtime.job.completed` event, never instead of it, for every job
  of the turn's own pipeline that completes inside the call, in completion
  order — so a console, CLI progress bar or editor test-run no longer needs a
  global subscriber guarded by request state. It is honoured only with
  `wait`, on the StateGraph and synchronous-pipeline engines; a job completed
  later in another request or process (a queued turn, a resumed run) is not
  delivered. The callable lives in a request-scoped registry and is never
  stored on the pipeline, a job, a checkpoint or a queue item; a non-callable
  value is refused with `\InvalidArgumentException`, and an observer that
  throws is logged as a warning naming the pipeline and the job without
  failing the turn. The mechanism has shipped undocumented since
  2.3.0-alpha1; it is now specified (spec-registry ORC-16) and its warning
  names the job.

- **A pipeline page links a nested run to the runs around it (#3592461).** A
  run started by a Workflow Executor node is a pipeline of its own, and the
  admin UI had no way from one to the other. The pipeline page's Overview now
  shows **Parent pipeline** and, when it is not the parent, **Root pipeline**
  for a nested run, and a **Sub-pipelines** section lists the runs this one
  started (oldest first, at most 50) with their status, workflow and duration.
  Both read the existing `parent_pipeline_id` / `root_pipeline_id` fields, so
  runs recorded before this release are linked too. A run the viewer may not
  open is named by its id and not linked, and a deleted one is named as
  deleted. The list is served by a new index, `flowdrop_pipeline__parent`,
  added by `flowdrop_pipeline_update_10008`; see UPGRADE.md. Linking the
  Workflow Executor *job* to its child run is still open on the issue.

- **Session message vocabulary: origin, display, drafts and queries (#3592465)** (`flowdrop_session`, all `@internal` until a second consumer has used them unchanged for a minor)
    - Every session row now carries three axes, each stated by its writer: `role` (who spoke), **`Origin`** (which component posted it: `user`, `workflow`, `engine`, `playground`, `interrupt`) and **`Display`** (how a viewer should render it: `default`, `bubble`, `log`, `notice`, `card`, `hidden`). `hidden` is presentation, never access control: the row still reaches the browser.
    - **`MessageDraft`** is an immutable description of one row (`MessageDraft::assistant($text)->from(Origin::Workflow)->node($id)->execution($pipelineId)->replyTo($userMessageId)`). Status and origin default by role (a user row is pending, everything else completed); nothing is derived from metadata.
    - **`MessageQuery`** is a bounded read: `latest(n)`, `afterSequence(seq, n)` or `page(n, before)`, narrowed by `roles()`, `origins()` and `execution()`, at most 500 rows.
    - **`MessageQuery::earliest(n)`** (the oldest rows) and **`->above(seq)`**, a lower sequence bound on any window; `afterSequence(seq, n)` is `earliest(n)->above(seq)`.
    - **`RoomWriterInterface::post(room, draft)`** and **`RoomReaderInterface::read()/count(room, query)`**, registered as service aliases (inject them by interface name), each implemented by its own class (`RoomWriter`, `RoomReader`).
    - `FlowDropSessionMessageInterface` gains `getOrigin()` and `setOrigin()`.
- **Session messages have an `origin` column (#3592465)** (`flowdrop_session`). A queryable base field, installed by `flowdrop_session_update_10006()` and filled for existing rows by the post-update `flowdrop_session_post_update_backfill_message_origin()`, which infers it from role and the old metadata markers (`Origin::infer()`). See UPGRADE.md.
- **The session message wire carries `origin` (#3592465)** (`flowdrop_session`). Every row from the Playground message endpoints now has an always-present `origin` field, appended after the nine existing base keys (PLAY-4). Additive.
- **The session contracts (#3592465)** (`flowdrop_session`, all `@internal` until a second consumer has used them unchanged for a minor). `SessionService` did six jobs; each is now its own service, injected by interface name:
    - **`RoomRepositoryInterface`** (`flowdrop_session.room_repository`): `create(RoomSpec)`, `load()`, `loadByUuid()`, `find(RoomCriteria)` and `count(RoomCriteria)` (access-checked, newest first, at most 500 per page), `delete()` (the room and its messages, in chunks). `RoomSpec::forWorkflow($workflow)->named()->ownedBy()->meta()->executionMode()->orchestratorSettings()` describes a new room.
    - **`SessionRunControlInterface`** (`flowdrop_session.run_control`): `stop()` and `reset()`. State only: it announces `SessionStoppedEvent` and `SessionResetEvent`, and the Playground posts the notices.
    - **`ToolArtifactParkingInterface`** (`flowdrop_session.tool_artifact_parking`): `carrier()`, `stash()`, `take()`, `forMessage()`, the paused run's artifacts. The 2 MB ceiling is `ToolArtifactParking::MAX_BYTES`.
    - **`SessionApiNormalizer`** (`flowdrop_session.api_normalizer`, in `flowdrop_session\Serializer`): `normalizeSession()`, `normalizeMessages()`, `normalizeMessage()`, the session and message rows every session door publishes.
- **`SessionContext` (#3592465)** (`flowdrop_runtime`, `@internal`): the session a pipeline runs under, read from its execution context. `JobCompletedEvent` and `PipelineCompletedEvent` gain `getSessionContext()`.
- **Chat turn ports on the workflow interface (#3592465)** (`flowdrop_workflow`). A port exposure entry may say what it is for in a chat turn, so a session can read the interface instead of guessing from node ids and types. A session reads it from this release on (see the headline).
    - **`turn`**, a closed vocabulary (`InterfaceTurn`, `@api`): on inputs `message` (the person's chat message), `history` (recent user and assistant messages), `session_id`, `message_id`, at most one input each; on outputs `reply` (saved as the assistant's answer), any number. **`meta`**, a free mapping stored verbatim; on a `history` entry `meta.limit` (default 10) bounds the history.
    - Both are in the config schema, round-trip through the REST `interface` (`turn`/`meta` on each entry, both sides) and the editor embed, and survive a save from the admin workflow form. `meta` was ignored on write until now.
    - **Validator rule R15** refuses at save a `turn` outside the vocabulary, on the wrong side, a second input holding an input value, a port whose lane cannot carry it, and a `meta` that is not a mapping or a `history` `meta.limit` that is not a positive integer (`R15_TURN_UNKNOWN`, `R15_TURN_DIRECTION`, `R15_TURN_DUPLICATE`, `R15_TURN_TYPE`, `R15_TURN_META_INVALID`). All five are save-only (`SAVE_ONLY_CODES`): they never stop a launch.
    - **The workflow doctor** gains the `turn_ports` diagnostic: a warning per `chat_input` or `chat_output` node whose turn ports the interface does not declare (`TURN_MESSAGE_UNDECLARED`, `TURN_REPLY_UNDECLARED`), with a "Declare the chat turn ports" remedy (new mutation primitives `AddExposureEntry` and `SetExposureTurn`). **Bundle import** refuses nothing and warns on each such node.
    - **Upgrade:** `flowdrop_workflow_post_update_derive_interface_turn_ports()` declares them on every stored workflow, by node type only. For the shipped chat example the interface goes from nothing to:

      ```yaml
      input_ports:
        - { name: message, node_id: chat_input.1, port: message, turn: message }
      output_ports:
        - { name: reply, node_id: chat_output.2, port: message, turn: reply }
        - { name: reply_2, node_id: chat_output.3, port: message, turn: reply }
      ```

      See UPGRADE.md for what is derived, what is skipped and why.
- **Caption node type** (`flowdrop_node_processor`, `flowdrop_node_type`). The
  bundled editor (2.10) adds short, high-contrast captions to the canvas from
  its right-click menu ("Add caption") and edits them in place; it offers the
  item only when the site serves a node type whose visual type is `caption`.
  This ships that node type (`caption`, category Helpers) and the `caption`
  visual type. The processor is non-executable, like Note: a caption never
  becomes a job and has no ports or settings, and its text is the node label.
  Existing sites get both from post-updates; see UPGRADE.md.

### Changed

- **Bundled `@flowdrop/flowdrop` 2.8.0 → 2.10.1**
  (`flowdrop_ui_components/lib/flowdrop`). Brings the editor's right-click
  menu on the canvas (Configure, Delete, "Delete n nodes", and "Add caption"
  with the caption node type above), the Chat turn selector in the interface
  editor, the `origin` badge and `hidden` display on Playground messages, and
  2.10.1's fix for the menu's Delete doing nothing after the editor loaded a
  workflow.
- **A chat turn reads the workflow interface (#3592465)** (`flowdrop_session`, `flowdrop_interrupt`, `flowdrop_playground`): the headline above.
    - **In:** `TurnInputBuilder` resolves the named inputs and fills the declared turn ports; nothing is injected into an undeclared port. The 300 s history cache in `session.metadata.message_history` is no longer written. The `history` port's window is counted after the conversation filter (it used to be ten rows of the room, then filtered).
    - **Out:** `TurnReplyMapper` writes one assistant row per `reply` value (per declared entry, per loop iteration), text as the value itself or JSON for a structure, `metadata.output` naming the entry, `meta.display` honoured. It is the one end of a stop: the interrupt resume no longer has its own copy, maps the replies of the pipeline's own workflow (a nested pipeline's child, not the session's), answers the turn's message, and stamps `node_type_id` and `workflow_id` like a turn's rows.
    - **A resumed top-level run fires `SessionTurnCompletedEvent`** again, under the turn id of the run's first message, with the stop's status; it never did.
    - **Form-only workflows (D4):** a workflow with turn ports but no `message` port refuses a non-empty message with a 400 (`error_code: MESSAGE_NOT_ACCEPTED`, the message naming the fix) on `POST /api/flowdrop/session/{id}/turn` and `POST /api/flowdrop/playground/sessions/{uuid}/messages`. Both doors now accept a turn with `inputs` and no `content`.
    - **Playground page:** the workflow data carries `interface` (as the workflow API does); `show_chat_input` and the `auto_run` gate come from the interface (a `message` port), the id guess only for an undeclared workflow.
- **A sub-workflow sharing its parent's session writes no trigger row, and receives only its declared inputs (#3592465)** (`flowdrop_workflow_executor`, `flowdrop_session`). The system row "Execute workflow with input data" is no longer saved to the parent's conversation each time a Run Workflow node fires; the child's pipeline is the record of the run (its outcome is read from the pipeline's status, not a message's). The child no longer gets `message`, `history`, `sessionId` and `messageId` injected into the first node whose id contains `chat_input.` or `text_input.`: it receives exactly what the Run Workflow node resolved from its declared inputs. Its rows answer the person's message (`parent_message_id`) and its pipeline's session context names that message. A child paused by a budget or signal pause now pauses its parent until it completes, instead of reporting success with partial outputs. A child run in a session of its own (not shared, or `job_async`) still starts from a user row in that session.
- **Session rows carry the workflow that wrote them (#3592465)** (`flowdrop_session`). Replies and the Playground's "Execution failed" row are stamped `metadata.workflow_id` with the executing workflow on every run, no longer only when it differs from the session's workflow.

- **The reporting rows are the Playground's (#3592465, #3592467)** (`flowdrop_session`, `flowdrop_interrupt`, `flowdrop_playground`). "started", the per-node job logs, the run outcome notice or card, "no output", the stop and reset notices, cron's timeout notice, every "Execution failed" row (a failed turn, a resume that failed or threw) and cron's stuck-session recovery notice used to be written by `flowdrop_session` and `flowdrop_interrupt` into every session; observers in `flowdrop_playground` now post them, unchanged in wording, role, display and metadata, with `origin: playground` (`JobLogObserver`, `RunOutcomeObserver`, `SessionNoticeObserver`, `TurnFailureObserver`). The failure rows are never filtered by `notice_level` or `persist_job_logs`. **Without the Playground a room holds only what people and workflows wrote — failures included:** a failed turn leaves no row, and a client reads the outcome from `TurnResult`, `SessionTurnResultsEvent` / `SessionTurnFailedEvent` or the pipeline's status. A StateGraph run that pauses for a person before any node produced output no longer gets a "no output" row. See UPGRADE.md.
- **The session bag is stored as `execution_context.session` (#3592465)** (`flowdrop_runtime`, `flowdrop_session`, `flowdrop_stategraph`, `flowdrop_workflow_executor`). Runs started for a session now write `session` (with `session_id`, `message_id`, `sequence_number`, `user_id`, `hierarchy`) instead of `playground`, and the orchestration option is `session` too. Every reader still accepts the old key for one minor, so pipelines stored earlier keep resolving. The pipeline payload's `execution_data.context` serves `session` (narrowed exactly like `playground`) and still serves a stored `playground` unchanged. The StateGraph thread id prefix `playground_session_` is unchanged. See UPGRADE.md.
- **Session rows are written in one save (#3592465)** (`flowdrop_session`, `flowdrop_interrupt`). A workflow reply, a resumed run's reply, and a system or log row with an execution id used to be created and then saved again to link it; they are now written whole by `post()`.
- **Every in-repo caller uses the session contracts, not `SessionService` (#3592465)** (`flowdrop_session`, `flowdrop_interrupt`, `flowdrop_workflow_executor`, `flowdrop_playground`). The execution service, the turn verb, the job-log and pipeline-status subscribers, cron, the interrupt resume subscriber, the workflow executor and its queue worker, and both Playground controllers depend on the repository, writer, reader, run control, parking and normalizer. Constructors of these `@internal` classes changed accordingly. The workflow executor's trigger rows are posted with `Origin::Engine`; the queued executor's trigger row, created straight through storage until now, goes through the writer too, so it gets a real sequence number instead of 0 and origin `engine` instead of `user`.
- **`DeferredMessageProcessor` takes the execution service as a constructor argument (#3592465)** (`flowdrop_session`). It used to fetch it from `@service_container` to break a construction cycle through `SessionService`; the execution service now depends on the writer and reader, so there is no cycle. The second constructor argument is a `MessageProcessorInterface` instead of the container.
- **The session row no longer publishes the server's own metadata (#3592465)** (`flowdrop_session`, Playground session endpoints). `metadata` on a session row is the caller's metadata only: the chat-input history cache (`message_history`, up to ten rows of conversation), the workflow executor's input and depth bookkeeping, `entity_context`, a sealed `tool_binding` and the pre-2.x `pending_*` keys are withheld (`SessionApiNormalizer::INTERNAL_METADATA_KEYS`). A message row's `metadata` no longer carries a trigger row's sealed `tool_binding`. No released client reads any of them. Key order and every other key are unchanged (PLAY-2, PLAY-4).
- **A session's latest pipeline is found by its `session_id` column (#3592465)** (`flowdrop_workflow_executor`). `WorkflowExecutionService` used a `LIKE '%"session_id":"N"%'` probe on the serialized execution context, which also matched pipelines of other sessions whose context named the id. Every session run writes the typed column, and the 2.x post-update stamped it on older pipelines, so no fallback is kept.
- **The HITL question states its own status (#3592465)** (`flowdrop_session`, `flowdrop_interrupt`). The interrupt row is posted with `Origin::Interrupt` and `MessageStatus::Pending` instead of being made pending because its metadata said `type: interrupt_request`. The key stays in the metadata, where the frontend reads it; the role verbs still honour it for callers that pass it.
- **An unknown role string is refused (#3592465)** (`flowdrop_session`). `postMessage()` and the other role verbs throw `InvalidArgumentException` for a role outside `user`, `assistant`, `system`, `log`, instead of storing it.
- **`display` may be `hidden` on the session message wire (#3592465)** (`flowdrop_session`). No FlowDrop writer emits it yet; the shipped editor renders an unknown hint as a bubble until it learns `hidden`.
- **Lists of jobs, pipelines, sessions and checkpoints show only the rows the viewer may view** (`flowdrop`, `flowdrop_job`, `flowdrop_pipeline`, `flowdrop_session`, `flowdrop_stategraph`). Admin lists, counts and API listings honour "view own"; the lists vary per user in the render cache. The anonymous user is never the owner of a job, pipeline or checkpoint, as it already was for sessions. See UPGRADE.md.
- **The admin lists look and behave the same** (all modules with an admin list)
    - **Status:** Pipelines, Jobs, Sessions, Snapshots and Checkpoints show a status chip, in the same colours as the run pages (one map: `RunPresenter::STATUS_VARIANTS`). Jobs gain chips for idle and interrupted; Snapshots lose their unstyled text.
    - **Workflow cell:** a workflow's name links to its visual editor on every list, including the Workflows list's own label column (settings stay in the dropbutton as "Edit settings"). It is a link only for people who may edit the workflow, plain text otherwise; a deleted workflow shows a "Deleted" chip and its id. Snapshots show the workflow's label instead of its machine id.
    - **First column:** Triggers link to the trigger page; node types, node categories, job types and pipeline types link to their edit form (with update access); a snapshot's ID links to the snapshot page.
    - **Dates** print in the site's short format in the viewer's time zone (Workflows and Checkpoints printed `Y-m-d H:i:s` in the server zone); empty cells print a dash, not "None", "N/A" or "Unknown".
    - **Words:** page titles drop "FlowDrop" and use sentence case, and the page title, menu link and dashboard card agree (Workflows, Pipelines, Jobs, Snapshots, Triggers, Node types, Node categories, Port shapes, Trusted publishers, Job types, Pipeline types, Checkpoints, My pending interrupts). Headers too: "Author" is "Owner", "Modified" is "Updated", the interrupt inbox's "Actions" is "Operations". Existing translations of the old strings stop applying.
    - **Sorting** follows the header in any language (it no longer maps English header labels to fields), and every content list breaks ties by id. Snapshot columns can be sorted.
    - **Checkpoints** are a paged list (50 per page, newest first) with a thread filter, instead of one table of every checkpoint. A workflow's Playground sessions page is the Sessions list scoped to the workflow: chips, sorting, a filter and a pager instead of 100 rows.
    - **Snapshots:** the status filter offers the stored statuses (cancelled and interrupted were missing; "approval required" is never stored), the workflow filter parameter is `workflow` like the other lists, and the total reads "N of M snapshots" under a filter.
    - **Pipeline → Jobs** (`/admin/flowdrop/pipelines/{id}/jobs`) redirects to the pipeline page, whose timeline lists every job. Generate jobs and Clear jobs move to the Pipelines list's row operations.
- **The job and pipeline pages are rebuilt for reading a run** (`flowdrop_job`, `flowdrop_pipeline`)
    - **Both pages:** a lineage trail (workflow › pipeline › job; a nested run goes through its parent and the job that started it), the status, a fact strip and one `data-inspector` for all stored data. They are read-only: the Overview, Configuration and Execution Details sections, the retry pills and the progress bar are gone.
    - **Both inspectors** list Input before Output, in the order the data flows, and open on Input (the job page on Error when the job failed with a message). The data inspector's tree toggles are `+`/`−` squares, and Raw mode wraps long lines under their text instead of breaking them into the line-number column.
    - **Job page:** the node id copies on click. The upstream and downstream jobs show as a dependency chain in three labelled columns (runs after, this job, runs next) of run cards: each names the node as the workflow does (its `instanceTitle`), with the node type id, the node category's colour and the status. Priority, retries and the created and changed times fold under Record details, where an id such as the executor plugin stays on one line.
    - **Pipeline page:**
        - The page title is the workflow label; the stored label, which is stamped in UTC, moves under it marked "(UTC)".
        - The run settings are one line in the fact strip.
        - The timeline groups a looped run by iteration, nests tool calls under the Invoke step that made them, adds a time split (model, tools, flow, orchestration), and states that its bars are representational, not exact.
        - Output keys link to the job that produced them.
        - Sub-pipelines are run cards named after the executor node that started them, with the workflow id, the job count and duration, and the job they ran through.
    - **Access:** every link and label on both pages is checked against what the viewer may view, with its cacheability. Times show seconds and the viewer's time zone, and the pages vary by time zone.
    - **Theme overrides:** sites that override `flowdrop-job.html.twig` or `flowdrop-pipeline.html.twig` keep every variable they used through 2.x; see UPGRADE.md.
- **The session and snapshot pages are rebuilt for reading a run** (`flowdrop_session`, `flowdrop_runtime`, `flowdrop_interrupt`)
    - **Both pages:** the workflow label is the title, with the stored name or label under it. Below come a lineage trail, the status and chips, a fact strip, one `data-inspector` and folded Record details. They are read-only, and only the `full` view mode is themed: other view modes keep core's rendering.
    - **Session page:**
        - The conversation, turn by turn, newest page first.
        - A red "Last turn failed" chip, and a callout with the error type and where to look in the site log. The error message stays withheld, and so does a failed step's error text in the run log.
        - Pending interrupts of the session as a read-only card, subject to each interrupt's own view access.
        - The inspector holds the workflow input, the metadata and the orchestrator settings.
    - **Snapshot page:**
        - The run the snapshot belongs to, or a note that none is linked, with the thread ID.
        - The node-state list.
        - An "Unchanged since …" note on a running or paused snapshot untouched for a day.
        - The inspector holds the initial input (and data only when it differs), the node states and the metadata, plus messages, iterator state and error when set.
    - **Pipeline page:** a Snapshot fact links the run's snapshot.
    - **`/admin/flowdrop/snapshots/{id}/view` redirects (301)** to the snapshot page, which now holds everything it showed.
- **The fd design tokens follow Gin's dark mode** (`flowdrop_ui_components`). The dark block also applies under `.gin--dark-mode`, so FlowDrop components on admin pages switch with Gin.
- **Code surfaces turn font ligatures off** (`flowdrop_ui_components`), so JetBrains Mono no longer draws `[]` as a box.

- **A wrong HTTP method on `/api/flowdrop/*` is now a coded JSON 405
  (#3592420).** The router's 405 used to fall through to Drupal's non-JSON
  error page; it is now `{error: 'Method not allowed', message, error_code:
  METHOD_NOT_ALLOWED}` with the original `Allow` header kept. The status is
  unchanged. `METHOD_NOT_ALLOWED` joins the shared `ApiErrorCode` vocabulary,
  and with it every refusal on `/api/flowdrop/*` carries an `error_code`
  (API-8 is pinned).
- **The pipeline signal and snapshot API routes moved under `/api/flowdrop/`
  (#3592420).** Signals are now
  `POST /api/flowdrop/pipeline/{pipeline_id}/{cancel,pause,resume}` (were
  `/flowdrop/api/pipelines/…`) and snapshots
  `/api/flowdrop/snapshot/{execution_id}`, `/api/flowdrop/snapshot` and
  `/api/flowdrop/snapshots` (were `/api/flowdrop-runtime/…`). Route names are
  unchanged. On the new paths a refusal thrown before the controller runs is
  the coded JSON body (`ACCESS_DENIED` for the access 403, `NOT_FOUND` for a
  rejected `execution_id`). A denied signal is told `You do not have
  permission to access this resource.` rather than the pipeline reads'
  "view this pipeline" wording. The editor's endpoint configuration declares
  the `signals` group relative to the API base, without its own `baseUrl`.
  See UPGRADE.md and the change record,
  https://www.drupal.org/node/3628486.
- **`execution_data.context` on the pipeline detail payload is now an
  allow-list (#3592400).** Only the keys in
  `ExecutionContextKeys::PUBLISHED` are served — `orchestrator_type`,
  `stategraph_config`, `playground`, `execution_time_us`, `paused_reason`,
  `rerun_of`, and the legacy `session_id` — the same top-level keys as
  before; three values nested inside two of them were withdrawn, see
  **Security** below. A key a service writes in future is
  no longer published by default (including one a third-party orchestrator
  writes): it is dropped until someone lists it — in
  `ExecutionContextKeys` for FlowDrop's own keys, or through the new
  `hook_flowdrop_pipeline_published_context_keys_alter()` for another
  module's — and a
  kernel test fails on any key that is in neither the published nor the
  internal list (`loop_map`).
- **A job is written twice per execution, not three times (#3592449).** The
  pipeline engines (`executeJob()` and the StateGraph engine's
  `executeJobWithState()`) used to save a job when it started and again
  once its input data was resolved; the two are now one save, so a poller
  sees a running job with its inputs already attached. The status sequence a
  poller can observe is unchanged (pending, running, then the outcome), and
  the started stamp is still taken before inputs are resolved. A start save
  that storage refuses is reported as the `start` record, as before; the
  internal `BookkeepingException::STEP_INPUT` constant is gone. Fewer saves
  mean fewer write transactions competing between parallel runs; a kernel
  test now counts them per engine.
- **A StateGraph loop saves its pipeline once per re-entry, not once per new
  job (#3592449).** When a node's completion re-enters a loop, every
  loop-iteration job it creates is now added to the pipeline by one save
  instead of one save each; in an agent loop that re-runs its decision
  node, that halves the pipeline writes of each extra round. No node runs
  between the new jobs and that save, so a poller sees them when it did
  before. If the process dies in between, the new jobs are left behind
  unlisted and never run, as a single new job always could be.
- **Generating a run's jobs writes each job once (#3592449).** Job
  generation used to insert every job and then save each job that has an
  upstream a second time to store its dependencies; a job is now created
  after its upstream jobs, with its dependencies already set. The jobs are
  still listed on the pipeline, returned and announced (`JobCreatedEvent`) in
  workflow node order; only when a workflow lists a node before its upstream
  do the job ids follow the dependency order instead of the node order.
  Nothing a poller sees changes: the jobs enter the job list with the same
  pipeline save as before.
- **A StateGraph run started through `orchestrate()` saves its pipeline once
  before it starts, not three times (#3592449).** The orchestration
  connector and the StateGraph test form start runs through
  `orchestrate()`, which used to insert the pipeline, then save it once for
  the StateGraph context (`orchestrator_type`, `stategraph_config`), once
  for the tool plan and once with its jobs. The StateGraph context is now
  written with the pipeline's insert, so the run's record says how it was
  started from its first row and keeps it if the run fails early; the tool
  plan is written with the jobs, so a run refused before they are saved (a
  tool wiring error, a generation error) has no plan. Job and pipeline
  statuses read the same as before. A pipeline handed to `orchestrate()`
  (a session turn inserts its own) and deferred launches and interrupt
  resumes (`executePipeline()`) still save the stamp themselves.

### Deprecated

- **The Playground's per-session API paths, the singular turn path and the Playground-prefixed interrupt list (#3592465)** (`flowdrop_playground`, `flowdrop_session`, `flowdrop_interrupt`): deprecated in flowdrop:2.7.0 and removed from flowdrop:3.0.0. `/api/flowdrop/playground/sessions/{uuid}` (`GET`, `DELETE`), `…/messages` (`GET`, `POST`), `…/messages/{message_uuid}` and `…/status`, `…/stop`, `…/reset`, `…/interrupts`, and `/api/flowdrop/session/{id}/turn` still answer as before; every response carries `Deprecation` and, where it can be built, a successor `Link`. Use `/api/flowdrop/sessions/{uuid}/…`; note that `POST …/turn` answers 202 with the turn result, where the Playground's `POST …/messages` answered 200 with the user's row. `PlaygroundErrorCode::EXECUTION_NOT_RUNNING` is deprecated for `SessionErrorCode::EXECUTION_NOT_RUNNING`.
- **The chat guess for workflows that declare no turn port (#3592465)** (`flowdrop_session`): deprecated in flowdrop:2.7.0 and removed from flowdrop:3.0.0. A top-level turn on such a workflow still sends the message, ten rows of history and both ids to the first node whose id contains `chat_input.` or `text_input.`, and saves replies from nodes whose type contains one of seven substrings (`LegacyChatInputLocator`, `LegacyReplyMatcher`, both `@internal`), and logs one warning per workflow and request naming what to declare. Declare the turn ports, or apply the workflow doctor's "Declare the chat turn ports" remedy.
- **`SessionService`, `SessionServiceInterface` and the `flowdrop_session.service` service (#3592465)** (`flowdrop_session`): deprecated in flowdrop:2.7.0 and removed from flowdrop:3.0.0. The service stays as a facade over the session contracts; every method raises `E_USER_DEPRECATED` and names its replacement, and fetching the service raises the container's deprecation. Session CRUD → `RoomRepositoryInterface`; the role verbs (`addUserMessage()`, `addAssistantMessage()`, `addSystemMessage()`, `addLogMessage()`, `postMessage()`) → `RoomWriterInterface::post(MessageDraft)`; `getMessages()`, `getLatestMessages()`, `hasMessagesBefore()`, `getAssistantMessageIdsForExecution()` → `RoomReaderInterface` with a `MessageQuery`; `stopExecution()`, `resetSession()` → `SessionRunControlInterface`; the artifact parking → `ToolArtifactParkingInterface`; `format*ForApi()` → `SessionApiNormalizer`; `findChatInputNode()`/`hasChatInputNode()` → the workflow interface's turn ports; `getCurrentUserId()` → `current_user`. The constructor keeps its seven original arguments, so a subclass keeps working. See UPGRADE.md.
- **`PlaygroundContext`, `JobCompletedEvent::getPlaygroundContext()` and `PipelineCompletedEvent::getPlaygroundContext()` (#3592465)** (`flowdrop_runtime`): deprecated in flowdrop:2.7.0 and removed from flowdrop:3.0.0, with `E_USER_DEPRECATED`. Use `SessionContext` and `getSessionContext()`. The `playground` execution-context key and orchestration option are read until 3.0 and no longer written.
- **Six admin route names** (`flowdrop_job`, `flowdrop_pipeline`, `flowdrop_node_type`, `flowdrop_trigger`): `flowdrop.jobs`, `flowdrop.pipelines`, `flowdrop.config.node_types`, `flowdrop.triggers`, `flowdrop.structure.job_types` and `flowdrop.structure.pipeline_types` are deprecated aliases of the entity collection routes (`entity.<type>.collection`) and are removed in 3.0.
- **`PipelineController::listJobs()`** (`flowdrop_pipeline`): deprecated in flowdrop:2.7.0 and removed from flowdrop:3.0.0. Its route now redirects to the pipeline page.
- **The `workflow_id` query parameter of the Snapshots list** (`flowdrop_runtime`): use `workflow`. `workflow_id` is still read until 3.0.
- **`SnapshotController::view()`** (`flowdrop_runtime`): deprecated in flowdrop:2.7.0 and removed from flowdrop:3.0.0. Its route, `/admin/flowdrop/snapshots/{id}/view`, now redirects to the canonical snapshot page.
- **`data-viewer`, `dependency-navigator`, `detail-grid` and `progress-bar`** (`flowdrop_ui_components`). Nothing in FlowDrop includes them any more. Use `data-inspector`, `dependency-chain`, `fact-strip` and `run-timeline`'s split bar instead. They are removed in 3.0. `job-timeline` stays, because the sub-pipelines section still uses it.

- **The pre-move signal and snapshot API paths (#3592420)** —
  `/flowdrop/api/pipelines/{pipeline_id}/cancel|pause|resume` and
  `/api/flowdrop-runtime/snapshot[s]…` — still answer as `.legacy` routes with
  the same controller, access and requirements, and are removed in 3.0. They
  sit outside `/api/flowdrop/`, so a refusal thrown there before the controller
  runs keeps Drupal's default response with no `error_code`.
  Every response from them, a refusal included, now carries
  `Deprecation: @1791072000` (RFC 9745) and
  `Link: <new path>; rel="successor-version"`, and the call is logged as a
  notice on the `flowdrop` channel naming both paths and this change record
  (once per route per day, since #3592465), so a caller can find out before
  3.0 removes them. Change record:
  https://www.drupal.org/node/3628486
- **Calling `ApiResponseTrait::errorResponse()` or
  `::cacheableErrorResponse()` without `$errorCode`** raises
  `E_USER_DEPRECATED` (deprecated in flowdrop:2.7.0, required in
  flowdrop:3.0.0). The 2.6.0 call shapes — `errorResponse($error)`,
  `errorResponse($error, $status)` and
  `cacheableErrorResponse($error, $status, $cacheMetadata)` — keep working:
  an earlier unreleased commit had made the code a required argument, which
  would have turned every refusal in modules built on the trait
  (flowdrop_ai_provider, flowdrop_ai_context, flowdrop_ai_search) into an
  `ArgumentCountError`. Pass an `ApiErrorCode` or module `*ErrorCode`
  constant.

### Removed

- **`PlaygroundApiController`'s access callbacks and per-session doors (#3592465)** (`flowdrop_playground`, `@internal`). `accessSession()`, `accessDriveSession()` and `accessDeleteSession()` re-implemented `FlowDropSessionAccessControlHandler`; every per-session route now uses `_entity_access` on the session, upcast by `SessionUuidConverter`. `getSession()`, `deleteSession()`, `getMessages()`, `stopExecution()` and `resetSession()` moved to `SessionApiController`; `sendMessage()`, `getMessage()` and `getMessageStatus()` now take the session entity. With the callbacks go two edges: `administer flowdrop_playground` no longer bypasses session access, and an unknown session UUID is the coded 404 (it was a 403 for an ownership-scoped caller).
- **The `execute playground workflow` permission (#3592465)** (`flowdrop_playground`). It was declared and never checked: sending a message in the Playground checks `execute session workflow`. A post-update revokes it from every role that had it. `Permissions::EXECUTE_PLAYGROUND_WORKFLOW` (`@internal`) is gone with it. See UPGRADE.md.
- **`MessageRole::TOOL` (#3592465)** (`flowdrop_session`). It was declared and never written; tool calls live in memory buckets and job records, not in the session. The session page draws a stray `tool` row as a notice, like any unknown role.

### Fixed

- **An unknown id in an API path answered an HTML page (#3592465)** (`flowdrop`). A route parameter that does not convert (an unknown entity id or session UUID) raised `ParamNotConvertedException`, which core turns into a 404 only below `FlowDropApiExceptionSubscriber`; it is now the coded JSON 404 `NOT_FOUND`.
- **The Playground settings route checks `administer flowdrop_playground` (#3592465)** (`flowdrop_playground`). It checked only `administer flowdrop`, while the README and the permission guide said `administer flowdrop_playground`. Both now open it.
- **The interrupt inbox renders without the Playground (#3592465)** (`flowdrop_interrupt`). Its Session cell linked to the Playground's session page unconditionally and threw `RouteNotFoundException` when the module was not installed; it now shows the plain session number then.
- **The Triggers menu link answered 400** (`flowdrop_trigger`). `flowdrop.triggers` shared its path with the trigger list but pointed at the configure controller, which needs `?workflow&node`; the menu link and the filter's Reset used it.
- **Page 2 of the Job types and Pipeline types lists was empty** (`flowdrop_job`, `flowdrop_pipeline`). They paged the query and then the result again.
- **Sorting a config list (Workflows, Triggers, Node types, Node categories) did nothing on a translated site** (all of them).
- **The snapshot `/view` page showed blank status cells** (`flowdrop_runtime`). The status render arrays sat straight in table cells, which Drupal reads as cell attributes. They now sit under `data`, and a structured node error renders as text.
- **The pipeline page no longer crashes for a pipeline without a workflow** (`flowdrop_pipeline`). `getWorkflowId()` threw a `TypeError`.

- **A node wired to the same upstream node twice keeps its place in the job
  order (#3592462).** Job generation's topological sort counted one
  dependency per edge, so two edges from A into B (two ports, or a data edge
  plus a trigger edge) left B, and everything downstream of it, without an
  execution order: those jobs fell back to priority 10000+, and a downstream
  job could be listed, and picked from a set of ready jobs, before its own
  upstream. The sort now counts distinct upstream nodes. Only priority, and
  so list order and ready-job tie-breaks, changes; when a job runs was always
  decided from its dependencies and is unchanged. Graphs without a double
  edge get the same priorities as before.
- **A cron trigger with no schedule stored no longer reports as idle
  (unfiled).** `CronScheduleMatcher::shouldTriggerRun()` fires a trigger whose
  `cron_schedule` is absent on every cron pass, while the history endpoint
  reported the same trigger with a bare `next_run: null`. It now carries
  `next_run_problem.code: "no_schedule"` (CRON-2) — an explanation, not a
  defect, since the trigger does fire. Whether triggers fire is unchanged, so
  nothing stops or starts on upgrade; the cleared advanced expression stays
  "never runs" (CRON-1).
- **A cron schedule with no interval runs every pass, and every reader now
  says so (unfiled).** `CronScheduleMatcher` reads a simple schedule with no
  `interval` (say, only `max_executions` stored), an empty one, an unknown key
  or zero seconds as no throttle and fires on every cron pass; the history
  endpoint read the same schedule as `every_hour` (an unknown key as 3600 s)
  and reported a `next_run` an hour after the last run. One shared resolver now
  serves all of them: the endpoint reports `next_run: null` with
  `next_run_problem.code: "no_interval"` (CRON-2), an explanation like
  `no_schedule`, and the trigger form and editor schema show and pre-select
  "Every cron pass" for such a schedule, and for a saved cron trigger with no
  schedule stored at all, instead of "Every hour", so saving either untouched
  no longer slows the trigger to hourly (a schedule-less trigger saved that way
  then reports `no_interval` rather than `no_schedule`; it fires the same). New
  triggers still default to every hour. Whether triggers fire is unchanged.

### Security

- **The pipeline payload no longer serves the session owner's uid or
  caller-supplied extras in `execution_data.context` (#3592400).** Three
  values were withdrawn from the wire: `playground.user_id` (the uid of the
  session's owner, served to anyone allowed to view the pipeline),
  any `playground` key other than `session_id`, `message_id`,
  `sequence_number` and `hierarchy` (the StateGraph engine stores a caller's
  `playground` option unchecked, so whatever a caller nested there was
  served), and `stategraph_config.metadata` (the caller's open-ended
  `stategraph.metadata`; nothing in FlowDrop sets it). `hierarchy` is now
  served shape-checked (`id`, `label`, optional `icon`), and the structural
  `stategraph_config` fields are unchanged. Nothing is removed from storage:
  the per-user memory scope still reads the owner's uid from the entity.
  **BC note for third-party pollers:** if you read the owner from
  `playground.user_id`, load the session (`playground.session_id`) instead,
  which applies its own access check; no reader exists in FlowDrop, the
  editor library or the demo site. Rule PIPE-8.

## [2.6.0] - 2026-09-22

**Highlights since 2.5.1.** 2.6.0 is the first stable 2.x release. Across
alpha1–alpha3 and this release: the editor exposes WebMCP tools and the AI
Assistant calls them through the same approval gate, and the chat door runs a
tool loop (#3592451); the runtime tables gain the indexes they were missing and
a retention report that ships entirely off by default (nothing is deleted yet,
#3592455); an unrecognised `edgeType` is refused at save (R14, #3592406); the
memory value ceiling is configurable (#3592436); every returned API refusal
carries an `error_code` (#3592420) and the signal API's wording is no longer
contract; jobs record their pipeline so loop resumes stop re-reading the run's
whole job history (#3592398); and a max-iterations resume no longer fails a
healthy run (#3592411).

### Added

- **Jobs now record their pipeline (#3592398).** `flowdrop_job` gains an
  indexed `pipeline_id` entity reference, declared by `flowdrop_pipeline`
  through `hook_entity_base_field_info()` (the reverse dependency would make
  `flowdrop_job` uninstallable alone). **Run `drush updb`:** `flowdrop_pipeline`
  update 10007 adds the column and index; the post-update
  `flowdrop_pipeline_post_update_backfill_job_pipeline_id` stamps existing jobs
  in batches of 50 pipelines. Additive: the pipeline's `job_id` field stays and
  keeps being written. `FlowDropPipelineJobLookupInterface` gains
  `getJobsNewestFirst(int $limit, ?string $before_id = NULL)`, and the
  StateGraph loop-round restore now pages through it with a keyset cursor as a
  ranged indexed query instead of reading and sorting the whole reference
  list.

- **Seven API doors now publish a stable `error_code` (#3592420, #3592451).**
  `SnapshotApiController`, `SessionTurnApiController`,
  `WorkflowLaunchApiController`, `TriggerConfigApiController`,
  `PipelineSignalController`, `ChatApiController` and
  `PlaygroundApiController` now carry `error_code` on every `errorResponse()`
  refusal. Two codes join the shared vocabulary: `INVALID_INPUTS` (a body that
  decoded but whose inputs do not match the workflow's manifest) and
  `RATE_LIMITED` (a flood-control refusal). Additive on the wire: the key is
  new, nothing that existed changed, no consumer has to move.

- **Every returned refusal now carries an `error_code` (#3592420).** The last
  three uncoded `errorResponse()` sites were the 409s in
  `InterruptApiController::resolveInterrupt()`, `::callbackResolveInterrupt()`
  and `PipelineSignalController::resume()`, all of which catch what
  `InterruptManager::resolveInterrupt()` throws. The manager now throws a
  typed refusal per condition — `InterruptResolutionInProgressException`,
  `InterruptNotPendingException` and `InterruptExpiredException`, publishing
  `RESOLUTION_IN_PROGRESS`, `INTERRUPT_NOT_PENDING` and `INTERRUPT_EXPIRED` —
  so a caller can tell "someone else is answering this right now, retry" from
  "already answered" from "you were too late", which one exception type and
  three messages could not. Each extends `\InvalidArgumentException` and keeps
  its message unchanged, so every existing `catch` and every message check
  still works. With these, **every refusal the ten migrated API doors return
  is coded.** The migration is not finished: the 22 refusals those doors
  *throw* (17 on `WorkflowsController`, 5 on `TriggerConfigApiController`) and
  `PipelineJobApiController`'s own envelope still name no reason.

### Changed

- **The signal API's refusal wording is no longer contract (#3592406).** The
  three 409s on `POST /flowdrop/api/pipelines/{id}/{cancel,pause,resume}` are
  now distinguished by `error_code` (`PIPELINE_TERMINAL`,
  `INWARD_SIGNAL_ALREADY_PENDING`, `NO_ACTIVE_PAUSE`) — `@flowdrop/flowdrop`
  has read the code instead of matching a substring of `error` since 2.3.0,
  and fddo pins `^2.8.0`. The `error` message is prose and may change.
  Integrators still matching on the message substring should switch to
  `error_code`.

- **The terminal outward reap runs in `SWEEPER_DEFAULT_LIMIT` chunks like
  every other sweeper (#3592459).** `OutwardInterruptCanceller::
  cancelForPipeline()` used to cancel every pending outward interrupt on a
  pipeline in one unbounded pass; it now fetches and cancels at most one
  `InterruptManager::SWEEPER_DEFAULT_LIMIT` (500) chunk at a time, repeating
  until a pass cancels nothing. Behaviour is unchanged for any pipeline at or
  under the limit; a larger backlog now drains over repeated passes instead
  of loading it all at once, matching `expireOverdueInterrupts()` and
  `cleanupOldInterrupts()`.

- **Door-specific `error_code`s moved off their controllers.** A code now
  lives with whatever owns the condition it names: an exception that
  implements `RefusalCodeInterface` carries its own code (so every door
  that catches it publishes the identical value), and a code specific to
  one module lives on that module's `src/Api/*ErrorCode.php` class —
  `PlaygroundErrorCode`, `InterruptErrorCode`, `TriggerErrorCode`,
  `WorkflowErrorCode`, `SessionErrorCode` — never as a `public const` on
  the controller itself. `ApiErrorCodeVocabularyTest` now enforces this:
  it scans every `*ErrorCode.php` class instead of `ERROR_*` controller
  constants, and asserts no controller declares a screaming-snake constant
  of its own. No published wire value changed: the six codes already on 2.x
  (`PIPELINE_TERMINAL`, `INWARD_SIGNAL_ALREADY_PENDING`, `NO_ACTIVE_PAUSE`,
  `CALLBACK_WRONG_TYPE`, `CALLBACK_WRONG_DIRECTION`, `NOT_CANCELLABLE`) keep
  their values on their new home classes. The `ConcurrentTurnException` and
  `MissingWorkflowException` codes are new in this release and were never
  published under another spelling.
- **The `catch (HttpExceptionInterface)` arm around the shared JSON decoder
  is no longer left uncoded.** `decodeJsonRequest()`'s exception
  (`ApiBadRequestException`) already carries `INVALID_REQUEST_BODY` via
  `RefusalCodeInterface`; the doors that caught it locally
  (`SessionTurnApiController`, `WorkflowLaunchApiController`,
  `ChatApiController`, `PlaygroundApiController`) now relay that code
  instead of omitting it. Additive on the wire.

- **New `@api` interface `FlowDropPipelineJobLookupInterface` (#3592398).**
  `Drupal\flowdrop_pipeline\Entity\FlowDropPipelineJobLookupInterface` carries
  `getJobIds()`, `getJobsById()` and
  `getJobsNewestFirst(int $limit, ?string $before_id = NULL)`, cheap partial
  job access.
  `FlowDropPipelineRuntimeInterface` is unchanged from 2.5. A custom
  `FlowDropPipelineRuntimeInterface` implementation should also implement the
  new interface; one that does not still works, but the StateGraph loop-round
  restore falls back to the slower whole-history replay and raises an
  `E_USER_DEPRECATED` notice. In flowdrop 3.0.0 the two methods move onto
  `FlowDropPipelineRuntimeInterface`, the lookup interface is removed, and the
  fallback goes with it.

### Fixed

- **A max-iterations resume could get short-changed and fail the run
  (#3592411).** The state-level valve (SG-14) was bounded at the bare
  `max_iterations` while the loop's own iteration counter restarts at zero
  per run segment (ORC-10); a resumed run restores the checkpoint's count
  untouched, so a low `max_iterations` could exceed the valve on the first
  wave after resume and fail the pipeline instead of finishing it. The valve
  is now bounded at the checkpoint's restored count plus `max_iterations` —
  the same window the loop counter itself measures. `Checkpoint` now carries a
  process-local write `sequence` and a `Checkpoint::compare()` ordering, so
  same-second checkpoints order correctly in any in-process checkpointer, not
  only the memory one.

- **Resuming a long-running loop re-read the run's whole job history
  (#3592398).** The per-loop round counters (SG-17) are derived from each
  job's `loops` stamp, and the derivation re-scanned and JSON-decoded every
  job on the pipeline on every resume, so a 100-round loop got slower every
  time it resumed. The replay now runs backwards over job ids, keeping the
  first (i.e. newest) stamp per loop, and stops once every loop is named —
  normally within the last round's jobs — reading bounded chunks through a
  new `getJobsById()` accessor instead of loading and sorting the whole set.
  `FlowDropJob::getMetadata()` also memoises its decode. Which rounds are
  restored is unchanged; this is a performance fix.

- **BR-6's cross-iteration data-read log reported its own anti-deadlock arm
  as an anomaly (#3592432).** The log compared only `loop_iteration`
  counters and flagged every stale-source delivery at `warning`, including
  the commonest case — a source outside the consumer's loop, such as a
  `conversation_buffer` read every round — which is SG-19's intended
  anti-deadlock delivery, not a defect. It now consults
  `LoopRound::sharesLoop()` the same way the staleness barrier does: an
  out-of-loop source logs at `debug`, naming SG-19; an unreadable stamp
  still logs at `warning`. Delivery itself is unchanged — pure
  observability.

## [2.6.0-alpha3] - 2026-09-20

The last alpha before 2.6.0: four small operator-facing fixes and the
housekeeping a stable tag needs. A workflow with a mistyped `edgeType` is now
refused when it is saved instead of silently running as an ordering edge; the
memory value ceiling is a setting; the interrupt inbox search reaches the node
id; the interrupt and pipeline API doors publish an `error_code`; and two
bookkeeping gaps that left finished runs pointing at interrupts, or interrupts
at finished runs, are closed. **Database updates: one post-update in
`flowdrop` (the withdrawn `slim` retention mode) and one in `flowdrop_pipeline`
(clearing stale interrupt pointers on finished runs) — run `drush updatedb`,
then clear caches.** Read the 2.6.0-alpha2 to 2.6.0-alpha3 section of
[UPGRADE.md](UPGRADE.md) before upgrading a site that set `slim`.

### Added

- **The memory value ceiling is a site setting, not a hard-coded 1 MiB
  constant (#3592436).** `MemoryManager::set()` refused any JSON-serialised
  value over `MAX_VALUE_BYTES` and there was no way to raise it short of
  patching the module. It is reachable in ordinary use: a ReAct agent's
  `conversation_buffer` crosses 1 MB on a single large document, and the
  pipeline dies appending to a buffer nothing was going to read again — *after*
  the reasoning node had already returned `status: success` and 38,306
  characters of correct final output. One measured run cost 3 model calls,
  503,925 input tokens, 593 seconds and ~$1.91 for zero delivered output, on a
  value 1.5 % over the cap. `flowdrop_memory.settings:max_value_bytes` now
  holds the flat limit, defaulting to `1048576` so no existing site changes
  behaviour, and `backend_config.<backendId>.max_value_bytes` overrides it per
  backend — the backends never had the same real ceiling, since `entity` is
  bounded by its column type and `static` only by PHP memory. New public
  `MemoryManager::getMaxValueBytes(?string $backendId = NULL)` resolves the
  effective number, so a caller can trim or roll a value before the write
  instead of discovering the ceiling by exception; `MAX_VALUE_BYTES` stays as
  the published default. The setting is editable on the memory settings form;
  no update hook is needed, because an absent key already falls back to the
  constant. The ceiling is resolved on each read rather than memoised on the
  service — `ConfigFactory` already caches the read, and a second cache here
  would need a config-save subscriber to invalidate it, which is a pattern this
  codebase uses nowhere else. A present-but-unusable value is no longer discarded in silence: a
  numeric value is accepted, including the numeric string an unvalidated
  `settings.php` override produces, and anything else is logged once and falls
  back rather than quietly restoring the old cap. It does not throw — this is
  the write path that already throws for a genuinely oversized value, and
  killing a pipeline over a misconfigured integer would be worse than the bug
  it guards.

- **Two more API doors publish a stable `error_code` (#3592420).** API-8's
  migration reaches `InterruptApiController` (20 refusals) and
  `PipelineApiController` (11) — the two doors an agent's `run_status` tool
  polls. Most reasons resolve to the shared vocabulary (`NOT_FOUND`,
  `ACCESS_DENIED`, `INVALID_REQUEST_BODY`, `INTERNAL_ERROR`); the interrupt
  door publishes three codes of its own, `CALLBACK_WRONG_TYPE`,
  `CALLBACK_WRONG_DIRECTION` and `NOT_CANCELLABLE`, because a caller debugging
  a failing callback URL needs to know whether it aimed at the wrong interrupt
  type or at an inward signal, and the two have different remedies. Additive on
  the wire: the key is new, nothing that existed changed, and no consumer needs
  to move. **Two 409s were left uncoded in this release** —
  `InterruptManager::resolveInterrupt()` threw one exception type for lock
  contention, "not pending" and "expired" alike, told apart only by its message,
  and a code that cannot discriminate is worse than no code; typed exceptions on
  the manager were the prerequisite, and they landed afterwards (see
  Unreleased). Each door's payload-contract test pins the exact refusal key
  set, three keys where a code is published and, as of this release, two where
  it is not.

### Changed

- **A workflow that declares an unrecognised `edgeType` is refused at save
  (#3592406).** A non-empty `data.edgeType` string that `EdgeType::isKnown()`
  does not accept fell through silently to handle-based classification, so a
  typo like `loopbak` became an ordering edge in the compiled graph — and if it
  was meant as a loopback, it hard-errored later as a forward cycle with no
  hint of the real cause. New validator rule **R14**
  (`R14_EDGE_TYPE_UNKNOWN`, locator `edge.{index}`) makes it a save-time error,
  and the Workflow Doctor reports it on an already-stored workflow. Absent,
  empty and non-string declarations are deliberately untouched: they are not
  typos, and the handle fallback they trigger is the intended default. **The
  read path is unchanged** — `EdgePortClassifier::edgeType()` keeps its
  fallback unconditionally, so a workflow already stored with a bad value still
  loads, compiles and runs; only a write refuses it. That holds at launch too,
  and by construction rather than by luck: `WorkflowLauncher` re-validates every
  stored definition before running it — deliberately, since a definition can
  reach storage unvalidated through the entity API or config import — and R14 is
  excluded from that gate through the new
  `WorkflowValidatorInterface::SAVE_ONLY_CODES`, which names the class of rule
  that guards a write boundary and nothing else. Bundle import and workflow
  migration do enforce it; they are writes. See UPGRADE.md.

### Fixed

- **`flowdrop_runtime`'s status-report entry no longer triggers a core
  deprecation.** It was a `hook_requirements()` with a phase switch, which
  drupal 11.3 deprecates unless it carries `#[LegacyRequirementsHook]`; every
  kernel test that booted the module logged the notice. The check only ever
  ran in the runtime phase, so it is now `hook_runtime_requirements()`, the
  same shape `flowdrop_trigger` already uses. No output changes.

- **Static analysis keeps up with `phpstan-drupal` 2.2.2.** drupal.org CI
  moved to it on 2026-09-18 and its stricter `t()` argument type flagged 60
  placeholder values that could be `NULL` or were untyped — mostly entity
  labels — across 22 forms and controllers; each now passes a string. The
  strings shown to the user are unchanged. Two `ArrayObject` fixtures in the
  node-runtime unit test gained the type they always had.

- **The interrupt inbox's text filter reached only the Message column
  (#3592412).** It was applied as a single `CONTAINS` condition on `message`,
  while the table also renders Workflow, Node, Session and Pipeline — so
  searching a node id such as `choice_input.1`, visible two columns over,
  returned nothing, which reads as *no such interrupt* rather than *that column
  is not searched*. The Workflow column has its own select, so the gap that
  actually bit was Node: there was no way to narrow the inbox to one node's
  interrupts. `InterruptInboxForm::baseQuery()` now applies the term as an OR
  condition group over `message` and `node_id`, both plain string columns on
  the base table, so it still composes with the status and workflow scoping and
  the pager without forcing a join. `node_id` is matched **exactly**, not by
  substring: a node id is a canvas-assigned `<type-slug>.<instance>` identifier
  like `choice_input.1` that an operator looks up whole, and an exact match is
  indexable where a leading-wildcard `LIKE '%…%'` can never be. `message` stays
  a `CONTAINS` scan because free text has no indexable shape; its cost is
  bounded by the rows the other filters have already narrowed to, not by an
  index. The widget is relabelled from *Message* to
  *Search*. The filtering stays in the entity query rather than moving to PHP
  the way the config-entity listings do — that is correct for a content entity
  with a pager. `workflow_id` is excluded (it has its own exact-match select),
  `session_id` is an entity reference, and `pipeline_id` is an opaque id an
  operator looks up exactly, where substring matching would mostly return
  noise.

- **A finished run left its outward interrupts pending forever (#3592459).** Only the
  in-loop signal cancel path cleaned them up. Every out-of-band route to a
  terminal status — the interaction form, trigger overlap policies, session
  stop, account cancellation, the expired-interrupt reaper — left them
  `pending` against a dead pipeline, and nothing could ever remove them: the
  cron sweep's predicate is `status <> 'pending'`, and an interrupt carries no
  expiry by default, so the overdue sweep never saw them either. They also kept
  reporting a live `pendingInterrupt` for a run that ended, and a retention
  sweep that deleted the finished pipeline would have left them pointing at
  nothing. `TerminalPipelineSignalReaper` now reaps both directions, and the
  shared `OutwardInterruptCanceller` gives each owning node its `cancel()` hook
  before the status flips — the behaviour the in-loop path always had.
  **`paused` is untouched**, in both directions: there the interrupt is the
  resume key, and reaping it would strand the run exactly as an expired one
  does. **Sub-workflow completion sentinels are untouched too**: a
  `pipeline_completion` interrupt carries the finished pipeline's id but belongs
  to the parent waiting on it, and is the row that hands the outcome over.
  Existing stranded rows are not repaired — that is a backfill, gated with the
  rest of the data-removal work.

- **A finished pipeline kept pointing at an interrupt that no longer exists (#3592460).**
  `pending_interrupt_id` had no owner: exactly one path cleared it — the session
  interrupt-resolved subscriber — while the only two others are a session *reset*
  and a stuck-session cron *recovery*, neither of which fires on a normal finish.
  So a run that completed, failed or was cancelled by any other route kept the
  pointer, its interrupt reached `resolved`, and the interrupt cleanup deleted it
  as it is entitled to. `GET /flowdrop/api/pipelines/{id}/status` then reported a
  finished run as carrying a live `pendingInterrupt` a client could try to
  resolve. Measured on one site: 56 pipelines.
  - `FlowDropPipeline::preSave()` now clears the slot on any terminal status, so
    which route ended the run stops mattering. A `paused` or `running` pipeline
    keeps its slot — that is live state, not debris.
  - `flowdrop_pipeline_post_update_clear_finished_pending_interrupts()` repairs
    the rows already stored, restoring `changed` so a repair does not make a
    finished run look freshly changed to a retention policy.
  - **Unfinished pipelines are deliberately not repaired.** Clearing a `paused`
    run's slot would destroy the only record of what the run was waiting for,
    and it is not the pointer that decides resumability: the interrupt is found
    by pipeline id, so a run whose slot dangles may still hold a perfectly live
    `pending` interrupt. Verified on one site — every unfinished row there did.
    The update names them and asks you to resume or cancel each one. Those rows
    come from
    `flowdrop_pipeline_post_update_backfill_session_and_pending_interrupt()`,
    which copied ids out of session metadata without checking the interrupt still
    existed; that guard is not retrofitted, because the update has already run
    everywhere it was going to.

### Removed

- **The retention mode `slim` is withdrawn (#3592455).** `2.6.0-alpha2` accepted
  three retention modes; there are now two, `off` and `delete`. Slimming — null
  the payload columns, keep the row — is out of the plan entirely: it is a
  *write* to a row that stays live and readable, so it needed a marker field to
  be expressible at all, a `setChangedTime()` restore on every save so a swept
  row did not become young again, and a UI string saying *payload removed by
  retention* rather than rendering an empty output as though the node produced
  nothing. Three pieces of machinery, each silent when wrong, to recover a
  fraction of what deleting the row recovers.
  - `slim` is gone from the `mode` enum in `flowdrop.retention_policy` and
    `flowdrop.retention_policy_age_only`. Leaving it would have been worse than
    never shipping it: an operator sets `slim`, config validation passes, and
    nothing whatsoever happens — data they believe is governed by a retention
    policy is kept forever, silently.
  - `flowdrop_post_update_drop_slim_retention_mode()` rewrites a stored `slim`
    to `off` on both policy types. `off` is the honest translation, because
    `off` is exactly what `slim` did.
  - No behaviour changes. Nothing swept before this release and nothing sweeps
    after it; `delete` is still accepted only so a later release can honour it
    without a config migration.

## [2.6.0-alpha2] - 2026-09-12

Runtime storage gets an audit rather than a cleanup. Every cron sweep and most
hot lookups now run on an index; blocking a user account finally does something
to that account's runs; and FlowDrop starts *reporting* what it stores per run,
with a retention configuration that ships entirely `off`. Nothing in this
release deletes, nulls or rewrites a stored row. **Database updates: nine
schema updates across seven modules plus two post-updates — run `drush
updatedb` in a maintenance window, then clear caches.** Read the 2.6.0-alpha1
to 2.6.0-alpha2 section of [UPGRADE.md](UPGRADE.md) for what the index updates
cost on a large site.

### Added

- **Data retention reporting (#3592455).** FlowDrop now declares what it stores
  per run — the age field, status vocabulary and payload columns of every
  runtime entity type — and reports on it. This release ships the declaration,
  the configuration, a cached report service, an informational status-report
  line and a read-only Drush command. There is no sweeper, no cron hook and no
  purge command.
  - New config group `retention:` in `flowdrop.settings`, one block per
    governed entity type (`flowdrop_session`, `flowdrop_pipeline`,
    `flowdrop_job`, `flowdrop_session_message`, `state_checkpoint`) with a
    `mode` (`off`, `slim`, `delete`) and one or two age thresholds. Every type
    ships `mode: off`; `slim` and `delete` are accepted by the schema so a later
    release can honour them without a config migration, and behave exactly as
    `off` today. `flowdrop_post_update_add_retention_settings()` stamps the
    defaults onto existing sites, absent keys only.
  - New Drush command `flowdrop:retention:report` (alias `fd:retention:report`,
    `--refresh`, `--fields`, `--format=json` with raw numbers): rows, size,
    oldest age, rows held by a non-terminal status, dry-run eligibility and
    estimated reclaim per type, plus the interrupt, snapshot and memory-record
    cleanups that already run so one place accounts for everything FlowDrop
    deletes.
  - New status-report line *FlowDrop data retention*, informational only. It
    reads the cached report and never scans a table while rendering a page.
    Cron builds the report once a day (a read-only warm: it measures, caches
    and deletes nothing) and rebuilds it on the next run whenever the cache
    is empty, so a cache rebuild costs one cron interval rather than a day;
    the stored report is permanent and invalidated by the config it renders.
    Until the first run the line reads *Not yet computed* and names
    `drush flowdrop:retention:report --refresh`.
  - Eligibility for stores another module already sweeps follows that
    sweeper's own rules: a snapshot counts only if its status is in
    `flowdrop_runtime.settings:snapshot_cleanup.statuses`, so a cancelled
    snapshot is never reported as reclaimable.
  - New services `flowdrop.retention_info` and `flowdrop.retention_report`, and
    `hook_flowdrop_retention_info_alter()` — marked `@internal` for this
    release; its shape settles when the sweeper ships.
  - `JobStatus`, `SessionStatus`, `InterruptStatus` and the `WorkflowSnapshot`
    DTO gained `terminalStatuses()`, so each vocabulary states once which of
    its values are final. `paused`, `pending`, `running`, `idle`,
    `awaiting_input` and `interrupted` are never eligible for anything.
  - This is an operational size-and-age report, **not** a GDPR erasure
    mechanism: it makes no claim about personal data and offers no
    subject-level deletion.

### Fixed

- **The memory record indexes that were declared but never installed
  (#3592453).** `MemoryRecordStorageSchema` has declared `(scope, scope_id,
  memory_key)` and `(expires)` since 89ff01b7, and no upgraded site ever got
  them: `SqlContentEntityStorage` resolves its `storage_schema` handler from the
  *last-installed* entity type definition, and the definition saved when the
  module was installed predates the declaration, so the class was inert and the
  entity definition update manager could not see the gap either. Fresh installs
  were unaffected, which is how it survived. Every memory read and write in
  every workflow run was a full table scan. `flowdrop_memory_update_10002()`
  applies them.
- **Blocking a user account now actually stops that account's runs
  (#3592456).** `status` was declared twice on both the pipeline and the job
  entity — a boolean "Enabled" flag and, immediately after, the `list_string`
  lifecycle field. The second declaration won, so the column has always held
  `pending`/`running`/`completed`/…, but `entity_keys` still advertised
  `published => status`. Nothing published-aware ever worked, and
  `hook_user_cancel()`'s `status = 1` query matched no row on any site, so
  cancelling an account with *"Disable the account and unpublish its content"*
  silently did nothing — and had it ever matched, it would have written `FALSE`
  into the lifecycle column. The duplicate declaration and the entity key are
  gone. The cancellation method now cancels every pipeline and job of the
  account that has not reached a terminal status, in batches; finished runs and
  other accounts' runs are untouched. Each pipeline cancellation is announced
  like every other out-of-band cancellation, so a parent workflow waiting on
  one of those runs is released instead of hanging — which is why the pipeline
  half of the hook lives in `flowdrop_runtime`, the module that owns the
  cancellation contract. `flowdrop_pipeline_update_10006()` and
  `flowdrop_job_update_10002()` remove the key from the installed definitions;
  no row and no column is touched.

### Performance

- **Every cron cleanup and the hot lookup paths now run on an index
  (#3592453).** Composite indexes are added across eight entity types, each
  declared in a storage schema class next to its entity: the age-then-status
  composites the retention report and the three shipped cleanup sweeps query
  (`flowdrop_job`, `flowdrop_pipeline`, `flowdrop_session`,
  `flowdrop_session_message`, `flowdrop_interrupt`,
  `flowdrop_workflow_snapshot`); the orchestration connector's
  completed-pipeline poll page; the trigger overlap policy; the cron
  stale-session and stale-message recovery; the transcript `/messages` poll and
  its carrier-message lookups; the checkpoint and workflow-snapshot resume
  paths, neither of which had an index on any column it queried; the
  scheduled-interrupt sweeper; and the interrupt inbox badge. Measured on a
  development database, none of the 29 query shapes surveyed filesorts any
  more. On PostgreSQL the indexes are declared without a key prefix, since a
  prefixed index there is a functional index no entity query can use.
- **Indexes that could never narrow a scan are dropped.** `flowdrop_pipeline`'s
  `job_priority_strategy` and `retry_strategy` and `flowdrop_session`'s
  `execution_mode` hold one value on every row, and four single-column
  indexes are now strict leading prefixes of a new composite
  (`flowdrop_pipeline.workflow_id`, `flowdrop_session_message.session_id`,
  `flowdrop_interrupt.session_id` and `.uid`). Each cost a write per save on the
  busiest tables in the module.

## [2.6.0-alpha1] - 2026-09-10

An **alpha of a minor**: FlowDrop's workflow assistant — conversational since
1.3.0, when `flowdrop_chat` first built workflows from a chat turn — moves from
DSL prompting to native tool-calling, and gains the one step it lacked. It now
*finishes* a workflow: describes node types, builds the flow in one approved
batch, saves it, runs it and reads the result back, over a bounded number of
rounds. The same editor command layer is opened to browser-resident WebMCP
agents, so a third-party agent works through the tools FlowDrop's own assistant
already uses. The site decides whether those surfaces exist at all: WebMCP
tools, the Command Console and the AI Assistant each have a switch.
Additive API only: node type and workflow payloads gain optional keys, a stale
save is refused with `CONFLICT`, one new chat route, no `@api` removals.
**Database updates: two schema updates in `flowdrop_ui_components` and four
post-updates (`flowdrop_node_type`, `flowdrop_chat`) — run `drush updatedb`,
then clear caches.** Read the 2.5.1 to 2.6.0-alpha1 section of
[UPGRADE.md](UPGRADE.md) for what an upgraded site will notice: new node types
appear, the editor tools are on by default, and a site whose chat runs a
processing workflow keeps the text mode.

Upgraded sites keep the behaviour they had: `chat_mode` is stamped `tools`
unless the site's `processing_mode` is `workflow`, in which case it is stamped
`dsl` so the configured processing workflow keeps answering; switch to
`tools` on the settings form when that workflow is no longer needed.

### Added

- **The workflow editor exposes its commands as WebMCP editor tools, and an
  agent can finish a workflow through them.** The `flowdrop_ui_components`
  editor mounts `@flowdrop/flowdrop` 2.7.0 with its WebMCP adapter, so a
  browser-resident agent (Chrome/Edge behind the WebMCP flag) discovers
  `flowdrop_describe_type`, `flowdrop_search_types`, `flowdrop_add_node`,
  `flowdrop_connect`, `flowdrop_set_config`, `flowdrop_batch`, `flowdrop_save`,
  `flowdrop_run`, `flowdrop_run_status` and the rest of the command layer on
  any editor page. Reads run at once; a change opens the library's confirm
  dialog and nothing touches the workflow until the person at the keyboard
  clicks Apply; `save` and `run` always ask. `run` and `run_status` are backed
  by host hooks in `editor.js` over the endpoints the launcher and the
  Playground already use (`POST workflow/{id}/run`, `GET pipeline/{id}/status`,
  `GET pipeline/{id}`, `GET interrupts/{id}`, with a fallback to
  `GET pipelines/{id}/interrupts` for runs the launcher path started); a paused
  run is reported as `PENDING` with the node and message it waits on — a person
  acts on the interrupt, no tool answers it. Answers use the library's host
  envelope with `FORBIDDEN`, `NOT_FOUND`, `INVALID`, `UNAVAILABLE` derived from
  the HTTP status. No-op in a browser without the API
  ([#3592450](https://git.drupalcode.org/project/flowdrop/-/work_items/3592450)).
- **Site settings for browser agents.** `flowdrop_ui_components.settings`
  gains `webmcp_tools` (default on) and `webmcp_bridge` (default off), edited
  under *Browser agents (WebMCP)* on `/admin/flowdrop/config/ui-settings`.
  `webmcp_tools` off mounts the editor without the adapter — the site-wide
  off-switch. `webmcp_bridge` additionally attaches a vendored page widget
  (`lib/webmcp-bridge/`, `@jason.today/webmcp` 0.1.13, MIT) that relays the
  same tools to a localhost MCP server the user runs and authorises with a
  one-time token, so a desktop MCP client can drive the editor in a browser
  without the origin trial; the confirm dialog and the server's permissions
  apply unchanged. A developer facility, with no effect when the tools are
  off. Both editor page controllers declare the settings config as a cache
  dependency, so a flipped switch reaches users without a cache rebuild.
  `flowdrop_ui_components_update_10005()` stamps the two keys on upgraded
  sites; `UiConfigBuilder` publishes them as `webmcp: {tools, bridge}` in
  `data-ui-config`. Unit and functional tests cover the wire shape, the form,
  the conditional library attach and the cache tag ([#3592450](https://git.drupalcode.org/project/flowdrop/-/work_items/3592450)).
- **The node type payload carries its confirmation policy and `can`.** The
  catalog (`GET /api/flowdrop/nodes`) and the enriched workflow nodes publish
  `confirmation` — `{policy: ask|skip, source: policy|plugin, authorControls,
  dynamicControls}`, derived the way `NodeRuntimeService::requiresConfirmation()`
  derives it minus the instance author choice and dynamic escalation — and
  `can` (`{add: true}`), so an agent learns before the run pauses that HTTP
  Request ships with policy `ask`. Both are optional keys on
  `NodeMetadata::toArray()`/`fromArray()`, emitted only when set; nothing that
  pins the existing key set moves. Kernel-tested ([#3592450](https://git.drupalcode.org/project/flowdrop/-/work_items/3592450)).
- **Workflow payloads carry `revision` and `can`; a stale `PUT` is refused with
  `CONFLICT`.** Both surfaces the editor loads from — the JSON read
  (`WorkflowsController`) and the editor page (`WorkflowController`) — publish
  `revision` (the `changed` stamp) and `can` (`{save, run}`), computed in one
  place, `WorkflowAffordances::forUser()`, from the update and run routes'
  permission lists. They let the client refuse early — the agent
  tools answer `FORBIDDEN` before asking the person — and the routes stay the
  authority. `PUT /api/flowdrop/workflows/{id}` compares a supplied `revision`
  with the stored stamp before mutating and answers **409** with `error_code`
  `CONFLICT` and `details {current, sent}` on mismatch (a door-specific code
  per API-8); an absent revision keeps last-write-wins, so existing clients are
  unaffected. The payload-contract pin grows to eleven keys; four new tests
  ([#3592450](https://git.drupalcode.org/project/flowdrop/-/work_items/3592450)).
- **One post-update installs every shipped node type an upgraded site lacks.**
  `config/install` YAML is imported on module install only, so a node type a
  newer release adds never reached a site updated in place, and
  `flowdrop_node_processor` had been growing one bespoke hook per node type.
  `flowdrop_node_type_post_update_install_missing_shipped_node_types()` sweeps
  every installed module's `config/install` for `flowdrop_node_type.*` and
  creates whichever ids are not loadable, stripping `uuid`/`_core`; a site
  whose own type carries the same id keeps it, which also makes the sweep
  idempotent. Kernel-tested: two deleted shipped types return with their
  shipped labels, a second run is a no-op ([#3592450](https://git.drupalcode.org/project/flowdrop/-/work_items/3592450)).

- **The assistant's turns become tool calls.** `ChatService::startTurn()` sends the transcript and
  the editor's WebMCP tool catalogue to `flowdrop.chat_reasoner`
  (`ChatReasonerInterface`); a model tool call comes back to the browser as
  `{turnId, toolCalls, done: false}` and the results are posted to the new door
  `POST /api/flowdrop/workflows/{id}/chat/turns/{turnId}/tool-results`, which
  `continueTurn()` folds in and asks again, until the model answers in text or
  `max_tool_rounds` is reached. The catalogue is validated and capped (64
  tools / 256 kB); an unknown tool name gets a synthetic `UNKNOWN_TOOL` result
  with no round-trip. `ServerToolInterface`, tagged `flowdrop_chat.server_tool`,
  lets a service run inside `advance()` for the current user with no HTTP
  crossing; the registry ships empty
  ([#3592451](https://www.drupal.org/project/flowdrop/issues/3592451)).
- **A default agent prompt and its settings.** `SystemPromptBuilder::buildAgentPrompt()`
  writes the tool-calling system prompt — call order (`search_types`/
  `describe_type` → `batch` → `save` → `run` → `run_status`), rules the tool
  schemas cannot carry, and a compact live workflow summary. New settings
  `chat_mode` (`tools`|`dsl`, default `tools`), `max_tool_rounds` (default 8)
  and `agent_prompt_template` sit in a new "Assistant mode" group
  ([#3592451](https://www.drupal.org/project/flowdrop/issues/3592451)).
- **The node-type catalogue is indexed once a site has too many types to
  describe in full.** The per-type shape made a 215 kB prompt (~54k tokens) on
  a 102-type site. Above `node_type_index_threshold` (new setting, default 30)
  the prompt lists a compact index instead and tells the model to `describe
  <type>` before first use; `GetNodeTypes` (workflow mode) applies the same
  threshold. Re-measured: 37.6 kB (~9.4k tokens), an 83 % cut
  ([#3592451](https://www.drupal.org/project/flowdrop/issues/3592451)).
- **Site switches for the Command Console and the AI Assistant.**
  `flowdrop_ui_components` gains `console_enabled` (default off) and
  `assistant_enabled` (default on); they decide which tabs of the editor's
  console group exist, and both off removes the canvas button. The endpoint
  config declares the chat group only when `flowdrop_chat` is installed, so a
  site without the module neither shows the tab nor 404s. Needs
  `@flowdrop/flowdrop` with `features.console`/`features.assistant`.

### Changed

- **Bundled `@flowdrop/flowdrop` 2.6.0 → 2.7.0** (`flowdrop_ui_components/lib/flowdrop`,
  build regenerated from the published package). 2.7.0 brings the
  `describe_type`/`search_types` tools, `get_config` with schema, teaching
  errors, the `save`/`run`/`run_status` tools and host envelope, `can`/`revision`
  on the workflow model, the batch summary and "apply further edits" checkbox
  in the confirm dialog, the desktop bridge, and fixes for the dialog's serif
  fallback on admin themes and the multi-type `set_config` warning. See the
  library's own changelog for the inventory.

- **Bundled `@flowdrop/flowdrop` 2.7.0 → 2.8.0.** Carries the editor's
  `run`/`run_status` hooks through the library's new `host` mount option (read
  by every agent surface, not only `webmcp`), alongside the new `features`
  mount option, and ships `chatMode: 'tools'` as the default setting so the
  chat panel enters tools mode when the backend declares the tool-results
  door.
- **The Settings modal no longer offers Sync to Cloud**, which had no service
  behind it in Drupal. `flowdrop_ui_components_update_10006()` keeps both new
  switches enabled as before on upgraded sites.
- **Unknown `processing_mode` values normalise to a known one.** Sites have
  been found storing values no code knows (a dev site had `'legacy'`); the
  code only ever checked for `=== 'workflow'`.
  `ChatService::normalizeProcessingMode()` makes the mapping explicit, the
  settings form reads and writes through it, and a post-update rewrites stored
  unknown values.

### Fixed

- **A tool-heavy turn can no longer wedge a conversation on the memory cap.**
  The tool-results door accepts up to 256 kB per result and the transcript is
  saved untrimmed mid-turn, so a few `describe_type` results pushed it past
  `MemoryManager`'s 1 MiB value limit and every continuation failed with a 500
  until the turn expired. A stored tool result is now cut to 64 KiB on a
  character boundary and says so (`ChatService::MAX_STORED_RESULT_BYTES`), and
  the saved transcript is trimmed oldest-row-first to 768 KiB
  (`MAX_TRANSCRIPT_BYTES`); `heal()` drops any tool row whose call was cut.
- **`agent_prompt_template` validates its placeholder** (`{{WORKFLOW_SUMMARY}}`)
  the way `system_prompt_template` always has, the tool-results route requires a
  well-formed `turn_id`, `flowdrop_chat` declares its `flowdrop_session`
  dependency, and `config/install` ships `processing_mode`/`processing_workflow`
  defaults.
- **A failed batch is reported, not glossed over.** A rolled-back batch went
  back to the model as `ok: false`, but its admission that it could not meet
  the request travelled in a tool-call round whose text the server dropped.
  `advance()` now returns the model's interim text as `content` alongside
  `toolCalls`, and the default agent prompt adds honesty rules: a rolled-back
  batch is not done, and the reply leads with any failure
  ([#3592451](https://www.drupal.org/project/flowdrop/issues/3592451)).
- **An argument-less tool call travels as `{}`, not `[]`.** A `save` call with
  no arguments was PHP-encoded as an empty array, and the editor's validator
  refused it every round until the round bound ended the turn. Empty
  arguments now leave the server as an object
  ([#3592451](https://www.drupal.org/project/flowdrop/issues/3592451)).
- **A bare page no longer leaks `<head-placeholder>` into the body.**
  `BarePageRenderer` wrote the placeholder but never attached `html_head`, so
  the literal tag reached the browser; an unknown element ended `<head>` early
  and every stylesheet parsed into `<body>` after the library's skin
  `<style>`, so switching UI Theme changed only the grid variant. Charset,
  viewport and favicon are now attached as `html_head` items instead
  ([#3592452](https://git.drupalcode.org/project/flowdrop/-/work_items/3592452)).

### Internal

- PHPStan and cspell on drupal.org CI: values from packages `composer.json`
  does not install (`Drupal\ai`, `League\CommonMark`) are narrowed or ignored
  so the allow-failure jobs go green; project words added for the 2.5.1
  changes. JS audit fixes in the module's scripts.

## [2.5.1] - 2026-09-08

A **patch**: the tool wiring a run is given is now decided once, checked on
both execution paths and persisted, and the runtime's own bookkeeping stops
fighting itself under parallel load. No `@api` removals; one `@internal`
service deprecated (`ToolProjector`). **Database updates: one schema update
and seven post-updates — run `drush updatedb`, then clear caches.** Read the
2.5.0 to 2.5.1 section of [UPGRADE.md](UPGRADE.md) for the one behaviour
change that reaches an existing workflow.

Most of the fixes below come from one week of running agent workflows three
at a time against the same site under the FlowDrop AI bench: deadlocks on
the shared entity cache, a scheduler that lost the job it had just promoted,
a failure message the database refused, a loop round that left its body jobs
behind. Each is fixed at the source, and each has a registry rule and a test
that pins it.

**The runtime's entities are no longer persistently cached.** Jobs,
pipelines, state checkpoints, workflow snapshots, memory records, interrupts
and session messages declare `persistent_cache: FALSE`. A job is saved three
times per execution and a pipeline once per scheduling pass, and every save
refilled the entity's `cache_entity` row and deleted it again inside the
save transaction while the reads in between mostly missed; two parallel runs
doing that for neighbouring ids deadlocked on the cache table, and a
concurrent page load could write a pre-save copy back after the invalidation,
which is the mechanism behind the stale-read bugs #3592444 and #3592435. With
the flag off none of those statements run, so the deadlock class is removed
rather than retried, and `loadUnchanged()` is a real read. Sessions keep the
cache: they are read on every poll and written once per message. A cold load
of a pipeline with its jobs costs two or three batched table reads instead
of a cache read. Seven post-update hooks refresh the installed definitions
and clear the `entity` cache bin of the rows the old definitions left behind
([#3592449](https://git.drupalcode.org/project/flowdrop/-/work_items/3592449)).

**A lock race with a parallel run no longer fails a pipeline.** Every entity
save deletes and refreshes the entity's `cache_entity` row, and two runs doing
that in parallel transactions could deadlock on InnoDB; the loser got
`SQLSTATE[40001] 1213 Deadlock found` from one of the runtime's own
bookkeeping saves, `executeJob()` treated it like a node exception, and a
multi-minute run failed over a lock held for milliseconds — with the SQL
text stored as the error of a node that had never executed. Every FlowDrop
content entity save (jobs, pipelines, memory records, session messages,
interrupts, snapshots, checkpoints) now retries a deadlock or lock-wait
timeout (three attempts, short backoff; nothing else is retried), and a
bookkeeping save that storage still refuses fails the job with a message that
names the record that could not be written and says the node was not at fault.
Nothing is retried while the caller holds a transaction of its own: a deadlock
rolls the whole transaction back, so a second attempt would commit outside it
([#3592445](https://www.drupal.org/project/flowdrop/issues/3592445)).

**A failed session run keeps its jobs.** When a workflow run on a session
failed, the session service recorded the failure on the pipeline instance it
had created before orchestration, overwriting the row the engine had written
on its own reloaded copies: every job reference was wiped (and a job has no
back-reference to its pipeline, so they were orphaned), and the engine's
execution-time stamp reverted. The pipeline page of every failed StateGraph
run showed a failed run with no jobs. The failure is now recorded on the
stored pipeline, and not at all when the engine has already marked it
terminal
([#3592448](https://www.drupal.org/project/flowdrop/issues/3592448)).

**Text Output's byte cap no longer splits a multibyte character.** The
`maxLength` cap counts bytes, and when byte `maxLength` fell inside a
multibyte character the truncated text ended in a lone lead byte and was not
valid UTF-8. Stored as a session message, a utf8mb4 column refused it with
MySQL 1366 "Incorrect string value", so whether an agent run failed was a
coin toss on where byte 1000 landed in text dense with 3-byte characters.
The cap is still counted in bytes, but the cut now backs off to the last
complete character, so the output is never longer than before and at most
three bytes shorter. The snapshot page's 100-byte message preview cut the
same way and showed a replacement character where the split was; it now
cuts on a character boundary too
([#3592446](https://www.drupal.org/project/flowdrop/issues/3592446)).

**A failure whose message cannot be stored no longer leaves the run `running`
forever.** When a node failed with an exception message the database refused
(invalid UTF-8 from a byte-split multibyte character, or Drupal's own dump of
the rejected query arguments), the `markAsFailed()` save was refused on
`error_message`, the status change was lost with it, the save exception
escaped the orchestrator's catch block before the failure event, snapshot
update and logs, and `launch(wait: TRUE)` returned `running` for a run nothing
would ever advance. Failure messages are now sanitized before they are stored
(argument dump dropped, invalid UTF-8 scrubbed, capped at 8 KB on a character
boundary), every orchestrator records a failure through one fail-safe service,
`flowdrop_pipeline.failure_recorder`, that retries with a generic message and
never throws — decorate it to keep more of a failure than the row holds, such
as the full exception chain — and an inline wait that ends
with a live status marks the run failed and says so
([#3592447](https://www.drupal.org/project/flowdrop/issues/3592447)).

**Session cron recovery works again.** `CronHooks::isExecutionRunning()` queried
a non-existent `execution_id` field on the pipeline entity and threw on every
call, so stale messages were never retried or failed (one error log line per
message per cron run) and stuck sessions were never recovered. The execution id
is the pipeline id; it is now loaded by id, and a non-numeric (external)
execution id is never treated as running. Stuck-session recovery also considers
every pending or running pipeline of the session, not only interrupted ones, so
a genuinely running session is no longer reset to idle mid-run
([#3592441](https://www.drupal.org/project/flowdrop/issues/3592441), reported
by stmh; also fixed on 1.x).

**A tool that answers with one document now speaks to the model in plain
text.** The ToolInvoke node renders a result-less tool's data as JSON for the
model to read back, and a sub-workflow tool such as "URL to Markdown" answers
with its leaf node's whole output, `{markdown, success, trigger, error}`. A
model handed that JSON string literal has been observed copying it back as its
final answer, `\n` and `\/` included, so a whole converted page came out as
one escaped line. Now a result whose only substantive value is a single string
(every other value a framework port, a bool, a null, or empty) surfaces that
string as-is, and any data that does stay JSON is encoded without escaping
slashes or non-ASCII. A `result` key still wins, as before.

**A loop-free workflow no longer warns that its loop extent could not be
restored.** The StateGraph engine warned "has a loop-extent snapshot that
could not be restored; loops in this run fall back to the per-node bound" on
every run of a workflow that has no loops, because an empty snapshot and a
malformed one both restore to an empty map. The warning now fires only for a
snapshot that is present and malformed; a well-formed empty one is the ordinary
case and is silent.

**A scheduling pass no longer loses the job it has just promoted.** A
StateGraph run paused as `paused` with no `paused_reason`, one job `pending`
and the log line `paused on unknown budget with ready jobs remaining`, although
no budget was hit and no question was pending; the session layer read the
reasonless pause as a HITL hold and the parent workflow waited on it forever
([#3592444](https://git.drupalcode.org/project/flowdrop/-/work_items/3592444)).
The scheduler had promoted the job to `pending`, saved it, and then re-read the
pending set from storage — where a concurrent request (the pipeline admin page,
in the observed run) that had loaded the job while it was still idle had just
written that copy into the entity cache, after the save's own invalidation. The
pass was told the job was idle, returned nothing, and the engine stopped; the
post-run check, on a fresh load, found the job and could only pause. Now
`getReadyJobs()` builds the pending set from the one job list it read — the
jobs it promoted plus the ones already pending — and never re-reads it, on both
engines. The StateGraph engine additionally confirms an empty ready set on a
fresh load before ending a run and re-schedules if that load finds work, and
ready work that outlives the loop with no budget reason is reported as a
`failed` run with an explicit message rather than a pause with none.

**A loop round that ends now retires the body jobs still waiting on it
(SG-21).** In a StateGraph loop, a node on an arm the round did not take was
left with an idle job stamped for that round, and the next round that did take
the arm ran inside that job — under the old round's stamp. The consumer minted
after it carried the right stamp, saw its only in-loop source as a round behind,
and the staleness barrier failed the run: `port 'value' cannot be satisfied in
round 2 — its only in-loop source … can no longer produce a value for this
round` on a Reflexion agent whose tool branch was skipped on one round and taken
on the next ([#3592443](https://git.drupalcode.org/project/flowdrop/-/work_items/3592443)).
The barrier was right on the stamps it was given; the stamps were wrong. Now,
when a loop re-enters, every idle or pending job of a node in that loop's body
whose round has just ended is skipped on the spot with `skip_reason:
superseded_round` in its metadata, and a dispatch never reuses a job minted for
an older round. Visible and deliberate: a node on an untaken arm is skipped when
its round ends rather than when the run ends, and a body job still pending when
a sibling arm re-enters the loop is skipped rather than run against the next
round's values.

**Text Output's length cap loses its ceiling.** The `maxLength` parameter was
bounded by `maximum: 10000` in the plugin schema, which
`FlowDropSchemaFormBuilder` turns into both a `#max` on the config field and a
validation error. An author whose output genuinely ran longer — a scraped page
handed to an agent, for one — could raise the cap only as far as 10 000 and
then had nowhere left to go. The bound is gone. `minimum: 1` and the
`default: 1000` are unchanged, and the cap still counts the same unit it
always has, so no existing workflow emits anything different. The constraint
lived only in `getParameterSchema()` and was never stored on the node type
entity, so there is no config change, version bump or update hook.

Known and deliberately unchanged: the cap and the `length` output both count
**bytes**, not the Unicode code points `conventions.md` calls for, and a cut
landing inside a multibyte sequence leaves a broken final character. Sites run
against this cap in production today and recounting it would silently change
what they emit, so it stays; unit tests now pin the byte behaviour so it
cannot drift unnoticed, and the node docs state the unit plainly instead of
claiming a character count.

Tools become a **typed argument of workflow execution** (decision DF9,
[#3592439](https://www.drupal.org/project/flowdrop/issues/3592439)). A run's
tool set is decided ONCE at launch into a persisted plan, a caller can bind
tools to a workflow's exposed tool port, and a Run Workflow node forwards the
tools wired into it to the child it runs. **One database update.** One
`@api` addition (`ToolForwardingConsumerInterface`), one `@internal` service
deprecated (`ToolProjector`), no `@api` removals.

**One behaviour change reaches existing workflows.** A tool edge into a node
that cannot take tools, or two tools on one consumer whose names collide, was
already refused on the synchronous path; the Job-mode path never ran those
checks and ran the graph with the tools silently ignored. Both paths now refuse
at launch, before any pipeline exists. A workflow that relied on the silent
ignore stops launching and says why. Fix the wiring; nothing else changes.

### Added

- **A run's tool set is a persisted plan** (`flowdrop_runtime`, `flowdrop_pipeline`, `flowdrop_stategraph`)
    - `ToolPlanBuilder` resolves every tool edge once per pipeline (ToolBox flattening, name uniqueness, consumer check, the inputs each tool has wired) and `ToolCollectionFactory` hydrates each job's tools from the stored plan. Before, the StateGraph path re-flattened every consumer's wiring for every job, once per ReAct iteration. The plan lives in the pipeline's new `tool_plan` field (`flowdrop_pipeline_update_10004`) and is the audit truth of which tools a run had and where each came from (`bound_by`: `edges`, `parent`, `api`, `config`, `none`).
- **`WorkflowExecutionService::execute()` takes tools** (`flowdrop_workflow_executor`)
    - A PHP caller binds tool references to a port the workflow exposes with `x-data-type: tool` (`ToolPlanBinding`). A reference may name a node of another workflow, which then runs inside the called workflow's own pipeline under its qualified id. Guarded by the new **`bind tools to workflow execution`** permission (restricted) **and by view access to every workflow a reference points into**; a refused call creates no run. The launcher accepts the same binding through `LaunchOptions`.
    - **Authority is decided once, and a parent's claim is verified, not trusted.** One `ToolBindingAuthorizer` answers for both doors. A parent run forwarding its wired tools needs no permission, but "I am a parent" is checked against the parent run it names: the caller's parent context must name that run, the run must belong to the named workflow, and every forwarded tool must be one the parent's own plan granted the forwarding node. A parent forwards exactly what its plan gave it.
    - **The binding travels sealed.** It rides on the trigger message (and the queue item) as a record sealed with the site's private key and hash salt (`flowdrop.payload_sealer`); the session path lifts only a record whose seal verifies. A `tool_binding` planted in message metadata by anything else is ignored with a warning, so the permission check cannot be bypassed by writing the storage the executor writes.
- **The Run Workflow node forwards its wired tools into the child** (`flowdrop_workflow_executor`)
    - A child workflow that exposes a tool port becomes placeable on a parent canvas with a `tool` input; the tools wired into it on the parent reach the child as its binding, with parent provenance. A tool input wired from another parent node is snapshotted when the Run Workflow node runs and pinned for the child: withheld from the model, always winning. A gated forwarded tool pauses the child run, not the parent's pipeline. Wiring tools into a Run Workflow node whose child exposes no tool port is refused at launch.
- `ToolForwardingConsumerInterface` (`@api`): the marker a tool consumer implements when it hands its tools to a run it starts instead of invoking them itself.

### Changed

- **A tool consumer waits for the nodes feeding its tools' inputs.** A tool is ready once every node feeding one of its wired inputs has completed, and a consumer runs only when all its tools are ready. Before, an LLM node with no authored dependency on that feeder could start first and its tool call found no value for an input the model is not allowed to fill. Both schedulers add the dependency; a feeder inside a loop body driven by the consumer is exempt and keeps the call-time lookup.
- An exposed tool port that nobody bound runs with an empty tool set and records `bound_by: none`, so a component stays runnable from the editor and by direct callers.
- **A workflow exposes at most one tool port.** A caller binds to a port by name and a Run Workflow node publishes one reserved `tool` input for the child, so a second tool-typed exposure could only have been dropped silently. It is now refused at launch with the port names in the message; route several tool sets through a ToolBox.
- **A stamped tool plan that cannot be read fails the run** instead of being silently rebuilt or skipped. The plan is written by this module for that very run, so an unreadable one is a bug or a downgrade, and a run scheduled without the dependencies it carried would be a run in an order the author never saw. A pipeline that was never stamped (created before this release) still gets its plan built on first use.
- `StateGraphOrchestrator` and `SynchronousOrchestrator` (both `@internal`) take a `ToolCollectionFactoryInterface` where they took a `ToolProjectorInterface`, in the same constructor position; `StateGraphOrchestrator` gains a trailing `ToolPlanBuilderInterface`. Sites that re-wire or decorate these services must update their arguments.
- The orchestrators' per-process caches of run graphs and plans are bounded and keyed by the workflow's changed time, so a queue worker that runs many pipelines no longer grows without limit and an edited workflow is picked up by the next run.

### Deprecated

- `ToolProjector` (`flowdrop_runtime`, `@internal`) is now a thin adapter over `ToolPlanBuilder` + `ToolCollectionFactory`, triggers an `E_USER_DEPRECATED` on construction, and is removed in 3.0.0.

### Fixed

- `ToolConsumerValidator` looked node types up by executor plugin id, so on a real graph it never fired and a tool edge into a node that cannot take tools ran with the tools ignored (see the behaviour change above).
- A sub-workflow started from a parent that itself ran without a session (launcher, cron) was recorded with no `parent_pipeline_id`; the lineage now carries over to the fresh session.
- **An exposed but unconnected input of a sub-workflow no longer shadows the inner node's configured value** (`flowdrop_workflow_executor`, `flowdrop_runtime`, [#3592438](https://www.drupal.org/project/flowdrop/issues/3592438)). The Run Workflow node forwarded a value for every declared input of its sub-workflow, fed or not, so a manufactured `NULL` default landed in the child's runtime slot and outranked the inner node's own config — a Reason node's authored system prompt was coalesced to `''` this way. `ParameterBag` now carries per-parameter provenance (`ParameterProvenanceInterface`: runtime, config, default) and the node forwards a declared input only when it was actually supplied; a defaulted one is never forwarded, whatever its value, so an explicit `NULL` delivered on a wire or authored in config still crosses (CFG-7). The resolver logs a notice when an empty runtime value shadows a non-empty configured one. Registry rows CFG-19 and MAN-22; CFG-14 amended.

## [2.5.0] - 2026-08-30

A **minor**: one new node, one guard fixed on a node that already shipped, and
one HITL-adjacent session bug. No `@api` additions and no `@api` removals.
**One database update and a config re-export if you export config.**

`text_replace` (**Find and Replace**) is the operation the module did not have.
It could MATCH text — `regex_extractor`, `text_processor`, `split_text` — and it
could not REWRITE it; the only substitution an author had was a Twig
`replace({'a': 'b'})` inside a `data_mapper`, literal pairs and nothing else.
The new node takes a `text`, a `search`, a `replace`, and a `mode` of `literal`
or `regex`. Read the Find-and-Replace section of [UPGRADE.md](UPGRADE.md) before
wiring it: a rewriter cannot report failure by handing the text back, so this
node refuses in four places where the alternative is a wrong answer that reads
like a right one.

**One behaviour change reaches an existing workflow, and only on a specific
kind of host.** The ReDoS backtrack guard `regex_extractor` has carried since
it was written took the lower of the host's `pcre.backtrack_limit` and its own
— and a host value of `0` or a negative number is not a bound at all, since
PCRE reads a negative limit as unlimited. On such a host the guard was absent,
not loose. It now falls back to the module's own ceiling. On every other host,
including the PHP default, nothing changes.

### Added

- **`text_replace` — find and replace, which the module could not do** (`flowdrop_node_processor`)
    - The module could MATCH text and could not REWRITE it. `regex_extractor` runs `preg_match`/`preg_match_all` and hands back capture groups; `text_processor` applies five fixed transforms (case, trim, strip tags); `split_text` and `data_extractor` cut a value up. None of them substitutes. The only substitution an author had was a Twig expression inside a `data_mapper` — `{{ text|replace({'a': 'b'}) }}` — which covers literal pairs and nothing else, because neither Drupal's Twig nor Symfony's ExpressionLanguage exposes a regex replace. A global regex rewrite therefore meant matching with `regex_extractor` and reassembling the string by hand, which does not survive more than one match. The new node is that missing operation: a `text` value, a `search`, a `replace`, and a `mode` of `literal` or `regex`.
    - **A rewriter cannot report failure by handing the text back, and that is what shapes the node.** For a matcher, "no matches" is a legitimate answer, so `regex_extractor` reports a broken pattern as an extra `error` key beside an empty match list and survives. For a rewriter, text-out-equals-text-in is *also* exactly what a correct pattern with no matches produces — so the same reporting style would make a broken pattern indistinguishable from a working one, and a workflow would carry it forever. Three consequences, all closed: an **uncompilable pattern refuses** (`InvalidNodeConfigurationException`, reaching an author through the reserved `error` output port under ERR-7) rather than passing the text through; a pattern that compiled and then failed at run time refuses too (`NodeProcessingException`), and neither is retryable, because the same input reproduces it — note that PCRE2 runs with the JIT enabled, so a catastrophically backtracking pattern over a large subject exhausts the **JIT stack** rather than `pcre.backtrack_limit`, and `PREG_INTERNAL_ERROR` is therefore the only code reported as a bad pattern (anything else is a run-time failure, never a claim about a pattern that compiles perfectly); and the node emits the **`replaced_any` / `replaced` pair** so a successful run can still say whether anything changed.
    - **An empty `search` replaces nothing, in BOTH modes** — checked before the mode is even read. This is the rule worth reading before wiring the node, because the two modes fail differently and one fails loudly: `str_replace('', …)` already returns the subject untouched, but the regex `//` is a *valid* pattern matching the zero-width position between every character, so an unwired or blank `search` in `regex` mode would otherwise splice the replacement through the whole document.
    - **One spelling of case-insensitivity, and it reaches as far as each mode can carry it.** `case_sensitive` governs both modes and `i` is therefore refused in the `flags` field — two ways to say the same thing is two ways to disagree, with no way for an author to read which won. What the modes then deliver differs, and the field descriptions say so. **Literal mode folds case per codepoint** (`mb_stripos()`), so `café` matches `CAFÉ`; the obvious `str_ireplace()` folds per byte, would answer 0 replacements, and that reads as a genuine no-match — the same silent-wrong-answer this node refuses to ship for a bad pattern. The codepoint scan is built from `mb_*` calls and **therefore requires valid UTF-8**: `mb_substr()` renders an invalid byte as `?` rather than passing it through, so such a subject would come back altered even on a run that matched nothing. A case-insensitive literal match refuses that input instead, and points at the case-SENSITIVE arm, which is byte-based end to end and carries any input through untouched. **Regex mode folds case the way PCRE does**, which is per byte until the author adds `u`, and that stays the author's call: forcing `u` would silently change what working patterns mean (`.` and `\w` begin counting characters rather than bytes) and would make a subject that is not valid UTF-8 fail outright rather than simply not match — two invisible limitations traded for one visible one.
    - `flags` is otherwise a closed allowlist (`m`, `s`, `x`, `u`) rather than a passthrough, so a typo presents as a rejected flag instead of as a broken pattern. `first_only` bounds both modes; in literal mode it is a single splice at the found offset, because `str_replace()` has no limit parameter — and the splice is what preserves the original casing of everything around a case-insensitive match. The two arms deliberately do not share a ruler: the case-sensitive arm is byte-based throughout (`strpos`/`strlen`/`substr_replace`) and the case-insensitive arm is codepoint-based throughout (`mb_stripos`/`mb_strlen`/`mb_substr`), because feeding a codepoint offset to a byte-based splice corrupts output whenever a multibyte character precedes the match. Backreferences (`$1`, `${1}`) expand in `regex` mode and are literal characters in `literal` mode, which is the reason to keep the literal mode at all. The ReDoS guard is `regex_extractor`'s, reused and restored in a `finally`. **An unrecognised `mode` refuses rather than falling back to `literal`**: the port is connectable, so the value can arrive from a model or from data, and the two modes do not do a similar thing slightly differently — they disagree about what `search` MEANS, so a `regexp` typo would turn `.` from "any character" into a full stop and still report a successful rewrite. Case and surrounding whitespace are forgiven (`Regex`, ` regex `), because they carry no second meaning.
    - **A non-scalar on the `text` *or* `replace` port is serialized with `JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES`.** The `replace` port needs this as much as the subject does: `ParameterBag::getString()` answers a non-scalar with its default, the empty string, so a mis-wired replacement would silently turn the node into a DELETE — every match removed, a non-zero count, and nothing anywhere saying the replacement never arrived. (`search` keeps `getString()` deliberately: its non-scalar answer is the empty string, which lands on the replaces-nothing rule, and finding nothing is the one safe way for this node to be wrong.) `json_encode()`'s defaults would render `['name' => 'café', 'path' => 'a/b']` as `{"name":"caf\u00e9","path":"a\/b"}`, so a search for `café` or `a/b` — the two things an author would actually type — would find nothing. This is the one place the node departs from `message_from_text`'s otherwise identical coercion, and the reason it can: that node's output is read as prose by a model, never matched against an author's literal.
    - `replaced_any` / `replaced` is the **third** shipped instance of the `<verb>_any` / `<verb>` shape after `executed_any` (RT-TOOL-10) and `appended_any` (MEM-14), and it copies the shape as documented rather than respelling it. The count is the number of substitutions performed, read from PHP's own out-parameter — never a length comparison, which would read a same-length rewrite (`a`→`b`) as a no-op.
    - The node type ships as `config/install` YAML, which Drupal imports on module install only, so `flowdrop_node_processor_post_update_install_text_replace_node_type()` creates the entity on an existing site — without it an upgraded site has the plugin and no node type to drive it, the editor catalog never offers the node, and a workflow anchored to the id fails R9.

### Fixed

- **The ReDoS backtrack guard switched itself off on a host that had removed its own limit** (`flowdrop_node_processor`)
    - `regex_extractor` bounded a pattern with `min((int) ini_get('pcre.backtrack_limit'), 100000)` — the lower of the host's limit and its own, so that a host which had already tightened the bound keeps its choice. But a host value of `0` or a negative number is not a bound at all: **PCRE reads a negative `pcre.backtrack_limit` as UNLIMITED**, and `min(-1, 100000)` hands back `-1`. On such a site the guard was not merely loose, it was absent, and a catastrophically backtracking pattern could hold the request open indefinitely. A value that is not a bound is no longer treated as one; the class ceiling applies instead.
    - The restore path is fixed in the same place. The host's limit was read with `(int)` and written back with `(string)`, so any value the integer cast does not reproduce — a shorthand, a blank directive — came back **altered**, leaving every later `preg_*` call in the request running under a limit the node invented. The raw string is now kept and restored verbatim.
    - `text_replace` reuses this guard and shipped with the same two holes; both are closed there too, before that node's first release. Pinned by `RegexExtractorTest` (2) and `TextReplaceTest` (3).

- **A finished session kept reporting "Running" until something else wrote to it** (`flowdrop_playground`, `flowdrop_session`) — [#3592435](https://www.drupal.org/i/3592435)
    - The row said `completed`, every message said `completed`, and the API kept answering `{"status":"running"}` — for as long as the cache entry lived, which on an idle session is until the next write to it, i.e. never. Reported from a playground session left open across a two-minute run.
    - It is a lost race with the module's own polling. A turn saves the session after **every** message, and each save invalidates the session's persistent entity-cache entry from *inside* the transaction the turn opened. A poll landing in that window reads the pre-commit snapshot — `running` — and writes it into the cache *after* the invalidation has already run. The entry is then stale and unowned: only the next write clears it, and after the last message of a run there is no next write. Nothing about this is specific to the status field; the poll simply re-published a whole snapshot of the session as it was mid-run.
    - Closed from both sides, because either side alone leaves a hole. **Write side:** every `flowdrop_session` / `flowdrop_session_message` update or delete made inside a transaction now schedules a second cache invalidation for after the **root** transaction commits (`EntityCacheHooks`, via the transaction manager's post-transaction callback), so whatever a losing poll cached during the window is dropped once the truth is committed. A rolled-back transaction schedules nothing to run — it changed no row, so the cached values were right all along. **Read side:** the playground's session and message loaders drop the entry and load, rather than trusting it, so a poll cannot serve a stale snapshot even if one was written by something outside this module's write path.
    - ⚠ **`loadUnchanged()` is not the fix here, despite reading like it.** `ContentEntityStorageBase` overrides it specifically to re-read the *persistent* cache — the override's own comment explains it as an optimisation over the parent's reload — so it steps past the static cache and lands squarely on the poisoned entry. A `resetCache([$id])` before the load is what actually reaches the row, and it repopulates the cache with the committed values, repairing the entry for every other reader instead of merely stepping around it.
    - Pinned by `SessionPostCommitCacheRepairTest` (2) and `PlaygroundStaleSessionCacheTest` (2). Three of the four reproduce the stale read on the old code and pass on the new; the fourth is the rollback guard, which asserts the repair does *not* fire when nothing committed.

## [2.4.2] - 2026-08-27

A **single-bug patch**. One HITL defect, found from a user report of a session
that could not be answered, plus the API inconsistency that sat underneath it.
No new features, no `@api` additions, no `@api` removals. **No database update
and no config re-export.**

Read the one behaviour change before deploying if you consume the pipeline API:
`pendingInterrupt.type` was publishing two different vocabularies depending on
which code path wrote it, and now publishes one.

### Fixed

- **Every interrupt after the first in a session rendered as an empty "Action Required" bubble** (`flowdrop_session`, `flowdrop_interrupt`) — [#3592434](https://www.drupal.org/i/3592434)
    - The HITL node processors (`ConfirmationNode`, `ChoiceNode`, `TextInputNode`, `FormInputNode`) all raise a single `schema_form` interrupt and encode the UI shape inside the schema — `presentation: confirmation`, `enum`, `type: object`. The frontend dispatcher still discriminates on the older type strings, and renders **no control at all** for a type it does not know; its fallback label is literally "Action Required". So the translation from entity type to presentation type is the whole difference between a working HITL bubble and a dead one.
    - `SessionExecutionService` did that translation on the fresh-run path. `SessionInterruptResolvedSubscriber::handleInterruptedResume()` — the path every interrupt *after* a resume takes — wrote the raw `schema_form` straight into the message metadata, and the shim it needed was `private` to the other class. A workflow with one interrupt looked fine; a workflow with two produced an unresolvable session sitting at `awaiting_input` with nothing to click.
    - The two paths had also drifted apart in what they extracted. The resume copy read confirmation labels only from the legacy `options[{value,label}]` form, so a node's `confirmLabel: Approve` / `declineLabel: Decline` were dropped and fell back to "Yes"/"No"; it derived no choice options from `enum`/`enumLabels` at all, and did not honour `format: multiline`.
    - The whole derivation — type translation, confirmation labels, choice options, text constraints — now lives in one `InterruptPresentationMetadata` service that both paths call, so they cannot drift again. It is owned by `flowdrop_session` because the module dependency runs `flowdrop_interrupt` → `flowdrop_session`; the reverse would be circular.
    - ⚠ **A pipeline's `pending_interrupt_type` changes value on the fresh-run path.** It was being stamped with the *presentation* type there (`text`, `confirmation`) because the variable was reassigned in place before the stamp, while the resume path stamped the entity type — the same field disagreeing with itself depending on which path wrote it. `PipelineApiController` publishes it as `pendingInterrupt.type`, so this was public API. Both paths now stamp the authoritative entity type (`schema_form`); a client keying off `"text"` there must key off the schema instead. The message metadata the UI reads is unchanged in vocabulary.
    - Pinned by `InterruptPresentationMetadataTest` (11).

## [2.4.1] - 2026-08-27

A **rule-conformance patch**. Almost all of it comes from one sweep: the
specification registry's rules were read against the code that claims to
implement them, and every place the two disagreed was closed. Nothing here is a
new feature — each entry is a promise the module already made and did not keep —
but several of them change what a working workflow does, because a rule the code
was breaking is a rule someone's graph may have been leaning on. **Read the
[upgrade notes](UPGRADE.md#24x-to-241) before deploying.**

### Fixed

- **A renamed node was renamed for the canvas only: the model, and the pipeline, still read the node type's name** (`flowdrop_runtime`, `flowdrop_pipeline`) — [#3592433](https://www.drupal.org/i/3592433)
    - A node carries two names. `data.label` is the node *type*'s, stamped once when the node is placed and never moved after; the author's rename lives in the reserved `instanceTitle` config key, with `instanceDescription` beside it, and it is what the editor shows on the canvas. Everything server-side read the label. So an author who renamed a tool node **Customer Lookup** and described it "Look up a customer by email" saw exactly that on the canvas, while the model was handed `http_request` and "HTTP Request — HTTP request operations", and the pipeline table labelled the job "HTTP Request" too.
    - This is not cosmetic on the tool plane: a tool's name and description are the model's whole basis for choosing between the tools an author wired. Two HTTP Request nodes — one hitting a CRM, one a search index — projected as the same slug with the same text, and the author's disambiguation was the field being discarded. Naming a tool for the job it does in *this* workflow is the ordinary way to make an agent pick correctly, and it had no effect on the wire.
    - `ToolProjector` now takes the model-facing name, the description and the `displayTitle` from the instance: `instanceTitle` → node label → node id for the title, and `instanceDescription` **replacing** the `<title> — <processor description>` composite when the author wrote one, since the field is authored as an override and the editor renders it as one. A whitespace-only value is not an override. `ScopedToolInvoker`'s tool-call job labels follow, and `JobGenerationService` labels every generated job the same way — so the pipeline table, kanban and loop-iteration clones (`Customer Lookup #2`) all report the node the author named.
    - **`WorkflowCompiler`'s tool-name collision check moves with it**, and had to: reading the label there while the projector reads the title would let a genuine collision through to the provider as two tools sharing a name, and would keep rejecting two instances of one node type *after* the author renamed them apart. Both directions are now pinned.
    - Shared resolvers `DependencyNode::getDisplayTitle()` / `::getInstanceDescription()` keep the call sites reading one source. The CMP-9 and DATA-10 registry rows now state which name is checked.
- **A thrown API refusal reached the client as an unparseable body, so its message and its reason were both lost** (`flowdrop`) — [#3592406](https://www.drupal.org/i/3592406), [#3592420](https://www.drupal.org/i/3592420)
    - Most 400s on `/api/flowdrop/*` are thrown, not returned: `decodeJsonRequest()` and `scalarQueryParameter()` raise five from the shared trait that every door inherits, and `WorkflowsController` throws seventeen of its own. `FlowDropApiExceptionSubscriber` converted 403 and 404 only, so a thrown 400 fell through to core's remaining handlers — probed through the real HTTP kernel it came back `text/plain`, and a themed site renders HTML. Either way unparseable by fdnpm, which means the door's own message was unreachable.
    - The subscriber gained a 400 arm. A refusal that wants to name its reason implements `RefusalCodeInterface` and the code travels on the exception; `ApiBadRequestException` is the 400 that carries one. Only the subscriber sees every refusal — a router 404, a failed parameter conversion and a `_permission` denial are all thrown before any controller runs — and the shared trait throws, so converting per door would have been ten copies of one catch block.
    - `ApiErrorCode` gives the reasons that mean the same thing at every door one definition (`NOT_FOUND`, `ACCESS_DENIED`, `INVALID_REQUEST_BODY`, `INVALID_QUERY_PARAMETER`, `VALIDATION_FAILED`, `INTERNAL_ERROR`); a reason specific to one door stays on that door. `error_code` is emitted only where a refusal actually names a reason — **a 400 that names none carries no code rather than a fabricated one**, since 400 covers an empty body, an oversized body, undecodable JSON and a bad query parameter, and a default would be wrong four times in five.
    - Additive for consumers: nothing that parsed these responses loses a key. `WorkflowsController` is the migrated exemplar; nine doors still emit uncoded refusals, and each carries an exact key-set pin so migrating one is a code change and a pin flip together. `RefusalCodeInterface` / `ApiBadRequestException` / `ApiErrorCode` are **`@internal` for now** — the shape is still being tested against the doors that follow, and a patch release is not where this module freezes a public contract.
- **A non-scalar list query parameter answered 500** (`flowdrop_workflow`) — API-7
    - `GET /api/flowdrop/workflows?search[]=a` returned `500 Failed to fetch workflows`. Symfony's `InputBag::get()` refuses a non-scalar value by throwing HttpFoundation's `BadRequestException` — a plain `\Exception`, not an `HttpExceptionInterface` — so it fell past the method's typed arm into the generic backstop, reporting a malformed parameter the door could perfectly well name as a server failure. `scalarQueryParameter()` now reads through the non-throwing `query->all()` and raises `BadRequestHttpException` naming the parameter; `search`, `limit` and `offset` all shared the defect.
- **An unmatched gateway outcome stalled the run in silence; it now fails loudly** (`flowdrop_node_processor`) — BR-4
    - A gateway whose configured branches answer no outcome — `Yes`/`yes` against `No`/`no`, where neither value denotes a boolean — fell back to the literal `"true"`/`"false"`. That literal names no configured port, so every outgoing edge was gated off and the run stalled downstream with nothing said: the exact failure that emitting configured names was meant to end. `GatewayBranches::nameForOutcome()` now scopes the fallback to its one legitimate case (a node with **no** configured branches, whose declared default ports are what the literal names) and returns NULL otherwise, and the gateway throws `InvalidNodeConfigurationException` naming the outcome and the configured branches.
- **An output marked unexposed was delivered anyway when the processor declared no schema** (`flowdrop_runtime`) — EXPO-11
    - `filterUnexposedOutputs()` early-returned on an output schema with no properties, so an output the node type marks `exposed: FALSE` — or one the instance hides through its `ports` override — reached the unified `output` port, job records and tool results regardless. A processor with a dynamic or absent schema is not a licence to leak. The candidate port ids are now the union of what the schema declares and what the instance configures.
- **`conversation_buffer` emitted a message shape its own port typing promised it would not** (`flowdrop_memory`) — MEM-5
    - The `messages` output declares `x-data-type: 'messages'`, but emitted the stored row verbatim, with `tool_calls` and `tool_call_id` nested under `metadata`. `MessagesShape` declares both at the top level and `ReasonMessage::fromArray()` reads nowhere else, so a graph wiring the buffer straight into `reason` — which is what the lane typing invites — handed the model assistant turns declaring no calls and tool results answering no id. `ToolPairing::heal()` then had nothing to pair, so the loop either re-called the tool or stalled, with no warning anywhere: a row with neither key is well-formed to everything downstream. The port's own description had said so out loud six lines above the `x-data-type` promising the opposite.
- **Two concurrent starters could run one pipeline twice** (`flowdrop_runtime`) — ORC-14
    - `queuePipelineExecution()` enqueued unconditionally and `startPipeline()` read, wrote and enqueued without holding anything in between, so two starters both passed `isReadyToStart()`, both marked the run started and both enqueued it; two workers then both passed `isRunning()` and executed the same jobs, firing a side-effecting node twice. `AsynchronousOrchestrator` now claims a per-run lock (`flowdrop_pipeline_execution_<id>`, the same `@lock` backend the interrupt resolver uses) across the whole start handover and the whole of `executePipeline()`.
- **Compilation re-enriches at every entry point, not only the array one** (`flowdrop_runtime`) — CMP-2
    - Re-enrichment hung off `compile()`'s array arm, so handing the compiler a pre-built `WorkflowDTO` used it as-is and a stale `executor_plugin` reached the compiled mapping. That made freshness a caller contract every DTO-building service had to remember, and one that forgot compiled attacker-controllable stored metadata with nothing to say so. The DTO arm now re-derives through `getRawData()`; enrichment is idempotent, so the three callers that already enrich lose nothing.
- **A case-insensitive comparison rewrote the author's regex** (`flowdrop_node_processor`) — LANG-28
    - IfElse lowercased both operands before the operator switch, so under the default `caseSensitive: FALSE` an author's `/^[A-Z]+$/` became `/^[a-z]+$/` and matched the very input it was written to reject. LANG-28 is explicit that the pattern itself is never rewritten: the regex operator is now evaluated before the lowercasing block, with case-insensitivity expressed as the engine's own inline `(?i)` flag instead. A follow-up corrected the witness committed with the fix, which asserted a rejection that cannot hold once the `i` modifier is applied (OPEN-19 decided the modifier; the implementation stands).
- **DataMapper let an engine `\Error` escape the failure policy** (`flowdrop_node_processor`) — LANG-21/29
    - The mapper caught only `\RuntimeException` where DataShaper and DataExtractor catch `\Throwable`, so an `\InvalidArgumentException` escaped without the failing port name and a `\TypeError` escaped the policy altogether — the orchestrators catch `\Exception`, so an `\Error` was never turned into a node failure or routed to an error edge. Now catches `\Throwable` and re-wraps naming the port.
- **A port name with a trailing newline was accepted, then used as a key** (`flowdrop`) — DYN-3
    - The identifier pattern anchored with `$`, which in PCRE also matches just before a final newline, so `"port\n"` passed and the value was collected under that key. Anchored with `\z`. Five sibling validators carried the same `$` in places where the accepted value becomes a key, an id or a query field — exposure names (R4.a) and `BundleImporter`'s `flow.id`, which becomes a **config entity ID**, among them — and are anchored too. Three further sites where the subject cannot hold a trailing newline today were anchored defensively, so "unreachable" stops being the thing keeping them correct.
- **The config-shape guard skipped any node that records no node type** (`flowdrop_workflow`) — R6.a
    - `checkConfig()` read the node-type anchor first and `continue`d when it was empty, so a note-style node with `config: 7` validated clean. R6.a is a requirement on config's *shape*, not its contents, and applies to a node with no type; only R6.b–R6.j need a resolvable one. The shape guard now runs first.
- **An empty object default was dropped while an empty array survived** (`flowdrop_workflow`) — MAN-7
    - `sanitiseDefault()` rejected `{}` with a warning while the parallel array branch retained `[]`, though MAN-7 keeps a one-level collection "an empty collection included". Retained now — as `[]`, not a `stdClass`, because the schema snapshot it feeds is stored on a config entity and exported to YAML, which carries arrays and scalars only.
- **A rejected bundle `flow.id` refused with an empty `details` list** (`flowdrop_workflow`) — STORE-9
    - The gate answered `INVALID` carrying the *passing* structural result, so the caller got a 422 `Workflow validation failed` with nothing in `details` and no hint that the id was the reason. It now builds a dedicated result with one error, code `BUNDLE_FLOW_ID_INVALID` at locator `flow.id`, which is what the controller's `details[{code,message,locator}]` mapper publishes.
- **A missing creation stamp published the request time as if it were real** (`flowdrop_pipeline`) — PIPE-9
    - `formatPipelineData()` substituted `date('c')` for a missing `created`, so the full pipeline document could publish a fabricated creation time indistinguishable from a true one — and disagreed with the lightweight `/status` document, which already returned NULL. Both publish the stamp or NULL. The branch is unreachable in normal use.
- **The STORE-10 guard counted expressions, not services** (`flowdrop`) — [#3592424](https://www.drupal.org/i/3592424)
    - CMP-2 made the compiler call the normalizing factory from both arms of one branch — one service, one decision, two expressions — which turned a guard asserting a total of four red for a change the rule permits. That is the failure mode that teaches people to edit the number and move on. STORE-10 constrains *which* paths may normalize, never how many expressions a sanctioned service spends doing it, so `CALL_SITES` became file ⇒ call count: a new call inside an already-sanctioned file is as much a STORE-10 question as one in a new file, which a bare service list would have waved through.

### Changed

- **Development tooling only:** the upgrade-status report is enabled in CI, and the dev dependency on `flowdrop_tool_provider` moves to `1.0.0-alpha1`. Neither affects a site running the module.

## [2.4.0] - 2026-08-23

### Added

- **Port shapes: a port can say it carries an `Order`, not just an object** (`flowdrop_node_type`)
    - A **port shape** is a named JSON Schema with editor and compatibility metadata, and its id IS the lane id — so declaring a shape called `order` is what makes `x-data-type: 'order'` a legal thing for a plugin or a site to write. A shape joins the served lane vocabulary, which means the editor styles it, lists it, badges its name on every port that wears it, and gates which edges an author may draw. **Nothing validates a value against the schema**: a shape names a payload, and enforcement is a property of a run rather than of a type, which is a separate change that has not been made.
    - **Two declaration sites, and the difference is whose the shape is.** A **plugin** (`#[PortShape]`, discovered from any module's `Plugin/PortShape`) is for a shape that belongs to code: it ships and updates with the ports that wear it, needs no config installed to exist, and can **compute** what it declares — which is what derivers exploit. A deriver mints one shape per thing its module already knows about: per commerce order type read from those config entities, per content entity type with its schema built from live field definitions, per remote contract pulled from an API schema. None of that could be typed into a form, because nobody visits a form when the source changes. A **`flowdrop_port_shape` config entity** is for a shape that belongs to the site: a site builder adds `Order` in the UI with no PHP, it exports with the rest of the site's config, and it is reviewable in a diff. Where both declare one lane id the **site wins**, whole-entry — a partial shape is a deliberate redefinition, the same choice the stored port-config overlay already makes for a lane entry.
    - **A derived shape's lane id is `base:derivative`**, because that is how plugin derivatives are named — so a deriver cannot mint the bare word `order`, and a shape that wants one declares its own class. For a machine-minted shape the compound id is the better answer anyway: it cannot collide, and since the editor badges the label rather than the id, an author never reads it.
    - **Compatibility is nominal, and mostly derived.** `order` accepts `order` because both spell `order`, never because two schemas were compared — structural typing would make edge legality depend on schema evolution, so two unrelated shapes that coincide today would silently interconnect and then silently disconnect when one gained a field. Every shape self-matches and derives a **one-way** widening into `json` and `mixed`, so a consumer already typed `json` keeps accepting a shaped value without being rewired; the reverse is refused, because a bare object carries no guarantee of the shape and accepting it is the silent mistyping shapes exist to catch. Anything beyond that is a hand-written rule that **must state its reason** — the admin form refuses a widening with none, since the served payload's from/to pair has nowhere to carry one.
    - **Four lane ids are reserved**: `trigger`, `tool`, `mixed` and `any`. Every generated compatibility rule in the payload is built from those, so a shape redefining one would change which edges are legal across every canvas — in the direction that unwires rather than the direction that adds. The form refuses them and the registry **ignores** one that arrives anyway, because config import and `drush cset` reach around the form and one bad shape must not take the lane vocabulary down with it.
    - Ships with the two shapes the module's own prose used to carry. **`error`** is a new lane, worn by the reserved error output every executable node gets: the port already declared `type: object`, shipped hidden and sorted last, and its four fields `{message, code, node_id, retryable}` lived in an English sentence inside a description string, where nothing could validate against them, autocomplete from them, or notice the producer drifting. It now declares `x-data-type: 'error'` **alongside** `type: 'object'` — the JSON Schema type still says what the value is and is what the launch boundary reads, so the boundary is untouched — and the derived widening means the port still wires into the `json` and `mixed` inputs it always could. **`messages`** is an existing lane that gains a schema; `conversation_normalize`, `message_from_text` and `ReasonMessage::fromArray()` now cite it instead of each restating the row shape.
    - New admin UI at **Configuration → FlowDrop → Port Shapes**, behind its own `administer flowdrop_port_shape` permission — deliberately separate from node type administration, because a shape decides which ports an author may wire together and that is edge-legality administration rather than styling. Spec rules SCH-41..SCH-45; SCH-10/10.a/36 and DYN-2 amended, MEM-5/MEM-16 now cite the shape.

### Fixed

- **Every node hue kept its light-mode value on the dark canvas** (`flowdrop_ui_components`)
    - `design-tokens.css` loads at theme weight (200) and the vendored bundle's stylesheet at component weight (0), and both declare `:root` and `[data-theme="dark"]` at specificity (0,1,0) — so the theme file's `:root` block was the last word on every `--fd-node-*` property and silently defeated the bundle's own dark ramp. Handles and port badges therefore wore `#10b981`-class light values against a `#1a1a1e` ground. The theme file now carries the lifted dark values itself, in a `[data-theme="dark"]` block beside the edge tokens. Add a node hue to the light block and it must be added here too; the block says so.
- **A site could paint a lane no port could ever wear** (`flowdrop_node_type`)
    - `PortDataType`'s own docblock says the enum is "the SHIPPED set, not a ceiling", and the stored `port_config` overlay has let a site add its own lane — colour it, categorise it, write compatibility rules for it — since 2.3.0, when the stored overlay stopped being served wholesale as a snapshot. No port could declare one: the resolver's `x-data-type` gate asked `PortDataType::tryFrom()`, so any value that was not a shipped lane was **silently dropped** and the JSON Schema type mapped as usual. The only symptom was a handle the wrong colour. The gate now asks the served payload — shipped enum ∪ declared shapes ∪ the site's overlay — which is the single source of truth for what is declarable, and the payload build moved out of `NodesController` into a `PortConfiguration` service so that the editor and the resolver cannot read different lists. A lane the payload does **not** declare is still refused, for the original reason: it would be compatible with nothing in the editor, not even with another port of its own lane.
    - The `PropertySchema` PHPStan alias typed `x-data-type` as `value-of<PortDataType>`, so contrib could not declare a lane at level 9 without a baseline entry it was told never to add. It is a string now; the vocabulary is enforced at run time against the payload, which is the only place that knows the answer.
- **`flowdrop_node_type.port_config` had no config schema at all** (`flowdrop_node_type`)
    - The one config a site is most likely to hand-write had no validation, no translation of the labels it carries, and a `$configSchemaCheckerExclusions` entry in every kernel test that touched it. It is now typed in full — lanes, rules, aliases — and the exclusion is gone, so a malformed overlay fails at save rather than at render. The new shape entity is typed alongside it, with the JSON Schema itself as `type: ignore`: a JSON Schema's keyword space is not ours to enumerate, and a mapping would refuse every keyword we had not thought of.

### Changed

- **Seven lanes change colour, and the palette gains two rules** (`flowdrop_node_type`)
    - The served lane vocabulary had grown by accretion, and it showed: `error` and `file`/`file[]` shared red, so a failed run and a PDF were the same thing on the canvas; `video` and `messages` shared the media family; `tool` was indigo while its own wire `--fd-edge-tool` was amber, so a tool edge changed hue at both ends; `trigger` was cyan while `--fd-edge-trigger` is theme-flipping ink. The re-cut: **`file`/`file[]` red → teal**, **`video` teal → fuchsia**, **`messages` fuchsia → orange** (the teal → fuchsia move recorded here earlier is folded into this one; it never shipped under a tag), **`array` amber → violet**, **`trigger` cyan → ink**, **`tool` indigo → amber**. **The served payload decides this at runtime**, so a site that recoloured a lane keeps its choice.
    - **Two hues are now reserved and the `#[PortShape]` attribute, the shape form and the port-configuration guide all say so.** Red belongs to `error` alone — sharing it with a data lane blunts the one distinction the palette most needs to carry — and amber to `tool`, because it must match `--fd-edge-tool`. A third rule is the reason the other moves land where they do: **a complex lane wears the hue of the shape it is made of**, which is why `messages` joins `json`/`json[]` on orange (a message list is an array of objects) rather than sitting alone on a hue that said nothing about what it carries, and why only the *untyped* `array` needs a token of its own — a typed array inherits its element's hue. When the shape is genuinely unclear, fall back to the sink's slate.
    - Two new tokens in `flowdrop_ui_components`: **`--fd-node-violet`** (`#7c3aed` / `#a78bfa`) for the untyped `array`, and **`--fd-node-ink`** — deliberately not a hue, resolving to `--_gray-9` light and `--_gray-3` dark exactly as `--fd-edge-trigger` does, so a trigger handle and its own wire are one colour in both themes. A literal `#18181c` here would have disappeared against the dark canvas. `--fd-node-fuchsia` is also declared here now rather than only by the bundle, which had made `messages` the one lane in the payload whose colour resolved from a different file than every other lane's.
    - `@flowdrop/flowdrop` **2.5.0** moves its own shipped defaults identically, and that is the build bundled here, so an editor running against library defaults and one running against this payload agree on **all 24 lanes** the two have in common — verified pairwise against both tables, not asserted. The one lane only this payload declares is the deprecated `any`, served disabled, which follows `mixed` onto slate.
- **The `reason` node's `messages` input declares the `messages` lane** (`flowdrop_node_processor`)
    - The port carries a conversation and always has — its own description has said so since the node shipped — but it declared `type: 'array'` and nothing else, so the resolver derived the lane `array` and the handle was a generic collection wearing a collection's colour. It now declares `x-data-type: 'messages'`, the lane the shape ships under.
    - **No saved workflow changes behaviour, and none is refused.** Compatibility rules are an authoring affordance and nothing else: no server path validates a connection against port lanes — `WorkflowValidator`, the compiler and the pipeline never read `dataType`, R7 gates edges on exposure rather than type, and the runtime routes on handle names via `EdgePortClassifier` (SCH-38; whether an edge between differently-typed ports is ever refused is still OPEN-7b). A graph that already feeds this port from an `array` or `json` output keeps launching and running exactly as before.
    - What changes is what the editor offers while drawing. Only `messages`, `mixed` and `any` wire *into* `messages`, so a generic array or object output is no longer suggested as a source for this port. Every shipped producer of the shape still reaches it — `conversation_buffer`, `conversation_normalize`, `message_assemble` and `message_from_text` all emit `messages`, and `memory_read`'s `value` is `mixed`, which is the wiring the node's description documents. `conversation_normalize` is the node that exists to sit between a generic collection and this port.
- **The bundled editor library moves to `@flowdrop/flowdrop` 2.5.0** (`flowdrop_ui_components`)
    - Carries the same lane re-cut this release makes to the served payload, so the library's own defaults and this module's payload no longer disagree for anyone reading either changelog. Also carries the corrected `WorkflowInterfaceEntry` typing: `dataType` is the port's lane and `schema` is one port's JSON Schema fragment, which is the client half of the interface-projection fix below.

- **A port shape's base class is `@api`, and `definition()` is `final`** (`flowdrop_node_type`) — #3592418
    - `PortShapePluginInterface` shipped `@api` above an `@internal` `PortShapePluginBase`, so contrib was invited to implement a stable interface with no stable base — while both shapes this module ships extend that base. Implementing the interface bare was not a supported position either: `definition()` returns `PortShapeDefinition`, which is `@internal` and stays so, because freezing it would freeze the shape of every field the served payload happens to carry. Both routes therefore landed on internals. The base is now `@api` and `definition()` is `final` — it assembles an internal value object and a subclass has nothing to say about it; the schema a shape does decide reaches it through `schema()`. Frozen for subclasses: the class stays extensible, `schema()` stays an overridable no-argument method returning a JSON Schema array, and `values()` keeps returning the attribute's declared values, which is how a computed shape reads its own extra declaration. `MessagesShape` and `ErrorShape` carried neither annotation and are `@internal`, on the footing the shipped node processors already have.
    - `bc-policy.md` gained the port-shape inventory it never had — which classes are `@api`, and that `PortShapeDefinition`, the registry, the plugin manager and `PortConfiguration` are deliberately outside it, unlike the node-processor system whose plugin manager *is* `@api`. Its scope rule was also a hand-count from 2.0.0 and no longer described the codebase: **754** in-scope classes, not 679, and **eight carry neither annotation** — the six dashboard classes, `PendingInterruptCard` and `FlowDropWorkflow`. Read those eight as `@internal` until each is annotated. Nothing tests the one-annotation rule, which is why it drifted.

- **The `reason` node's Temperature is a slider** (`flowdrop_node_processor`)
    - The value is bounded on both sides and what an author picks is a *position* between deterministic and wild, which a track shows and a number box does not. `format: 'range'` selects the editor's range field. It carries an explicit `step` of `0.1` because it must: the field infers a step from the decimal places it can see when none is given, and `default`, `minimum` and `maximum` here are all whole numbers, so it would infer `1` and offer an author exactly three temperatures. Note that `step` is the editor's own key and **not** JSON Schema's `multipleOf`, which the form does not read and which would make `0.7` fail config validation.

### Added

- **`message_from_text` — the string→message adapter an agent loop was missing** (`flowdrop_node_processor`)
    - Every message-shaped port in the module consumes a message LIST, and every shipped producer of that shape is a conversation store (`conversation_buffer`, `conversation_normalize`, `message_assemble`). The string producers an author actually has on the canvas — `prompt_template`'s `prompt`, a `text_input`, any `text_processor` output — could therefore not reach the `reason` node at all: `message_assemble` drops a bare string on purpose (a port there contributes messages, and guessing a role for a loose string is the caller's decision), so a one-shot prompt meant hand-building the `{role, content}` row in a data node. The new node is that missing edge and nothing more: a `text` value plus a `role` become one message, emitted both as a one-element `messages`-typed list (the port that wires anywhere) and as a single `json` `message` object.
    - Three rules, all closed: `role` is one of `user|assistant|system|tool` and anything else resolves to `user` rather than travelling to a provider that would reject the whole request; `tool_call_id` is attached **only** on role `tool`, because on any other role the id names no pairing `ToolPairing` could answer and would seed a buffer row whose id looks answerable and is not; and **empty text emits no message at all** — the same "contribute nothing, never a placeholder" choice `message_assemble` makes for an unwired port, since a blank turn would satisfy the `reason` node's no-messages guard while giving the model nothing, turning an unwired port into a silent inference on an empty prompt.
    - Content coercion mirrors `conversation_normalize`'s, reused rather than re-derived so the two cannot disagree about what a value means: a scalar casts, a parts-style multimodal array is JSON-serialized rather than blanked, and content that cannot be encoded reads as no text. **`reason` is unchanged** — it still takes a conversation list and only that, which is the point: the adapter is a node, not three input shapes on the reasoning node. Spec rule MEM-16.
    - The node type ships as `config/install` YAML, which Drupal imports on module install only, so `flowdrop_node_processor_post_update_install_message_from_text_node_type()` creates the entity on an existing site — without it an upgraded site has the plugin and no node type to drive it, the editor catalog never offers the node, and a workflow anchored to the id fails R9.
- **Pipeline signal refusals carry a stable machine-readable `error_code`** (`flowdrop`, `flowdrop_interrupt`)
    - All three of the signal API's refusals answer `409`, so `@flowdrop/flowdrop` told them apart by matching substrings of the human message — which made the wording load-bearing: a reword that dropped a substring silently reclassified the refusal, the operator saw the wrong explanation, and nothing errored. `ApiResponseTrait::errorResponse()` now takes an optional `$errorCode` and emits `error_code` **only when supplied**, so the addition is invisible to every existing consumer, and the three refusals supply `PIPELINE_TERMINAL`, `INWARD_SIGNAL_ALREADY_PENDING` and `NO_ACTIVE_PAUSE` (published as constants — a code's meaning must have one definition a client and a test can both name). This is API-8's first retrofit; the rule stays unpinned because it says *every* refusal, and most doors still emit none. **The substrings remain contract until the consumer reads the codes** — INT-16's wording clause retires in the commit that says the consumer has moved, not before.

### Changed

- **A port's lane and a property's JSON Schema `type` are two vocabularies, and the editor's handles were reading the wrong one** (`flowdrop`, `flowdrop_node_type`, `flowdrop_workflow`)
    - A property's `type` was doing two unrelated jobs: JSON Schema's structural claim, closed at seven words, and the editor's port lane, open at ~25. They overlap on `string`/`number`/`boolean`/`array`, so a lane name written into `type` looked correct — and the schema→lane map answered the miss with `?? "string"`. Seven shipped ports carried the wrong lane and no test noticed. Lanes now have one declaration site, `PortDataType`, and a lane the schema cannot express is declared with **`x-data-type`**, not `type`. A plugin schema writing `type: json`, `type: any`, `type: mixed`, `type: tool` or `type: trigger` now fails static analysis; move the value to `x-data-type`. Spec rules SCH-34..SCH-40.
    - **`any` is deprecated, not removed.** It was the same idea as `mixed` with a second spelling and — the actual defect — a different behaviour: the payload built a compatibility rule into `any` from every other lane and none at all into `mixed`, so a `mixed` port refused a `string` wire while an otherwise identical `any` port accepted one. `mixed` is now the single sink, wired in both directions. `any` is out of the enum but still **served with `enabled: FALSE` and both rule directions**, so a third-party plugin, a `port_config` overlay or an fdnpm consumer still declaring it keeps working; it is **removed in 3.0.0**. Nothing FlowDrop ships wears it any more — the loopback ports that did are control sinks and now say `trigger`.
    - **An undeclared port means the sink, everywhere.** Seven readers disagreed about what an absent `type` meant; all of them now answer `mixed`. Two consumer-visible effects: the port configuration endpoint's `defaultDataType` changes from `string` to `mixed`, and the **launch and session-turn endpoints widen** — for a port whose schema declares no `type`, a caller may now post an array or NULL where `is_scalar()` was silently demanded. Widening breaks no existing caller. The classifier behind those endpoints still accepts both vocabularies on purpose; tightening it would be a separate, announced change.
    - **Trigger inputs accept data outputs.** The loopback ports needed "every lane may flow into me", which is a property of being a control sink rather than of the retired `any` lane, so the rule now targets `trigger` generally. Compatibility rules are an authoring affordance only — no server path validates an edge against port types — so this changes what the editor lets an author drag and nothing else.
    - **A dynamic port may declare any lane that carries a value**, derived from the enum instead of a hand-written list of nine, so the author picks from the whole vocabulary rather than a third of it. `DynamicPortTrait::DYNAMIC_PORT_DATA_TYPES` is gone with it — a **break for a third-party processor that overrode that constant** to restrict its dynamic port types; override `dynamicPortDataTypes()` instead.
    - A sub-workflow's stored output schema is the one schema no plugin author writes and no analyser can see, so `WorkflowNode` normalizes it on read: an informal `float`/`int`/`bool`/`list`/`map` becomes the JSON Schema word it meant, a lane name moves to `x-data-type`, and anything else is dropped to leave the sink to answer.

- **A property-level `required: TRUE` now seeds the node-type form's Required checkbox** (`flowdrop_node_type`)
    - The flag has one runtime consumer — `ToolParameterScope::normalizeForModel()`, which lifts it into the enclosing object's standard `required` array before a tool-exposed node's schema reaches a model — and the node-type form now reads it as a *form default* as well, in place of the nested `flowdrop` key it used to read and no plugin wrote. **Effect: a node type created after this release starts with Required checked for the twelve in-tree properties that declare it**, where before it started unchecked. Existing node types are untouched — a saved config value wins over the schema suggestion in every case. Spec rule SCH-2.

- **The specification registry's N/A rows were audited, and "—" now means one of four things** (docs)
    - A structural statement, a cross-reference, a rule superseded by another, or a deleted surface. Two rows had been sheltering there: **SCH-1** was marked structural although the plugin attribute's constructor signature *is* its whole claim — reflection reads it, so it is now pinned; and **ORC-14** (atomic job claiming under concurrent workers) states behaviour that is not true today, which makes it a DECIDED target belonging in the denominator as unpinned, not excluded beside a cross-reference. **OCX-6** moves to partial: a contract of omission can be asserted, and calling it N/A claimed the promise was untestable rather than untested.
    - **`DECIDED` was doing three jobs at once**, which is why 18 rows read as contradictions when none of them were. It now means only what the document says it means — agreed, not built, no test — and API-8 is the single such rule left. Shipped behaviour with a named successor is **TRANSITIONAL** (and must be pinned; an unpinned transitional pin is not a pin); a rule created by a ruling that has since shipped carries `← OPEN-n` as provenance. `spec-coverage.php --check` enforces both with no grandfathered exceptions.

### Removed

- **`x-display-order` is no longer read** (`flowdrop_node_type`)
    - The pre-2.x spelling of `x-config-order` has been honoured for a release behind a deprecation warning naming the offending property. A config schema still carrying only the old key now orders at 0, alongside every property that never declared an order. `UiSchemaGenerator` needed a logger only for that warning, so its constructor argument and service wiring go too — the class is `@internal`. Spec rule SCH-31.
- **The nested `flowdrop` authoring-flags key is no longer read** (`flowdrop_node_type`)
    - The node-type form read a property's `connectable`, `configurable` and `required` defaults from a nested `flowdrop` key that no plugin in this repo has ever written, while twenty-odd properties declared the same flags FLAT, where nothing read them. The flat spelling wins because it is the one that exists in the declarations. **This is a break for a third-party plugin schema that did write the nested key**: its suggested defaults are no longer offered, and the node-type form falls back to unchecked. Move the flags to the top level of the property schema. `required: FALSE` declarations were also dropped throughout — `!empty()` could never tell a FALSE from an absent key, so they said nothing on any path. Spec rule SCH-2.

### Fixed

- **The workflow schema endpoint's `ETag` ignored the `?annotated` variant** (`flowdrop_workflow`)
    - `GET /api/flowdrop/workflows/{id}/schema` returns a different document for `?annotated=1` — the same snapshot with `title`/`description` reattached from the source plugins — but the entity tag was the schema version alone, so both variants shared one tag. A client that had fetched the plain body and then asked for the annotated one with its stored `If-None-Match` was answered `304 Not Modified` and went on serving a body with every annotation missing; the reverse direction failed the same way. The Drupal cache contexts already varied on the query argument, so nothing local caught it. The annotated variant's tag is now `"<schema_version>+annotated"`, and a conditional request is answered against its own variant. Spec rules META-6 / META-7.
    - **Consumer note:** a client caching the annotated variant will see one unconditional `200` as its stored tag stops matching, then resume `304`s.
- **The categories endpoint published the caught exception's message** (`flowdrop_node_category`)
    - `GET /api/flowdrop/categories` wrapped its work in a blanket `catch (\Exception)` and returned `$e->getMessage()` straight into the response body, logging nothing — so whatever the storage layer said reached any caller holding `view flowdrop_node_category`, and the door's own test asserted the leaked string as if it were the contract. It now logs at `error` on the `flowdrop_node_category` channel and returns the fixed string `Failed to fetch categories`, which is what API-3 and API-7 already required of every non-cacheable door. Spec rule META-3.

### Fixed

- **Conformance fixtures declaring a launch refusal asserted only that *something* was refused** (`flowdrop_runtime`, tests)
    - The fixture schema documents `expect.launch.refused` as asserting the refusal "naming the rule/ports", and the README was right — the harness was not. It called `expectException(WorkflowLaunchValidationException::class)` and never looked at the fixture's `rule:` or `ports:` keys, so the two fixtures declaring `rule: R7` and a specific port asserted neither: a refusal for any reason passed them. A graph refused by the wrong rule is a different bug wearing the right exception. The harness now asserts the declared rule code (`R<n>` matches any of that rule's reason codes and no other rule's) and that every locator the fixture names appears in an error message.

### Added

- **Thirteen validator rules gained a second witness that is not a mock** (`flowdrop_runtime`, tests)
    - 33 of GR-VAL's 41 rules were pinned solely by `WorkflowValidatorTest`, which prophesies both the node processor plugin manager and the node metadata resolver — so if real plugin metadata diverged from the mocks, those rules were guaranteed by a fiction and nothing would report it. New fixtures under `modules/flowdrop_runtime/tests/fixtures/validator/`, run by `ValidatorConformanceTest`, drive six structural rules (R2, R3, R8.a, R8.b, R12, R13) and seven schema-driven ones (R6.d–R6.j) through real `flowdrop_node_type` entities and real processor plugins via the launch-time validator (VAL-LAUNCH). The R6 group mattered most: the schema R6 judges config against is the **derived, edge-aware** one `NodeMetadataResolver::buildForNodeTypeId()` builds from the live plugin, which is exactly the object the unit test replaces with a prophecy.
    - The unit test remains the primary pin — it is the fast feedback loop. GR-VAL's preamble now lists the 20 rules still mock-only *and* which of those are blocked rather than merely unwritten (R6.a needs the harness to stop coercing `data.config`; R6.c and R6.l are warnings, which a refusal fixture cannot observe; R4.a–R4.e need the fixture schema to carry workflow `exposure` entries).
- **Conformance fixtures can assert what a refusal must *not* say** (`flowdrop_runtime`, tests)
    - `rules_absent` and `ports_absent` in `expect.launch`. Several rules are as much about what they decline to refuse — bounds skip non-numeric values, an invalid schema `pattern` is the schema's fault and not the author's, and R6.j's entire claim is that an unresolvable node type leaves R6 *silent*. Naming the rule that did fire says nothing about the rule that should have stayed quiet, so those halves were prose until now. The `ports` matcher also searches an error's locator as well as its message, since rules split that information differently (R8 names the node in its message, R6 in its `node.{id}.config.{key}` locator).

### Added

- **The editor metadata doors' route-level access contract is pinned** (`flowdrop`)
    - Both doors gate purely at the route, with no controller-side access check to fall back on, so RT-META's other bindings — which call the controllers directly — would all pass unchanged if a route lost its `_permission` entirely. A kernel test now reads the route collection and asserts each door's path, its permission string **verbatim including `+` separators** (`+` is OR, so one more alternative widens who may read the door), and its method list (an empty one means *every* method, so dropping `methods:` opens POST/PUT/DELETE on a GET controller). It also checks every named permission is actually declared by some module — a route requiring a permission nobody defines is a typo that 403s the administrator, not a locked door. Spec rule META-9, which closes the last of RT-META's gaps.
- **The two editor metadata doors have a specification section** (`flowdrop_node_category`, `flowdrop_workflow`)
    - The category list and the workflow schema snapshot both shipped with no rule in any section of the specification registry, which is how the two defects above survived. New **RT-META** (nine rules) covers the categories envelope and row shape, that door's cacheability declarations, the schema door's bare document and bare-`{error}` 404 — the two response shapes `GR-API` does not govern — its `ETag`/`304` semantics, and its `Cache-Control` split. META-9 is recorded unpinned: the route-level access contract of both doors has no test.

## [2.3.0] - 2026-08-18

### Added

- **Loops now have a defined extent: the language says which nodes are inside one** (`flowdrop`, `flowdrop_pipeline`, `flowdrop_stategraph`, `flowdrop_runtime`)
    - FlowDrop said what a loop *does* (SG-4, SG-5, SG-7, ORC-10) and never what a loop *is*. No membership computation existed anywhere in the module, and only re-dispatched clones were stamped with loop metadata — so a node **outside** a loop and a node **inside** it on round 0 were indistinguishable in job metadata, because absence meant both at once. Extent is now computed: for a loopback edge S→H, the body is `({H} ∪ descendants(H)) ∩ ({S} ∪ ancestors(S))` over the forward graph, and a loop is keyed by its **head**, so two tails re-entering one node are one loop with one round counter rather than two. Membership is topological, so a node on a conditional arm inside the loop is in the body even on rounds it does not run — which is exactly the node whose stamp used to be ambiguous. Spec rules SG-16 / SG-17 / SG-18.
    - The computation is two reachability sweeps per loop, not a strongly-connected-components pass, and that is load-bearing rather than an optimisation: the compiler hard-errors on every cycle except loopback/tool/agent-result (CMP-5), so the forward graph is a DAG by construction. CMP-5 now records the dependency, because loosening it would silently make loop membership ill-defined.
    - Every job carries a `loops` metadata key — loop id ⇒ round, outermost first, **present and empty for a node in no loop, and present with round 0 from the first pass**. `is_loop_iteration`, `loop_iteration`, `loop_source_node` and `parent_job_id` are unchanged and still written beside it, so nothing that reads them (including BR-6's cross-iteration logging and SG-8's result keying) changes behaviour. The extent map itself is snapshotted onto `$pipeline->getExecutionContext()['loop_map']` when the run's jobs are generated, so editing a workflow mid-run cannot redraw the body of a loop that is already several rounds deep — the same argument as the existing branch-declaration snapshot. The snapshot is **not** published: `execution_data.context` used to be forwarded verbatim by the pipeline API, which would have made this internal a consumer-facing key the moment it was written, so the payload is now filtered at one choke point and `loop_map` is removed there (PIPE-8). Inverting that deny-list into an allow-list — the real fix, since the next internal key leaks the same way — needs the live consumers audited first and is tracked in [#3592400](https://www.drupal.org/i/3592400).
    - Nested loops are representable for the first time (the old `loop_iteration` was a flat integer) and **advancing an outer round now resets the rounds of loops nested inside it**. Because of that reset a round counter is not monotonic, so a resumed run restores its counters by replaying the job stamps in creation order — newest wins — rather than by taking the highest round each loop reached, which would hand an inner loop the budget it spent under a *previous* outer round and destroy the cross-round comparability the reset exists to provide.
    - Loops that overlap without one containing the other are irreducible; rather than reject a workflow that runs today, they are merged into one coarser loop over the union. **The degradation is reported to the author in the workflow doctor**, not written to the log on every run: a tangle is a static property of the graph, so a per-run warning repeats forever and reaches whoever reads dblog rather than whoever drew the edges. The same diagnostic reports the other topology the engine tolerates silently — a loopback edge whose tail cannot reach its head, which closes no loop, has nothing between the two to re-run, and is drawn on the canvas exactly like one that works. Both are informational: untangling two loops means deciding which shared nodes belong to which, which is intent, not mechanism.
    - Edge classification gained a guard on the way: a `data.edgeType` declaration now only wins if it names a type the engine knows (EDGE-5). An unrecognised string used to be carried through as a type of its own, which nothing matches — so it was neither excluded from execution (CMP-5) nor classified, and a typo like `loopbak` became an ordering edge in the compiled graph and in the forward walk this feature added, where a mistyped loopback edge turns into exactly the forward cycle CMP-5 hard-errors on. Unrecognised declarations now fall through to the handle, alongside absent, empty and non-string ones.
    - Groundwork only: this does **not** change data-edge delivery. BR-6 declines a universal staleness barrier because it "would deadlock every loop" — an argument that is downstream of the missing definition, since a gate could not tell an input that will never re-fire from one that has not re-fired yet. With extent defined that distinction is now expressible, and the barrier is reopened on its own merits separately.

- **The workflow API speaks the client's `interface` object** (`flowdrop_workflow`, `flowdrop_ui_components`)
    - Writes accept `interface` and map it onto the stored `input_ports`/`output_ports` (client `id` ⇄ server `name`); exactly one binding per entry in v1 — an over-bound entry is a 400, a zero-binding draft entry is skipped. Absent on update preserves both lists, present rewrites them, and an empty side clears to NULL. Structural problems are 400s; everything semantic stays with the validator's 422s, and the presave snapshotter picks the port-list changes up unchanged.
    - Reads emit `interface` derived from the port lists and schema snapshots through the new shared `WorkflowInterfaceProjection` — one builder for all four API surfaces and for the editor page's server-side embed, which had been a fifth hand-copied literal that silently dropped the key. Registry: new MAN-20; STORE-4/STORE-14/MAN-3 amended.
    - The editor navbar gained a "Workflow settings" action opening the canvas settings/interface surface, which the Drupal host's custom navbar had made unreachable; the vendored `@flowdrop/flowdrop` build moved to 2.2.2 (interface editor, launch preflight, `workflowFormats` mount option).

- **Port exposure `required` is a first-class, enforced flag** (`flowdrop_workflow`)
    - `required` is now a legal key on `port_exposure` entries, the authoring form exposes it on inputs, `WorkflowSchemaBuilder` folds flagged names into the snapshot's top-level `required` list — and `WorkflowInputChecker` enforces the union of entry-level and snapshot-level required at launch. A published constraint that is never checked is worse than none: a launch missing an input the interface declares required is now refused. Implements the OPEN-16 ruling (MAN-15); MAN-2/MAN-16 trued up.
    - Alongside it, new validator rule R4.e (`CODE_NAME_RESERVED`) refuses exposing a port under a runtime-reserved name: R4.a's format regex admits dunder names, so an author could expose `__interrupt_id__` and collide with the parameter the runtime injects into every sub-workflow manifest. The reserved set is deliberately that one name.

- **The State Storage node can now be placed on a canvas** (`flowdrop_stategraph`)
    - `state_storage` shipped as a processor plugin from the start, with a configuration table in the node guide and a billing in the module README as one of two built-in processors — and **no node type entity in any release**. Node config resolves from the node type plus the plugin schema, so with no entity there was nothing to place and nothing to configure: the documentation described a node nobody could add. The runtime half was live the whole time (`StateGraphOrchestrator` injects `__data__` from `GraphState` unconditionally and folds `state_update` back), so a hand-built entity would have worked, which is presumably why it went unnoticed. The entity now ships in `config/install`, and `flowdrop_stategraph_post_update_install_state_storage_node_type()` creates it byte-for-byte from the shipped file on existing sites — only when genuinely absent, so a site that hand-built one keeps it.
    - Its `state_update` port ships hidden and declares `x-exposed-by-default` in the plugin schema to match, so a regenerated node type cannot seed the engine channel onto the canvas. `StateStorageNodeTypeTest` pins the entity against the processor's own schema in both directions, which `foreach` — shipping six hidden outputs while `ForEachNode` declares none — still needs.

### Changed

- ⚠️ **State Storage no longer has `delete` or `clear` operations** (`flowdrop_stategraph`)
    - **Both were silent no-ops in every release that documented them.** Graph state `data` is folded in through the `merge` reducer (SG-1), which adds a key and overwrites a value but **cannot remove one**: `delete` emitted the map minus the key and the reducer put it straight back while the outputs reported `was_present: TRUE`, and `clear` emitted `{}`, which is definitionally a no-op to merge. No error, no log line, no failing test. Removal cannot be expressed through an additive fold at all — `GraphState::withUpdate()` resolves the reducer from the `StateField` attribute and offers no per-update override — so the operations are now **refused with an explanatory `\RuntimeException`** rather than left looking like they work, and are gone from the shipped `operation` enum and the guide.
    - To reset a value, `set` it to an empty value (`""`, `[]`, `0`). Whether removal is a capability worth building a channel for is deliberately left open; Langflow, which solves the same problem, ships append/update/get with no removal verb at all.

- ⚠️ **An advanced cron schedule with a blank expression no longer fires** (`flowdrop_trigger`)
    - **Action needed if any site holds this state.** A cron trigger in advanced mode whose `cron_expression` is empty used to run on **every cron pass** — the emptiest configuration the module can hold was the most aggressive schedule it can express, while the history endpoint reported the same trigger as having no next run. A blank schedule now means "not scheduled", which is what every comparable scheduler means by one: a blank crontab line is ignored, Kubernetes and EventBridge refuse the object, Jenkins deactivates the timer.
    - The form does not produce the state — `cron.run` declares a default of `0 * * * *`, so it takes clearing the field — but stored config, a migration or the API can, so a site can hold it without anyone having chosen it. Such triggers **stop firing on update**. There is no `post_update` hook, because the config is valid and only its meaning changed; the repair is an author deciding what the schedule should have been. `flowdrop_trigger_runtime_requirements()` names the affected triggers on the status report until they do, and the skip is logged at DEBUG rather than WARNING so a standing state does not write the same line to dblog on every cron pass forever.
    - The comparison is `=== ""` and deliberately not `empty()`: the malformed expression `"0"` must still reach the parser and be reported as invalid rather than silently sharing this branch. `TriggerConfigApiController` makes the identical comparison so the firing and reporting sides cannot drift.

- ⚠️ **StateGraph now delivers an explicitly emitted wire NULL instead of silently falling through to config/default** (`flowdrop_stategraph`)
    - Presence on the wire is `array_key_exists`, never `isset()`: a source emitting `['out' => NULL]` must leave the target port key present with a NULL value, so the parameter resolver's Priority 1 takes the NULL and it beats the author's config and the schema default (CFG-7). The two runtime orchestrator builders (`AbstractOrchestratorBase::buildRuntimeInputData`, `SynchronousOrchestrator::resolveNodeInputs`) already honored this; the StateGraph input builder still gated with `isset()`, so on that engine alone a wire NULL silently vanished and the target read its config value or schema default instead — the same workflow resolving a different parameter value depending on which engine ran it. The gate is now `array_key_exists()` on every builder.

- ⚠️ **The direct-sync engine refuses workflows containing loopback edges at launch (422) instead of silently running the loop body once** (`flowdrop_runtime`)
    - `SynchronousOrchestrator` walks the compiled execution order exactly once and never re-enters a node, so a loopback edge used to be inert: the loop body ran a single time and the run still reported `completed`, as if the author's loop never existed. SCH-32 made this easy to hit — every re-enterable node type can now expose a loopback port. The engine now checks the compiled `DependencyGraph` for `loop_back`-classified edges right after compiling and before any node executes; if any are present it throws the new typed `LoopbackWorkflowException`, naming the offending edge/node ids and pointing at the pipeline engines that do iterate (`flowdrop_runtime:synchronous_pipeline`, `flowdrop_runtime:asynchronous`, `flowdrop_stategraph:stategraph`), with zero nodes executed.
    - This is engine-scoped, not workflow-scoped: the same loopback workflow keeps launching and completing on every pipeline-based engine (`SynchronousPipelineOrchestrator`, the asynchronous engine, StateGraph), which genuinely re-enter nodes across scheduler passes. It also does not affect the workflow-launch HTTP door (`POST /api/flowdrop/workflow/{id}/run`), which always executes through a pipeline-based engine regardless of the declared orchestrator setting.

### Fixed

- **The node metadata endpoint 500'd on every request** (`flowdrop_node_type`)
    - `/api/flowdrop/nodes/{id}/metadata` never worked in any release: the route declared its placeholder as `{plugin_id}` while the controller takes `$node_type_id`, and Drupal resolves controller arguments by name, so the argument resolver threw before the controller ran. Every existing test of the endpoint instantiated the controller and called the method directly — which skips exactly the step that was broken — so a new test now makes a real routed request. The placeholder is renamed; the URL itself is unchanged.

- **A chat session's conversation history was frozen at its first ten messages** (`flowdrop_session`)
    - The history a ChatInput node replays was fetched through `getMessages()`'s default window, which is the *forward* one — the **oldest** `$limit` rows, ascending. Right for tail-polling, wrong for "the recent conversation": once a session outgrew the limit, every later turn was answered against the session's opening messages, forever, with nothing failing. The builder now reads the newest window.
    - `SessionService` gained the explicit accessor, `getLatestMessages()`, so meaning "recent" no longer requires knowing the non-obvious `$latest` flag three optional arguments into `getMessages()` — whose own default is unchanged, because the message poll's forward paging is a published contract (PLAY-3).

- **A StateGraph run that failed on loop re-entry hid the job that failed** (`flowdrop_stategraph`)
    - When an exception escaped the StateGraph execution loop, the failure handler saved the caller's **stale** pipeline instance — one loaded before the loop attached its re-entry clone jobs — silently reverting the pipeline's job references and detaching exactly the failed job the failure was about. The result was the shape reported in [#3592407](https://git.drupalcode.org/project/flowdrop/-/work_items/3592407): every job the pipeline listed was `completed`, the run was `failed`, and the real reason (the round-1 clone's parameter validation error) was invisible to `getJobs()`, the job APIs and the unhandled-failure check. The handler now reloads the pipeline before marking it failed, as the interrupt arm already did.
    - The full conformance fixture set now also runs under the StateGraph engine (`StateGraphEngineConformanceTest`), which is how this was found. One fixture, `topology-loopback-excluded.yml`, is excluded there and documented in place: the StateGraph engine follows a completed loopback tail back into the loop (bounded by the round cap) where the pipeline engine never re-enters, and on re-entry that fixture's own typing is contradictory — the open half of #3592407.
    - The node read the whole `data` map, appended locally and returned the **complete new list**, which `MergeReducer::deepMerge()` then **concatenated onto the stored one** — re-adding every element already there on each pass. A list grew as **2^n - 1**: three appends stored seven entries, ten stored 1 023, and the item appended on pass `k` of `n` appeared `2^(n-k)` times. Silent — the outputs reported the count the author intended.
    - Every write is now shaped as a **delta**: the smallest nested map naming only the path that changed, so `append` sends one element and lets the fold accumulate. That is the shape an additive reducer wants, and it also removes a latent hazard for `set` and `increment`, which worked only because scalars happen to replace — a stale whole-map write from a node that read state before a parallel branch wrote to it would have clobbered the sibling key. The one case a delta cannot express, appending onto a stored **scalar**, sends the complete list, because the reducer replaces a scalar with an incoming array wholesale.
    - Note for anyone tempted to "fix" `deepMerge` so lists replace instead of concatenating: **that would break this.** A delta-shaped append would then replace the stored list with its single new element, turning duplication into data loss.

- **A loop in a session only ran on every other turn** (`flowdrop_stategraph`)
    - Thread continuity restores a thread's latest checkpoint to seed a new turn, so a session carries its conversation across turns. It cleared the previous run's outcome but kept its **execution position**, and the loop iterator was explicitly classed as accumulated state. It is not: a ForEach that ran to completion leaves an **exhausted** iterator, so the next turn's loop emitted a `null` item and fell straight through without iterating. Because that non-iterating turn then wrote a fresh iterator back, turns **alternated** between working and not — a loop printing `1, 2, 3` on one run and nothing on the next.
    - The seed now splits on scope rather than on outcome: what the **thread** accumulates (messages, data, metadata, thread id) carries over, and what the finished **run** owned — its outcome plus `iterator`, `iterationCount` and `currentNodeId` — is cleared. This also closes a latent bug of the same family: `iterationCount` feeds the `maxIterations` budget, so carrying it across turns spent a thread's whole loop budget on whichever run exhausted it first.
    - Only the **terminal** arm clears. A paused or interrupted run restores through the non-terminal arm untouched, so a mid-loop pause still resumes at its exact position — that is what makes clearing safe here.
    - `GraphState::withOutcomeCleared()` is **deprecated** in favour of `::withRunStateCleared()`, which describes what it now does. `GraphState` is `@api`, so the old name keeps working until 3.0.0 — but it **delegates**, so it carries the corrected behaviour rather than the old one. A caller who wanted the outcome dropped while the position was kept was relying on the defect. Change record: [#3617586](https://www.drupal.org/node/3617586). Spec rules SG-12 and INT-13.

- ⚠️ **Data integrity: a node inside a loop could run on a mix of rounds — two visible behaviour changes, and the first one is silent** (`flowdrop`, `flowdrop_pipeline`, `flowdrop_runtime`, `flowdrop_stategraph`, `flowdrop_workflow`)
    - ⚠️ **A node fed by a round-behind trigger is now SKIPPED instead of running, and nothing reports it as an error — the node simply stops appearing in results.** Lead with this one: it is the half authors will actually meet. A trigger edge carries a *routing decision*, and inside a loop the consumer could fire on the decision the gateway made in the **previous** round, because the check that gated triggers only ever asked "does a newer job for this source exist", never "is it from my round" — and jobs are created on dispatch rather than from a plan for the round, so the round-N wavefront crosses a loop body one node at a time and a source that has simply not been re-dispatched yet is still its own newest job. Such a consumer now stays idle and is collected by the end-of-run skip sweep, exactly as an untaken branch always has been. It is deliberately **not** an error: a trigger that never fires means the node was not meant to run this round, which has always been a skip. Error edges gained the same round check for the same reason — a failure routed in round N−1 no longer re-activates a handler that already handled it.
    - **A node whose data port cannot be filled in its round now FAILS, and the failure is catchable with an error edge.** Previously the port was filled from whatever was still the newest completed job for its source, which inside a loop is the previous round's value. A consumer with two or more re-executing inputs could therefore be satisfied by round N on one port and round N−1 on another and run on the mix, with the result keyed to round N and every downstream artefact rendering as coherent — including an operator's confirmation prompt, which is assembled from the same resolved inputs and so cannot catch it. **Merge is the most exposed node type**: its AND across ports is real, but each port was filled with no regard for round. A completed source that shares a loop with the consumer and is a round behind no longer satisfies the edge; if no other source on the port can fill it, the job fails with a message naming the port, the round and the source (and the gateway that routed away from it, when that is determinable) rather than waiting for the run's budget pause. With an error edge wired the failure is routed like any other node failure; without one it is an unhandled failure and fails the run, like any other node failure.
    - **The remedy is one node and one edge, and it is the same for both halves.** To assemble anyway, wire the gateway's other branch to a default node feeding the **same port** — sources on one port are an OR, so a single fallback is enough and this works today with no new mechanism. To not assemble this round either, wire that branch so the consumer is skipped too. Neither wired is the failure above. Before this release all three intents collapsed into "silently use the last round's value", which was inexpressible as intent and undocumented, which is why there is **no grandfather flag**: the old behaviour cannot be preserved without preserving a way to corrupt data.
    - **The workflow doctor gets there first for anyone who opens the workflow.** A new warning reports a data port on an in-loop consumer whose every in-loop source sits downstream of a gateway inside the loop — the shape that produces the failure — naming the port, the sources and the gateway, and stating both remedies. It is deliberately conservative: a gateway that in practice always takes the branch is flagged anyway, because the rule is static and the decision is not.
    - **Bounded by shared-loop membership, which is what stops it deadlocking.** A source outside every loop the consumer is in has no later round to wait for, so it is never gated and its value keeps satisfying forever. Gating universally is exactly what the previous rule declined to do, correctly — but only because nothing could tell an input that will never re-fire from one that has not re-fired *yet*. Loop extent makes that distinction expressible for the first time (see the extent entry above), and this is the rule it unblocks. A pipeline generated before loop extent that resumes under this release keeps its old behaviour rather than being re-gated mid-run: an unreadable or absent round stamp is never treated as behind.
    - ⚠️ **This does not close everything, and the gap is easy to misread as closed.** Covering trigger edges fixes *when* a trigger-driven consumer fires, not *what it reads*. A node with any incoming trigger edge has its data ports ignored at readiness by design, and delivery then takes the highest job id per source node — which can still be a previous round's job. So such a node now fires on the right round and can still read the wrong one. That is a delivery-plane fix, not a readiness one, and it is **filed separately**; the existing cross-iteration read logging stays as the observability floor under it, alongside pre-extent pipelines and sources that share no loop with their consumer.
    - Spec rules BR-6 (rewritten), SG-19 and SG-20 (new), with DATA-4, BR-7, SG-17 and SG-18 amended.

- **`max_iterations` bounded executions of a node instead of rounds of the loop, so a loop could overrun its budget** (`flowdrop_stategraph`)
    - The branch-driven loopback gate compared the *target node's* execution count against `maxIterations`. On a body where every node runs every round the two agree, so most loops never showed the defect. They diverge on a body with a conditional arm: a node that only runs on some rounds has a lagging count, and the loop kept accepting re-entry after the author's budget was spent — a runaway backstop that did not hold at the number the author configured. The bound is now the loop's round count, which is what the setting has always read as and what its documentation has always claimed. A loop that used to overrun now stops where it was told to.
    - A pipeline whose jobs were generated before this release and resumes under it has no extent snapshot for the head and falls back to the previous per-node bound, so an in-flight run is not re-bounded underneath itself.
    - **The round counters survive a pause.** They are rebuilt on entry from the `loops` stamp each job already carries, rather than persisted separately where they could drift from the stamps. A stamp that cannot be read, and a snapshot that is present but restores to nothing, are both logged rather than absorbed — either one silently returns a loop to an unbounded state, which is the failure this bound exists to prevent. This is what makes the bound reachable at all: within a single request a round costs at least two scheduler passes, so ORC-10's pass budget — which reads the same `max_iterations` — always breaks the loop first. A paused run resumes with a *fresh* pass budget by design, so before this the round count reset too and an exit-less loop could be resumed forever with no counter ever stopping it.
    - The gate compares rounds **run**, which is the re-entry count plus the round currently executing. The `+ 1` is not a fencepost detail: the per-node count it replaced was incremented before the gate ran and so already included the round in progress, and without the compensation every branch-driven loop would quietly gain one round over the behaviour this replaces. A cap of 5 permits 5 runs of the loop head, exactly as it did before.
    - This is now the third counter reading `maxIterations`, and the three stay deliberately distinct (ORC-10 records the pairing): the orchestrator's *scheduler-pass* budget, shared by every loop and reset on resume — which is what makes a paused run resumable; this per-loop *round* bound, which is restored on resume and keeps accumulating; and SG-14's hard safety valve on the state's own `iterationCount`.

- **Sub-workflow execution mode was documented, tested and unreachable; `__execution_mode__` is now the reserved parameter `executionMode`** (`flowdrop`, `flowdrop_workflow_executor`)
    - `WorkflowNode::process()` read `__execution_mode__` to choose between running a sub-workflow inline and dispatching it to the queue, and the module README told authors to pass `job_async` for the latter. The name was never declared in `getParameterSchema()`, and `ParameterResolver` forwards exactly the schema's property keys and nothing else (CFG-13), so the key was stripped on every real invocation, the read always returned the synchronous default, and the async branch was unreachable in production. `__interrupt_id__` was declared in the same file, in the plugin's first commit, for exactly this reason. The existing unit tests could not see it: they handed `process()` a `ParameterBag` constructed by hand, which is a bag the resolver would never have produced — they proved the branch works *if* the value arrives, and nothing proved it arrives. A kernel test now drives the real `flowdrop_runtime.parameter_resolver` service, and pins the old behaviour alongside the new so the assertion cannot become tautological.
    - ⚠️ **The name changed.** It is now `executionMode`, published as `ReservedName::EXECUTION_MODE`. Dropping the `__` prefix is the point rather than a tidy-up: an internal `__` parameter can never take a config value (CFG-5), and this setting needs both directions — the author's design-time choice on the node, *and* a parent whose own business logic decides the mode per execution wiring a value in, which wins by the ordinary precedence chain. Anything still writing `__execution_mode__` is writing a key nothing reads; **`flowdrop_tool_provider` names the old spelling in its `INTERNAL_PROPERTIES` list and needs updating on its own cadence.**
    - The constraint is spelled `enum` and not `oneOf`, because `ParameterResolver`'s validator enforces `enum` and treats `oneOf` as declarative only — so an unknown mode is now rejected during resolution, before the node runs, and `ParameterValidationException` extends `\RuntimeException`, which routes the rejection to the node's error edge (ERR-1) rather than failing the whole run. `WorkflowExecutor`, a separate plugin with its own `execution_mode`, had the matching defect on the other side: a bare `WorkflowExecutionMode::from()` threw a native `\ValueError`, which is not a `\RuntimeException` and so escaped the error-edge channel entirely.
    - **No behaviour change, and no migration.** Both surfaces are opt-in through the node type's `connectable`/`configurable` gates, which fail closed (CFG-1); closed gates skip the runtime and config priorities and fall through to CFG-6's unconditional default, `job` — create the job and wait for completion, exactly how sub-workflows behaved before this parameter existed. Async is therefore opt-in twice over: an author opens a gate on the node type, and then someone supplies a value. A node type created by any route that writes no entry for the name is not broken, it is simply not opted in, so nothing needs a `post_update` hook to stay correct.
    - Where the target sub-workflow already declares an input port called `executionMode`, the injection is skipped and the author's declaration wins — the same precedence SCH-32 applies to a plugin-declared `loop_back` — and the processor runs synchronously rather than reinterpreting the author's data as a mode.
    - **`job_async` no longer degrades to synchronous when `flowdrop_interrupt` is absent** — it throws, and takes the error edge. The fallback was deliberate ("no pause primitive available") but it is the same substitution refused one branch over for an unknown mode, and for the same reason: async decides that the parent does *not* wait for the child, so running the child inline and returning its outputs is a different execution than the one requested, reported as a success. A missing module is a deployment problem to fix, not a mode to substitute.
    - ⚠️ **Open, and a decision rather than an oversight:** `executionMode` is deliberately non-internal and `connectable`, which means it is an ordinary property on every sub-workflow node exposed as a tool — so a tool-calling model can choose whether a sub-workflow runs inline or is dispatched. `flowdrop_tool_provider` lists only the old `__execution_mode__` spelling in its `INTERNAL_PROPERTIES`, so nothing currently hides the new name. Whether it should is a call for that module, on its own cadence; it is recorded here so it is chosen rather than inherited.
    - **`job_fire_forget` is no longer offered on a Workflow node.** `WorkflowExecutionMode` is shared with `WorkflowExecutor`, which implements it; publishing every case put a mode in the dropdown that fell through to the synchronous branch and reported success for a run nobody dispatched. The published `enum` is now `job`/`job_async` and `process()` refuses anything else.
    - It is withdrawn rather than implemented because this plugin **cannot** carry it. `job` and `job_async` are output-equivalent — both fill the sub-workflow's declared output ports, async just later on resume — so swapping them at runtime changes scheduling, which is what makes `executionMode` safe to wire. A detached run has no outcome to deliver, so it changes the node's *shape*: the output ports must not exist. FlowDrop can express that, since an unexposed output is unwireable and non-delivering — but exposure resolves from **config**, while `connectable`/`configurable` are per-**property** gates, and no mechanism makes one *value* of an enum config-only while its siblings stay wireable. A detached run therefore needs its own config-only setting or its own derivative with no output ports, which is where the support will come from if it is wanted.
    - Still uncovered, and stated rather than implied: the **full async lifecycle** — queue dispatch, the parent raising a linked interrupt, the cascade subscriber resuming it when the child pipeline completes. Only the resume half is exercised today, through the synchronous paused path that shares `raiseLinkedInterruptForSubPipeline()` with `dispatchAsync()`.

## [2.3.0-alpha5] - 2026-08-16

**Most of this release is test coverage and CI work** — the 2.x coverage
programme accounts for the bulk of the commits and changes no behaviour of its
own. It is not a test-only release, though. **Run `drush updatedb`**: two new
post_update hooks mutate stored config on existing sites — a dead key is
removed from every node category, and the Idea node type's parameter and output
names are realigned — and both mutate active config, so **re-export if you track
config in code**. Three more changes need no hook to be visible: the dashboard
hides cards a user cannot reach, the two pipeline execution forms select a
pipeline by autocomplete instead of a full option list, and errors on the
`/api/flowdrop/` surface render as JSON again rather than as a themed HTML
page. Integrators polling the job API should also read the *Changed* entry on
`jobs[].pipeline_id`.

### Added

- **A dashboard extension API, and the dashboard's dependencies inverted** (`flowdrop`, all feature submodules)
    - `FlowDropDashboardController` lived in the base module and hardcoded knowledge of twelve submodules that all depend on it, laundered through 20 `moduleExists()` literals and 24 route-name literals. The layering rule held formally — no upward `use` statements — but contrib had no way to put a card on the dashboard except by patching the controller. Cards are now YAML plugins discovered from `MODULE.flowdrop_dashboard_cards.yml`, with pages and sections declared in `MODULE.flowdrop_dashboard.yml`. Each card is declared by the module that owns the feature, discovery visits only enabled modules, and a card that is just a link needs no PHP at all. The class was `@internal`, uncovered and had no contrib consumer, so this is a rewrite rather than a deprecation: 1260 lines to 80.
    - Two decisions carry most of the weight. **The section owns the presentation**, so one declaration renders as both a stat tile and a link card — the stats and Manage sections had previously listed the same nine entities twice. And **cacheability is part of the card contract**: cards declare their own cache tags and contexts and the builder merges them, so an implementer cannot forget to bubble.
    - ⚠️ **Behaviour change: a card is now hidden from a user who cannot access its destination route.** Before, anyone holding `administer flowdrop` saw every card regardless of whether the link led anywhere they were permitted to go. If your editors relied on seeing the full grid, they now see only the part of it they can use.
    - Two of the three quick actions had **never rendered**: "Add Workflow" named `flowdrop.workflow.add`, which is an action-link plugin ID rather than a route, and "Execute Pipeline" named `flowdrop_runtime.pipeline_execution`, which no module defines. Both pointed at real routes all along and now appear. A Trusted Publishers card is added to the Configuration page — it had a route and a menu link but no card. A repo-wide test now reads the YAML directly and fails the build if a declaration names a section, icon or class that does not exist, since a typo in a card ID costs a card and raises no error anywhere.

### Changed

- **The pipeline-scoped job endpoints moved to `flowdrop_pipeline`, and one formatter now owns the job payload** (`flowdrop_job`, `flowdrop_pipeline`)
    - `/api/flowdrop/pipeline/{id}/jobs` and `.../job-status` are pipeline endpoints that happened to live in `flowdrop_job`. Because `flowdrop_job` sits *below* `flowdrop_pipeline` in the module layering they could not name `FlowDropPipelineInterface`, and reached a pipeline's jobs through a string-keyed `hasField('job_id')` read — tighter coupling than the interface dependency it avoided, with no static guarantee. **The paths are unchanged and are the contract**; only the route names move, and nothing outside the routing files referenced them. Access moved onto the route as `_custom_access` returning the entity's own `AccessResultInterface` verbatim, so `cachePerPermissions()`, `cachePerUser()` and the entity cache dependency now reach the router instead of being discarded by a boolean cast.
    - `JobApiController::formatJobData()` and `PipelineApiController::formatJobData()` were two implementations of one documented contract and had already drifted — the job half emitted `priority` and `pipeline_id`, the pipeline half emitted `execution_time_us`. `JobPayloadFormatter` is now the single owner and emits the union of both, **additive in key names**: the ported list endpoint gains `execution_time_us`, the pipeline API's `jobs[]` gains `priority` and `pipeline_id`, and no key is removed or renamed, so a consumer on another release cadence keeps working untouched and adopts the new keys on its own schedule. Key order is part of the contract; a test now compares each of the three publishing surfaces against the live service output rather than against a fourth hardcoded key list, so a reintroduced local copy fails the build. Registered as PIPE-5 (linkage), PIPE-6 (route access) and PIPE-7 (payload shape) in the specification registry.
    - ⚠️ **`jobs[].pipeline_id` changed both its wire type and its value.** `getMetadataValue()` returns `mixed` off a JSON-decoded blob, so an externally stamped array or object could previously reach a key documented as a string; only `int|string` is honoured now, and anything else is discarded — and logged, because a non-scalar there means something external is writing garbage into a persisted blob and discarding it silently meant nobody would ever find out. Where the owning pipeline has to be resolved rather than read from metadata, the tiebreak now reports the **most recent** viewable pipeline instead of the lowest-id one: if a job ever has two owners the realistic cause is a rerun path that started sharing jobs, so lowest-id returned the stalest possible answer. More than one candidate now raises a warning rather than being papered over by an arbitrary winner. A workspace-wide sweep found no consumer that reads this field with a conflicting type — both OpenAPI specs mention `pipeline_id` only in the launch response and already type it `string`, and the one genuine external consumer types `jobs` as opaque records — but a site with its own integration against it should check.

- **Choosing a pipeline to execute no longer builds an option list over every pipeline on the site** (`flowdrop_runtime`) — ⚠️ visible change to the two execution forms
    - Both pipeline execution forms rendered a `<select>` over every pipeline and labelled each option with its job counts. `calculateJobCounts()` loads a pipeline's jobs, so building the element hydrated every pipeline *and* every job entity — on a tree with 6,937 pipelines and 34,182 jobs that measured **16.4s and 376 MB per build**, paid again on every AJAX rebuild. The selector is now an `entity_autocomplete`: the selection handler queries by label and bounds its own result set, so cost stops scaling with the table. The same tree builds in **0.19s / 18 MB**. The job counts are not lost — they already appear in the per-pipeline details table, which loads only the pipeline actually picked.
    - Picking "use an existing pipeline" had the same shape: it loaded every pipeline ever generated from the chosen workflow, so cost scaled with execution history rather than with the length of the list — one workflow with 2,584 accumulated pipelines measured **2.26s and 118 MB** to render 2,584 radio buttons, now **0.08s / 16 MB**. The list is bound to the **25 most recent**, newest first, with the total reported in the description so a truncated list says so rather than presenting the newest few as if they were all of them. This is a pick-a-recent-run list, not a search. A pager was considered and rejected: the pager is a GET link, so paging out of an AJAX-built form section would discard the form state and any selection already made.

- **`status` is now the only enabled/disabled key on a node category** (`flowdrop_node_category`) — ⚠️ ships a post_update that rewrites stored config on every upgraded site
    - `config_export` declared an `enabled` entry that no property backed, so `toArray()` exported a dead NULL. The real gate is `ConfigEntityBase::status()` — what `CategoriesController` reads and what the category form has always written. Seventeen shipped configs set `enabled: true` and never set `status:`, so the key the examples taught was inert and the key that worked was undocumented: **shipping a category disabled the obvious way would silently have had no effect.** The attribute entry and the schema mapping are dropped, the seventeen configs converted, and `flowdrop_node_category_post_update_remove_dead_enabled_key` strips the stale key from saved config so existing sites stay valid against the slimmed schema. Nothing ever read `enabled` and `status` already carries whatever the site set, so no site's categories change state. Closes [#3592395](https://www.drupal.org/project/flowdrop/issues/3592395).

- **Logic-kind test coverage is now ratcheted in CI** (repo-wide)
    - The bulk of the commits in this release are the 2.x coverage programme, which carries no behaviour of its own. The programme spans several releases — it opened at **54.9%** logic-kind coverage, well before the alpha4 tag — and this release continues it across the node processors, the controller layer, the orchestrator plugin layer and the trigger configuration surface, closing at **76.1%**. It is called out here only because it changed the gate — `scripts/coverage-report.php` gained `--check` against a committed floor in `coverage-floor.txt` and `--update-floor` to bank a gain, and the job now runs on 2.x pushes, so each wave's gain is permanent rather than eroding between waves. Several defects the programme surfaced are fixed below; others are deliberately **pinned by test as current behaviour rather than fixed** — Calculator replacing a fewer-than-two-value list with `[0, 0]` so unary `sqrt` returns 0.0, `ChoiceNode`'s unenforced `min_selections`/`max_selections`, and the four gateway processors returning a bare `[]` output schema. Those are unchanged in this release; the tests are written so that landing each fix turns the assertion red.

### Fixed

- **The pipeline-scoped job endpoints reported every real run as having no jobs** (`flowdrop_job`, `flowdrop_pipeline`)
    - Both endpoints filtered the whole job table on `metadata.pipeline_id`, a key nothing in production ever writes — `JobGenerationService` never sets it, and `flowdrop_job.module`'s own preprocess hook already treated it as unreliable and queried the owning pipeline instead. Every real pipeline therefore answered `count: 0` with an all-zero `status_summary`, while the sibling `PipelineApiController`, reading `getJobs()`, reported the same run correctly. Jobs now resolve from the pipeline's own `job_id` entity-reference field — the link `JobGenerationService` and `StateGraphOrchestrator` write as each job is created — so both halves of the RT-PIPE polling contract agree on which jobs a run has. Metadata stays honoured as a supplementary override of the reported `jobs[].pipeline_id`, never as the filter.
    - Fixing the resolution also made a missing authorization check reachable. `view any flowdrop_job` is authority over jobs, not over a pipeline, and these two endpoints never gated on `$pipeline->access('view')` the way `PipelineApiController::getPipeline()` always has. Both now answer **403** for a denied pipeline, reporting neither jobs nor `pipeline_name`. The single-job route, which has no pipeline in hand, access-checks the owning pipeline it looks up and reports `pipeline_id: null` rather than the id. The wiring is pinned by tests that read the routing YAML and drive `AccessManager::checkNamedRoute()` for three callers, rather than by calling the access callback directly — verified by deleting each `_custom_access` line in turn, which previously left the whole suite green.

- **FlowDrop API errors are rendered as JSON again, not a themed HTML page** (`flowdrop`)
    - These routes declare no `_format`, so the request format is `html` and core's `ExceptionJsonSubscriber` never fires — a denied caller received a themed HTML error page. The regression also split one URL family in two: `/api/flowdrop/pipeline/{id}` and `.../status` still returned JSON 403s while `.../jobs` and `.../job-status` did not. A new exception subscriber restores a JSON error across the whole `/api/flowdrop/` surface, reusing the exact pre-existing body bytes for the pipeline paths. It is scoped **by path rather than by route name**, deliberately: a router-raised 404 has no route name to match, and the paths are the contract while the route names have just been shown to be movable. The response is a `CacheableJsonResponse` carrying the thrown exception's cacheable metadata, so the access result's cacheability is not dropped one layer below the controllers that propagate it. The two error envelopes on this surface remain deliberately un-unified.

- **The single-job route's access check was dead code, and enforcing it revealed it was the wrong model** (`flowdrop_job`)
    - `accessJob()` was tested but named by no route, so `/api/flowdrop/job/{id}` gated on `_permission` alone. Wiring it as `_custom_access` — which Drupal ANDs with the permission requirement — immediately exposed that the check was narrower than the route it now gates: the route permits `view any flowdrop_job` **or** `administer flowdrop`, and `accessJob()` recognised only the former, so a role holding just `administer flowdrop` was locked out. One missing permission was the symptom; the cause was hand-rolling authorization at all. `FlowDropJobAccessControlHandler` already encodes four tiers plus any `hook_flowdrop_job_access()` a site implements, and the controller was a fifth, narrower model that bypassed all of it — so a hook honoured on the pipeline-scoped list endpoint was silently ignored here. The route now delegates to `$job->access('view', …)` and returns the result verbatim, giving a job one authorization model and letting the handler's cacheability propagate.
    - A missing job is still deliberately **allowed** here, so the controller runs and answers the documented `{error: 'Job not found', message}` 404 rather than the access layer turning an unknown id into a 403. `AccessResult::neutral()` does not achieve that and must not be reintroduced: `AccessManager::check()` seeds the chain with `allowed()` and `andIf()`s every check, so neutral renders the very 403 the branch exists to avoid. Every branch now keeps its cacheability, including the allowed-because-missing branch, which carries the job list cache tags so it stops being cached once that id exists.
    - `resolveOwningPipelineId()` picked one referencing pipeline with `range(0, 1)` and no `sort()`, then access-checked it: which pipeline you got was storage-order dependent and could differ between two identical requests, and an unlucky pick landing on a denied pipeline reported nothing even when another perfectly viewable one existed. It now orders by id and walks the candidates, so only "no candidate is viewable" yields NULL. Latent today, since `PipelineRerunService` regenerates jobs rather than sharing them, but nothing enforces that one-owner invariant and the code no longer assumes it.

- **A zero step and an unknown timezone now take the author's error edge instead of failing the run** (`flowdrop_node_processor`)
    - Per ERR-1, only a `\RuntimeException` becomes an error-status Output; anything else fails the whole run without the author's error edge ever being consulted. Two processors let a native exception escape `process()`, so a single mistyped config value took down every node downstream of it in a workflow that had declared exactly how to handle that node failing. Range's sign auto-correction only flips a *mismatched* sign, so a step of exactly `0` reached `range()` unchanged and raised a native `\ValueError`; it is rejected before the call now. DateTime's `\DateTimeZone` construction is wrapped and re-thrown as a `\RuntimeException` naming the offending zone, keeping the native exception as the cause.

- **The Idea node type delivered nine undeclared outputs downstream, and its own labels never reached the config form** (`flowdrop_node_processor`) — ⚠️ behaviour change for workflows wired off an Idea node
    - `Idea::getOutputSchema()` declared no properties while `process()` returned nine keys. That is an exposure hole rather than a documentation gap: per EXPO-11, `filterUnexposedOutputs()` iterates the schema's properties and short-circuits on an empty list, so the node type's `outputs` — every one of them `exposed: false` — governed nothing and all nine keys were delivered downstream regardless. The seven non-reserved keys `process()` actually emits are now declared; `instanceTitle` and `instanceDescription` stay undeclared because they are reserved config names and must never become ports. **The advertised port surface is unchanged in the editor** — `filterOutputSchema` drops all seven for being unexposed, as it dropped all zero before — so this is a runtime-delivery fix: if you built a workflow that consumed one of those nine keys downstream without exposing the port, it stops arriving. Expose the port on the instance to keep it.
    - Following that thread found the shipped node type had drifted from the plugin on both sides: its `parameters` and `outputs` said `title`/`description` where the plugin says `instanceTitle`/`instanceDescription` and emits no title/description output at all. Both resolvers key entity config off the **plugin's** schema, so all four entries named nothing. The output half was inert; the parameter half was not — `buildParameterSchemas()` defaults an unlisted parameter to non-configurable, so Idea's own labels and defaults never reached the config form and the generic Title/Description fields were injected instead. That customization has been dead since it was written. The plugin moves `1.0.0` → `1.1.0` on both the attribute and the node type, and `flowdrop_node_processor_post_update_realign_idea_node_type()` converges existing sites: it is the one hook here that *removes* stored entries, safe precisely because they are inert — a key no schema declares cannot encode a site's decision about a real parameter or port — and a site's own edit to the stale parameter travels to the name that replaces it. Only the exact predecessor version is advanced.

- **The Markdown-to-HTML fallback converter now encodes each text node once, up front** (`flowdrop_node_processor`)
    - `league/commonmark` is only a `suggest` in `composer.json`, so on a site that has not installed it the regex fallback **is** the whole converter. Its encoding was applied per emission point — headings, fenced-code content, image alt text and link hrefs — and so never reached prose, list items or blockquote text, which the class docblock claimed it did. The whole input is now encoded once immediately after line-ending normalization and every downstream `htmlspecialchars()` call is removed, so each text node is encoded exactly once by construction. What a site owner should expect on a site without CommonMark installed: `&`, `<` and `>` typed in ordinary prose, list items and blockquotes now arrive escaped in the output instead of passing through raw, matching what the same input already produced under CommonMark.
    - Up-front is the only ordering that works here. The paragraph arm skips a block that already starts with a tag, a test that is sound only if every `<` left in the buffer is one the converter wrote — encoding at emission points cannot make author markup and converter markup distinguishable by then, and encoding up front makes them distinguishable by construction. `ENT_NOQUOTES` rather than `ENT_QUOTES`, because quotes are inert in a text node and CommonMark leaves them, whereas encoding them would render `echo 'hello';` in a code block as `echo &#039;hello&#039;;`. The three attribute sites therefore handle quotes themselves through a quote-only replacement, since a second `htmlspecialchars()` there would double-encode the ampersand. Registered as the new `RT-MD` registry section (MD-1, MD-2), which states the ordering as the contract so a refactor back to per-emission encoding reads as breaking a written rule rather than as a style change. Three fidelity gaps in this converter are pinned by test rather than fixed: a fence nesting inside a paragraph, underscores inside a word becoming emphasis where CommonMark leaves them alone, and an unclosed fence degrading to literal text.

- **Filter buttons on the FlowDrop listing pages align with the widgets again** (`flowdrop_ui_components`)
    - The eight listing filter forms set the `views-exposed-form` class, but the stylesheet behind it never loaded on their pages: Claro ships it as a `claro/views` library attached through `libraries-extend` on `views.module`, so it reaches real views only. These listings are plain controllers, which left the filters carrying the class and none of the layout — the form did not lay out inline, sat flush against the table below it, and the buttons aligned with the filter labels instead of the widgets. That layout is now restated in `flowdrop_ui_components` as its own exposed-filters library rather than by attaching `claro/views`, so the listings do not depend on a specific admin theme being installed. The row aligns on its bottom edge instead of copying Claro's fixed label-height offset, because Gin zeroes the first item's `margin-block-start` through an ID-specificity selector no class selector can outrank. The markup assembly moved into `ExposedFilterFormTrait` so the eight forms stop carrying a copy each. Thanks to **d34dman** and **gxleano**. Closes [#3592070](https://www.drupal.org/project/flowdrop/issues/3592070).

- **`Nop` ships a well-formed output schema** (`flowdrop_node_processor`). `getOutputSchema()` returned a bare `[]`, omitting `type` and `properties` entirely — the only processor in the module whose output schema was not the shape every consumer reads. Nop emits nothing, so nothing depended on it, but "produces no outputs" and "is not a schema" are different statements and only one of them was true. The override itself stays, because the abstract base declares a `data` output Nop never emits. The four gateway processors with the same degraded shape are pinned by test, not fixed, in this release.

- **The dashboard's entity counts were rendered with no cacheability metadata** (`flowdrop`). The controller carried no `#cache` at all while its counts ran `accessCheck(TRUE)` and the interrupt count filtered on the current user, so under Dynamic Page Cache the counts went stale and one user could be served another's access-filtered numbers. Entity list cache tags and a user cache context are now present, and cards declare their own tags and contexts as part of the card contract — see the dashboard entry under *Added*.

## [2.3.0-alpha4] - 2026-08-15

### Fixed

- **Every side-effecting node type now ships a confirmation policy instead of deriving one** (`flowdrop_memory`, `flowdrop_node_processor`, `flowdrop_interrupt`, `flowdrop_node_type`)
    - `HasSideEffectsInterface` means "mutates persistent state". The confirmation gate reads an undecided policy through it and asks "performs an action an operator should approve". Those coincide for an outbound HTTP call and diverge completely for a conversation-memory write — so a node type left undecided was not carrying a neutral default, it was delegating a governance decision to a fail-safe. All ten side-effecting node types now state a policy in `config/install`: `ask` for the two that reach outside the site (`http_request`, `call_and_wait`), `skip` for the eight that change this site's own state (`logger`, `messenger`, `entity_save`, and the five memory types).
    - Most visibly, this ungates **`conversation_buffer`**, which paused for operator approval **twice per turn** in this project's own `flowdrop_chat_processor_v2` workflow. It arrived in 2.3.0-alpha1, and the only pass that had ever supplied a node type a governance answer — `flowdrop_node_type_post_update_grandfather_requires_confirmation` — is a one-shot 2.2 sweep over the types that existed when it ran. No site, upgraded or fresh, could ever have reached it.
    - The same gap affected **sites installed fresh on 2.1 or 2.2**: core registers an installing extension's post_updates as already invoked, so the grandfather never ran there either, and `logger`, `messenger`, `entity_save` and `http_request` have been gating on those sites while every *upgraded* site of the same version had them stamped `skip`. Three new `stamp_shipped_confirmation_policies` post_updates converge the two install paths. ⚠️ **If you installed fresh on 2.1/2.2 and relied on the gate for `entity_save` or the memory nodes, set their policy back to Ask after `drush updatedb`** — see [UPGRADE.md](UPGRADE.md#22x-to-230).
    - Nothing is tightened and no explicit choice is overwritten: the pass writes a policy only where none is stored and no 2.1.x tri-state is pending, and a narrowed control list survives untouched. It reads each module's own install files rather than a hardcoded list, so the next side-effecting node type is carried to existing sites by the same code path — and a repo-wide test now fails the build if a shipped side-effecting node type leaves its policy undeclared. Spec-registry rule RT-GATE-15.

## [2.3.0-alpha3] - 2026-08-15

### Added

- **A positive "work happened" signal on the nodes that silently suppress work** (`flowdrop_node_processor`, `flowdrop_memory`)
    - alpha2's at-most-once ledger left only the negative half visible. An all-repeat batch returns a full `tool_messages` list (every suppressed repeat re-emits its stored message, by design) and `ok` TRUE (it reports the recorded first-execution outcome) having invoked nothing — so an agent loop gated on "messages non-empty" re-enters forever, on exactly the fan-in pass the ledger exists to defend against. `skipped` is the complement of what a gate needs, and deriving the answer is set arithmetic no `boolean_gateway` can do. `tool_invoke` now emits **`executed_any`** (boolean, exposed by default — wire it straight into a Boolean Gateway) and **`executed`** (the ids behind it, hidden by default). TRUE means at least one call was handled for the first time this run; an unwired tool name counts, because its recoverable error is a new result the model must re-plan against. Spec-registry rule RT-TOOL-10.
    - The same gap on the idempotent buffer: `conversation_buffer`'s dedupe was invisible to the graph, since `count` is a snapshot of the buffer rather than a delta — two identical passes report the same number. It now emits **`appended_any`** (boolean, exposed by default) and **`appended`** (count, hidden by default), reporting how many incoming messages were added as new entries after the dedupe. A count of appends, deliberately not a size delta: the sliding window can evict as many messages as the call added. Spec-registry rule MEM-14.
    - Each new hidden-by-default port ships with an update hook so an upgraded site's canvas matches a fresh install: run `drush updatedb`.

### Changed

- **`tool_invoke` and `conversation_buffer` are now plugin version 1.1.0** (`flowdrop_node_processor`, `flowdrop_memory`). Both gained output ports, which is a change to the node type's shape, so the plugin attribute and the shipped node type move together — the `plugin_version` mismatch warning in the node type form is the one in-UI signal that a site's stored node type is behind the code, and it can only fire if the version actually moves. An update hook advances a site still sitting on `1.0.0`, so a site that ran `drush updatedb` converges silently and only a site that skipped the update sees the warning. A node type on any other version is hand-built or regenerated from a different plugin and is left alone.

- **The `<verb>_any` / `<verb>` pair is now a documented convention** for processors that can legitimately do nothing (`docs/development/flowdrop-node-processor.md`). Two nodes arrived at the same shape independently in this release; the guide names it, explains why the obvious ports (`ok`, a result list, a `count` snapshot) all misreport a suppressed pass, and records the four rules the pair had to settle — report the delta not a snapshot, count a recoverable error as work, state where the two halves stop partitioning, and declare the hidden half's exposure on both the plugin schema and the shipped node type.

### Fixed

- **`tool_invoke`'s `tool_messages` port regenerated as exposed** (`flowdrop_node_processor`). The shipped node type hides it, but the plugin schema declared no `x-exposed-by-default` suggestion, so rebuilding the node type from the plugin — via the generator or the node type form — seeded it visible and drifted away from `config/install`. Only an author who regenerated the node type was affected; the shipped config and every runtime path already resolved exposure correctly, since exposure is config-only. `conversation_buffer`'s `count` had the same gap. Both now declare the suggestion, and the two node types gained a conformance test that fails on the next port to diverge.

## [2.3.0-alpha2] - 2026-08-15

### Added

- **At-most-once tool execution** (`flowdrop` core seam, `flowdrop_memory` implementation)
    - The stategraph schedules a fan-in node once per predecessor, so `tool_invoke` could receive the SAME batch of tool calls twice in one run — and re-apply every tool's side effects. Each `tool_call_id` now executes at most once per run: `ToolInvoke` consults an `ExecutionLedgerInterface` (`flowdrop.execution_ledger`, `@api`) before invoking, and claims the id — together with the call's result — only once the call has returned, so a gated tool's HITL pause still reaches its post-approval re-ask unclaimed. A suppressed repeat is not re-invoked; its stored tool-role message is re-emitted so every declared call stays paired even when a batch paused mid-way. Core's default ledger never persists (unchanged behaviour, no memory backend required); installing `flowdrop_memory` supplies a pipeline-scoped, persisted one (one record per claim, 30-day TTL sized to HITL approval latency). New `skipped` output lists suppressed ids. Spec-registry rule RT-TOOL-9.
- **`decline_synthesize` node** (`flowdrop_interrupt`)
    - For each user-declined tool call, synthesizes one tool-role "Not executed: declined" message so the conversation buffer keeps every declared call paired and provider-valid after a refusal, plus a `synthesized_any` boolean for the decline-branch gateway. Ships the node type config and an update hook that installs it on existing sites.

### Changed

- **Tool arguments are normalized before dispatch** (`flowdrop_node_processor`) — ⚠️ behaviour change for existing `tool_invoke` workflows
    - A JSON-string argument is decoded when — and only when — the tool's own input schema declares `array`/`object` for that parameter and the parsed shape matches, repairing the provider disagreement about how structured arguments are sent. Independently, **every string leaf is now HTML-entity decoded** (named + numeric, to a fixed point): LLMs habitually escape text they think is destined for a page, and persisting `Ember &amp; Oak` as plain text double-encodes it at output. If a workflow deliberately passes literal HTML entities as a tool argument, that value now arrives decoded — this is a known limitation with no opt-out; file an issue describing the workflow if you need one. Spec-registry rule RT-TOOL-8.

### Fixed

- **`conversation_buffer` silently discarded a configured storage backend** (`flowdrop_memory`)
    - The shipped node-type config never declared the `backend` parameter, so `ParameterResolver` resolved it non-configurable and every instance ran on the `static` default — a workflow that chose the durable `entity` tier silently stayed non-durable. The install config now declares it; run `drush updatedb` (`flowdrop_memory_update_10001`) to add it to existing node types. An operator who already added their own `backend` parameter is left alone.

## [2.3.0-alpha1] - 2026-08-14

**Agent loops stop being a three-node privilege, and a message list stops being
"an array".** Re-entry was never node-specific in the engine — the edge
classifier, the compiler, the job generator and the orchestrator all keyed on
the handle suffix, and only the port *declaration* confined loops to `foreach`,
`reason` and `memory_read`. The reserved `loop_back` input is now injected on
every re-enterable node type, so any node can be the head of a loop. Alongside
it, chat-message ports gain a real type (`messages`) instead of borrowing
`array`/`json`, two nodes for assembling and normalizing a conversation, and a
typed artifact channel that carries tool output out of a turn without mining
exposure-dependent job rows.

**Upgrading needs two steps and one access-model review. Run `drush updatedb`**
— three hooks carry stored config and stored workflows forward; see *Fixed*
for what each one repairs and why skipping them is not cosmetic. **If you
track config in code, re-export afterwards**: all three hooks mutate active
config (two node type entities created, exposure overrides written into
stored workflows), so the next `drush config:import` without a re-export
reverts every repair on every deploy. And this release **tightens who may
drive a session** (see *Security*): a role that ran turns on other users'
sessions via `view any flowdrop_session` now needs `edit any
flowdrop_session`, and anonymous-owned sessions can no longer be driven at
all. Full steps: [Upgrade Guide](UPGRADE.md#22x-to-230).

### Added

- **A deploy-time workflow migration service** (`flowdrop_workflow`, `@api`)
    - `WorkflowMigrationService` (`flowdrop_workflow.migrator`) gives module authors six primitives — `replaceNodeType`, `insertNodeBetween`, `renamePort`, `rewireEdge`, `removeNodeReconnect`, and the batch wrapper `migrate()` — for carrying placed node instances forward after a node type's schema or ports change. Until now every such change was a bespoke, hand-rebuilt `hook_update_N`, and it could only ever heal *config-shipped* workflows; a workflow a site author built entirely in the database had no healing path at all. This service works uniformly on both.
    - **Refuse-with-report, not partial-save.** The contract is deliberately the opposite of the interactive workflow doctor: every primitive validates the full mutated graph and either saves and returns an `Applied` report, or refuses — saving nothing — and returns a machine-readable `MigrationReport` carrying typed refusal codes. A batch via `migrate()` is all-or-nothing across every op inside it. Every primitive is idempotent, so the same `hook_post_update_NAME` is safe to re-run. See `docs/development/workflow-migrations.md` for the full primitive reference, the doctor-vs-migrator contrast, and a copy-pasteable example hook; registered as the new `RT-MIG` specification-registry section.
- **A reserved `loop_back` input on every re-enterable node type** (`flowdrop_node_type`)
    - The port is injected on all node types but Start (nothing upstream can re-enter an entry point), Terminal (reaching one ends the run) and NonExecutable (nothing to re-run) processors, with `x-port-order: 95` and type `any`. A plugin that declares its own `loop_back` keeps it — ForEach's declaration carries live semantics, the value doubling as `item_result` — and the node type form applies the same precedence, appending the reserved exposure row only when the plugin declares nothing.
    - It **ships hidden**: no canvas gains a re-entry handle until an author exposes the port on the instance. The node-type default lives in `RESERVED_PORT_EXPOSURE_DEFAULTS` as `loop_back_input`, and the node type form gets the same badged reserved row the trigger input has.
    - **Consequence for hand-built graphs:** the port moves from metadata-undeclared (out of validator R7's scope) to declared-and-hidden, so an edge into an unexposed `loop_back` — previously ignored — is now rejected as `R7_EDGE_TARGET_NOT_EXPOSED`. Unreachable from the editor, since no handle existed to drag from, so this only ever affected API- or hand-authored workflows; stored ones are carried forward by an update hook (see *Fixed*). Registered as SCH-32 in the specification registry.
- **A semantic `messages` data type for chat-message ports** (`flowdrop_node_type`)
    - A `messages` port is **one-way** compatible into `array` and `json`: existing consumers keep accepting message lists without being rewired, but a plain `array` no longer wires silently into a message-list port — exactly the mistyping the type exists to catch. Plugins opt in through an `x-data-type` schema override held to a closed allowlist, so the SCH-10 pairing between the mapper and the served type list stays test-enforced. Dynamic ports may pick it too.
- **`message_assemble` and `conversation_normalize` node types** (`flowdrop_node_processor`)
    - **Assemble Messages** concatenates N `messages`-typed dynamic inputs in declared port order into one flat list. Unwired ports contribute nothing — unlike Merge, which leaves NULL placeholders.
    - **Normalize Conversation** enforces provider sequence rules over an assembled list: shape coercion to the reasoner's message shape, tool-pairing repair, system messages floated to the front, no orphan tool head. It reports what it discarded on a `dropped` output (hidden by default). Registered as MEM-1..5.
- **Typed tool artifacts on `TurnResult`** (`flowdrop`, `flowdrop_node_processor`, `flowdrop_runtime`, `flowdrop_session`)
    - A tool node can emit a reserved `artifacts` output (a list of `{type, payload}` maps). `ScopedToolInvoker` lifts it off the raw output onto the `ToolResult`, leaving the prose fed back to the model untouched; `tool_invoke` aggregates them on a `tool_artifacts` output port and feeds a collector; the session write-back persists them on the assistant message's metadata; and a waited turn surfaces them as `TurnResult::artifacts`. Registered as the new RT-TOOL section.
    - **Collection is opt-in per run and bounded.** The collector retains artifacts only for a pipeline id a drain owner registered first (`ToolArtifactCollectorInterface::expect()`), so trigger launches, queue workers, cron and drush — paths that never drain — accumulate nothing for the life of the PHP process. Caps: 512 KB per encoded payload, 50 artifacts per run, a 2 MB aggregate payload budget per run (reset at each drain, so it is equally the per-message bound), and a 2 MB ceiling on what a pause chain may park on one message; anything beyond is dropped with a warning, never an exception. This interface freezes at this release.
    - **A HITL pause does not destroy artifacts.** A run that stops on a question before any assistant message exists parks its artifacts durably on the turn's trigger message; the resume delivers them exactly once on the resumed assistant message, and a resume that pauses again re-parks everything. A write-back that fails after taking the parked list re-parks it rather than losing it.
- **A `user` memory scope** (`flowdrop_memory`, `flowdrop_session`)
    - A `user_id` now rides the playground options next to `session_id` — **the session owner, or nothing**: there is deliberately no fallback to the acting user (memory follows the conversation, and a support agent driving a user's session must not splice their own memory into it), and uid 0 never stamps the key (anonymous is the absence of an identity, not one identity shared by every visitor). It is copied into node execution metadata, so `resolveScopeId()` gains a real `user` arm.
    - **When no owner uid resolves, the scope REFUSES rather than degrading**: a `user`-scoped node on an identity-less path — a queue worker, cron, drush, the launch endpoint, an anonymous-owned session — reads its default (`found: FALSE`), writes and deletes nothing (`success: FALSE`), and a `conversation_buffer` returns an empty buffer without appending; each refusal logs one warning naming the node and pipeline. Before this, exactly those paths silently collapsed into the shared global bucket.
    - **Address change:** before this, a node configured with the `user` scope resolved to no address and fell through to the **global** one — per-user memory silently collapsed into shared memory. It now resolves per user, which means such a node reads a *different* (empty) address after upgrading; anything written under the old behavior is still at the global address, deliberately unmigrated (data written under the bug is indistinguishable from genuine global data).

### Changed

- **`artifacts` is a forbidden port name** (`flowdrop`, `@api`)
    - `ReservedName::ARTIFACTS` joins `CONTROL_OUTPUTS` and the `forbiddenPortNames()` list. Like `active_branches` and `state_update` it is an engine channel read straight off the node's raw output, so port exposure must not govern it — a hidden `artifacts` would drop tool artifacts depending on whether the author happened to expose a port. **Tightening an `@api` constant:** a third-party node type or plugin declaring a port literally named `artifacts` is now refused. Rename the port; the reserved key stays available as the artifact channel.
- **A stored port configuration overlays the shipped defaults instead of replacing them** (`flowdrop_node_type`)
    - `flowdrop_node_type.port_config` was served wholesale, which made it a snapshot: a site that had ever saved one kept serving the type list it saved, and every data type added afterwards was simply absent from its payload. Absent is not cosmetic — the editor seeds compatibility from the served `dataTypes` alone, so an absent type is compatible with nothing, not even itself. Without this, `messages` ports would be unwireable on exactly the sites that customised port colours. Stored keys still win outright; shipped entries the stored value never mentions now fill the gaps (`dataTypes` merged per `id`, `compatibilityRules` unioned on the `from`/`to` pair). Registered as SCH-10.a.
- **The `session` memory scope refuses without a session identity** (`flowdrop_memory`)
    - The same treatment the `user` scope gets in this release, applied to the other identity scope: a `session`-scoped node on a path that carries no `session_id` — a queue worker, cron, drush, the launch endpoint — previously fell through to the shared **global** bucket, splicing every session's history into one shared conversation. It now REFUSES exactly like `user`: reads return the default (`found: FALSE`), writes and deletes no-op (`success: FALSE`), a `conversation_buffer` returns an empty buffer without appending, one warning per refusal. Data written under the old fallback stays at the global address, deliberately unmigrated, for the same reason as the `user` scope. Registered as MEM-13.
- **`ConversationBuffer` takes a logger** (`flowdrop_memory`, `@internal`)
    - The constructor gains a `Psr\Log\LoggerInterface $logger` parameter for the debug-only dedupe log that backs the new idempotent append and open-turn healing. The class is `@internal`, so this is not a BC event — but a subclass or a hand-built instantiation needs the extra argument.

### Fixed

- **The upgrade path for this release's config-affecting changes** (`flowdrop_node_processor`, `flowdrop_workflow`)
    - `config/install` runs on module **install** only, so every config change shipped in a release reaches fresh installs and skips existing sites — the drift `flowdrop_node_type_update_10004`/`10005` exist to repair. Three new hooks close this release's instances of it. All three are idempotent and leave an author's stored choice alone.
    - **`flowdrop_node_processor_post_update_install_message_node_types`** creates the `message_assemble` and `conversation_normalize` node type entities from the shipped files when the site has none. Without it an upgraded site gets the two processor plugins with no node type to drive them: the editor catalog never offers them, and a workflow anchored to either id fails validation.
    - **`flowdrop_node_processor_post_update_hide_tool_artifacts_output`** writes `tool_artifacts: {exposed: true, exposed_by_default: false}` onto the stored `tool_invoke` config. A **missing** output entry resolves to exposed, so without this the new port shows on every upgraded canvas and hides on every fresh one. Only an absent entry is written. Registered as EXPO-18.
    - **`flowdrop_workflow_post_update_legalize_loopback_edges`** legalizes loopback edges stored before the universal `loop_back` port existed, by writing the instance-level exposure override on each node such an edge targets. This is the one hook whose absence *breaks running workflows* rather than merely drifting a canvas: the newly declared-and-hidden port makes R7 reject the edge at save **and** at launch, where the validator re-runs, so a workflow nobody touched would stop running. Which nodes need the override is decided from live metadata, never a hardcoded type list. Batched 25 workflows per pass, since workflow entities are large. Registered as EXPO-19.
- **A broken plugin no longer empties a node type's stored parameters** (`flowdrop_node_type`)
    - The node type form's save reclassifies every parameters row against the plugin's live schema, and a schema that failed to load — or loads without a usable `properties` map — used to read as "this plugin declares nothing": a plugin-declared `loop_back` row was silently refiled as the reserved port and dropped from the saved map, permanent config loss from a momentary plugin failure. The form now refuses the save with an error when the schema is unreadable and stored parameters are at stake, and the submit path writes the stored map back verbatim even when validation is bypassed. Registered as SCH-33.
- **`conversation_buffer` healing, dedupe and concurrency** (`flowdrop_memory`)
    - A real tool result arriving for an id the buffer had already healed with a synthetic "interrupted" placeholder now **replaces the placeholder in place** instead of being deduped against it forever; healing inserts its synthetic adjacent to the declaring assistant turn, not at the buffer's tail; dedupe and heal read a call id in both spellings (`tool_call_id` and the provider-flat `id`); and the read-modify-write is serialized under Drupal's lock service per storage address — bounded waiting, and an append that still cannot take the lock proceeds unsynchronized with a warning rather than dropping the turn. Registered as MEM-10..12.
- **`ToolPairing` drops a re-declared tool call id** (`flowdrop`)
    - A double-persisted assistant turn declaring an id an earlier turn already declared left the later declaration permanently unanswerable — a provider rejects the whole history, and a re-run changed nothing. The later duplicate declaration is now dropped (the first owns the pairing) and counted in the repair's drop count.

### Security

- **Driving a session now requires `update` access to it — `view` no longer suffices** (`flowdrop_session`, `flowdrop_playground`)
    - A turn runs under the session **owner's** identity, per-user memory included, so the canonical turn route and the playground's drive callbacks (send message / stop / reset) moved from `view` to `update` entity access. Previously, a role holding `view any flowdrop_session` plus the execute capability could run turns on another user's session — and through them read and write that user's `user`-scoped memory. Read-only surfaces (the session page, message polling) stay on `view`.
    - So ordinary chat keeps working, the access handler grants `update` on **ownership alone** — no `edit own` permission needed (none is shipped) — while refusing uid 0: **anonymous never owns a session**, so a site that offered anonymous playground chat loses it under this model (an anonymous visitor can create a session but never drive one). That is a deliberate consequence, not an oversight; grant a real role or revisit if anonymous chat is a requirement.
    - Ownership-based `update` deliberately does **not** include re-homing: the owner field is clamped to the `edit any`/administer tier (`checkFieldAccess()`), since reassigning a session re-binds its memory principal. The same uid-0 owner guard is applied to interrupt ownership checks. Registered as MEM-9.

## [2.2.0] - 2026-08-09

**Confirmation becomes governance.** Requiring operator approval is a
governance/security decision, not a processor property — a "harmless" node may
need confirmation for purely business reasons nothing in its code can know. The
2.1.0 `requires_confirmation` tri-state therefore grows into a **`confirmation`
governance map on every node type**: a policy (*ask* / *skip* / unset = derive
from the executor plugin's side-effect marker at gate time, fail closed) plus
per-mode allowed-control lists declaring what a workflow author's instance
choice and a runtime input may do to the answer. The 2.1.0 one-way ratchet
stops being an engine law: "Always" is now policy `ask` with the author `waive`
control unchecked — the same safety posture, owned by the site admin as a
default checkbox state instead of hardcoded.

Alongside the model change, the gate itself is hardened before it ships in
anger: consent consumption is atomic under a lock, gate questions expire
instead of living forever, the side-effect derivation fails closed as an error
when the executor plugin cannot be resolved, resolved secrets are redacted from
the persisted prompt, background runs get a findable owner for their approval
questions, and the governance controls sit behind a dedicated permission.

**Upgrading is non-breaking from any 2.x.** Run `drush updatedb`; two
order-independent post-updates carry stored tri-states over with their meaning
intact, and `FlowDropNodeType::preSave()` folds a legacy key forward on every
import path forever. Nothing that ran unattended before pauses after, and no
stored waiver stops working. If you track config in code, re-export afterwards —
the diff is `requires_confirmation` replaced by the `confirmation` map. Full
steps and the trust-boundary notes: [Upgrade Guide](UPGRADE.md#21x-to-220).

No `@api` surface changes: every class added in this release is `@internal`.

### Added

- **The `confirmation` governance map on node types** (`flowdrop_node_type`, `flowdrop_runtime`)
    - Per node type, a site admin now declares the **policy** (`ask`, `skip`, or unset to keep deriving from `HasSideEffectsInterface` at gate time — never baked into stored config, so a plugin adopting the marker later re-gates existing config automatically) and two **allowed-control lists**: `author_controls` (may a workflow author's instance choice `waive` and/or `require` the gate) and `dynamic_controls` (may a runtime input `require` it). A never-stored map resolves to defaults reproducing 2.1.x authoring freedom (`author_controls: [waive, require]`, no dynamic surface); a stored map is taken literally — an emptied control list is a revocation, not a fallback.
    - The gate resolves **governance-first**: an allowed dynamic `require` whose runtime input is truthy, then an allowed instance-level author choice (2.1.x booleans and the served select's `require`/`waive` strings both read), then the stored policy, and only an unset policy derives from the plugin. **Governance can revoke:** a stored author choice whose control the admin has since unchecked is ignored at gate time, so unchecking `waive` re-gates every instance that had waived.
    - Editor exposure is **schema-driven with zero editor changes**: the instance choice is served as a select offering exactly the granted controls plus "Default" (no grant, no field — a value that is not allowed has no option to arrive through), and granting the dynamic `require` control declares the reserved `requiresConfirmation` input port so the escalation is wireable. Enforcement lives at the gate, not the canvas: identical wiring on an ungranted type delivers a value the runtime ignores.
    - **Dynamic escalation is arm-only.** A truthy runtime input gates the execution; a falsy one does not participate — upstream data (model-filled tool arguments included) can add an approval but never remove one, and unparseable truthiness escalates. The escalation binds into the consent hash, so a policy flip between executions forces a re-ask. Dynamic `waive` is representable in the model but deliberately ships without a checkbox.
    - Registered as RT-GATE-7..10 (rewritten/new) in the specification registry; the node-processor developer guide teaches the governance model.
- **A dedicated permission for confirmation governance** (`flowdrop_node_type`)
    - The node-type form's confirmation fieldset is now gated by **`administer flowdrop confirmation policy`** (`restrict access: true`), deliberately split from `administer flowdrop_node_type` *before* 2.2.0 is tagged so the split is never a BC event: being able to rename a node type must not imply being able to disarm its gate. A save by an editor without the grant preserves the stored `confirmation` map byte-identical — the unseen fieldset never writes (RT-GATE-14).
- **Gate questions expire** (`flowdrop_interrupt`)
    - Pending gate interrupts were structurally immortal — an abandoned gated run held an inbox entry forever. Every raised gate interrupt now carries the new **`gate_expiry`** setting (`flowdrop_interrupt.settings`, default 72 hours — deliberately below `cleanup_max_age`, so the cancellation is processed before cleanup could delete the row). Expiry is fail-closed on both paths, differing in blast radius: the cron sweeper expiring the question on a persisted run **cancels the pipeline** (terminal, announced — days of silence mean no operator is attending); a question found already expired on re-entry takes the **decline** path. Late approval was already refused. See the [Upgrade Guide](UPGRADE.md#new-behavior-gate-questions-expire) for the semantics in full.

### Changed

- **A gate question belongs to the run's initiator** (`flowdrop_interrupt`)
    - Gate interrupts took their owner from the persisting context — uid 0 on cron/queue runs — so a background run's approval question matched no `*_own` permission and appeared in no inbox. The question is now assigned to the **execution initiator** (the job owner); a run with no initiator (cron, webhook, anonymous trigger) raises it **unassigned**, and the interrupt inbox shows unassigned *gate* rows to holders of `resolve any flowdrop interrupts` — the one relaxation of the inbox's hard own-uid scope, covering unassigned gate rows only. Residual: an unattended unassigned question waits out `gate_expiry` and the run is cancelled — fail closed, never silently approved (RT-GATE-13).

### Fixed

- **One approval could authorize two executions** (`flowdrop_interrupt`)
    - The gate's check-consume sequence was load → check → save, so two queue workers entering for the same (job, node, args-hash) could both read an unconsumed consent — the exact failure the gate exists to prevent. The sequence now runs under the lock service (`flowdrop_interrupt_gate_{jobId}_{nodeId}`) with the interrupt re-loaded fresh inside the lock; a contended entry pauses on whatever the winner left behind instead of raising a duplicate question. The guarantee is as strong as the deployed lock backend — see the [trust-boundary notes](UPGRADE.md#trust-boundary-what-the-gate-does-and-does-not-guarantee) (RT-GATE-2).
- **The gate derivation failed open when the executor plugin could not be resolved** (`flowdrop_runtime`)
    - The probe-freely plugin manager reads an unresolvable plugin as "no side effects", so the `HasSideEffectsInterface` derivation would have silently ungated every uninstalled-provider node (only an unrelated earlier throw kept it closed by accident). The derivation now resolves the plugin strictly at the gate call site and **errors — it does not ask**: deriving to "ask" would spend an operator's approval on an action that can never execute, which trains rubber-stamping. Same rule on the upgrade path: the grandfather pass never stamps `policy: skip` on a type whose plugin it cannot resolve (RT-GATE-11).
- **Resolved secrets landed in plaintext in the persisted gate prompt** (`flowdrop_runtime`)
    - A connectable, exposed parameter whose stored config carries a `${{ secrets.* }}` reference resolves to plaintext *before* the gate fires, and the prompt is persisted verbatim in the interrupt row. The resolver now tracks — by top-level parameter name, so partial (`"Bearer <token>"`) and nested substitutions redact the whole value — every parameter a secret was substituted into, and the persisted prompt shows `<secret>` instead. The consent **hash** still binds to the real values (different secret values stay distinguishable); only the digest is ever persisted. This closes the config-secret hole only — see the [trust-boundary notes](UPGRADE.md#trust-boundary-what-the-gate-does-and-does-not-guarantee) for what the prompt still deliberately shows (RT-GATE-12).
- **A 2.1-era config export imported onto a 2.2 site left its confirmation choice silently inert** (`flowdrop_node_type`)
    - The one-shot post-updates cover config already stored on the site, but an import (new environment builds, site copies) hydrated the legacy `requires_confirmation` and nothing read it. `FlowDropNodeType::preSave()` now folds a legacy value with no `confirmation` map forward — the same tri-state translation both post-updates use — and sheds the key, so every import path is covered durably (RT-GATE-10).
- **The confirmation post-updates resaved every node type** (`flowdrop_node_type`)
    - Both 2.2 upgrade passes now save exactly the entities they migrate and report a summary to the update runner, so a `drush cex` diff after `updatedb` shows only real changes.

## [2.1.0] - 2026-08-09

**Human-in-the-loop confirmation for side-effecting nodes.** A node type can now
require operator approval before it executes: the run pauses on an ordinary HITL
interrupt, an approve lets that exact execution proceed once, and a decline routes
down the node's normal error channel instead of failing the run. The gate covers
**both execution planes** — nodes scheduled by the graph *and* nodes invoked as
tools by an agent mid-turn — so an agent asking to send an email pauses for the
same approval a wired-up email node does.

The default is **fail-closed for new configuration**: a node type that has not
chosen derives its answer from whether its executor plugin declares side effects
(`HasSideEffectsInterface`). On an *updated* site that default would have flipped
existing workflows from "runs unattended" to "pauses for an operator", so one
post-update runs on `drush updatedb` and exists solely to prevent that: it stamps
an explicit "never require" on exactly the node types whose behavior would have
changed, preserving pre-update reality. Nothing that ran unattended before 2.1.0
pauses after it. See the [Upgrade Guide](UPGRADE.md#200-to-210).

No `@api` surface changes: every class added in this release is `@internal`, and
the frozen 2.0.0 promise is untouched.

### Added

- **The confirmation gate** (`flowdrop_runtime`, `flowdrop_interrupt`, `flowdrop_orchestration`)
    - Sits in `NodeRuntimeService::executeNode()` after parameter resolution and before `process()`, so the operator approves the *resolved* arguments, and only ever on the execute direction — a resumable node answering its own interrupt (e.g. `Call and Wait`) is never re-gated on resume.
    - The pause is a standard `SchemaForm` interrupt reusing the Confirmation node's boolean `presentation: confirmation` schema — it lands in the existing interrupt inbox with Approve/Decline buttons and ships **zero new UI**. The prompt shows the node's label, type, and a truncated summary of the resolved arguments.
    - **Consent is bound to the arguments and consumed exactly once.** Approval is stored against a hash of the resolved arguments; if they differ on re-execution (retry with changed inputs, resumed run recomputing parameters), the stale approval is discarded and the operator is asked again. An approval never authorizes a second execution.
    - **Decline is an error, not a verdict on the run.** It surfaces as error code `confirmation_declined` on the node's error channel: the error edge on the graph plane, an error `ToolResult` on the tool plane — so a workflow can route a decline, and an agent can hear "the operator said no" and continue the conversation. A decline never fails the run by itself; cancel and expire on the gate interrupt read as declines too, so an ignored request cannot hold a run open forever.
    - The contract (`ConfirmationGateInterface`) lives in `flowdrop_orchestration` and the consent store in `flowdrop_interrupt`, wired into the runtime as an optional service — with `flowdrop_interrupt` uninstalled the gate simply does not exist, matching the rest of the interrupt feature set.
    - Registered as RT-GATE-1..7 in the specification registry; developer guidance in [flowdrop-node-processor.md](docs/development/flowdrop-node-processor.md) ("Side Effects and the Confirmation Gate"). The gate protects against *unreviewed executions* — it is not a security boundary against a malicious workflow author, who could as easily add an ungated node type.
- **`requires_confirmation` tri-state on node types** (`flowdrop_node_type`)
    - A new select in the node type form: **Always** (every instance gates), **Never** (no instance gates), or **Default** — derive at execution time from the executor plugin's `HasSideEffectsInterface`. The derived state is never baked into stored config, so a plugin that adopts (or drops) the side-effects marker changes behavior without a config migration.
    - A per-instance `requiresConfirmation` reserved config key lets a workflow waive the gate for one trusted node — a **one-way ratchet**: an instance can opt *out* of a derived or Never default, but a type set to Always cannot be overridden off. The runtime honors the key today; exposing it in the bundled editor is a coordinated `@flowdrop/flowdrop` change and not part of this release.
    - Editing node types (and therefore the gate policy) remains gated by the existing `administer flowdrop_node_type` permission.
- **Tool-invoked nodes can pause on interrupts at all** (`flowdrop_runtime`)
    - Before this release an interrupt raised inside a tool invocation was swallowed by the invoker's catch-all and reported to the model as a generic tool failure. Interrupts now escape the scoped tool invoker: the tool job is marked interrupted, the consumer's turn pauses, and the answer resumes it — which is what makes the confirmation gate (and any future HITL inside tools) work on the tool plane.

### Changed

- **Error-edge payloads may carry a structured `details` object** (`flowdrop_runtime`)
    - The graph-plane error payload (`message`, `code`, `nodeId`, …) gains an optional `details` key populated from the failing Output's metadata. A gate decline uses it to deliver `{type: confirmation_declined, reason, declined_by, declined_at, interrupt_id}` so error-edge consumers can distinguish "the operator said no" (and by whom) from an ordinary failure. Additive: payloads without details are unchanged (ERR-7).
- **A failed tool job is always marked error-routed** (`flowdrop_runtime`)
    - A tool failure is handled by construction — it is delivered to the consuming agent as a model-recoverable error result — but the job itself carried no record of that, so a run recovered after a crash could read the failed tool job as unhandled and fail retroactively. Tool jobs now stamp `error_routed` on failure, aligning them with the graph plane's contract (ERR-9).
- **Re-invoking a tool supersedes its interrupted predecessor** (`flowdrop_runtime`)
    - When a consumer invokes the same tool node again while a prior invocation sits interrupted (declined and retried, or asked again with new arguments), the stale interrupted tool job is now cancelled. Previously it lingered and kept the finished run reporting `paused` forever.

## [2.0.0] - 2026-08-04

**The 2.x line is stable. The public API is frozen from here.** Everything the
[BC policy](docs/reference/api/bc-policy.md) promises starts at this tag — the
alphas and betas were deliberately outside it and took breaks freely.

**What made this releasable:** the `@api`/`@internal` boundary is complete. beta1
shipped with "a substantial share of production classes still declare neither", so
the surface could not be frozen. It now is: **all 679 in-scope production classes
carry exactly one of `@api` or `@internal`** — 55 annotations added across seven
module sweeps, and four surfaces stabilized and documented in the process (the
workflow launcher, the session-turn contract, workflow diagnostics, and the memory
backend). An unannotated class read as internal before 2.0.0 and no longer exists.

Nothing to run on upgrade from beta1: no schema updates, no config changes, no
behaviour changes to workflows. Coming from 1.x, see the
[Upgrade Guide](UPGRADE.md#1x-to-200) — you upgrade through **1.6.0** first.

One caveat if you maintain an orchestrator plugin outside this repo: the annotations
on the orchestrator surface are mutually inconsistent, and the BC policy records
[what we promise about it in the meantime](docs/reference/api/bc-policy.md#the-orchestrator-surface-is-annotated-inconsistently).
Nothing about that surface changed in this release.

### Changed

- **The bundled editor is `@flowdrop/flowdrop` 2.0.0** (`flowdrop_ui_components`)
    - The vendored Svelte build moves from `2.0.0-beta.11` to the 2.0.0 GA release, in step with this tag; the npm package's `latest` is now 2.0.0. 19 rebuilt bundles under `lib/flowdrop/build/`, plus the library declarations that reference them.
    - No API change on the Drupal side — the endpoints and payload contracts the editor consumes are unchanged.
- **The BC policy is written for the 2.x line** (docs)
    - It still promised stability "in the 1.x release line" while describing a 2.0 surface. It now states the promise for 2.x and dates its start at this tag, and records what the annotation sweep settled: the scope of the every-class-carries-one rule, that an unannotated class reads as internal, and the two consequences people mistake for exceptions — the concrete class behind an `@api` interface is internal, and so are the shipped node processors, whose plugin ids and ports are covered by the config rules instead.
    - Adds the deprecation message format and the PHP/Drupal floor-raise rule, both previously unstated.

### Docs

- **The `@api`/`@internal` line is drawn across every module** (all modules)
    - `flowdrop_workflow`: the diagnostics extension point is public — the context a diagnostic reads, the findings/remedies/severity it returns, the doctor's report and plan, and the mutation primitives, with the closed-vocabulary rule on `WorkflowMutationInterface` recorded since the mutator dispatches on concrete classes.
    - `flowdrop_memory`: `MemoryBackendInterface` is `@api`, so the abstract base a custom backend extends is public too, along with the exception `MemoryManager` documents itself as throwing.
    - `flowdrop_session`: the chat-turn contract is public — the options in, the handle out, and the three exceptions that distinguish a refused turn from a broken session. `InvalidTurnInputException` is now named in `executeTurn()`'s `@throws`.
    - `flowdrop_workflow_executor`: the five launcher classes already said "part of the launcher's BC surface" in prose; the tag now matches the sentence.
    - `flowdrop_chat` and the `flowdrop_runtime` tool wiring are `@internal` — container aliases on their interfaces are autowiring convenience, not a stability promise.

## [2.0.0-beta1] - 2026-08-04

**The 2.x line moves from alpha to beta.** No new features: this release exists
because the module did not actually run on the PHP version most of its audience
is on. `composer.json` advertised PHP 8.2 and CI tests 8.3, but 89 promoted
constructor properties across 50 classes were declared `readonly` beneath
Drupal base classes that use `DependencySerializationTrait` — a combination that
**fatals on any PHP below 8.4** the moment such an object is unserialized. The
declared floor is now 8.3 and the incompatibility is gone.

**Beta, not a release candidate.** The `@api`/`@internal` boundary that
[bc-policy.md](docs/reference/api/bc-policy.md) requires on every class is not
finished — a substantial share of production classes still declare neither, so
the public surface is not yet frozen and may still move before 2.0.0. Treat
anything undeclared as internal until it is annotated.

Nothing to run on upgrade: no schema updates, no config changes, no behaviour
changes to workflows.

### Changed

- **The declared PHP floor is 8.3** (all modules)
    - `composer.json` required `>=8.2` and `flowdrop_chat.info.yml` `^8.2`, but `core_version_requirement` is `^11.3` and Drupal 11.3 itself requires PHP 8.3 — so 8.2 was never actually installable, and the `readonly` fix below is verified against 8.3 as the floor rather than merely asserted. Both constraints now say 8.3, along with the four documents that repeated the 8.2 claim (`README.md`, `INSTALL.md`, `DEVELOPMENT.md`, `docs/getting-started/installation.md`).
    - No action for existing sites: any site running Drupal 11.3 already satisfies this.

### Fixed

- **The module fatalled on PHP 8.3 whenever a service-holding object was unserialized** (all modules)
    - Drupal's `DependencySerializationTrait` — used by `PluginBase`, `FormBase`, `EntityListBuilder`, `ControllerBase` and `QueueWorkerBase` — reassigns injected properties in `__wakeup()` when an object comes back from serialization. PHP below 8.4 forbids initializing a `readonly` property declared in a child class from the parent's scope, so **every one of those reassignments was a fatal `Error`**. 89 properties across 50 classes were affected: node processors, forms, list builders, interrupt handlers, expression evaluators and a queue worker.
    - **`WorkflowExecutionQueueWorker` was the sharpest case.** Drupal serializes queue items, so fire-and-forget workflow execution — the whole point of that worker — could not survive a round trip through the queue on PHP 8.3.
    - The `readonly` modifier bought nothing on these classes in either direction: the trait reassigns the property regardless, so it either no-ops (8.4) or fatals (8.3). Every affected property is an injected service on a `protected`, `@internal` surface, so no documented invariant depended on it. **Immutability on value objects is untouched** — DTOs, events, snapshots and `GraphState` (spec registry `SG-1`) are plain classes with no such parent and keep `readonly`; 933 of the codebase's 1022 `readonly` declarations are unchanged.
    - Why it went unseen: DDEV runs PHP 8.4, where the conflict does not exist, and PHPStan analyses whichever version it runs on — so `ddev phpstan` reported zero errors while CI reported 89. `phpstan.neon` now pins `phpVersion` to the full supported range (`min: 80300`, `max: 80400`) so local analysis covers both ends, and the drupal.org `phpstan` job is green rather than red-but-ignored.
- **Five StateGraph port-resolution tests errored, keeping the 2.x pipeline red** (`flowdrop_stategraph`)
    - `StateGraphMultiSourcePortResolutionTest` injects a `NullLogger` by reflection into a constructor-less orchestrator, but scoped the `ReflectionProperty` to `AbstractOrchestratorBase` when `$logger` is declared in `AbstractOrchestratorCore`. PHP only permits initializing a `readonly` property from its declaring class's scope, so all five tests errored.
    - Test-only: production wiring passes `$logger` through `parent::__construct()` correctly and was never affected. This was the sole hard failure in the `phpunit` job, which had been red since before the 2.0.0-alpha15 tag.

### Docs

- **Custom triggers: how to inject services into an event type plugin** (`flowdrop_trigger`)
    - `FlowDropEventTypeBase` extends `PluginBase`, so an event type plugin is subject to the same `DependencySerializationTrait` constraint — injected services must be `protected` and non-`readonly`. [custom-triggers.md](docs/development/custom-triggers.md) gave no guidance, while the event subscriber sample directly below it uses `private readonly` (correct there — it is a plain service with no Drupal base class), which was easy to carry upward into a plugin where it fatals. Both cases are now shown and explained.
    - `AGENTS.md`'s constructor-promotion example taught the same broken pattern and now shows the plain `protected` form, with a note on which side of the line each kind of class falls.

## [2.0.0-alpha15] - 2026-08-02

The outbound half of external integration lands: a **Call and Wait** node that
starts work on another system and pauses the run until that system calls back,
answered through a new machine-facing callback route. Alongside it,
`flowdrop_orchestration_connector` — the inbound half — is realigned so that
external invocation works end to end for the first time; **webhook push
delivery is removed from it** (see Removed: it could never fire, and polling is
now the only way to retrieve a result). Two security fixes: the SSRF guard now
survives redirects, and the new callback route is scoped by interrupt type
rather than direction.

One schema update runs on `drush updatedb`: `flowdrop_interrupt` **update_10006**
creates the `call_and_wait` node type on sites that already had this module, and
touches nothing else. **Two behaviour changes on upgrade** — an expired outward
interrupt now cancels the run it was holding open (see Changed), and a redirect
into a private or reserved range now fails the node (see Security). Both are
narrow; both are described where they belong rather than only in the spec
registry.

### Added

- **`Call and Wait` — an outbound call-and-wait node** (`flowdrop_interrupt`)
    - The inverse of the orchestration connector's inbound trigger: instead of an external platform starting a FlowDrop run, a run starts work elsewhere and waits for the result. Fire-and-forget is what `HTTP Request` already does; this is for when the answer matters and arrives later. Config is `url`, `payload`, `headers`, `timeout`, `expires_in` and `allow_internal_requests`; outputs are `response`, `interrupt_id` and `response_time`.
    - **The ordering is the design.** The interrupt is created *before* the call goes out, because the callback URL is built from its UUID — there is nothing to tell the remote until there is something to answer — and eager creation also closes the race where a fast remote calls back before the local request returns. The outbound body is `{callback_url, interrupt_id, payload}`. A call that fails to go out cancels the interrupt and rethrows as `\RuntimeException`, so it routes to the node's error edge rather than leaving the run waiting on a message nobody was asked to send; a URL refused by the SSRF guard creates nothing at all.
    - **Every wait is bounded.** `expires_in` has no wait-forever value (a non-positive one is refused) and defaults to 3600 seconds, the message shape carries a mandatory TTL, and the handler always stamps it — so a remote that goes silent yields a cancelled run rather than a permanently paused one (see the expiry entry under Changed). The `external_call` interrupt handler is **operational, not human**: it does not implement `HitlInterruptHandlerInterface`, so the wait never appears in the interrupt inbox where an operator could hand the workflow a fabricated response as though the remote had sent it. `resume()` passes the callback body through verbatim — only the workflow author knows the remote's contract.
    - Ships the `call_and_wait` node type as config, so the node is placeable in the editor. `flowdrop_interrupt` **update_10006** creates that one config item on existing sites if it is absent, reading it from the module's `config/install` — it is scoped to that single node type, so a site that deliberately deleted `confirmation`, `delay` or `rate_limit` does not get them back. Idempotent and safe to re-run; customised node types are untouched. Registered as INT-20.
- **A machine-facing interrupt callback route** (`flowdrop_interrupt`)
    - `POST /api/flowdrop/interrupts/{interrupt_id}/callback` with body `{"value": …}` — the same key and the same manager call as the human resolve route. That route requires a session-bound CSRF token, which a machine caller cannot obtain (a basic-auth POST there is a flat 403), so an outbound call-and-wait had nothing to be answered by. The callback route drops the token requirement, and `options._auth: ['basic_auth']` is what makes dropping it safe: no cookie-authenticated browser authenticates here, so there is no session for a forged request to ride.
    - Authorisation is a new **`resolve flowdrop interrupts via callback`** permission plus the unguessable interrupt UUID. It is deliberately not satisfied by `resolve own/any flowdrop interrupts` and grants neither: a service account answering an outbound call gains no inbox. Unknown UUID is 404, an interrupt that is not an `external_call` is 409, and pending-ness and expiry are the manager's own checks surfacing as 409 — so a replayed callback never resolves twice. A missing `value` is a 400 raised before the lookup, so a malformed request reveals nothing about which UUIDs exist. Registered as INT-19.
- **A status-report warning when the callback route has no authentication provider** (`flowdrop_interrupt`)
    - The callback route lists `basic_auth` as its only `_auth` provider, but the module does **not** depend on `drupal:basic_auth` — a hard dependency would switch an authentication provider on site-wide for the human-in-the-loop majority that never calls the route. Without that module nothing resolves the provider, the request stays anonymous, the permission check fails, and every callback is a 403 with no log line naming the cause; the run then waits out `expires_in` and is cancelled. `hook_runtime_requirements()` now raises a warning on the status report naming the module and the consequence.
    - It is gated on the **grant, not the install**: it appears only once some role explicitly holds `resolve flowdrop interrupts via callback`, which is the deliberate act of provisioning the service account and the first moment the missing provider can bite. An admin role's implicit hold does not count. Runtime phase only, so it never blocks an install or an update. Registered as INT-21.

### Changed

- **An expired outward interrupt now ends the run it was holding open** (`flowdrop_interrupt`)
    - An outward interrupt is the only thing that can resume the pipeline that created it, so once the sweeper expired it the resume key was gone: nothing resolved it, nothing called the resumer, and the pipeline sat `paused` forever — never terminal, never announced, invisible to everything that reports on finished runs, the orchestration poll included. `InterruptExpiredEvent` had no subscriber at all. `ExpiredInterruptPipelineReaper` now cancels the owning pipeline's still-active jobs, marks the pipeline cancelled and announces it like any other terminal outcome.
    - **This is a behaviour change on upgrade, for one case.** Interrupts default to no expiry, so an open-ended human-in-the-loop prompt is never swept and never reaches this path — but a workflow author who explicitly set a TTL on a HITL node previously got a pipeline left `paused` when it lapsed and now gets a **cancelled** run. If a lapsed prompt was being treated as "still waiting, resume it later", it no longer is.
    - Two exclusions carry the change. *Outward only:* an inward Cancel/Pause signal acts on a pipeline it does not own, and a lapsed request is a request that went unanswered, not a run that ended — expiring one must never kill a healthy pipeline. *Non-terminal only:* a run that already recorded an outcome keeps it, and no second announcement fires. Failures are logged, never thrown, so one bad pipeline cannot abort the sweeper mid-backlog. Registered as INT-18; closes the hole OCX-8 carried.
- **The external invocation payload is flat, and `pipeline_mode` is honoured** (`flowdrop_orchestration_connector`, `flowdrop_trigger`)
    - The connector hand-rolled its initial-data envelope and keyed the trigger data by node id, so the payload arrived at `data.{nodeId}.payload` while `OrchestrationTrigger::getOutputSchema()` advertised `data.payload`. A workflow wired against the documented path silently got nothing, and the path that did work embedded the node id — so renaming the trigger node broke every downstream expression. Invocations now build through `OrchestrationRequestBuilder::buildInvokeRequest()`, the same entry point the entity, form and cron triggers use, and the payload lands at **`data.payload`** as advertised.
    - **Rewire against `data.payload` if a workflow reads the node-id-keyed path.** That path was never the documented one, but it is the one that worked, so it is the one an existing workflow is likely to be using.
    - Two fixes fall out of the same change: `orchestrator_settings.pipeline_id` / `pipeline_mode` are honoured via `determinePipelineId()` (the pipeline id used to be hardcoded, so `reuse` and `singleton` were silently ignored), and the poll response's `input_data` populates, because the poll reads `$inputData['payload']` — correct for the flat shape all along. Registered as OCX-1 and OCX-4.
- **`execution_id` is the pipeline entity id on every engine** (`flowdrop_orchestration_connector`)
    - The engines disagreed: the pipeline engines returned the pipeline entity id, while the asynchronous engine returned a synthetic request id (`pipeline_<workflow>_<uniqid>`) and put the entity id in `metadata.pipeline_id`. The poll response identifies runs by the entity id, as `pipeline_id` — so a platform that kept `execution_id` as its correlation handle, which is the obvious reading and the whole basis of the async round trip, could start a run and never match it to its result. The entity id is now republished as `execution_id` whenever the run has one. Runs with no pipeline entity are left alone; they appear in no poll either, so there is nothing to correlate against. Registered as OCX-7.
    - The in-memory `flowdrop_runtime:synchronous` orchestrator persists no pipeline entity, so a run on it can never be polled. A trigger configured for it is now logged and run on `synchronous_pipeline` instead, rather than silently producing a run no caller can ever observe.
- **Orchestration trigger conditions are schema-valid, and live under `conditions.custom`** (`flowdrop_orchestration_connector`)
    - `flowdrop_trigger.conditions` is a closed mapping, and this module wrote four undeclared keys straight into it — `description`, `payload_schema`, `required_fields`, `response_mode` — so an installed orchestration trigger produced four config-schema violations. Strict config-schema checking is on by default in kernel and functional tests, which is the likely reason this module had no test coverage at all; `drush cim` does not validate strictly, which is why it went unnoticed in manual use.
    - The two keys that are actually read move under **`conditions.custom`**, the mapping's declared `type: ignore` extension point. `description` and `response_mode` are dropped — neither had a single read site. **No update hook ships for this**: an orchestration trigger configured before this release keeps its old keys, which are no longer read and still do not validate. Re-save the trigger configuration to move them. Registered as OCX-5.
- **`flowdrop_orchestration_connector` declares the modules it actually uses**
    - It referenced `Drupal\flowdrop` (the node-processor attribute, ConfigEdit DTOs) and `Drupal\flowdrop_pipeline` (`PipelineStatus`, the pipeline entity interface) while declaring neither, relying on them arriving transitively through `flowdrop_runtime`. Both are now declared in `.info.yml`, so the dependency graph matches the code. No new code arrives on a site as a result — these modules were already installed for the connector to have worked at all.

### Removed

- **Webhook push delivery** (`flowdrop_orchestration_connector`) — **it never fired; polling is now the only way to retrieve a result**
    - `PipelineEventSubscriber`, its service definition and every trace of the webhook flow in the module's documentation are gone. The subscriber listened on `RealTimeBroadcastEvent`, which **no entity-backed orchestrator emits**, and the one engine that does emit it (`flowdrop_runtime:synchronous`) persists no pipeline entity — so the pipeline lookup failed and the subscriber returned silently, every time. There is no version of this module in which a registered webhook was ever delivered.
    - **Read this if you registered a webhook.** The module's own README used to document `POST /orchestration/webhook/register` with a `webHookUrl` for FlowDrop results, and this module is marked `lifecycle: stable`, so that instruction was reasonable to follow. It did nothing: no `workflow.completed` or `workflow.failed` callback was ever sent to that URL. If a platform-side integration is waiting on one, it has been waiting since it was built. **Switch it to polling** — `POST /orchestration/poll`, which returns every *terminal* run (cancelled included, see below) and is scoped to externally invoked runs only. Unregister the webhook on the platform side; nothing on the Drupal side holds it.
    - It was removed rather than repointed at `PipelineCompletedEvent`. Making push delivery *reliable* means owning timeouts, retry, backoff and dedup, and this module is an adapter — delivery semantics belong to the platform. It would also couple the module to `@internal` runtime event shapes. Polling reads persisted pipeline entities, so it cannot stall a caller and survives changes to the execution engine. Recorded as OCX-2.

### Fixed

- **Polling served other triggers' runs, and never reported a cancelled one** (`flowdrop_orchestration_connector`)
    - Two defects in one query. *Scoping:* the poll selected pipelines by the mere presence of `trigger_config_id` in `input_data` — a key cron, entity and form triggers set too — so a poll served their runs, `output_data` included, to any external platform. Measured on a dev site: a poll for FlowDrop pipelines returned a `cron_test` run with its full output. Scoping is now on a **positive** `source` marker that only externally invoked runs carry. *Completeness:* the status filter was `[Completed, Failed]` while `PipelineStatus::terminalStatuses()` is `[Completed, Failed, Cancelled]`, so a cancelled run reached a terminal state that appeared in no poll and a caller waiting on it waited forever. Registered as OCX-3 and OCX-8.
- **The poll marker had two independent definitions** (`flowdrop_orchestration_connector`)
    - The value written into `input_data` was a bare literal `"orchestration"` hardcoded in the invoke event type, with no reference to `InvokeTriggerService::SOURCE`, the constant the poll subscriber matches against. Two literals had to agree or polling silently returned nothing, forever, with no error anywhere — and a second, inert copy in the orchestration *options* (which configure the orchestrator and never reach `input_data`) made it look as though the marker were set in two places on purpose. The writer now references the constant, the inert copy is removed, and a new round-trip test drives `invoke()` through to a persisted pipeline and then fires a real poll. Registered as OCX-3.
- **A first poll could exhaust memory** (`flowdrop_orchestration_connector`)
    - Both poll handlers were unbounded: `onPollId()` applied its `id > lastId` condition only when the caller sent a non-empty numeric id, so a *first* poll selected every terminal pipeline the site had ever run, `loadMultiple()`d all of them, and then discarded most in PHP. `onPollTimestamp()` had the same shape for `timestamp: 0`. On a site with real history that is an OOM, not a slow query. Both queries are now `range()`-bounded to one 50-row page.
    - Paging is sound rather than truncating because two things guarantee the caller can always walk to the end. *The cursor is never split:* completion timestamps are not unique, so the sort is `completed` ASC then `id` ASC — a total ordering — and a page whose last row shares its `completed` value with rows outside it is extended to cover the whole group. *A page is never empty while rows remain:* the externally-invoked marker cannot be a query condition (`input_data` is a `string_long` JSON document), so the guard runs in PHP and a page can filter down to nothing; the handlers keep paging until something is emitted or the result set is genuinely exhausted, so an empty response now means an empty backlog and nothing else. A large backlog may take several polls to drain; nothing is dropped on the way. Registered as OCX-9.
- **`update_10006` no longer resurrects deleted node types** (`flowdrop_interrupt`)
    - As first written the hook backfilled the `call_and_wait` node type by calling `installDefaultConfig()`, which re-creates *every* item under the module's `config/install` that is absent from active storage. That is harmless for customised config and wrong for deleted config: an operator who deliberately removed `confirmation`, `delay` or `rate_limit` had it silently restored by an update hook about an unrelated node type. The hook now reads exactly one file and creates exactly that one entity when it is absent. Only relevant to sites that ran a pre-release build of this release.

### Security

- **The SSRF guard now survives redirects** (`flowdrop`, `flowdrop_interrupt`)
    - `HTTP Request` and `Call and Wait` validate the URL the workflow author typed and pin the request to the address it resolved to — but Guzzle follows up to five redirects on its defaults and the pinning binds the **first** host only. A public endpoint answering `302 Location: http://169.254.169.254/latest/meta-data/` therefore walked straight past a guard that had already reported success, and `allow_internal_requests: false` was a promise the module could not keep. Every redirect target is now re-validated, through Guzzle's `on_redirect`, before the hop is taken.
    - **Behaviour change:** a redirect onto a private or reserved address is refused where it previously returned a response, surfacing as a node error and routing down the error edge like any other node failure. On a `Call and Wait` node a mid-flight refusal is a failed outbound call, so the interrupt is cancelled and the run does not pause. Redirects between public hosts are followed exactly as before — hops are re-validated, not refused — and nodes with `allow_internal_requests: true` are entirely unaffected, per-hop check included. A workflow that legitimately relied on being redirected into the private network must set that flag.
    - The rest of the posture is now stated rather than inherited: max 5 hops, non-strict (a 301/302 on a POST degrades to GET, as browsers do), no referer forwarded, and hop protocols held to `http`/`https` so the scheme check cannot be sidestepped mid-chain.
    - One residual window is documented rather than claimed closed: a hop's hostname is resolved for the check and resolved again by the client for the request, because there is no per-hop `CURLOPT_RESOLVE` — so per-hop DNS rebinding remains possible where the initial request's pinning excludes it. Registry rules NET-1..NET-3.
- **The interrupt callback route is scoped by interrupt type, not by direction** (`flowdrop_interrupt`)
    - Only affects sites running a **pre-release build** of this release that had already enabled the callback route; the route is new in this release and shipped correct. As first written, the callback action guarded only on `InterruptDirection::Outward` — but every human-in-the-loop shape (`confirmation`, `choice`, `text`, `form`, `schema_form`) is stamped outward too, so a service account holding nothing but `resolve flowdrop interrupts via callback` could answer a human's approval prompt over basic auth and resume the run as though a person had approved it. That is precisely the grant the permission's description promises not to include.
    - Direction was never the right axis. The guard is now on **type**: only `InterruptType::ExternalCall` — the one shape a remote system was invited to answer — is resolvable through this route, and everything else is a 409 naming the type it actually is. The direction check is kept *behind* the type check as defence in depth, since nothing at the storage layer forbids an inward-stamped `external_call` row, and it keeps its own wording so each refusal still states its true reason. Registered as INT-19.

## [2.0.0-alpha14] - 2026-08-01

A single-fix release, out one day after alpha13 because that release is what
broke this. Upgrade straight from alpha13 if you declare any workflow input
port — `mixed` is the port editor's default type, so this is more likely to
affect you than the one-line summary suggests. No schema updates, no
`post_update` hooks, no configuration changes.

### Fixed

- **A `mixed`/`any` input port refused every structured value at the launch and session-turn doors** (`flowdrop_workflow`)
    - Regression in **2.0.0-alpha13**, which introduced the shared `WorkflowInputChecker` behind both doors. It classifies each declared port type via `SchemaFragmentChecker::kind()`, whose `match` had arms for integer/number/boolean/json and a `default => 'string'` — and no arm for `mixed` or `any`. Those types therefore checked as `string` (`is_scalar()`), so passing an array or NULL to a port that declares *no constraint at all* was refused with `expected mixed, got array` before a pipeline was created.
    - An unconstrained port is precisely where a caller passes a map — a per-run variables bag, an arbitrary payload — so alpha13 closed the door on the one type whose purpose is to leave it open. **This was not an exotic opt-in type: `mixed` is the *default* `dataType` in the port editor's closed enum (spec-registry DYN-2), so a port whose author never picked a type explicitly is a `mixed` port.** The break therefore sat on the default authoring path, not off to one side of it. It only bit on non-scalar values, though — a `mixed` port fed a string kept working, and a workflow declaring no inputs was untouched, which is why it survived the alpha13 release and why the blast radius reads smaller than it is.
    - **The runtime never agreed with the boundary.** `ParameterResolver::validateValue()` short-circuits validation on `mixed`, `isValidType()` has an explicit `'mixed' => TRUE`, and `ToolParameterScope::normalizeForModel()` drops `mixed`/`any` when emitting JSON Schema because omitting `type` is the standard "any type" form. FlowDrop's own nodes declare these ports (`flowdrop_memory`'s buffer/read/write). So this was a missing case, not a policy: the same value the run accepts was refused on the way in, and a port's declared type meant two different things depending on which side of the door you stood.
    - `mixed`/`any` now check as a kind of their own that matches every value. The waiver is scoped to `type`: an `enum` on a `mixed` port is still enforced, the other declared types still refuse mismatches, and an unknown/custom type still falls through to the scalar-only `string` default. Pinned at **both** doors — `WorkflowLauncherTest` and `SessionTurnApiInputContractTest` — since API-2 makes them share one checker, and coverage on one side would not have caught a regression on the other. Spec-registry **MAN-16** amended accordingly; **OPEN-7b** re-scoped, because this settles the value-check reading of `mixed`/`any` and a future save-time compatibility matrix must not contradict it.

## [2.0.0-alpha13] - 2026-07-31

Credentials stop being stored in workflow config, plus three issue-queue fixes
and a repair of three editor features that were dead against live routes (RUN,
session reset, operator signals). Several `post_update` hooks run on
`drush updatedb`: the playground `auto_run` one only fills in a key that was
never set, so an explicit choice is preserved, and the rest strip configuration
keys that no code ever read (see Removed). One schema update
(`flowdrop_interrupt` update_10005) adds an index.

### Added

- **Secret references in node configuration** (`flowdrop_runtime`, `flowdrop_job`, `flowdrop_workflow`)
    - A credential typed into node config — an HTTP Request `Authorization` header, most obviously — was stored in plaintext twice over: workflows are config entities, so it reached `drush config:export` output and then git, and `JobGenerationService` copied the merged config into `job.metadata` on every run. The job and pipeline APIs serve that metadata verbatim under `view any flowdrop_job` / `view any flowdrop_pipeline` — permissions well below workflow authoring — so a role granted only "can look at pipeline runs" could read every credential on the site.
    - Authors now write `${{ secrets.NAME }}` instead. The reference is what is stored, so there is nothing to redact and the exposure above closes on its own; the value exists in memory for one node execution. A token usable in any string rather than a typed secret field, because a typed field cannot reach inside free-form JSON like a headers map, and because whether a value is sensitive is business logic no plugin author can know.
    - **Substitution is gated on provenance, not on the parameter.** It runs on the resolution cascade's config and default sources, never on runtime input — so a reference arriving in an upstream node's output, a webhook payload, or a tool parameter an LLM chose stays literal text. Resolving over the assembled `ParameterBag` instead would lose provenance and open three paths that reach it while bypassing the connectable/exposed checks: internal `__` params, dynamic input ports, and a runtime value overriding config. `resolveValue()` therefore returns its source alongside the value; `ParameterResolverSecretProvenanceTest` pins all three.
    - Storage stays with [Key](https://www.drupal.org/project/key) (config, file and environment providers) as a **soft dependency** — a site without it leaves references as written and runs unchanged. An administrator allowlists each resolvable key at `/admin/flowdrop/config/secrets`; the list starts empty, because a reference lets an author *use* a credential they cannot *read*, and without the gate "can edit a workflow" would quietly mean "can spend anything the site holds". An unresolvable reference **fails the node** rather than substituting empty and sending a half-formed credential to a third party; not-allowlisted and does-not-exist fail identically so the error cannot enumerate the key store.
    - Two supporting leak fixes: the per-parameter debug log ran for every parameter of every node on every execution and would have written substituted values to watchdog continuously, and resolved values are scrubbed from job `input_data`/`output_data`/`error_message` on write — applied at the entity setters rather than the dozen orchestrator call sites, since one missed site is a leaked credential. Scrubbing is exact-match against the values actually substituted, not a heuristic.
    - Author-facing guide: `docs/guide/secrets.md`. Runtime semantics: `docs/development/parameter-resolution-truth-table.md`.
- **"Show Pipelines" operation on the workflow list** ([#3589740](https://www.drupal.org/project/flowdrop/issues/3589740), `flowdrop_workflow`)
    - The per-workflow pipeline listing was reachable only as a local task inside the editor, leaving a workflow's runs two navigations from the row that owns them. The operation defers to the route's own access check, which is gated on pipeline view access independently of workflow access.

### Changed

- **Expression *errors* fail the node and route to its error edge** (`flowdrop_node_processor`)
    - The four processors that evaluate author-written expressions handled a broken expression four different ways: Data Mapper aborted the node, Data Extractor turned the failure into a normal-looking result, Data Shaper and Prompt Template let the raw engine exception escape past error routing. They now all do the same thing — an expression the engine cannot evaluate (an invalid path, an engine error, a Twig syntax error) fails the node, so the failure routes down the node's `error` edge where one is wired, and fails the run where none is.
    - **Scope is errors, not empty results.** An expression that evaluates cleanly and simply matches nothing is not a failure and never was: Data Extractor's **Default Value** config and its `success` output behave exactly as before — the default is still delivered and `success` is still `FALSE` when no non-NULL match is found. What changed for that node is only that a genuine *error* no longer arrives disguised as a `success: FALSE` result carrying the default.
    - Data Shaper and Prompt Template move the other way and get *softer*: a template or mapping error that previously escaped as a raw exception is now a routable node failure, so an error edge can catch it.

- **A malformed request body is a 400 on every JSON API door** (`flowdrop_playground`, `flowdrop_chat`)
    - Three doors disagreed with the other six about what a bad body means. Creating a playground session decoded its *optional* body by hand and tolerated anything: malformed JSON, a scalar instead of an object, or a payload of any size all silently became "no options", so the session was created as though nothing had been sent. Sending a playground or chat message did use the shared decoder, but wrapped it in a `try` whose only handler was a catch-all, and since the decoder reports a bad body by throwing, every malformed message came back as a 500 "failed to process" — a server error for a client mistake.
    - All three now answer 400 with the specific reason (`Request body contains invalid JSON`, `must be a JSON object`, `exceeds the maximum allowed size`), and the 8 MiB size and 63-level nesting bounds that guard every other door now guard these too.
    - **An absent body is still fine where it always was.** Creating a session without a body, or with `{}`, is unchanged — the optional-body case is handled ahead of the decoder rather than by tolerating garbage inside it. Only bodies that were actually sent and are actually invalid change outcome: previously a 201 or a 500, now a 400.

- **Config-form field ordering is `x-config-order`; `x-display-order` is deprecated** (`flowdrop_node_type`, `flowdrop_node_processor`)
    - Two nearly identical schema keys ordered two different things: `x-port-order` positions a node's *ports*, `x-display-order` positioned its *config-form fields*. Writing the more obvious of the two in the wrong place validated and then silently did nothing. The config-form key is now `x-config-order`, which cannot be mistaken for the port one, and the in-tree plugin schemas use it.
    - Third-party plugin schemas do not have to move this release: `x-display-order` is still read, with the same effect it always had, and logs a deprecation warning naming the property so the plugin can be updated. When a property carries both keys, `x-config-order` wins. Support for the old spelling is removed in the next release.

- **A cancelled StateGraph run stays cancelled** (`flowdrop_stategraph`)
    - Graph state recorded only whether execution had finished, so the three ways of finishing were indistinguishable once written down: reading a checkpoint back re-derived the outcome from that flag plus the error message, and a cancelled run — no error, finished — came back as *completed*. Cancelling a run and then looking at what it left behind reported success.
    - The state now carries its outcome, the checkpoint payload stores it, and the workflow snapshot generated from it reports it instead of guessing. Stopping a run on a Cancel signal writes a final checkpoint that says `cancelled`, and that checkpoint is not resumable — a finished run is never re-entered.
    - Checkpoints written before this release simply have no status recorded, and are read exactly as they were: error means failed, otherwise finished means completed. Nothing is migrated. Continuing a conversation is unaffected in either direction — a thread's next turn is seeded with the accumulated state but not with the previous turn's verdict, so a cancelled turn does not end the thread and a new turn reports its own result.
- **Job, pipeline, session and message statuses are backed enums** (`flowdrop_job`, `flowdrop_pipeline`, `flowdrop_session`)
    - `JobStatus`, `PipelineStatus`, `SessionStatus` and `MessageStatus` were bags of string constants, which is how the six status vocabularies in the codebase drifted apart in the first place — nothing typed prevented a job status from being compared against a pipeline status, or a status string from being invented at a call site. They are `enum … : string` now, with the cases renamed to the PascalCase the coding standards require (`JobStatus::Completed`, not `JobStatus::COMPLETED`).
    - **No persisted value, JSON payload or event payload changes.** The backing values are exactly the strings the constants held, and every boundary passes `->value`, so entity fields, API responses and dispatched events are byte-identical. The set helpers stay string lists for the same reason: `PipelineStatus::terminalStatuses()`, `MessageStatus::terminalStatuses()`, `JobStatus::activeStatuses()` and `allowedValues()` still return values, so they drop straight into entity-query conditions and `allowed_values` settings. `PausedReason` is untouched — it is a reason vocabulary, not a status one, and `budgetReasons()` behaves as before. All four classes are `@internal`.
- **A finished session turn is `completed`, not `idle`** (`flowdrop_session`, `flowdrop_interrupt`, `flowdrop_workflow_executor`)
    - `idle` meant two opposite things: "created, never executed" for a fresh session, and "the turn finished" for a session released after a successful run. The workflow-executor status mapping had to translate `idle` to *Completed* to compensate, so a session that had never run once reported as finished. Releasing a session now stamps `completed` and `idle` keeps only its first meaning. A conversation cycles `running` → `completed` per turn; `completed` says the turn is over and the session accepts a fresh message, not that the conversation ended.
    - Sessions written before this release still carry `idle` meaning "turn finished", so both readers accept both values — the status mapping keeps its `idle` arm, and the synchronous sub-workflow wait accepts either. No data migration ships with this change; the dual read stays until those rows are migrated or age out. Anything reading `session.status` off the playground API or the session list sees `completed` where it used to see `idle` at the end of a turn.

- **One payload key per node-type concept: `node_type_id` and `visual_type`** (`flowdrop_runtime`, `flowdrop_session`, `flowdrop_orchestration`)
    - `node_type` in a payload meant two different things depending on which code wrote it: a node-type entity id in run results, node-status updates and assistant-message metadata, but a node's *visual* type in the per-node snapshot payload. Nothing in the payload distinguished them, so the key could not be read without knowing its producer.
    - The entity id is now `node_type_id` everywhere — the spelling job metadata and node metadata already used — and the visual type is `visual_type`. No payload writes a bare `node_type` any more. `node_id` is unchanged, and so is `node_type_id` on a node's own metadata; this change moves *towards* that name, never away from it.
    - **Both keys work this release for the two payloads that persist.** Session-message metadata and stored snapshots are read tolerantly: a row written before this release carries `node_type`, and it is read and reported under the new name, with the new name winning if both are present. Nothing is migrated and no stored row is rewritten, so an integrator reading the new key gets it for old and new conversations alike. The snapshot fallback is removed once pre-2.x snapshots have aged out; the message one stays until those rows are migrated, since conversation history does not expire on its own.

- **Signalling a pipeline that does not exist answers 404, not 403** (`flowdrop_interrupt`)
    - `POST /flowdrop/api/pipeline/{id}/signal` answered 403 with an HTML body for an absent pipeline, so an operator acting on a deleted or mistyped id was told they lacked permission. The controller's two "Pipeline not found" 404 branches were unreachable: the route's access callback returned a neutral result, which Drupal renders as 403. Every other API door in this codebase 404s on a missing entity.
    - Who may learn that a pipeline is absent stays a permission question. A caller holding `cancel any` / `pause any` (or either admin permission) now gets the 404 — they may already act on any pipeline, so its existence is no secret from them. Everyone else still gets a 403, indistinguishable from "exists but is not yours". The gate is deliberate: these routes carry no `_permission` requirement and the id may be the sequential entity id, so an ungated 404/403 split would be an enumerable existence oracle over the pipeline table.

- **The inward-signal lookup is indexed** (`flowdrop_interrupt`)
    - `findPendingInwardSignal()` filters on `(target_pipeline_id, direction, status)` and runs on every cancel, pause and resume request plus once per 100 ms per running pipeline. It was served by the single-column `direction` index — a two-value enum — so it scanned every inward row in history, resolved and cancelled included, to find at most one. A composite `(target_pipeline_id[64], direction, status)` index now leads with the selective column; measured on 3001 synthetic rows the lookup examines 1 row instead of 3001, and the gap widens linearly with signal volume.
    - Ships as a storage schema handler for fresh installs plus `update_10005` for existing ones, guarded by `indexExists()` so it is safe to re-run.

### Removed

- **Four unused edge-key constants** (`flowdrop`)
    - `EdgeKeys::IS_TRIGGER`, `EdgeKeys::IS_LOOPBACK`, `EdgeKeys::BRANCH_NAME` and `EdgeKeys::EDGE_ID` are gone. They named keys of the snake_case job-metadata edge record while sitting next to the camelCase transport keys of a different edge format, and nothing read them — which made `EdgeKeys::SOURCE_HANDLE` look like the way to write a job-metadata handle, when in fact it produced `sourceHandle`, a key the runtime never reads. `EdgeKeys` now covers only the transport edge (`source`, `target`, `sourceHandle`, `targetHandle`); the job-metadata record's key names belong to `ExecutionEdge`, its sole reader and writer. No payload key changes — both formats emit exactly what they did before.

- **The execution monitor** (`flowdrop_runtime`)
    - `flowdrop_runtime.execution_monitor` and its `ExecutionMonitor` class are gone, together with the four events only it dispatched (`MonitoringStoppedEvent`, `MonitoringNodeExecutionEvent`, `MonitoringErrorEvent`, `MonitoringWarningEvent`). Nothing ever fed it: no orchestrator, node runtime or queue worker called `startMonitoring()`, `recordNodeExecution()`, `recordError()` or `recordWarning()`, so its session table and metrics cache were always empty and the four events were never dispatched. Its one reader was the `/api/flowdrop-runtime/metrics` endpoint removed earlier this release, which is why that endpoint reported zeros.
    - It could not have worked as written in any case: sessions and metrics lived in per-request PHP arrays, so a monitor started during one request was gone by the next — timings, error counts and the performance score never survived to be read. Per-run execution facts are recorded where they persist: job and pipeline entities carry status and timing, `ExecutionLogger` writes the execution log, and the pipeline API serves both. Metrics across runs need persistent backing and a fresh design; this was not it. `MonitoringStartedEvent` stays — `RealTimeManager` dispatches it when a run begins broadcasting — and drops its unused `$session` argument. All of it was `@internal`.

- **The duplicate node-type metadata pipeline on `FlowDropNodeTypeManager`** (`flowdrop_node_type`, `flowdrop_chat`)
    - The service carried its own copy of the connectable/configurable/output derivation that `NodeMetadataResolver` owns, and the copy had drifted: it knew nothing about reserved names, so metadata built through it had no `trigger`/`tool`/`error` ports and none of the reserved config keys, it returned plain port arrays without `exposedByDefault`/`displayOrder`, it matched parameter flags loosely, and one of its three schema filters failed *open* where its neighbours failed closed. The fork is gone; `getAllNodeTypes()` now returns `NodeMetadataResolver` output — the same payload the editor's node catalog API serves — so there is one derivation of a node's ports and config schema and no way for the two to disagree. Its only consumer is the chat system prompt, which therefore now describes node types to the model accurately (reserved ports included); the two renamed keys in that payload (`node_type_id`, `supportedTypes`) are handled, and the category is reported by its machine name rather than the fork's ad-hoc pluralisation.
    - The unused CRUD and lookup methods that existed only to feed that fork go with it: `getNodeType()`, `getNodeTypesByCategory()`, `createNodeType()`, `updateNodeType()`, `deleteNodeType()`, `importFromMapping()` and `searchByTags()` had no callers in the codebase. Node types are config entities — create, update and delete them through entity storage, or through the admin UI and config import that already do. The service's constructor loses the plugin manager and logger factory and gains the metadata resolver. The class is `@internal`.

- **Never-implemented interrupt-handler decorator interfaces** (`flowdrop_interrupt`)
    - `WebhookInterruptHandlerInterface` and `QueueDelegationInterruptHandlerInterface` are gone. Both described resolution paths that were never built: no plugin implemented either one, nothing ever `instanceof`-checked them, and the generic callback endpoint the webhook interface documented (`POST /flowdrop/interrupt/callback/{token}`) does not exist. The decorator interfaces that *are* wired stay and are unchanged — `HitlInterruptHandlerInterface` (inbox + resolve form) and `ScheduledInterruptHandlerInterface` (cron sweep). An interrupt type resolved by a webhook or a queue worker is perfectly buildable today: the handler resolves through `InterruptManager::resolveInterrupt()` like the cron sweeper does, and needs no marker interface to do it.

- **Unreachable write and query surface on `WorkflowStateManagerInterface`** (`flowdrop_runtime`)
    - The interface advertised a full snapshot lifecycle — a node-status write API (`setNodeRunning()`/`setNodeCompleted()`/`setNodeFailed()`/`setNodeSkipped()`/`markNodesCompleted()`/`updateStatus()`), handover helpers (`createSnapshot()`/`initializeNodesFromWorkflow()`/`initializeFromSnapshot()`), conversation and loop writers (`addMessage()`/`updateIterator()`/`incrementIteration()`), and listing/lookup helpers (`getLatestByThread()`/`getNodeState()`/`listByWorkflow()`/`listByThread()`/`cleanup()`). Seventeen methods in all, with zero production callers: orchestrators do not report node lifecycle through this service, they assemble a `WorkflowSnapshot` themselves from the results they just produced and hand the finished snapshot to `save()`. The interface now states what the seam actually is — `computeWorkflowVersion()`, `save()`, `getSnapshot()`, `delete()`, `getSnapshotEntity()`, plus the `validateSnapshot()`/`validateDependencies()` consistency check. Snapshot *content* is written where it always was, on the immutable `WorkflowSnapshot` DTO (`create()` and its `with*()` methods), which is untouched; the in-memory thread and workflow indices that only these list methods read are gone with them. The service is `@internal`, so this is a break only for code that reached past that marker.

- **The orchestrator capability API** (`flowdrop_orchestration`, `flowdrop_runtime`, `flowdrop_stategraph`)
    - `supportsWorkflow()` and `getCapabilities()` are gone from `OrchestratorInterface`, the plugin base and every strategy. They were documented as routing gates and never were one: every implementation returned a constant (`TRUE`, or a hardcoded flag map), and no production code called either method — an override could never affect which engine runs a workflow. Orchestrator selection has always been the resolution chain (trigger settings → site settings → default), and that is unchanged. The `Orchestrator` attribute's `capabilities:` list is untouched and still meaningful — `OrchestratorHelper` reads it from the plugin definition to answer engine-selection questions (`stateful`, `synchronous_execution`); it is now the single source for those flags. Third-party orchestrators implementing the two methods keep a harmless orphan; code that called them was consulting an oracle that always said yes.

- **`validateParams()` is gone from the node-processor contract** (`flowdrop`, all processor modules)
    - The method promised per-plugin parameter validation and never delivered it: no verdict gated execution, the base implementation always returned success, and the two runtime call sites either logged the result or duplicated a check the node itself performs. Save-time workflow validation now covers what it pretended to — every config value is checked against the derived schema and every configured expression against its engine — so the method is removed from `FlowDropNodeProcessorInterface` together with every in-tree override, `NodeRuntimeService::validateNode()` and the tool invoker's pre-execution argument check (invalid tool arguments now fail inside the node and still surface as a recoverable tool error). Third-party processors that merely *implement* `validateParams()` keep working with a harmless orphan method; code that *called* it must rely on save-time validation or the node's own runtime errors.

- **The node config-validate endpoint** (`flowdrop_node_type`)
    - `POST /api/flowdrop/nodes/{plugin_id}/validate` is gone. Its verdicts disagreed with the save path: it checked submitted config against the raw plugin schema, so it flagged required-but-configurable parameters that an input edge satisfies — parameters the actual save accepts. It could not be made edge-aware without a contract change (the endpoint received only `config`, never the surrounding workflow), and the FlowDrop editor has never called it. Save-time workflow validation is the one authoritative config verdict; clients that want a pre-save check should validate the whole workflow, not one node's config in isolation.

- **The real-time status polling endpoints** (`flowdrop_runtime`)
    - `GET /api/flowdrop-runtime/status/{executionId}` (and its `/nodes` and `/details` variants), plus the `/api/flowdrop-runtime/health` and `/api/flowdrop-runtime/metrics` routes that lived on the same controller, are gone — together with the `StatusController` and the in-memory `StatusTracker` behind them. The tracker was request-scoped, so a cross-request poll always saw an empty map: any async or queued run answered with a permanent 404, which is why nothing ever consumed this surface. Live run status is served by the pipeline status API (`GET /api/flowdrop/pipeline/{id}` and `/status`), which reads persisted entity state — that is what the FlowDrop editor polls. Real-time broadcasting is unchanged: every node and execution update still fires `RealTimeBroadcastEvent` for in-process subscribers.

- **Configuration keys that nothing ever read** (`flowdrop`, `flowdrop_trigger`, `flowdrop_runtime`, `flowdrop_playground`, `flowdrop_interrupt`, `flowdrop_job`, `flowdrop_pipeline`)
    - Eighteen settings were writable, schema-validated and consulted by no runtime code — administrators changed them and nothing changed. They are gone from the schema, and each owning module ships a `post_update` that strips the key from saved configuration, so a site that had set them still validates against strict config-schema checking after `drush updatedb`.
    - Site settings (`flowdrop.settings`): `execution.max_execution_time` bounded nothing (node execution is bounded by PHP and by the orchestrator's own `timeout` option), and the whole `realtime` group (`enabled`, `polling_interval`) reached no broadcaster and no poller. Broadcasting itself is unchanged and unconditional.
    - Trigger settings (`flowdrop_trigger`): the data and logging toggles `include_form_values`, `include_form_state`, `track_login_history`, `include_ip_address`, `log_entity_changes`, `log_cron_triggers` and `min_interval`. No event subscriber read any of them, so — to be explicit about the two with a privacy reading — form values were always included in trigger data and IP addresses never were, whatever the toggle said. `min_interval` throttled nothing; `max_workflows_per_run` is unaffected and stays.
    - Orchestrator options: `enable_realtime_updates` and `log_level` on the synchronous orchestrator's trigger configuration form. They were copied into the orchestration request options and read by no engine; execution log verbosity is `flowdrop.settings` → `logging.verbosity`, which is live.
    - Playground (`flowdrop_playground`): `default_session_timeout`, `max_sessions_per_workflow` and `message_retention_days` — nothing timed a session out, capped concurrent sessions or pruned messages. Interrupt (`flowdrop_interrupt`): `default_expiration`, which was never consulted when an interrupt was created; expiry comes from the value stamped on the interrupt itself, and the `cleanup_*` and `timer_max_delay` settings are live and unchanged.
    - Job and pipeline type "defaults": `default_priority`, `default_max_retries` and `node_executor_plugin` on `flowdrop_job_type`; `default_max_concurrent_jobs`, `default_job_priority_strategy`, `default_retry_strategy` and `allowed_workflow_types` on `flowdrop_pipeline_type`. No job or pipeline was ever created from them — concurrency and priority come from the orchestration request, retry from the node's own configuration, node execution from the processor plugin manager — and the workflow-type allowlist gated no launch. Their accessors go with them (both classes are `@internal`); `execution_timeout` and `memory_limit` are untouched.

### Fixed

- **The RUN button, session reset and operator signals work again** (`flowdrop_ui_components`, `flowdrop_playground`)
    - The JS client merges endpoint groups one level deep, so a group declared on the Drupal side *replaces* the library's same-named group wholesale — an omitted key does not fall back, it disappears, the client's presence check fails, and the feature goes silently unavailable with no error anywhere. Our `workflows` group omitted `run`, so `workflowLaunchService.isSupported()` was `FALSE` and both the RUN button and the `/run` command were dead against a live route. The same trap caught the session-scoped playground page, which narrowed one endpoint by restating the whole `playground` group: `2.0.0-beta.11` added `playground.resetSession`, the seven-key block did not list it, and session reset vanished.
    - `FlowDropEndpointConfigService` now declares `workflows.run`, the complete eight-key `playground` group as the single source of truth, and a new `signals` group for operator pause/resume/cancel into a running pipeline. `PlaygroundController` overrides the one key it needs instead of the group, so keys added upstream flow through untouched. Session-pinning behaviour is unchanged. The signals group is the one served from `/flowdrop/api/…` rather than `/api/flowdrop/…`, so it carries an absolute base derived from the site root — the library's relative default drops the prefix on a site installed in a subdirectory — and is omitted entirely when no absolute root is known rather than guessing. A new test pins group completeness and the placeholder tokens the client substitutes.
    - Bundles the `@flowdrop/flowdrop` client update to `2.0.0-beta.11`.
- **Inward signals stranded on a terminal pipeline are reaped** (`flowdrop_interrupt`)
    - Accepting a signal is not observing it. The signal API accepts a Cancel or Pause whenever the pipeline is non-terminal at that instant, but the engine only notices it at a poll boundary between job iterations — so a run that finishes first, or fails before creating a single job, left the row `pending` against a dead pipeline with nothing to reconcile it. Observed in practice: a run failed at its first node in 0.001 s, so no poll boundary ever existed, and its accepted Pause signal stayed pending indefinitely. Left alone those rows accumulate, surface in pending-interrupt listings for runs that ended long ago, and make a permanent 409 `duplicate` on that pipeline avoidable only by the order of two statements in the controller.
    - A `PipelineCompletedEvent` subscriber now reaps them on the terminal announcement, after the subscribers that act on the outcome. A `paused` announcement is deliberately excluded: a pending inward Pause signal *is* that run's resume key, so reaping there would strand the run with no way back. Stateless runs have no pipeline entity and are skipped; storage failures are logged rather than thrown, since the run's outcome is already recorded. Registered as INT-17.
- **Skipped nodes no longer show as "Pending" on the live canvas** ([#3589739](https://www.drupal.org/project/flowdrop/issues/3589739), `flowdrop_runtime`)
    - A node on an untaken branch was logged as skipped and announced via `NodeSkippedEvent`, but never reported to the real-time status map — it kept the `idle` status it was initialized with. `idle` means "not reached yet", so the canvas could not tell a resolved node from a waiting one and showed the untaken branch as pending for the rest of the run. Adds a terminal `skipped` status alongside `completed` and `failed`. (The execution-details endpoint carried the same arithmetic one layer down; it has since been removed with the rest of the status polling surface — see Removed.)
- **The exposed-port picker no longer offers ports hidden on the node** (`flowdrop_workflow`)
    - The workflow form's "expose an input/output" picker listed every port a node type declares, including the ones the author had hidden on the node instance and the ones that ship hidden (a node's `error` output, most obviously). Picking one produced an exposure entry the save boundary then refused, so the only route through the form was trial and error.
    - The picker now offers only ports that are exposed on the instance, resolved through the same override-then-default chain the validator uses, so what is offered is what saves. Re-exposing a port on the node makes it selectable again. Existing exposure entries are untouched — a workflow that already targets a hidden port keeps reporting it on validation, with the same two remedies as before.
- **The job status summary in the pipeline and job APIs has one shape** (`flowdrop_pipeline`, `flowdrop_job`)
    - `job_status_summary` on `GET /api/flowdrop/pipeline/{id}` — the payload the editor polls during a run — was built in three places with two different key sets: the productive read counted `interrupted`, while the "pipeline could not be loaded" and error fallbacks left that key out, so a client's key set depended on which branch answered. All three now derive the summary from the job status vocabulary itself, so it always carries `total` plus one integer counter per status. The additional key on the fallback responses is the only payload change; nothing is renamed, retyped or removed.
    - Counting a status was also unguarded: a persisted value outside the vocabulary raised a PHP warning and added a stray key to the response. Such a value is now counted in `total`, left out of the per-status counters, and the distinct unexpected values are logged once per read — so the counters can sum to less than `total`. The job API's own `status_summary` (`GET /api/flowdrop/pipeline/{id}/job-status`) shares the same builder and guard; it previously omitted `idle`, `skipped` and `interrupted`, all statuses a job actually reaches, and warned when it met one.
- **The playground `auto_run` fix now reaches existing sites** ([#3592073](https://www.drupal.org/project/flowdrop/issues/3592073), `flowdrop_playground`)
    - Shipping `auto_run` disabled in alpha12 only changed `config/install`, which applies at install time. Both readers still fell back to `TRUE` when the key was absent, so every site whose config predates the key kept auto-executing a workflow on playground page load — the behaviour behind the assistant appearing to hang on open. The fix never reached the sites that had the problem. The fallbacks now match the shipped default, and a `post_update` sets the key only where it is missing.

## [2.0.0-alpha12] - 2026-07-27

Hardening release, three threads. **One:** the launch contract is now explicit
end to end — launch-input errors name the accepted set, supplied values are
type-checked against the workflow's schema snapshot before any pipeline work,
`wait` on an async-orchestrator workflow is refused instead of silently
ignored, and hidden output ports stop delivering (the canvas is the contract).
See `.claude/plans/launch-contract-explicitness.md`. **Two:** PHPStan rises
from level 6 to level 8 in two migrations (827 + 233 findings, all fixed at
the source, `phpstan-baseline.neon` empty) — a sweep that surfaced a dozen
real runtime bugs, fixed individually below. **Three:** the 2026-07 dead-code
audit's confirmed-dead units are removed, each with an `UPGRADE.md` migration
note. Plus two access-control fixes and a CSRF fix. No stored-format change;
one `post_update` (stategraph settings cleanup) runs on `drush updatedb`.

### Added

- **Launch inputs are validated against the workflow's schema snapshot** (`flowdrop_workflow_executor`, `flowdrop_workflow`)
    - The launchable-input surface is derived from port exposure, so the unknown-input / missing-required-input error was the only place a caller could learn what a workflow accepts — and it named nothing. Launch-input errors now append the accepted set (`Known inputs: …`, or "This workflow accepts no inputs.").
    - The launcher had promised that type mismatches raise `InvalidLaunchInputException`, but only checked names and requiredness — a string supplied to an integer port surfaced as a downstream execution error. `validateInputs()` now checks each supplied value against its stored `parameter_schema` fragment (type and enum only, no coercion) and refuses violations before any pipeline work, naming the port, expected type, and got-type. Workflows without a snapshot skip the value check rather than false-refusing. The check lives in a shared `SchemaFragmentChecker`, so the workflow form's example validation and the launch boundary share one type semantics.
    - `WorkflowSchemaResolver::resolveInputs()` gains a `$strict` flag: strict throws on an unresolvable input name, lenient (default) logs a warning instead of dropping the key silently. `WorkflowLauncher` resolves strictly — its own validation already refused undeclared keys, so a resolver throw there means the two contracts drifted and should fail loudly. The session path stays lenient and gains the warning trail.
- **YAML-fixture conformance suite for the engine's port and topology semantics** (`flowdrop_runtime`)
    - An executable truth table: 21 fixtures (workflow definition + launch inputs + expected node outputs/statuses) run through the real launcher, validator and runtime, covering the parameter-resolution precedence chain, the exposure cascade in both directions, trigger-vs-data activation, OR/exclusive source semantics and loopback exclusion. Fixtures execute against dedicated stub processors, so expectations pin engine behavior, not shipped plugin behavior. A red fixture means fix the engine or consciously change the contract — never quietly adjust the fixture.
- **`ddev phpunit-parallel`** — wraps core `run-tests.sh --concurrency` (one process per test class, isolated DB prefixes); the full suite drops from ~5 min to under 2. `--quiet`, `--dots` and `--progress` output modes. Stricter than the serial runner: `failOnWarning=true`, so PHP warnings in production code fail a class even with green assertions (which promptly caught one — see the pipeline dependency-graph fix below). Docs now prescribe it for full-suite runs.

### Changed

- **Hidden output ports no longer deliver values** (`flowdrop_runtime`, plus 18 shipped ports flipped visible)
    - `exposed_by_default` is the default of the instance-level exposure toggle — one flag, one meaning, resolved instance ports → type default → TRUE. A port whose effective exposure is FALSE does not exist on that node instance: not wireable (validator R7), not delivering, not persisted. `filterUnexposedOutputs()` was the single place in the engine that resolved the cascade and then overrode the answer with a hardcoded TRUE, letting canvas-hidden output values leak into unified output, job records, checkpoints and tool results.
    - The strip is safe now where it wasn't in alpha10: engine control channels (`state_update`, `active_branches`) are `CONTROL_OUTPUTS`-protected, the interrupt/timer resume path reads its data upstream of the filter, and R7 guarantees no valid workflow wires a hidden port without an instance reveal — which survives the strip. No migration: absent wiring means absent usage.
    - Consequently, 18 shipped output ports whose value drives control flow now ship visible — the `success`/`status`/`error_message` family (`workflow_executor`, `workflow_results_retriever`, `entity_query`), `http_request.status_code`, the conversion success flags (`json_to_data`, `data_to_json`, `html_to_markdown`, `data_extractor`), `data_shaper.valid`/`errors`, `tool_invoke.ok`, and `memory_read`/`memory_read_raw.found`. Provenance echoes and audit trails deliberately stay hidden — that retention saving is the point of the strip. Install-config only: existing sites keep their imported node type config.
- **`wait: TRUE` on an async-orchestrator workflow is refused, not ignored** (`flowdrop_workflow_executor`)
    - It used to queue anyway with only a server-side log notice — the caller who asked to wait got `status: running` with idle jobs, which every first integration tripped over. An option named `wait` must be honored or refused: the launcher now throws `WorkflowLaunchException` before any pipeline work, telling the caller to drop `wait` or the author to declare a synchronous orchestrator. No production caller hits this path.
- **PHPStan raised to level 8; production baseline stays empty** (`flowdrop`, all submodules)
    - Two migrations (6→7: 827 findings in five waves; 7→8: 233 nullability findings), every finding fixed at the source — type guards, narrowing, DTO-typed boundaries — never by baselining. Alongside the type work, four `method_exists()` duck-typing boundaries (workflow compiler, session/executor pipeline access, trigger form events — the last on a hot path running on every form submit site-wide) now type against the real interfaces, and plugin managers declare what `createInstance()` returns. The genuine bugs the sweep surfaced are listed under Fixed.
- **The runtime health endpoint reports only what it can observe** (`flowdrop_runtime`)
    - `getHealth()` hardcoded two services as operational (both now removed) and a fictitious `"1.0.0"` version. A health check that cannot fail misleads operators during an incident; it now reports that the module answered, plus PHP process facts.

### Fixed

- **Snapshot viewing enforces ownership** (`flowdrop_runtime`)
    - The snapshot view route was gated by a bare permission requirement, so "view own" holders passed the route check for *any* snapshot id and entity access never ran — exposing other users' node outputs and initial input. The route now runs `_entity_access`. The list API had the same hole one layer down (the snapshot entity type has no query-access handler, so `accessCheck(TRUE)` scoped nothing); list and count queries now carry an explicit uid condition for users without an any/administer permission. A kernel test pins both surfaces.
- **State-changing pipeline operations are no longer GET links** (`flowdrop_pipeline`)
    - generate-jobs, clear-jobs and rerun mutated state on a plain GET — forgeable cross-site and triggerable by any prefetcher. All three are now `ConfirmFormBase` forms: GET renders the confirmation, the mutation runs on the token-protected POST. The "Regenerate Jobs" button is dropped — it was a mislabeled duplicate of Clear Jobs that never regenerated anything.
- **The playground no longer auto-runs workflows on page render** (`flowdrop_playground`)
    - Rendering a playground page must not start a workflow execution by itself; `auto_run` now ships disabled. Sites that want the old behavior can opt back in.
- **A single bad queue item no longer halts every pipeline in the queue** (`flowdrop_runtime`)
    - The queue worker classified failures by exception-message keyword sniffing: any engine `\RuntimeException` — the documented error-routing type — was "permanent" and threw `SuspendQueueException`, halting every other pipeline for the rest of the cron run; "timeout"/"connection" messages requeued with no attempt counter; the fall-through silently consumed the item, leaving its pipeline RUNNING forever. Replaced with a bounded policy: broken items are logged and consumed, database-layer failures re-queue with an attempt counter capped at `MAX_ATTEMPTS`, and past the cap — or for any other throwable — the pipeline is marked FAILED so it reaches a terminal state.
- **Declared input names win over the node-id pass-through** (`flowdrop_workflow`)
    - `resolveInputs()` checked the node-keyed pass-through before the manifest lookup, so a declared input whose name collides with a node id was hijacked as raw initialData whenever the value was an array. Precedence flipped: declared names resolve first. The pass-through is also pinned as an internal contract for trusted callers — the launcher refuses undeclared keys before the resolver runs, covered by a test so the guard cannot erode.
- **Trigger edges are classified by exact suffix, not substring** (`flowdrop_workflow`)
    - `WorkflowEdgeDTO::fromTransport()` detected trigger edges with `str_contains('-input-trigger')`, misclassifying any target port whose name merely starts with "trigger" (e.g. `trigger_mode`). Handle parsing now routes through the shared `EdgePortClassifier`.
- **Log volume at default site settings roughly halves** (`flowdrop_runtime`, `flowdrop`)
    - Every broadcast wrote two log entries (debug before dispatch, info after); only the richer post-dispatch line remains, at debug. The Logger *node* shipped defaulting to `debug` — invisible at default log settings and disagreeing with its own plugin schema default — and now defaults to `info`. The settings form warns that Debug verbosity persists complete node inputs and outputs, including sensitive values, to the database log.
- **Write-only stategraph settings removed** (`flowdrop_stategraph`)
    - `checkpoint_retention`, `checkpoint_retention_days` and `debug_mode` were never read from module config (checkpoint pruning was never implemented; debug mode is a per-workflow orchestrator setting). Removed from install config and schema; a `post_update` clears them from existing sites. Only `max_iterations` remains.
- **Runtime no longer imports interrupt types from above its layer** (`flowdrop_runtime`, `flowdrop_orchestration`, `flowdrop_interrupt`)
    - `flowdrop_runtime` imported interrupt entity/exception types while `flowdrop_interrupt` depends on runtime — circular, undeclarable in info.yml, working only because `instanceof` tolerates unloadable classes. Two `@api` contracts in the base orchestration module (`PersistedInterruptInterface`, `InterruptEntityCarrierInterface`) complete the soft-coupling design; runtime now types against orchestration only.
- **Data-operation edge cases surfaced by the PHPStan migration** (`flowdrop_node_processor`, `flowdrop_memory`, `flowdrop`, `flowdrop_orchestration`, `flowdrop_job`, `flowdrop_pipeline`)
    - Aggregating a column absent from every row fataled (`min()`/`max()` on an empty array); the median indexed sorted values with a float offset for odd counts; the mode passed floats to `array_count_values()`, which skips them with a warning, so a float series had no mode at all. A malformed split pattern (`preg_split()` FALSE) and unrepresentable `json_encode()` input (recursion, NAN) now produce named placeholders instead of fatals or empty messages.
    - A corrupt stored public key or truncated signature now returns an *untrusted* verdict from bundle verification instead of letting a `SodiumException` fatal escape; a wrong-sized signing key names the misconfiguration.
    - Generated pipeline IDs (`pipeline_{workflowId}_{time}`) collided when the same workflow ran twice within one second; IDs are minted in one place with a random suffix.
    - The job entity's admin-permission bypass now skips when the entity type declares none; the memory backend verifies the configured cache bin actually resolves to a cache backend before assigning it; imported bundle exposure entries with array values no longer fatal validation (coerced, reported against their own index); dependency-graph nodes that produce no job (e.g. notes) no longer raise an undefined-array-key warning.

### Removed

All confirmed dead by the 2026-07 multi-agent audit (three-lens adversarial
verification, catalog in `docs/`), each with an `UPGRADE.md` migration note.
The `@api` interfaces among them are removed at the 2.0.0 major boundary.

- **`ErrorHandler` and `DataFlowManager` services** (`flowdrop_runtime`) — ~1,100 lines registered with no consumers, carried dead through two PHPStan migrations. Their never-dispatched companion events (`ExecutionErrorEvent`, `BatchExecutionErrorEvent`) go too. `DataFlowException` stays (live parent of `NonSerializableOutputException`).
- **`InMemoryJobStorage`/`InMemoryJob`** (`flowdrop_runtime`) — ~900 lines, registered private and untagged, injected nowhere. The sibling in-memory *pipeline* storage carries the collector tag and stays.
- **The never-implemented `flowdrop_iterator` seam** (`flowdrop_runtime`) — `IteratorExecutorInterface` had zero implementations; the only reachable behavior of the whole pathway (special node type, compiler support, optional injection) was an `OrchestrationException`. Loops are served by the stategraph `foreach` node.
- **Legacy iterator triad and `loop_control` processors, and `ArrayIteratorHelper`** (`flowdrop_stategraph`) — `iterator_start`/`iterator_next`/`iterator_collect` had zero fan-in and no shipped node types; all superseded by `foreach`, which handles initialize/advance/collect in one processor via `IteratorState` and loopback edges. The helper's solely-owned `IteratorHelperInterface` (`@api`) and `IteratorExhaustedException` go with it.
- **Unused interrupt persistence service** (`flowdrop_interrupt`) — registered private, injected nowhere; interrupt state is persisted through `InterruptManagerInterface`. Its solely-owned `InterruptPersistenceInterface` (`@api`) is removed; consumers are pointed at `InterruptManagerInterface`.
- **Five unused SDC components** (`flowdrop_ui_components`) — `schema-form`, `button`, `content-card`, `flowdrop-logo`, `search-toolbar`: zero render references in FlowDrop or its downstream consumers. The README advertised them as design-system API, hence the `UPGRADE.md` note. The `flowdrop-logo.svg` asset used by `BarePageRenderer` is untouched.
- **Unused `Permissions` constants class** (`flowdrop_node_type`) — zero references repo-wide; sibling modules keep their own (used) constants classes.

## [2.0.0-alpha11] - 2026-07-26

Feature release. Consolidates workflow routing onto one mechanism — named
branches — after a loop-guard bug opened into two findings of the same shape:
`data.condition` edge expressions honoured by only one of two executors, and
an editor type checker whose undeclared types were compatible with nothing.
Also closes three config-schema conformance gaps that broke strict validation
for any module installing a `flowdrop_workflow` or `flowdrop_stategraph`
config object, and hardens serialization/DI in six services PHPStan flagged.
See `decisions/fddo.md` DF3 for the full design record. No stored-format
change beyond what's noted below.

### Changed

- **Branch routing is now the only routing mechanism; `edge.condition` is inert** (`flowdrop_stategraph`, `flowdrop_workflow`)
    - `data.condition` on an edge was an expression evaluated against graph state, honoured by exactly one of two executors — the synchronous pipeline executor never consulted it, so the same workflow routed differently depending on which executor ran it. Its one real use was hiding a loop guard on an edge, invisible on the canvas.
    - `ConditionalEdgeEvaluator`, `RoutingResult` and their service wiring are deleted; routing now reads a node's outgoing edges directly — every edge is a route, decided by the ports it leaves. Dispatch moves from per-target to per-edge, so parallel loopback edges into one target OR together instead of collapsing to a target id first.
    - `data.condition` stays declared in config schema (stored workflows keep passing strict validation) and `preSave` still preserves it — this is not a data migration. An edge that still carries one is logged once at launch and always routes.
    - **`active_branches` now carries a list of branch names**, not a bare string. A gateway naming several branches at once used to be comma-split, which corrupted a legitimate branch name containing a comma (a `SwitchGateway` branch named `'a, b'` matched no port). The five in-tree gateways now emit a one-element list per branch; a third-party processor still emitting a bare string keeps working, so this widens the reader before moving the writers rather than breaking the wire.
    - **A gateway wired into a `loop_back` port now gates loop re-entry.** Previously every loopback edge re-entered regardless of a gateway's decision, and the only way to terminate a loop conditionally was the now-inert `data.condition`. This is the first end-to-end way to terminate a loop from a node visible on the canvas.
    - Two open items outside this repo: **AIncient hold 5 edges relying on `data.condition`**, whose guards are now inert — tell them before a run surprises them. And **nothing validates connection types on manual drag-connect** (client or server) — a deliberate product question, not a bug.

- **Editor port-type compatibility closed for `any`, `trigger` and `tool`** (`flowdrop_node_type`)
    - The port-configuration endpoint declared none of `any`, `trigger` or `tool` as a data type, and the editor's compatibility checker treats an undeclared type as compatible with *nothing — not even itself*. Loopback ports (ForEach, MemoryRead, Reason), every trigger port, every tool port, and every gateway branch port (typed `trigger`) were consequently unconnectable — proximity-connect never snapped to them, connection suggestions never offered them, and node-swap read them as incompatible.
    - All three are now served (`trigger`/`tool` with `enabled: FALSE`, so they stay out of the author-facing type picker — connectable, not pickable). `any` accepts every type except `tool`, since a capability wire into a loopback port carries no meaning. Nothing on the canvas looked broken (styling never consulted the type list), which is why it went unnoticed.

### Fixed

- **29 input ports the alpha10 exposure sweep hid are wireable again** (`flowdrop_node_type`, `flowdrop_node_processor`, `flowdrop_memory`, `flowdrop_interrupt`)
    - `368cb47c` swept the shipped node type configs alongside the switch to config-only exposure resolution and wrote `exposed_by_default: false` onto 29 parameters that were already `connectable: true` and exposed. Those parameters declare no `x-exposed-by-default` in their plugin schema, so they had always resolved to exposed — this was a behaviour change, not the behaviour-preserving freeze `update_10004` performs.
    - The cost was not a cosmetic canvas tweak. A hidden input port is not wireable (`WorkflowValidator` R7 refuses the launch by name), and on a tool-exposed node type it silently drops out of the model-fillable arg set with no error anywhere. Several are `configurable: false`, so an edge was their only possible source: `entity_save.entity_id` could no longer target an existing entity, `reason.tool` could no longer receive wired tools, and `memory_read_raw` / `memory_write_raw` / `memory_delete_raw` each lost a `required: true` `scope`, leaving those nodes unable to run by any route.
    - All 29 are restored. `flowdrop_node_type_update_10005` repairs sites **installed fresh on alpha10**, which imported the swept config; sites that *upgraded* through alpha10 were never affected, because `update_10004` only wrote the key where the plugin schema declared it FALSE. An instance-level `ports` override still wins, so a deliberate per-node choice is preserved. The 92 parameters the sweep newly made `connectable` stay hidden — nothing could have been wired to them before, so they regressed nothing.

- **Canvas visibility no longer deletes node output values** (`flowdrop_runtime`)
    - `NodeRuntimeService::filterUnexposedOutputs()` resolved a port's fate from `exposed_by_default`, but that flag is *canvas* visibility — per the config schema, "the port ships hidden on the canvas until an author opts in per workflow". A hidden port still exists and still produces a value. Because `2.0.0-alpha10`'s exposure sweep (`368cb47c`) wrote `exposed_by_default: false` onto **143 shipped ports that also declare `exposed: true`**, every one of those values was stripped at the production point — gone from job records, checkpoints, real-time updates and tool results. Visible symptoms included `delay`/`rate_limit` reporting NULL for `resolved_by_timer`, `throttled` and `drift_seconds`.
    - Output filtering now keys on `exposed` (does the port exist), matching `composeUnifiedOutput()` in the same class, and strips only when the node type does not expose the port or the *instance* explicitly un-exposes it — which is the deliberate opt-out the filter was built for. `exposed_by_default` returns to governing canvas defaults alone.
- **ForEach loops no longer run away to `max_iterations`** (`flowdrop_runtime`, `flowdrop`)
    - The same sweep hid ForEach's `state_update` output, and output filtering ran before the orchestrator read it: `StateGraphOrchestrator` never received a `StateUpdate`, so the iterator never advanced, `has_more` stayed TRUE, and every ForEach loop re-dispatched its body until the iteration budget ran out — ending PAUSED instead of COMPLETED, with the body executed many times over. On agent-loop graphs this surfaced as duplicated tool invocations and repeated model turns.
    - Reserved control outputs (`state_update`, `active_branches`) are now exempt from exposure filtering entirely: they are the engine's own channel, read on the way out, never author-facing data. New `ReservedName::CONTROL_OUTPUTS` holds the set. The shipped configs keep these ports hidden on the canvas, which was always the right editor behaviour — only the runtime strip was wrong.
    - Restores the three loop fixtures in `StateGraphBranchSemanticsTest` (iterator loop body, and both loop-clone iteration-scoping guards), red since `368cb47c`.

- **Three duplicate copies of "is this branch active" disagreed with each other** (`flowdrop_stategraph`, `flowdrop_node_processor`)
    - The rule was extracted to a shared `BranchActivation` utility, but two more inline copies were left standing — one of them in the same file as the extraction. `JobGenerationService`'s trigger-satisfaction check had no value-port exemption, so a trigger edge leaving a dual-mode node's data port (`Confirmation`'s `confirmed`) was gated as if it were a branch, and the consumer wedged IDLE with no trigger it could ever satisfy. `SynchronousOrchestrator` carried a third copy with the same gap.
    - Routing also asked the payload which ports were branches — a guess, wrong in both directions: it couldn't see a value port a run emitted no key for (stalling everything downstream of `Confirmation`'s `response_time` when an interrupt is cancelled), and it excused a branch that happened to share a name with an emitted debug key. Both call sites now read the gateway's configured `branches` set directly.
    - Three gateways (`BooleanGateway`, `IfElse`, `AorB`) emitted a hardcoded `"true"`/`"false"`/`"a"`/`"b"` literal instead of the branch's *configured* name. This worked only because branch matching was case-insensitive against the shipped defaults; renaming a branch in the node config — which the branch manager UI invites — matched no port at all and stalled the workflow with nothing in the log to say why. All three now resolve the name from config, matching by value with a type-aware comparison (a boolean outcome only matches a branch whose configured value denotes a boolean).

- **Config-schema conformance restored for `flowdrop_workflow`, `flowdrop_chat` and `flowdrop_stategraph`** (`flowdrop_workflow`, `flowdrop_chat`, `flowdrop_stategraph`)
    - Seven keys the editor writes into `flowdrop_workflow` config were never declared in its schema, and one declared key had the wrong type (a draft-03/draft-04 `required` dialect collision), so installing any workflow tripped Drupal's strict config-schema check — reproduced in this repo by `flowdrop_chat`'s two shipped workflows, no third-party module needed. Editor bookkeeping Drupal never reads (`edge.selected`, `node.nodeId`, `metadata.format`/`schemaVersion`/`versionId`/`updateNumber`/`created`/`changed`) is now stripped by a denylist-based slimming pass instead of declared; genuinely-consumed keys (`edge_data.condition`, `metadata.author`/`tags`) are declared and documented as internal where appropriate. A `post_update` resaves stored workflows to apply the new slimming.
    - `flowdrop_chat`'s two shipped workflows carried the now-stripped `metadata.format: flowdrop`, and `flowdrop_stategraph`'s node category config carried a stray `weight` key belonging to no declared property. Both removed. A new test asserts all 101 shipped config objects validate against their declared schema, so a future mismatch surfaces immediately instead of waiting for a downstream module's test suite to go red.

- **Two suites of tests were invisible to CI** (`flowdrop_stategraph`, `flowdrop_runtime`)
    - 53 test files sat one directory too high (`tests/Unit`/`tests/Kernel` instead of `tests/src/Unit`/`tests/src/Kernel`), which Drupal's `TestDiscovery` — and therefore drupal.org's CI — never scans; they ran locally only because `phpunit.xml` globs modules wholesale. A `tests/Integration` directory (a suite Drupal doesn't have) is retired the same way, each file moved to the suite its base class actually belongs to. `scripts/tests-discoverable.sh` now gates the layout in CI.

- **Serialization and dependency-injection hardening flagged by PHPStan** (`flowdrop`, `flowdrop_trigger`, `flowdrop_workflow_executor`)
    - 54 private properties across 32 files on classes using `DependencySerializationTrait` are widened to protected — that trait cannot restore a private property on wakeup, so any of these services or plugins coming back from serialization had the property silently unset.
    - `TriggerManager` and `WorkflowExecutionQueueWorker` each resolved their logger from `LoggerChannelFactory` in the constructor and held the channel as a plain property, which does not survive serialization either; both now inject their logger channel directly. Log entries from the queue worker move from the (unregistered) `workflow_executor` channel to `flowdrop_workflow_executor`.
    - Six services (`EntitySnapshotStorage`, `InterruptFactory`, `ScheduledInterruptSweeper`, `InterruptManager`, `SessionService`, `TriggerConfigListBuilder`) resolved and cached an entity storage handle in the constructor; each now resolves it per call instead, since `EntityTypeManager` already memoises the handler and invalidates it on `clearCachedDefinitions()` — the cached property could go stale across that call and never would again.
    - The seven `*ListBuilder` classes gain the optional `CacheableMetadata` parameter Drupal 11.3 added to `EntityListBuilder::getDefaultOperations()`; unused so far, this is groundwork for cacheability-aware operations.

## [2.0.0-alpha10] - 2026-07-23

Bugfix release. Fixes a fresh-install defect on `flowdrop_pipeline`: the base
fields that `flowdrop_runtime` (`snapshot_id`) and `flowdrop_session`
(`session_id`) contribute via `hook_entity_base_field_info()` were never
physically installed on fresh sites, so pipeline-linked snapshot and session
state had no column to land in. Each module's `hook_install()` now creates the
storage against the real installed schema, and new update hooks backfill sites
already affected. No stored-format change from `2.0.0-alpha9` for correctly
installed sites; affected sites gain the missing columns on `drush updatedb`.

### Fixed

- **Contributed `snapshot_id` / `session_id` columns now install on fresh sites** (`flowdrop_runtime`, `flowdrop_session`)
    - Drupal does not auto-install a base field added to *another* entity type via `hook_entity_base_field_info()`, so `flowdrop_runtime` and `flowdrop_session` each install their field on `flowdrop_pipeline` from `hook_install()`. That install guarded on `EntityDefinitionUpdateManager::getFieldStorageDefinition()`, which returns the code-declared (hook) definition and is therefore *never* NULL once the module is enabled — so the guard always short-circuited and the storage was never created. Since Drush 13 / Drupal 11 no longer auto-apply entity schema updates, fresh installs on the affected alphas ran without the `snapshot_id` and `session_id` columns on `flowdrop_pipeline`.
    - The guard now reads the last-installed schema repository (`entity.last_installed_schema.repository`), the authoritative record of what is *physically* installed, and reuses the code-declared definition so the runtime declaration and installed storage cannot drift. `flowdrop_runtime_update_10004` and `flowdrop_session_update_10004` backfill sites already installed without the columns; both are idempotent and a no-op once the storage exists.
- **`flowdrop_pipeline`'s own base-field backfills guard on installed schema** (`flowdrop_pipeline`)
    - The pipeline update hooks that backfill its own base fields (`pending_interrupt_id`/`pending_interrupt_type` in `update_10002`, `parent_pipeline_id`/`root_pipeline_id` in `update_10003`) carried the same wrong `getFieldStorageDefinition()` guard. They now guard on the last-installed schema repository and reuse the definitions from `FlowDropPipeline::baseFieldDefinitions()`. The superseded cross-module install blocks are removed — `session_id`/`snapshot_id` are owned by `flowdrop_session`/`flowdrop_runtime` now — and `update_10001` is retained as a documented no-op so the update sequence stays stable. Pinned by `CrossModuleBaseFieldInstallTest`, which reproduces the real installer path.

## [2.0.0-alpha9] - 2026-07-22

Feature release. Follows up `2.0.0-alpha8`'s layout work: a node's config form
now opens in the **right sidebar** by default (was a centered modal), matching
the bundled library's own default and sitting alongside the console / AI
Assistant group. Still a seeded default, not a lock — the `ui` settings category
stays exposed, so users can move it back. Existing sites are migrated by
`hook_update_10004`. Also bumps the bundled `@flowdrop/flowdrop` editor library
`2.0.0-beta.7` → `2.0.0-beta.10`. No stored-format changes from `2.0.0-alpha8`.

### Changed

- **Node config now opens in the right sidebar by default (was a modal)** (`flowdrop_ui_components`)
    - The seeded `ui.configPlacement` default changes from `modal` (shipped in `2.0.0-alpha8`) to `sidebar`, so a node's config form opens in the right sidebar alongside the console / AI Assistant group instead of a centered modal overlay. This matches the bundled library's own default. Still a default, not a lock — the `ui` settings category stays exposed, so users can move the form back to a modal (or the bottom panel) themselves. `hook_update_10004` migrates existing sites, flipping only a stored `modal` so a deliberate `sidebar`/`below` choice is left untouched; users who already moved the surface keep their persisted browser choice.

- Bundled `@flowdrop/flowdrop` editor library upgraded `2.0.0-beta.7` → `2.0.0-beta.10` and the Drupal bundle rebuilt (`flowdrop_ui_components`).

## [2.0.0-alpha8] - 2026-07-22

Feature release. Editor layout defaults, all in `flowdrop_ui_components`: a
node's config form now opens in a **centered modal** and the **console / AI
Assistant** group docks in the **right sidebar** (instead of the bottom panel),
and the editor **theme follows the OS** light/dark setting. These are seeded
defaults, not locks — the `ui` settings category stays exposed so users can
relocate the surfaces and override the theme. Existing sites are migrated by
`hook_update_10001`–`10003`. No stored-format changes from `2.0.0-alpha7`.

### Changed

- **Node config opens in a modal; console / AI Assistant dock in the right sidebar (by default, user-adjustable)** (`flowdrop_ui_components`)
    - The bundled `@flowdrop/flowdrop` library (2.0.0-beta.8+) made auxiliary surfaces relocatable via two `ui` settings, `configPlacement` and `consolePlacement`. The module now ships `configPlacement: modal` and `consolePlacement: sidebar` as defaults (`config/install`), so a node's config form opens in a centered modal overlay and the console/AI Assistant group is hosted in the right sidebar instead of the bottom panel.
    - These are defaults, not locks: the `ui` settings category stays exposed in the Navbar settings modal, so users can move either surface (sidebar / modal / bottom panel) themselves. Seeding is non-authoritative in the library, so a user who already changed a placement keeps their persisted browser choice; fresh users get the new layout. Existing sites are migrated by `hook_update_10001` (seeds the placement defaults) and `hook_update_10003` (keeps `ui` exposed), preserving any other `default_settings` keys.

- **Default editor theme follows the system preference** (`flowdrop_ui_components`)
    - The shipped `theme.preference` default changes from `dark` to `auto` (follow the OS light/dark setting). `hook_update_10002` migrates existing sites, flipping only a stored `dark` so a deliberate `light`/`auto` choice is left untouched.

## [2.0.0-alpha7] - 2026-07-21

Feature release. Two authoring gains at the tool/workflow boundary: **data-wired
inputs on tool nodes** let an author feed ground-truth context into a tool the
model must not author (withheld from the model, resolved from run state and
injected at invoke time), and **exposed workflow inputs** now carry
author-supplied title/description/examples in their derived schema contract.
Plus a config-schema validation fix for polymorphic schema-fragment leaves. No
stored-format changes from `2.0.0-alpha6`.

### Added

- **Data-wired inputs on tool nodes — inject ground-truth context the model must not author** (`flowdrop_runtime`)
    - A node exposed as an agent tool is invoked out of band of graph scheduling, so a data edge drawn into one of its input ports used to be silently ignored. Now such a port is **connected**: it is withheld from the model-facing tool schema (`ToolProjector`) and stripped from the model's tool-call args (`ScopedToolInvoker`), then resolved from the live run state and injected at invoke time — so an author can wire a source (e.g. a brand-state node) into a tool input the model must not fill, without hiding the port on the canvas. `ToolParameterScope` gains `connectedInputNames()` as the one shared definition of "which ports are wired", and `fillableNames()` takes an optional connected-inputs list; both the schema projection and the arg-enforcement boundary read the same set so they cannot diverge.
    - Injection resolves each wired input from the execution context, falling back to this run's pipeline job trail (newest completed job wins) so the agent/stategraph loops are covered. A source that has not produced output this run is skipped — the wire degrades to no injection rather than a stale value — and injected values reach execution as runtime inputs, outranking the author's static config for the port. When two sources feed one connected port, the latest-executed source wins, matching how `SynchronousOrchestrator` resolves a scheduled node's inputs. Fully backward-compatible: a tool node with no wired inputs computes an empty connected set and behaves exactly as before; no `hook_update_N`.

- **Author-supplied metadata on exposed workflow inputs — title / description / examples** (`flowdrop_workflow`)
    - A workflow author exposing an input port can now attach a caller-facing title, description, and examples *at the workflow boundary*, so the derived `parameter_schema` contract carries human- and agent-facing metadata written for the caller rather than borrowed from the internal source plugin. The exposed-input editor gains a collapsible panel per port (node/port/type read-out, exposed-name field, and Title/Description/Examples editors); Title/Description show the source port's own value as placeholder text so a blank field visibly inherits, and an inherit/customised badge flags which ports carry author metadata. The output side is unchanged.
    - Examples is a one-per-line, type-aware widget: `integer`/`number`/`boolean` lines are coerced to typed values and `object`/`array` ports take one JSON value per line. Blank fields are omitted on save (so they inherit from the source port at read time), a save is blocked with a per-line error when a value can't be coerced to the port's type, and a stale-examples notice warns when a stored example no longer matches its port's data type after the source port changed.
    - Under the hood, `WorkflowSchemaBuilder` overlays author metadata on top of the stripped contract fragment (input side only) — `pickContractKeys` stays the pure structural filter, so the base contract never carries the source plugin's jargon and author values are the sole snapshot source; `?annotated=1` (`WorkflowSchemaController`) now fills only the title/description an author left blank, so author metadata always wins over the plugin fallback. An annotation-only change classifies as a new **patch**-level schema diff (`WorkflowSchemaDiffer`), bumping the patch digit of `schema_version` rather than a minor/major. Additive and BC-safe: existing workflows carry no author metadata and behave exactly as before; no `hook_update_N`. Examples are scoped to inputs — outputs are produced, not supplied — and output-side metadata is a deliberate follow-up.

### Fixed

- **Workflow schema-fragment polymorphic leaves are typed correctly** (`flowdrop_workflow`)
    - The `flowdrop_workflow.schema_fragment` config type declared its `enum` entries and `default` value as an undefined `type: variable`, which resolves to "missing schema" under strict config-schema validation whenever populated — so any exposed port whose contract fragment carried an `enum` or a `default` would have failed validation. Both polymorphic leaves now use the module's idiomatic `type: ignore`.

## [2.0.0-alpha6] - 2026-07-10

Feature release. Adds the pieces to author an agent loop as a graph — a
provider-neutral reasoning contract in core with `reason` and `tool_invoke`
nodes — plus a `Stop` terminal node, in-editor trigger configuration, and
named dynamic ports on Prompt Template. Also repairs a gateway
branch-gating regression and two latent correctness bugs. No stored-format
changes from `2.0.0-alpha5`.

### Added

- **Graph-authored agent loops — `reason` and `tool_invoke` nodes over a provider-neutral core contract** (`flowdrop`, `flowdrop_node_processor`)
    - You can now build an agent's think→act loop directly on the canvas rather than inside a single opaque node: a `reason` node decides what the model wants next, a `tool_invoke` node runs the tools it chose, and a Conversation Buffer carries the history around the loop.
    - **Core reasoning boundary (`flowdrop`)** — new provider-neutral value objects (`DTO\Reason\{ReasonMessage,ReasonRequest,ReasonResult,ModelChoices}`) and a `Service\Reasoning\ChatReasonerInterface` service (`flowdrop.chat_reasoner`), defaulting to `NullChatReasoner`. Core's composer `require` stays free of `drupal/ai` — a `reason` node can be placed and validated with no AI backend installed; a backend module overrides the `flowdrop.chat_reasoner` service id to supply a concrete reasoner. `DTO\Reason\ToolPairing::heal()` repairs tool-call/tool-result pairing in a buffer (dangling call → synthetic "interrupted" result; drop orphan/duplicate results) so a crash-corrupted thread can't wedge the loop.
    - **`reason` node (agent step)** — one tool-aware LLM inference: given the conversation on the `messages` port and the tools wired via `tool_availability` edges, it asks the backend what the model wants next (tool calls or a final answer) and executes nothing. Heals the buffer before inference and no-ops on a trailing assistant turn (loop idempotency / interrupt-resume double-fire). Populates its own model/role config fields via the reasoner's `getModelChoices()`, so it needs no backend service wired into the node.
    - **`tool_invoke` node (loop body)** — runs a batch of model-chosen `tool_calls` (`[{name, args, tool_call_id}]`) against the wired tools via the `ScopedToolInvoker`, emitting one `tool`-role message per call. Exposure is topology: the wired `tool_availability` edges are the allow-list, and an unknown/unwired tool is a recoverable tool-error message, not a throw. Sits beside the existing single-named-tool `tool_caller` reference node rather than overloading it.
    - **Note:** with only `flowdrop` core installed the `reason` node uses `NullChatReasoner` and performs no inference; install a backend module that provides `flowdrop.chat_reasoner` to actually reason. Covered by `ToolPairingTest`, `ReasonTest` (fake reasoner), and `ToolInvokeTest`.
- **`Stop` terminal node — end a run cleanly from inside the flow** (`flowdrop`, `flowdrop_node_processor`, `flowdrop_runtime`, `flowdrop_stategraph`)
    - A new user-facing `Stop` node (logic category) ends the run when reached, optionally carrying a wired-in result payload and a configured reason. It is reached via the flow (keeps its trigger input) — a terminal, not a start, node.
    - Introduces the terminal/stop concept as the outbound dual of start nodes: `WorkflowStopException` (extends `\Exception` directly, **not** `FlowDropException`, so node-level error-routing catches never swallow it — mirroring the interrupt exception) and a `TerminalNodeProcessorInterface` marker. Every orchestrator (synchronous, frontier/job, StateGraph, async-by-delegation) now handles it: the throwing job is marked **COMPLETED** with the terminal payload (not FAILED), downstream jobs are abandoned, and the run completes. The sequential orchestrator stops precisely at the node; the frontier path keeps jobs already running in the current ready-batch and abandons the rest.
    - `WorkflowValidator` now emits a non-blocking **warning** when a node is wired after a terminal node (it can never execute). Terminal-ness is read from the plugin definition's class via `is_subclass_of` — no instantiation — preserving the validator's laziness contract.
- **Start/terminal node boundary markers** (`flowdrop`, `flowdrop_node_type`)
    - New `StartNodeProcessorInterface` marks node processors that begin a workflow (entry points). Since nothing upstream fires a start node, the metadata resolver no longer injects the reserved trigger-*input* port for any start node. `TriggerNodeProcessorInterface` now extends it (Trigger ⊂ Start), so every existing trigger inherits the behavior and a future non-trigger start node just implements the marker.
    - Symmetrically, the metadata resolver no longer injects the reserved trigger-*output* port for any `TerminalNodeProcessorInterface` — a terminal node ends the run when reached, so an outgoing flow edge is meaningless there (the editor now offers none, rather than relying only on the after-the-fact validator warning). Additive and BC-safe.
- **Prompt Template — named dynamic input ports** (`flowdrop_node_processor`)
    - The existing Prompt Template node gains `DynamicPortTrait`: authors can declare named input ports and reference each as a `{{port_name}}` placeholder, alongside the existing `variables` bag. A named port wins over a same-key bag entry; an unconnected declared port is filtered so it can't clobber a bag key; the whole bag stays reachable as `{{ variables.x }}`. Additive and BC-safe — with no ports declared the node behaves exactly as before.
- **Trigger configuration from the workflow editor** (`flowdrop_trigger`, `flowdrop_workflow`)
    - Triggers can now be configured inline on the canvas, not only via the standalone admin form. The schema endpoint returns the event-type-specific fields hydrated with the reserved config props plus a matching grouped uiSchema; trigger domain fields render inline while General/Execution/Ports collapse into fieldsets like any other node. On save, `flowdrop_workflow_presave` flushes the buffered `event_type`/`conditions` into the trigger-config entity and strips them from the stored node, so the entity stays the single persisted copy ("no drift by construction"); a config is created for a node configured inline before one existed. Event-specific output ports (user/form/cron) ship not-exposed by default, so a cron trigger no longer dangles five always-null form ports. Trigger processor `2.2.0` → `2.3.0`.

### Fixed

- **Gateway nodes no longer branch-gate their own data-output ports** (`flowdrop_pipeline`)
    - A source emitting `active_branches` was gating *every* one of its outgoing edges by branch membership, poisoning its data-output ports: a dual-mode node such as Confirmation emits both a `confirmed` value and a true/false branch, so its `confirmed → …` data edge was gated as a branch named "confirmed" (never in `["true"]`), skipping everything downstream. `isEdgeBranchActive()` now distinguishes data ports (name is a data-output key → flows unconditionally) from genuine branch ports (name absent from the output payload → subject to branch-membership gating). Regression cover added for both wiring patterns.
- **Confirmation node now declares the gateway marker** (`flowdrop_interrupt`)
    - `ConfirmationNode` is dual-mode (emits both a `confirmed` value and a true/false branch) but didn't declare `BranchingNodeProcessorInterface`, so the editor treated it as an ordinary node. It now surfaces as a gateway (capability badge + gateway visual-type default). Marker only — branch routing is still driven by the `active_branches` output, so there is no runtime change.
- **Reserved config-schema-only params are now gated on per-node-type opt-in** (`flowdrop_node_type`)
    - `deriveSchemas()` force-routed every reserved config-schema-only param (`dynamicInputs`, `dynamicOutputs`, `branches`) into the config schema unconditionally, so the editor showed dynamic ports / branches as configurable even where the node type didn't declare them — yet the runtime resolves those only when the entity marks the param `configurable:true`, so ports could be wired in the editor but never substitute at runtime. Exposure is now opt-in per node type; the editor agrees with the runtime. Every shipped consumer already declares the param, so no behavior change for them.
- **Trigger config lifecycle — clone, cleanup, and dependency** (`flowdrop_trigger`, `flowdrop_workflow`)
    - A duplicated workflow got a new ID but kept its source node IDs, so its trigger nodes computed a `trigger_config_id` with no backing entity — copied triggers were silently unconfigured. `flowdrop_workflow` now dispatches `WorkflowDuplicatedEvent` and `WorkflowDuplicateSubscriber` clones each source config onto the new workflow ID.
    - Trigger configs were orphaned when a workflow was deleted programmatically or a trigger node was removed from the canvas. `flowdrop_workflow_predelete` now deletes every trigger config for the workflow, and `flowdrop_workflow_update` deletes configs whose node is no longer in the saved graph.
    - A trigger config declared no dependency on its parent workflow, so it didn't travel on export/staging and config sync wouldn't remove it. `FlowDropTriggerConfig::calculateDependencies()` now declares a config dependency on the workflow.
- **Config-entity listings now paginate across the full result set** (`flowdrop_node_type`, `flowdrop_workflow`, `flowdrop_node_category`, `flowdrop_trigger`)
    - The node-type, workflow, node-category, and trigger-config list builders do in-memory filter/sort/paginate, but `ConfigEntityListBuilder` applied a query pager in `getEntityIds()` that sliced the result to the first page before that pipeline ran — capping the pager at one page and scoping sorting/filtering to page one. Each list builder now overrides `getEntityListQuery()` to drop the query pager so the full set reaches the in-memory pipeline.
- **Two latent correctness bugs repaired** (`flowdrop_runtime`)
    - `WorkflowStateManager::validateDependencies()` used `!$status === SKIPPED`, which binds as `(!$status) === 'skipped'` and is always false — the dependency-consistency guard never fired. Corrected to `$status !== SKIPPED`, with regression tests.
    - `ExecutionLogger` called `$params->toArray()` on a `ParameterBag` that only exposes `all()`/`jsonSerialize()` — a fatal on the node-execution hot path waiting for verbose logging to be enabled. Switched to `all()`.
- **Tighter entity type guards and a dead orchestrator argument** (`flowdrop_runtime`, `flowdrop_trigger`, `flowdrop_stategraph`, `flowdrop_job`, `flowdrop_node_type`)
    - Replaced generic `EntityInterface` access with proper `instanceof` narrowing across the checkpointer, trigger manager, trigger-config controller, and constraint validator, removing reliance on undefined-method/property calls. Also dropped a second argument `StateGraphOrchestrator` passed to the single-parameter `JobGenerationService::generateJobs()` (silently discarded), and removed dead null-coalesces on non-nullable expressions.

### Changed

- **`json_to_data` now has distinct strict/tolerant failure contracts and a trustworthy `success` flag** (`flowdrop_node_processor`)
    - Previously `success` was derived from the decoded *value* (`$result !== NULL`), not the parse outcome. In **strict** mode every failure path — invalid JSON, empty string, non-string, missing input — returned `[]`, so `success` was `true`; the only input that reported `false` was the *valid* JSON literal `null`. The two modes also disagreed on identical inputs (strict `[]`/`success=true` vs tolerant `null`/`success=false`), and tolerant `'null'` reported `parse_source='direct'` alongside `success=false`. The flag was effectively unusable — the bug stayed latent only because nothing wired the `success` port.
    - **Strict mode is now assert-or-fail:** a parse failure throws (a non-retryable `\RuntimeException`), so it surfaces as a routable error output — routed to the node's error edge where the author declared one, otherwise failing the run. Strict output is now `{data}` only (no `success`/`parse_source`).
    - **Tolerant mode is best-effort:** it never throws and reports `{data, success, parse_source}`, with `success` derived from `json_last_error()` and `data` unified to `null` on failure. `parse_source` is never set when `success` is `false`.
    - Valid non-container JSON (numbers, strings, booleans, and the literal `null`) is now **accepted** as data in both modes rather than treated as failure; the output schema's `data` type was broadened accordingly. **Note:** a strict-mode node that was unknowingly fed malformed JSON now fails loudly instead of silently emitting `[]` — switch it to tolerant mode or wire an error edge if the old behavior was relied upon.
- Bundled `@flowdrop/flowdrop` editor library upgraded `2.0.0-beta.6` → `2.0.0-beta.7` and the Drupal bundle rebuilt (`flowdrop_ui_components`).
- Development tooling only: the PHPStan production baseline is now empty (zero suppressions), a CI gate rejects any new production suppression, and the ddev PHP version moved to 8.4. No runtime behavior change.

## [2.0.0-alpha5] - 2026-07-07

Follow-up to `2.0.0-alpha4` refining how the new node-output serializability
guard fails. No API or stored-format changes from `2.0.0-alpha4`.

### Changed

- **Non-serializable node output now fails as a routable, non-retryable error instead of aborting the run** (`flowdrop_runtime`)
    - `2.0.0-alpha4` raised `NonSerializableOutputException` *after* the node's processor try block, so it propagated out of `NodeRuntimeService::executeNode()` and failed the entire run unconditionally — bypassing error-edge routing and retry, and (in StateGraph) leaving no checkpoint at the failing node.
    - The check now runs *inside* the processor try block, so the failure surfaces as a **non-retryable error output** and follows the node's normal failure path: routed to an error edge where the workflow author declared one, otherwise failing the run (the unchanged default). Retry is still withheld because a non-serializable output is deterministic. This keeps the failure loud and node-scoped while honoring author-declared error handling and preserving StateGraph resumability.

## [2.0.0-alpha4] - 2026-07-07

Hardening release. Node processors that return a value `json_encode` cannot
represent now fail loudly at execution time instead of silently corrupting to an
empty object once persisted. No API or stored-format changes from
`2.0.0-alpha3`.

### Added

- **Node output is now validated as JSON-serializable at execution time** (`flowdrop_runtime`)
    - Every execution engine (synchronous, asynchronous, StateGraph) persists node output through `json_encode` — job records and StateGraph checkpoints alike. `json_encode` does not throw on a value it cannot represent; it silently emits an empty object. A processor that returned a non-serializable value (a loaded entity, a `Url`, a `Markup` object, a closure, a resource) therefore had its output silently mangled to `{}` at the persistence boundary — surviving the in-memory synchronous path but corrupting to empty data once persisted, so a downstream node saw nothing and the loss was engine-dependent and silent.
    - `NodeRuntimeService` now validates the composed output at the single point all engines converge on, before it is persisted anywhere, and throws `NonSerializableOutputException` (a `DataFlowException`) naming the node, plugin, dotted path, and offending value type. The check mirrors `json_encode`'s own contract — scalars, null, arrays, `stdClass`, and `\JsonSerializable` are allowed; any other object or resource is rejected — rather than the Symfony/Drupal serializer, which would accept entities this pipeline cannot store.
    - The exception propagates to the orchestrator (logged as a node failure), turning previously-silent data loss into a loud, node-scoped error. **Note:** a workflow that was unknowingly relying on the old silent-`{}` behavior will now fail loudly — the fix is to reduce entities to a reference such as `{entity_type, id}` (and cast `Markup`/`Url` to strings) before returning them from a processor.

## [2.0.0-alpha3] - 2026-07-07

Bug-fix release. The central logging settings now govern all runtime execution
logging. No API or stored-format changes from `2.0.0-alpha2`.

### Fixed

- **Logging settings were ignored by runtime execution logging** (`flowdrop_runtime`, `flowdrop_stategraph`, `flowdrop_workflow_executor`)
    - The controls at `/admin/flowdrop/config/flowdrop` were only partially wired: `logging.log_to_watchdog` was never read by any code, and `logging.verbosity` was honored only inside `ExecutionLogger`. The ~130 direct `$logger->info()/debug()/notice()` calls across the execution engines (orchestrators, `DataFlowManager`, `ParameterResolver`, `StatusTracker`, the StateGraph engine, and the workflow executor) wrote to their channels regardless of either setting, so turning verbosity down — or disabling watchdog logging entirely — had no effect.
    - A logger-factory decorator (`FilteredLoggerChannelFactory`) now gates every write on the FlowDrop execution-engine channels (`flowdrop_runtime`, `flowdrop_stategraph`, `flowdrop_workflow_executor`) against the central settings, no matter how a service obtained its channel. Both toggles are absolute: `log_to_watchdog` off — or `silent` verbosity — silences everything including errors; `minimal` = errors only; `standard`/`verbose` = all but debug; `debug` = everything. All other channels are untouched.

### Changed

- Development tooling only: resolved all PHPCS and PHPStan violations across the modules and suppressed unresolvable `flowdrop_ai_provider` class references in CI (circular-dependency artifact). No runtime behavior change.

## [2.0.0-alpha2] - 2026-07-06

Bug-fix release closing two regressions introduced by the 2.0.0 node-metadata
slimming (the `data.metadata.node_type_id` anchor rename). No API or stored-format
changes from `2.0.0-alpha1`.

### Fixed

- **Lean execution path could not resolve node types** (`flowdrop_runtime`, `flowdrop`)
    - `SynchronousOrchestrator` handed `NodeRuntimeService::executeNode()` the executor-*plugin* id (e.g. `flowdrop_node_processor:chat_input`) where it expects the node-*type* entity id (`chat_input`). The runtime loads the `flowdrop_node_type` entity by that id, so every node failed with `Node type '<plugin-id>' not found` — breaking the no-persistence execution path (`executeWorkflow()`) for all workflows.
    - `NodeMapping` now carries the node-type entity id from the node's `node_type_id` anchor (mirroring the pipeline path) and `SynchronousOrchestrator` passes it to `executeNode()`; the trigger-node check still resolves via the plugin id. A missing anchor now fails loudly rather than silently substituting the plugin id.
- **Edge-free nodes were dropped from the execution graph** (`flowdrop_workflow`)
    - A node with no incoming *and* no outgoing edges (a single-node workflow, or a node not yet wired up) was classified as an orphan and excluded, so it never ran. `WorkflowCompiler` now treats an edge-free executable node as a standalone root and executes it. Non-executable processors (e.g. Note) are still excluded earlier via their marker interface, independent of topology.

## [2.0.0-alpha1] - 2026-07-02

> **⚠ Upgrade to the latest 1.6.x first — it is a mandatory security release.** 1.4.x and 1.5.x carry security fixes that first reached the stable line in 1.6.0, so the supported path into 2.0.0 is *via 1.6.x* (don't jump straight from 1.4.x/1.5.x).
>
> The entries below are the delta **from 1.6.0**. Everything a 1.6.0 site already has — its security fixes, timing nodes, permission split, and other features — lives in the **[1.6.0] section of [CHANGELOG-1.x.md](CHANGELOG-1.x.md)** and is not repeated here. Genuinely new in 2.0.0: three **BREAKING** changes (Drupal `^11.3`, slimmed node metadata, failed-node-fails-the-run), Workflow Doctor, node-failure error-port routing, signed bundle import/export, Conversation Buffer tool-calling messages, dangling-edge R8, four deprecated subsystems now removed, and the breaking completion of the HITL loop-replay fix.

### Security

- **HITL consent gate — resolutions are now bound to the job that raised them** (`flowdrop_runtime`, `flowdrop_stategraph`) — **BREAKING**
    - Completes the loop-replay fix that 1.6.0 shipped only half of (see the [1.6.0] Security entry in [CHANGELOG-1.x.md](CHANGELOG-1.x.md)).
    - The bug: in a cyclic StateGraph workflow with a confirmation/approval node in the loop body, the gate paused only on the **first** iteration — clones inherited an already-resolved `interrupt_id` and were routed to `resume()` instead of `process()`, silently auto-approving every later iteration with iteration 1's answer (and duplicating the trigger-gated consumer's side effects).
    - 1.6.0 shipped the *clone-hygiene* half: a loop-iteration clone strips the raising job's `interrupt_id` / `execution_time_us`.
    - 2.0.0 adds the structural half — **ownership at the point of consumption**: `ResolvedInterruptInterface` (`@api`) gains `getJobId()`, and `NodeRuntimeService::resolveResumeInterrupt()` honors a resolution only when its `job_id` matches the executing job. A missing/mismatched id falls through to `process()` — re-asking the question, the safe direction for a consent gate.
    - Closes the whole bug class: no producer of job metadata (clones, retries, copies) can reintroduce the bypass.
    - **BREAKING (fail-closed):** external `ResolvedInterruptInterface` implementations fatal at class load until they add `getJobId()` — no shim, since an implementation that can't say which job owns a resolution can't safely resume.
    - Pinned by `StateGraphInterruptScopingTest`.

### Added

- **Workflow Doctor — diagnose & repair stored workflows** (`flowdrop_workflow`)
    - A new admin "Doctor" inspects a *stored* workflow for problems — missing executor plugins, invalid `data.config`, dangling edges, unknown keys — and offers per-issue recovery through a two-step **review → confirm** form.
    - Surfaced at route `flowdrop.workflow.doctor`, a local-task tab on the workflow, and a "Doctor" operation on the workflow list — all gated by update access.
    - UI-agnostic spine: diagnostics are tagged services (`flowdrop_workflow.diagnostic`, collected via `!tagged_iterator`) implementing `WorkflowDiagnosticInterface`, returning `Finding` objects (each with `RemedyOption`s and a stable locator). `ValidatorDiagnostic` adapts the shared `WorkflowValidator` rules R1/R6/R7/R8 + unknown-key warnings without re-detecting them.
    - The client sends only a `RemedySelection`; the server rebuilds it into `WorkflowMutation` primitives, applies them through one `WorkflowMutator`, re-validates, and saves (closing the TOCTOU window). `applyRemedies()` persists partial fixes, so residual findings don't block.
    - `WorkflowDoctorInterface` (`diagnose` / `previewRemedies` / `applyRemedies`) is the shared entry point.
- **Dangling-edge handling: reject on write (validator R8), repair on read** (`flowdrop_workflow`)
    - Orphaned edges can only enter through hand-edited JSON, imports, or migrations (the editor removes a deleted node's edges atomically, and the swap flow drops incompatible edges). Two defenses close the gap:
    - **Reject on write** — new `WorkflowValidator` rule **R8** requires every edge endpoint to resolve to an existing node, else the save/import is refused (`R8_EDGE_SOURCE_MISSING` / `R8_EDGE_TARGET_MISSING`, located by `edge.{index}`). Runs in the shared `validate()` choke-point, covering both the REST API and the entity form.
    - **Repair on read** — `WorkflowDTO::fromArray()` now prunes edges whose source or target node is gone (was: dropped from the edge *index* but kept in the edge *list*). Pruned edges stay observable via `getDroppedEdges()` for a load-time notice or diagnostic.
- **Node failure handling — opt-in retry, first-class failure, and error-port routing** (`flowdrop`, `flowdrop_runtime`, `flowdrop_pipeline`, `flowdrop_stategraph`)
    - Lets workflow authors handle a node's failure from inside the flow, opt-in. **See the BREAKING entry below** — this is *not* fully transparent on upgrade.
    - **Retry** — a processor throwing the new `@api` `RetryableNodeProcessingException` (or any `@api` `RetryableExceptionInterface`, mirroring `InterruptExceptionInterface`) is re-run in place while retryable and the per-node budget remains. Attempts are **immediate — no delay or backoff** (fits optimistic-concurrency conflicts and transient locks; for failures that only clear after a wait — network timeouts, upstream 5xx, rate limiting — route the `error` port to a Timer/Delay node instead). Retry re-runs `process()` wholesale, so the node must be idempotent (documented on the interface).
    - **Error output port** — a new reserved `error` output port (`ReservedName::PORT_ERROR`, handle `{nodeId}-output-error`). An edge from it declares the node's error path: on terminal failure (after any retries) the engine marks the job `FAILED` + `error_routed`, emits `{error: {message, code, node_id, retryable}}` on that port, routes it to the handler, and the run continues — completing unless an *unhandled* failure occurs elsewhere. Success and error paths are mutually exclusive; a node reachable from both runs on whichever fires first (trigger-like OR-semantics, same stale-source guard as branch gating).
    - Handle classification lives in the shared `@api` `EdgePortClassifier` (`isErrorEdge`/`isReservedOutputPort`). Routing is implemented once in `AbstractOrchestratorBase` and shared by the StateGraph and synchronous-pipeline orchestrators (so the queue-backed async path inherits it).
- **Conversation Buffer: agent-loop (tool-calling) conversations** (`flowdrop_memory`)
    - The `conversation_buffer` node can now store a full tool-calling history, not just `{role, content}`.
    - New optional **`message`** input accepts a complete message object (or an array), normalized to the Message-DTO shape `{role, content, metadata, timestamp}` (matching `flowdrop_orchestration`'s `Message::toArray()`). An assistant turn's `tool_calls` and a `tool`-role turn's `tool_call_id` (top-level or under `metadata`) are preserved under `metadata` instead of being stripped — so a provider replaying the history sees paired tool_use/tool_result turns.
    - When `message` is connected, `role`/`content` are ignored (fully BC — existing role+content workflows unchanged). The `role` enum gains `tool`.
    - Empty-content rules match provider behavior: an assistant turn that only calls tools is kept; any other empty message is dropped; a `tool` turn with no `tool_call_id` fails loudly (`InvalidNodeConfigurationException`).
    - The sliding window (`max_messages`) is now **pair-safe**: once any message carries tool metadata, the cut moves to the first `user` turn at/after the boundary (or keeps the buffer whole), so a `tool_use` is never split from its `tool_result`; a tool-free buffer trims exactly as before.
    - `memory_read` also gains a `loop_back` input port, so it can be a StateGraph loopback target and re-read the buffer each iteration.
    - Lets agent-loop consumers retire bespoke conversation-append/read forks.
- **Signed workflow bundle transport — import/export** (`flowdrop`, `flowdrop_workflow`, `flowdrop_node_type`)
    - Workflows export as a portable JSON bundle envelope (`flowdrop.bundle/v1`) and import on another site — the transport layer beneath the workflow marketplace.
    - **Trust is detached-Ed25519:** a `flowdrop_trusted_publisher` config entity (admin UI under FlowDrop) registers a publisher's public key; `BundleVerifier` resolves a signature against an *enabled* publisher over canonical payload bytes (`BundleCanonicalizer`). An unknown/disabled publisher, a key-id mismatch, or a tampered payload all resolve as untrusted, never trusted (signing happens off-site; private keys never in this repo).
    - **Import gate chain:** format check → signature verify → capability manifest (a node referencing an uninstalled processor is reported as "install module X") → structural validation → conflict check (never overwrites an existing id) → `NodeTypeGenerator` mints node types for installed-but-unprovisioned plugins (additive; provider anti-spoofing enforced) → save.
    - Untrusted/unsigned bundles are blocked unless the caller holds **`import untrusted flowdrop_workflow`** and confirms; `import flowdrop_workflow` gates the endpoint.
    - Exposed over `@internal` REST endpoints and `drush flowdrop:workflow:export|import|diagnose` (CLI treats shell access as the trust gate via `--allow-untrusted`).
    - **Untrusted-input hardening:** request bodies are bounded by size (8 MB) and nesting depth (64) before decode/canonicalization; the workflow id and any generated node-type id are validated against the config machine-name pattern (and length) before storage; a missing or unsupported `format` is rejected up front.
    - The bundle subsystem's PHP classes are `@internal`; the `flowdrop_trusted_publisher` entity type and its config schema follow standard config/entity BC rules.

### Changed

- **Minimum Drupal core raised to `^11.3`** (all modules) — **BREAKING**
    - `core_version_requirement` in every `*.info.yml` and the `drupal/core` constraint in `composer.json` now require `^11.3` (was `^11.2`); the bundled `flowdrop_ui_components` build targets 11.3's module-loading behavior.
    - Update core to 11.3+ before installing 2.0.0. See [UPGRADE.md](UPGRADE.md#requirement-change-drupal-113).
- **Workflow node metadata slimmed to a single source of truth** (`flowdrop_workflow`, `flowdrop_node_type`, `flowdrop_pipeline`, `flowdrop_runtime`, `flowdrop_stategraph`, `flowdrop_chat`) — **BREAKING (stored format)**
    - Was: a saved node's `data.metadata` duplicated its node type (`executor_plugin`, `name`, `inputs`/`outputs` ports, config defaults, visual `type`) plus a node-level React Flow `type` — attacker-controllable over the API and prone to drift from the authoritative node type + plugin schema.
    - Now: nodes persist only the node-type anchor `data.metadata.node_type_id` (renamed from the ambiguous `data.metadata.id` — matches the engine's `node_type_id` vocabulary and stops colliding with the top-level node `id`) plus genuine per-instance input (`data.config`, `data.label`, `position`, the `data.extensions` bag).
    - `FlowDropWorkflow::preSave` strips the derived fields, transient canvas state (`selected`, `dragging`, `deletable`), and the redundant `data.nodeId`; the `measured` layout cache is kept. The API/editor re-injects derived fields on read (`NodeMetadataResolver::enrichNodes`); every execution/save/export/admin reader re-resolves them from the node type (new `resolveExecutorPlugin()`).
    - Migrated readers: `WorkflowNodeDTO` (via all three orchestrators), `JobGenerationService`, `SystemPromptBuilder`, `WorkflowValidator`, the schema controller/builder, the exposure form, and the editor/playground page controllers (`WorkflowController::openWorkflowEntity`, `PlaygroundController` — which had been shipping slim, port-less nodes to the editor canvas).
    - Save-time config validation (rule **R6** in the shared `WorkflowValidator`) now checks `data.config` per key against the plugin schema. The `flowdrop_workflow.node_metadata` schema is tightened to `{ node_type_id }` (dead `node_input`/`node_output` removed).
    - Runtime reads `node_type_id` only through the shared `NodeAnchor` helper, which asserts loudly on an un-migrated node rather than misrouting (no read-time fallback to `id`). The one rename seam, `slimNodesForStorage`, renames `metadata.id` → `node_type_id` on save, so an un-migrated workflow self-heals on its next save. `NodeMetadata::toArray()` now keys `node_type_id` (`fromArray()` reads either; the object property is unchanged).
    - Migration: `flowdrop_workflow_post_update_slim_node_identity` resaves every stored workflow. Config sync is exempt (1.x YAML warns under the tightened schema until re-saved/re-exported); an `@internal` admin form at `/admin/flowdrop/workflows/migrate-node-identity` re-runs it for config re-imported after the update. Bundle export stays self-describing (full metadata re-inflated, now carrying `node_type_id`; re-slimmed on import).
    - Transparent for UI authors; affects custom PHP that read derived metadata off the stored shape. See [UPGRADE.md](UPGRADE.md#stored-format-change-workflow-node-metadata-slimmed-to-its-source-of-truth).
- **A failed node now fails the run instead of silently completing; auto-retry is off by default** (`flowdrop_runtime`, `flowdrop_pipeline`) — **BREAKING (runtime behavior)**
    - Two long-standing behaviors changed, both surfaced by the new node-failure work above.
    - **First-class failure** — until 2.0.0 a processor that threw a `\RuntimeException` was swallowed by `NodeRuntimeService` into an error-status result and the job marked `COMPLETED`, so the run carried on masking the error and feeding empty/partial output downstream. Now a failing node fails its job: with an `error` edge wired the failure routes down it (run continues); with no error edge the job fails and the run fails.
    - **Retry is opt-in** — per-node retry budget now defaults to **0** (was an implicit **3**), authored via the injected reserved **`maxRetries`** config property (`ReservedName::MAX_RETRIES`) — a "Max retries" integer field `NodeMetadataResolver` adds to every executable node's config schema (like `instanceTitle`). Read at job generation into the job's `max_retries` field (snake_case tolerated). Engages only for failures a processor explicitly marks retryable. The `preSave` coercion that rewrote a stored `0` to `3` is removed; `getMaxRetriesForNode()` clamps negatives to 0.
    - Net effect on upgrade: a node that used to flake, get retried up to three times, then silently "succeed" will now fail the run on its first error unless you raise `max_retries` and/or wire an error edge.
    - No stored data changes and no database update — the change is only in how stored workflows execute. See [UPGRADE.md](UPGRADE.md#behavior-change-a-failed-node-now-fails-the-run-and-auto-retry-is-off-by-default).
- **Workflow dependencies declared as config dependencies on referenced node types** (`flowdrop_workflow`, `flowdrop_node_type`)
    - `FlowDropWorkflow::calculateDependencies()` now records a `config` dependency on each node type a workflow references (resolved from the `data.metadata.node_type_id` anchor via `entity_type.manager`), instead of re-deriving each node's executor-plugin provider as a `module` dependency.
    - The module dependency is carried transitively — every node type already declares a `module` dependency on its plugin's provider — so uninstalling that provider cascades through the node type to the workflow rather than vanishing out from under it.
    - Drops the two domain-service lookups the entity previously made (`flowdrop.node_processor_plugin_manager`, `NodeMetadataResolver`); the remaining `entity_type.manager` lookup is the accepted seam for `calculateDependencies()`. All shipped node-type and workflow `config/install` dependency blocks were regenerated.
    - **Behavior change:** a workflow now hard-depends (config level) on the node types it uses — deleting a referenced node type flags/cascades to the workflow (before, a missing provider failed only at runtime). No DB update; existing config slims on its next non-sync save.
- **Tool-exposed node schemas normalized to standard JSON Schema** (`flowdrop_runtime`)
    - When a node is exposed as a tool, the schema projected into the model-facing `input_schema` is now normalized so providers (Anthropic, OpenAI, …) accept it without consumer-side cleanup.
    - FlowDrop's relaxed dialect is rewritten: a per-property `required` boolean is lifted into (and merged with) the enclosing object's `required` array and removed from the property; the non-standard `type` values `mixed`/`any` are dropped (omitting `type` is the valid "any type" form). Nested object `properties` and array `items` normalize recursively; an already-standard schema is unchanged.
    - Runs in `ToolProjector::describe()` after parameter-pinning projection (new `ToolParameterScope::normalizeForModel()`); affects only the schema the model sees, not author config or validation.
- **Per-group icons on the injected config fieldsets** (`flowdrop_node_type`, `flowdrop_ui_components`)
    - The reserved-config fieldset groups now carry meaningful icons — General (cog), Execution (bolt), Ports (arrows-right-left) — threaded through `UiSchemaGenerator` into the emitted Group element and rendered with the filled header-bar fieldset styling from the rebuilt `@flowdrop/flowdrop` bundle.

### Removed

- **StateGraph ApprovalGate subsystem** (`flowdrop_stategraph`) — removed (deprecated in 1.6.0)
    - Gone: the `approval_gate` node plugin and the entire surface — `ApprovalGateInterface`, `ApprovalStatus`, `ApprovalGateHandler`, the `flowdrop_stategraph.approval_gate_handler` service, `ApprovalRequiredException`, and the three `ApprovalGate*Event` classes.
    - Use the `flowdrop_interrupt` HITL system instead: the `confirmation` (approve/reject) or `form_input` (approval with notes) nodes, interrupt entities, and `InterruptRequiredException`.
    - `StateGraphOrchestrator` still catches `InterruptExceptionInterface` (the modern path is unaffected); it no longer advertises the `approval_gates` capability. See <https://www.drupal.org/node/3593796>.
- **`SessionService::sendMessage()`** (`flowdrop_session`) — removed (deprecated in 1.6.0)
    - Use `SessionTurnService::executeTurn()` for a chat turn (post + execute, with the concurrent-turn guard and turn events), or `postMessage()` to append to the room without executing.
    - Its private scheduling helpers and the then-unused `@queue` / deferred-scheduler constructor dependencies were dropped with it. See <https://www.drupal.org/node/3593549>.
- **`InterruptManagerInterface::createInterrupt()` and `InterruptRequiredException::$interrupt`** (`flowdrop_interrupt`) — removed (deprecated in 1.4.0)
    - Create interrupts by throwing `InterruptRequiredException` with an `InterruptMessageInterface`, or — for synchronous creation — build an `InterruptCreationData` and call `InterruptFactoryInterface::create()`.
    - Read the entity via `getInterrupt()` and the message via `getInterruptMessage()`. See <https://www.drupal.org/project/flowdrop/issues/3591539>.
- **`AgentExecutorInterface` and `AgentTraceInterface`** (`flowdrop_runtime`) — removed (deprecated in 1.6.0)
    - Also gone: `SynchronousOrchestrator`'s optional `$agentExecutor` constructor argument and its `executeAgentNode()` dispatch path.
    - Agent nodes now execute through the standard node-execution path: implement `ToolsAwareInterface` on the processor — tools wired via `tool_availability` edges are injected with `setTools()` and the result is returned from `process()` (no separate executor, `DependencyGraph`, or `WorkflowDTO` in plugin code).
    - No production code wired an executor, so this is a no-op for existing workflows. See <https://www.drupal.org/node/3593582>.
- **Legacy `PipelineStorageInterface` orchestrator constructor argument** (`flowdrop_runtime`) — removed (deprecated in 1.4.0)
    - The first argument of `AbstractOrchestratorBase` (and its `SynchronousOrchestrator`, `AsynchronousOrchestrator`, `SynchronousPipelineOrchestrator`, and `flowdrop_stategraph` `StateGraphOrchestrator` subclasses) no longer accepts a `PipelineStorageInterface`; pass a `PipelineStorageRegistryInterface`.
    - The internal `LegacyPipelineStorageRegistryAdapter` shim that wrapped a single storage as a registry is deleted. All shipped service definitions already inject the registry. See <https://www.drupal.org/project/flowdrop/issues/1>.

### Fixed

- **Shipped config dependency blocks were stale, mis-homed, or missing** (`flowdrop_node_type`, `flowdrop_node_processor`, `flowdrop_stategraph`, `flowdrop_chat`)
    - Config dependencies are a snapshot recomputed only on a non-sync save and imported verbatim by config sync, so 58 shipped node-type install files had carried empty `dependencies: {  }` blocks since before per-node-type provider tracking existed — declaring no module dependency despite using namespaced executor plugins.
    - Three latent install/runtime bugs fixed: (1) the `foreach` node type shipped under `flowdrop_node_processor` but its executor plugin (`flowdrop_stategraph:foreach`) lives in `flowdrop_stategraph` — moved to `flowdrop_stategraph/config/install`, since `flowdrop_node_processor` neither can nor should depend on the orchestration layer; (2) `flowdrop_chat` now declares its dependency on `flowdrop_node_processor`, which its shipped chat workflows use (`text_input`, `text_output`, `data_shaper`, `prompt_template`) but never declared — a missing module dep that failed only at runtime; (3) every shipped node-type and workflow `config/install` dependency block was regenerated from a fresh recalculation.
    - A new `ConfigDependencyIntegrityTest` installs the node-processor config and asserts no stored node-type dependency drifts from a fresh `calculateDependencies()`, guarding against recurrence.
- **Multi-source input ports resolve to the latest executor** (`flowdrop_runtime`, `flowdrop_stategraph`)
    - When several edges target one non-`multiple` input port the engine keeps a single value (never an aggregated array) — and that value must come from the most recently executed source, so resolution flows naturally into StateGraph loop order and keeps the error-recovery alternate path easy to reason about.
    - The bug: all four input-gathering paths sorted edges latest-execution-order first but then **overwrote** as they iterated, so the *earliest* executor's value won — the opposite of the documented intent. `JobExecutionWorker::buildRuntimeInputData()`, `AbstractOrchestratorBase::buildRuntimeInputData()`, and `SynchronousOrchestrator::resolveNodeInputs()` now keep the first value written (the latest executor) and ignore later collisions, with a corrected warning.
    - `StateGraphOrchestrator` (the loop path) never stamped `execution_order` on completion and resolved by raw edge order; it now stamps it (via `updateJobExecutionMetadata()`, which also sets the existing `execution_time_us`) and applies the same last-executor-wins sort.
    - Pinned by `MultiSourcePortResolutionTest`, `SynchronousOrchestratorMultiSourceInputTest`, and `StateGraphMultiSourcePortResolutionTest`.
- **Duplicate workflow CRUD routes removed; entity-generated routes win** (`flowdrop_workflow`)
    - The entity type's link templates + `AdminHtmlRouteProvider` already generate `entity.flowdrop_workflow.{collection,add_form,edit_form,delete_form}`, but the module also declared `flowdrop.workflows`/`.add`/`.edit`/`.delete` manually at the same paths — two routes per path collided, the entity-generated ones won every match, and the manual routes were left dead.
    - Knock-on: the "Edit Settings" local task pointed at the dead `flowdrop.workflow.edit`, so no tabs rendered on the workflow edit page.
    - The four redundant manual routes are removed and every reference (menu / action / task links, `MigrateNodeIdentityForm`, `WorkflowFilterForm`, and the cross-module call sites in `flowdrop_runtime` / `flowdrop_pipeline` / `flowdrop_trigger`) is repointed to the `entity.*` names.
    - The collection now follows the entity `admin_permission` (`administer flowdrop_workflow`) — admin-only, which suits a config entity.
