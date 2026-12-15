# FlowDrop Upgrade Guide

This document covers breaking changes and upgrade steps for FlowDrop, one section per release, newest first.

## Table of Contents

- [2.7.2 to 2.7.3](#272-to-273)
  - [Who the faster backfill affects](#who-the-faster-backfill-affects)
- [2.7.1 to 2.7.2](#271-to-272)
  - [The bundled editor is the released library 2.15.2](#the-bundled-editor-is-the-released-library-2152)
- [2.7.0 to 2.7.1](#270-to-271)
  - [Behaviour notes](#behaviour-notes)
- [2.7.0-beta1 to 2.7.0](#270-beta1-to-270)
  - [The bundled editor is the released library 2.15.1](#the-bundled-editor-is-the-released-library-2151)
- [2.7.0-alpha4 to 2.7.0-beta1](#270-alpha4-to-270-beta1)
  - [Trigger ports are always shown](#trigger-ports-are-always-shown)
  - [The bundled editor is the released library 2.14.0](#the-bundled-editor-is-the-released-library-2140)
  - [Calculator fails on bad input](#calculator-fails-on-bad-input)
- [2.7.0-alpha3 to 2.7.0-alpha4](#270-alpha3-to-270-alpha4)
  - [Fixes you can see](#fixes-you-can-see)
- [2.6.0 to 2.7.0](#260-to-270)
  - [Run the database updates and clear caches](#run-the-database-updates-and-clear-caches)
  - [Checklist](#checklist)
- [2.7.0-alpha2 to 2.7.0-alpha3](#270-alpha2-to-270-alpha3)
  - [No database updates](#no-database-updates)
  - [The bundled editor is the released library 2.12.0](#the-bundled-editor-is-the-released-library-2120)
  - [Theming: `<html data-theme>` is back, deprecated](#theming-html-data-theme-is-back-deprecated)
- [2.7.0-alpha1 to 2.7.0-alpha2](#270-alpha1-to-270-alpha2)
  - [Run the database updates](#run-the-database-updates)
  - [Chat binding lives in Playground settings](#chat-binding-lives-in-playground-settings)
  - [Deprecated: `turn` on the workflow interface](#deprecated-turn-on-the-workflow-interface)
  - [Behavior change: how a turn uses the binding](#behavior-change-how-a-turn-uses-the-binding)
  - [Sub-workflows: replies follow the parent's settings](#sub-workflows-replies-follow-the-parents-settings)
  - [Sessions carry per-module settings; session names link to the session page](#sessions-carry-per-module-settings-session-names-link-to-the-session-page)
  - [Bundle import keeps every module's settings](#bundle-import-keeps-every-modules-settings)
  - [Runs know their workflow version; the Assistant can read a run](#runs-know-their-workflow-version-the-assistant-can-read-a-run)
  - [Deprecated: the standalone Playground page; the editor opens in Test mode](#deprecated-the-standalone-playground-page-the-editor-opens-in-test-mode)
  - [`SessionService`: the chat-box check points at the binding](#sessionservice-the-chat-box-check-points-at-the-binding)
  - [Theming: the design tokens come from the library](#theming-the-design-tokens-come-from-the-library)
  - [Triggers: a trigger that did not fire skips itself](#triggers-a-trigger-that-did-not-fire-skips-itself)
  - [Node types: `when_missing`, and visual types are derived](#node-types-when_missing-and-visual-types-are-derived)
  - [Editor: "Match Drupal" colour scheme, zoom tiers, Switch branches](#editor-match-drupal-colour-scheme-zoom-tiers-switch-branches)
- [2.6.0 to 2.7.0-alpha1](#260-to-270-alpha1)
  - [Run the database updates: the router must be rebuilt](#run-the-database-updates-the-router-must-be-rebuilt)
  - [Deprecated: the signal and snapshot API paths moved](#deprecated-the-signal-and-snapshot-api-paths-moved)
  - [Behavior change: a wrong HTTP method is answered as JSON](#behavior-change-a-wrong-http-method-is-answered-as-json)
  - [Theming: the run page templates changed](#theming-the-run-page-templates-changed)
  - [Behavior change: lists show only the rows the viewer may view; anonymous is never an owner](#behavior-change-lists-show-only-the-rows-the-viewer-may-view-anonymous-is-never-an-owner)
  - [Deprecated: six admin route names; list builders changed](#deprecated-six-admin-route-names-list-builders-changed)
  - [Database update: session messages gain an `origin` column](#database-update-session-messages-gain-an-origin-column)
  - [Deprecated: `PlaygroundContext` and the `playground` execution-context key](#deprecated-playgroundcontext-and-the-playground-execution-context-key)
  - [Session messages: the writer, `origin` on the wire, `MessageRole::TOOL` removed](#session-messages-the-writer-origin-on-the-wire-messageroletool-removed)
  - [Deprecated: `SessionService`; inject the session contracts](#deprecated-sessionservice-inject-the-session-contracts)
  - [Post-update: chat workflows declare their turn ports](#post-update-chat-workflows-declare-their-turn-ports)
  - [Behavior change: a chat turn reads the workflow interface](#behavior-change-a-chat-turn-reads-the-workflow-interface)
  - [Sub-workflows: `shareSession`, and no trigger row in the parent's conversation](#sub-workflows-sharesession-and-no-trigger-row-in-the-parents-conversation)
  - [Playground: two reporting settings, one permission removed](#playground-two-reporting-settings-one-permission-removed)
  - [Deprecated: the Playground's per-session API paths; the session API moved](#deprecated-the-playgrounds-per-session-api-paths-the-session-api-moved)
  - [Post-update: the caption node type and visual type](#post-update-the-caption-node-type-and-visual-type)
- [2.6.0-alpha3 to 2.6.0](#260-alpha3-to-260)
  - [Database update and cache clear](#database-update-and-cache-clear)
- [2.6.0-alpha2 to 2.6.0-alpha3](#260-alpha2-to-260-alpha3)
  - [Database update: stale pending-interrupt pointers on finished runs](#database-update-stale-pending-interrupt-pointers-on-finished-runs)
  - [Removed: the retention mode `slim`](#removed-the-retention-mode-slim)
  - [Behavior change: an unrecognised `edgeType` is refused at save](#behavior-change-an-unrecognised-edgetype-is-refused-at-save)
  - [New setting: the memory value ceiling is configurable](#new-setting-the-memory-value-ceiling-is-configurable)
- [2.6.0-alpha1 to 2.6.0-alpha2](#260-alpha1-to-260-alpha2)
  - [Database updates: indexes, in a maintenance window](#database-updates-indexes-in-a-maintenance-window)
  - [Database updates: the `published` entity key is removed from pipelines and jobs](#database-updates-the-published-entity-key-is-removed-from-pipelines-and-jobs)
  - [Behavior change: blocking an account cancels its unfinished runs](#behavior-change-blocking-an-account-cancels-its-unfinished-runs)
  - [New: data retention settings and report (nothing is deleted)](#new-data-retention-settings-and-report-nothing-is-deleted)
- [2.5.1 to 2.6.0-alpha1](#251-to-260-alpha1)
  - [Database updates and cache clear](#database-updates-and-cache-clear)
  - [Behavior change: shipped node types the site lacked appear](#behavior-change-shipped-node-types-the-site-lacked-appear)
  - [Behavior change: the editor exposes WebMCP tools by default](#behavior-change-the-editor-exposes-webmcp-tools-by-default)
  - [Behavior change: the AI Assistant calls the editor's tools](#behavior-change-the-ai-assistant-calls-the-editors-tools)
  - [Site switches: Command Console and AI Assistant](#site-switches-command-console-and-ai-assistant)
  - [Wire format additions: `confirmation`, `can`, `revision`, and 409 `CONFLICT`](#wire-format-additions-confirmation-can-revision-and-409-conflict)
- [2.5.0 to 2.5.1](#250-to-251)
  - [Database updates and cache clear](#database-updates-and-cache-clear-1)
  - [Tools as an argument of execution](#tools-as-an-argument-of-execution)
- [2.4.2 to 2.5.0](#242-to-250)
  - [Post-update hook and config re-export](#post-update-hook-and-config-re-export)
  - [New node: Find and Replace](#new-node-find-and-replace)
- [2.4.1 to 2.4.2](#241-to-242)
  - [Behavior change: a pipeline's `pendingInterrupt.type` publishes the entity type](#behavior-change-a-pipelines-pendinginterrupttype-publishes-the-entity-type)
- [2.4.x to 2.4.1](#24x-to-241)
  - [Behavior change: a renamed tool node changes the name the model sees](#behavior-change-a-renamed-tool-node-changes-the-name-the-model-sees)
  - [Behavior change: an unmatched gateway outcome now throws](#behavior-change-an-unmatched-gateway-outcome-now-throws)
  - [Behavior change: unexposed outputs stop being delivered](#behavior-change-unexposed-outputs-stop-being-delivered)
  - [Behavior change: `conversation_buffer` moves two keys to the top level](#behavior-change-conversation_buffer-moves-two-keys-to-the-top-level)
  - [Behavior change: a case-insensitive regex keeps its pattern](#behavior-change-a-case-insensitive-regex-keeps-its-pattern)
  - [Behavior change: identifiers with a trailing newline are refused](#behavior-change-identifiers-with-a-trailing-newline-are-refused)
  - [Behavior change: validation reaches nodes it used to skip](#behavior-change-validation-reaches-nodes-it-used-to-skip)
  - [Requirement: asynchronous runs need a working lock backend](#requirement-asynchronous-runs-need-a-working-lock-backend)
  - [Wire format change: thrown API refusals are JSON, and some carry `error_code`](#wire-format-change-thrown-api-refusals-are-json-and-some-carry-error_code)
  - [Wire format change: a missing pipeline `created` publishes `null`](#wire-format-change-a-missing-pipeline-created-publishes-null)
- [2.3.x to 2.4.0](#23x-to-240)
  - [Post-update hook and config re-export](#post-update-hook-and-config-re-export-1)
  - [New permission: `administer flowdrop_port_shape`](#new-permission-administer-flowdrop_port_shape)
  - [Correctness fix: the `reason` node's `messages` input declares the `messages` lane](#correctness-fix-the-reason-nodes-messages-input-declares-the-messages-lane)
  - [Behavior change: `mixed` is the single sink, and `any` is deprecated](#behavior-change-mixed-is-the-single-sink-and-any-is-deprecated)
  - [Correctness fix: seven shipped ports change lane](#correctness-fix-seven-shipped-ports-change-lane)
  - [Wire format change: `defaultDataType` is `mixed`](#wire-format-change-defaultdatatype-is-mixed)
  - [Behavior change: launch and session-turn endpoints widen](#behavior-change-launch-and-session-turn-endpoints-widen)
  - [Visual change: seven lanes change colour](#visual-change-seven-lanes-change-colour)
  - [For module authors: a lane goes in `x-data-type`, not `type`](#for-module-authors-a-lane-goes-in-x-data-type-not-type)
  - [For module authors: `x-display-order` is no longer read](#for-module-authors-x-display-order-is-no-longer-read)
  - [For module authors: the nested `flowdrop` authoring-flags key is no longer read](#for-module-authors-the-nested-flowdrop-authoring-flags-key-is-no-longer-read)
  - [`@api` addition: the port shape extension point](#api-addition-the-port-shape-extension-point)
- [2.2.x to 2.3.0](#22x-to-230)
  - [Post-update hooks and config re-export](#post-update-hooks-and-config-re-export)
  - [Access change: driving a session requires `update`](#access-change-driving-a-session-requires-update)
  - [Behavior change: loops define membership and refuse cross-round input](#behavior-change-loops-define-membership-and-refuse-cross-round-input)
  - [Behavior change: a blank advanced cron schedule stops firing](#behavior-change-a-blank-advanced-cron-schedule-stops-firing)
  - [Behavior change: State Storage `delete` and `clear` refuse](#behavior-change-state-storage-delete-and-clear-refuse)
  - [Behavior change: StateGraph delivers explicitly emitted wire NULLs](#behavior-change-stategraph-delivers-explicitly-emitted-wire-nulls)
  - [Behavior change: declared-required workflow inputs are enforced at launch](#behavior-change-declared-required-workflow-inputs-are-enforced-at-launch)
  - [Behavior change: the direct-sync engine refuses loopback workflows](#behavior-change-the-direct-sync-engine-refuses-loopback-workflows)
  - [Behavior change: the `user` and `session` memory scopes resolve — or refuse](#behavior-change-the-user-and-session-memory-scopes-resolve--or-refuse)
  - [Behavior change: dashboard cards follow the destination route's access](#behavior-change-dashboard-cards-follow-the-destination-routes-access)
  - [Wire format change: `jobs[].pipeline_id`](#wire-format-change-jobspipeline_id)
  - [`@api` tightening: `artifacts` is a forbidden port name](#api-tightening-artifacts-is-a-forbidden-port-name)
  - [For module authors: `ConversationBuffer` constructor](#for-module-authors-conversationbuffer-constructor)
- [2.1.x to 2.2.0](#21x-to-220)
  - [The confirmation governance map](#the-confirmation-governance-map)
  - [Post-Update Step and config re-export](#post-update-step-and-config-re-export)
  - [New permission: `administer flowdrop confirmation policy`](#new-permission-administer-flowdrop-confirmation-policy)
  - [New behavior: gate questions expire](#new-behavior-gate-questions-expire)
  - [New behavior: who owns a gate question](#new-behavior-who-owns-a-gate-question)
  - [Trust boundary: what the gate does and does not guarantee](#trust-boundary-what-the-gate-does-and-does-not-guarantee)
- [2.0.0 to 2.1.0](#200-to-210)
  - [Post-Update Step](#post-update-step)
  - [New behavior: the confirmation gate, and who it applies to](#new-behavior-the-confirmation-gate-and-who-it-applies-to)
  - [For module authors: shipped node types and `requires_confirmation`](#for-module-authors-shipped-node-types-and-requires_confirmation)
- [1.x to 2.0.0](#1x-to-200)
  - [Requirement change: Drupal 11.3](#requirement-change-drupal-113)
  - [Removed: `SessionService::sendMessage()`](#removed-sessionservicesendmessage)
  - [Removed: `InterruptManagerInterface::createInterrupt()` and `InterruptRequiredException::$interrupt`](#removed-interruptmanagerinterfacecreateinterrupt-and-interruptrequiredexceptioninterrupt)
  - [Removed: `AgentExecutorInterface` and `AgentTraceInterface`](#removed-agentexecutorinterface-and-agenttraceinterface)
  - [Removed: legacy `PipelineStorageInterface` orchestrator constructor argument](#removed-legacy-pipelinestorageinterface-orchestrator-constructor-argument)
  - [Removed: StateGraph ApprovalGate subsystem](#removed-stategraph-approvalgate-subsystem)
  - [Removed: legacy `/playground` route](#removed-legacy-playground-route)
  - [`@api` additions that affect third-party code](#api-additions-that-affect-third-party-code)
  - [Behavior change: the StateGraph loop now enforces `timeout`](#behavior-change-the-stategraph-loop-now-enforces-timeout)
  - [Behavior change: a failed node now fails the run, and auto-retry is off by default](#behavior-change-a-failed-node-now-fails-the-run-and-auto-retry-is-off-by-default)
  - [Stored format change: workflow node metadata slimmed to its source of truth](#stored-format-change-workflow-node-metadata-slimmed-to-its-source-of-truth)
  - [For module authors: regenerate shipped node-type and workflow config dependencies](#for-module-authors-regenerate-shipped-node-type-and-workflow-config-dependencies)
  - [Post-Update Steps](#post-update-steps)
- [1.0.0-beta1 to 1.0.0-beta2](#100-beta1-to-100-beta2)
- [1.0.0-alpha5 to 1.0.0-beta1](#100-alpha5-to-100-beta1)
- [1.0.0-alpha4 to 1.0.0-alpha5](#100-alpha4-to-100-alpha5)
- [1.0.0-alpha3 to 1.0.0-alpha4](#100-alpha3-to-100-alpha4)
- [1.0.0-alpha2 to 1.0.0-alpha3](#100-alpha2-to-100-alpha3)
- [1.0.0-alpha1 to 1.0.0-alpha2](#100-alpha1-to-100-alpha2)
- [0.6.x to 1.0.0-alpha1](#06x-to-100-alpha1)
- [Pre-Release to 1.0.0](#pre-release-to-100)
  - [Database Updates](#database-updates)
  - [API Changes](#api-changes)
  - [Configuration Changes](#configuration-changes)
- [Version 0.4.x Changes](#version-04x-changes)
- [Version 0.3.x Changes](#version-03x-changes)

---

## 2.7.2 to 2.7.3

No new database updates: this release adds no update hooks and no
post-updates. Clear caches (`drush cr`). No `@api` change.

### Who the faster backfill affects

The post-update `flowdrop_pipeline_post_update_backfill_job_pipeline_id`
shipped in 2.6.0. 2.7.3 rewrites how it runs; what it writes is unchanged.

- **Already on 2.6.0 or later, updates finished:** it ran once and is
  recorded. Nothing runs again and there is nothing to do.
- **Upgrading from 2.5.x or earlier:** it is still pending and runs the new
  code. On MariaDB before 11.1 with many pipelines, expect seconds or minutes
  instead of up to an hour.
- **A `drush updb` that was stopped during this backfill:** the post-update
  is only recorded once it finishes. Run `drush updb` again; it skips the
  jobs it already filled in.

---

## 2.7.1 to 2.7.2

No database updates: this release has no update hooks and no post-updates.
Clear caches (`drush cr`). Only the bundled library changed.

### The bundled editor is the released library 2.15.2

`flowdrop_ui_components/lib/flowdrop` is `@flowdrop/flowdrop` 2.15.2
(`package.json` names `^2.15.2`). A site that builds the library itself should
rebuild from 2.15.2. The one change you will notice: a collapsed section in a
node's config panel, such as General, no longer folds shut while you type in
one of its fields.

---

## 2.7.0 to 2.7.1

No database updates: this release has no update hooks and no post-updates.
Clear caches (`drush cr`). A patch release of run fixes; no `@api` change.

### Behaviour notes

- **A cancelled run stays cancelled and is announced once.** A run cancelled
  on the entity (session Stop, admin Cancel, overlap Terminate, the expiry
  reaper) is no longer finished as `completed` by the loop that was running
  it, and a finished run is no longer driven again by a late resume or a
  duplicate queue item. A subscriber to the run's completion event sees it
  once, from whoever ended the run.
- **A queue worker that finds a run held puts the item back.** When another
  process holds a run's execution claim, the worker raises
  `DelayedRequeueException` and the queue offers the item again later,
  instead of consuming it. Expect such an item to show up again in the queue
  for a short while.
- **The budget signal lasts only while the run is paused.** With
  `flowdrop_interrupt` enabled, the "Execution budget reached" Pause signal
  still appears in the inbox while the run waits for its continuation. When
  the continuation starts, the signal is cancelled and leaves the inbox; the
  next budget pause raises a new one. A Pause or Cancel from a person during
  the continuation is honoured, and the Cancel and Pause routes accept one
  again.
- **Resolving the budget signal of an asynchronous run resumes nothing in
  the request.** When the queue worker paused the run on its budget, it has
  already queued the continuation; resolving the signal leaves the run to
  that item and queues no other. This holds however the run was started (the
  workflow launcher or an admin form). Synchronous and StateGraph runs still
  resume in the request.
- **Errors after a run's outcome is saved are logged, not thrown.** An
  exception from a `PipelineCompletedEvent` subscriber, or from the snapshot
  or final checkpoint the engine writes after it, no longer escapes the
  synchronous pipeline or StateGraph engine: the run keeps its saved outcome
  and the error is logged on the `flowdrop_runtime` / `flowdrop_stategraph`
  channel.
- **A new queue action, `resume`.** When a person answers a question while
  another process holds the run, the answer queues a
  `flowdrop_runtime_pipeline_execution` item with `action: resume`. The job
  stays `interrupted` until a worker takes that item; a site that processes
  the queue only on cron sees the run continue on the next cron run.
- **A question raised on a run cancelled meanwhile is cancelled.** Its job is
  marked `cancelled` and the question no longer shows in the inbox.

---

## 2.7.0-beta1 to 2.7.0

No database updates: this release has no update hooks and no post-updates.
Clear caches (`drush cr`). Only the bundled library changed since the beta.

### The bundled editor is the released library 2.15.1

`flowdrop_ui_components/lib/flowdrop` is `@flowdrop/flowdrop` 2.15.1
(`package.json` names `^2.15.1`). A site that builds the library itself should
rebuild from 2.15.1. FlowDrop for Drupal uses none of 2.15.0's additions
(`runCommand`, `onExternalEdit`, `workflowSettingsSchema`), so the editor
behaves as it did. The one change you may notice is in node config forms with an
autocomplete field whose schema sets `fetchOnFocus: true` and `minChars: 0`: a
filled field shows its label instead of the stored value, and opening the form
sends one extra request per such field. FlowDrop for Drupal's own forms have no
such field.

---

## 2.7.0-alpha4 to 2.7.0-beta1

No database updates: this release has no update hooks and no post-updates.
Clear caches (`drush cr`). From this beta on, the 2.7.0 API is frozen: only bug
fixes go in before the stable release.

### Trigger ports are always shown

Every node that has a `trigger` input or output now shows it, and nothing can
hide it: not an instance's Show/Hide, not the node type's reserved-port
setting. A start node still has no trigger input and a terminal node no
trigger output.

- Stored settings are left alone. A node type with
  `reserved_port_exposure.trigger_input: false` (or `trigger_output`) keeps
  that value in config; it is just no longer read, and
  `isReservedPortExposedByDefault()` returns TRUE for both keys. A workflow
  that wired a trigger its node type hid by default keeps working.
- The node metadata API marks the port `exposureLocked: true`. The editor
  shows it as on with a lock badge and no toggle; the node type form shows the
  Exposed checkbox ticked and read-only.
- The lock goes by the port name `trigger`, including a `trigger` port a
  plugin declares in its own schema. `loop_back` stays the author's to toggle.

Expect trigger ports to appear on nodes where an author had hidden them.
Nothing that ran before runs differently.

### The bundled editor is the released library 2.14.0

`flowdrop_ui_components/lib/flowdrop` is `@flowdrop/flowdrop` 2.14.0
(`package.json` names `^2.14.0`). A site that builds the library itself should
rebuild from 2.14.0, which is the version that reads `exposureLocked`. What
you will see:

- In the Ports tab, a port that still has connections, or is on the workflow
  interface, cannot be hidden and says what to do first.
- Console `clear` keeps the workflow's interface (entries stay, bindings are
  dropped); `clear --all` removes the interface and the Playground chat
  settings as well.
- Deleting a node removes the Playground replies that named it, so the
  workflow no longer refuses to save.
- The library's "Default" theme is now called "Classic", and the UI settings
  form says so. The stored value stays `default`, which the library loads as
  Classic until 3.0.

### Calculator fails on bad input

The Calculator node now takes the error edge where it used to report a
successful `0` or `INF` (#3592483). It fails on:

- an entry in `values` that is not an int, a float or a numeric string (it used
  to be dropped without a word); a single numeric value outside a list is a
  one-element list, anything else non-numeric fails;
- a wrong number of values: `sqrt` takes exactly one value, `power` exactly
  two, every other operation at least one. The old replacement of a short list
  by `[0, 0]` is gone, so `add` of `[7]` is now 7 and `sqrt` of `[9]` is 3;
- division by zero (it used to return `INF`), the square root of a negative
  number, and any result that is not a finite number.

A workflow that relied on the `0` fallback now needs an error edge, or input
that is checked before it reaches the Calculator.

---

## 2.7.0-alpha3 to 2.7.0-alpha4

No database updates: this release has no update hooks and no post-updates.
Clear caches (`drush cr`).

### Fixes you can see

- A workflow's Interface tab can expose a node's dynamic port (a Prompt
  Template's named inputs, a Data Mapper's outputs). Before, the save refused
  it with `R4_PORT_MISSING`. Nothing that validated before validates
  differently.
- The `LOOP_PORT_BEHIND_GATEWAY` finding is narrower. It no longer shows for a
  consumer fed only from behind a gateway branch, because that consumer is
  skipped on a round the gateway routes the other way. It still shows when
  another input starts the consumer on that round. Expect some Doctor findings
  to disappear.
- The `entity.presave` and `form.validate` trigger event types now say that
  the run only observes. Behaviour is unchanged. Nothing ever applied a run's
  result to the entity or the form.
- The bundled editor is the released `@flowdrop/flowdrop` 2.13.0
  (`package.json` names `^2.13.0`). A site that builds the library itself should
  rebuild from 2.13.0. Its one addition is the `playground` mount option below.
- **Load library defaults** now loads the current library defaults: the
  Graphite theme and the light colour scheme (it loaded Default and dark
  before), plus the layout gaps, sidebar widths and other keys added since
  1.10.0. It does not change
  settings a site has already saved. Load the defaults again only if you want
  them.
- Drift detection ignores key order in schema fragments, so a workflow is no
  longer reported as drifted because its keys came in another order.
- Test mode and the standalone Playground stop polling a completed or failed
  session, and start again on the next turn. Test mode needs the bundled 2.13.0.

---

## 2.6.0 to 2.7.0

This is the one path for a site on 2.6.0. It does not repeat the alpha
sections. Each item in the checklist links to the section that has the detail.
A site on an alpha should read the sections between its version and this
release instead.

### Run the database updates and clear caches

```bash
drush updatedb
drush cr
```

The updates are described in
[2.6.0 to 2.7.0-alpha1](#run-the-database-updates-the-router-must-be-rebuilt)
and [2.7.0-alpha1 to 2.7.0-alpha2](#run-the-database-updates). Run them
together in one `drush updatedb`, in a maintenance window on a large site: one
adds an index to the pipeline table. If the sessions update says sessions were
not checked, run `drush flowdrop:playground:mark-sessions`. If you manage
config in code, run `drush config:export` afterwards.

### Checklist

- **Chat binding.** A workflow's chat is now stored in its Playground settings.
  The upgrade writes it for every workflow that chats today. A workflow of
  `text_input` / `text_output` nodes only has no chat until you set one up.
  Check your chat workflows in Test mode.
  See [Chat binding lives in Playground settings](#chat-binding-lives-in-playground-settings),
  [Behavior change: how a turn uses the binding](#behavior-change-how-a-turn-uses-the-binding)
  and [Sub-workflows: replies follow the parent's settings](#sub-workflows-replies-follow-the-parents-settings).
- **Deprecated interface `turn`.**
  [Deprecated: `turn` on the workflow interface](#deprecated-turn-on-the-workflow-interface).
- **Deprecated API paths and routes.** The signal and snapshot API paths moved,
  and six admin route names are deprecated. Update your clients and links
  before 3.0. See
  [the signal and snapshot API paths](#deprecated-the-signal-and-snapshot-api-paths-moved)
  and [six admin route names](#deprecated-six-admin-route-names-list-builders-changed).
  Change record: https://www.drupal.org/node/3628486
- **Deprecated services and classes.**
  [`SessionService`](#deprecated-sessionservice-inject-the-session-contracts),
  [`PlaygroundContext`](#deprecated-playgroundcontext-and-the-playground-execution-context-key)
  and [the standalone Playground page](#deprecated-the-standalone-playground-page-the-editor-opens-in-test-mode).
- **Behaviour changes.**
  [A wrong HTTP method is answered as JSON](#behavior-change-a-wrong-http-method-is-answered-as-json),
  [lists show only the rows the viewer may view](#behavior-change-lists-show-only-the-rows-the-viewer-may-view-anonymous-is-never-an-owner),
  [reporting rows are the Playground's](#behavior-change-reporting-rows-are-the-playgrounds),
  [a trigger that did not fire skips itself](#triggers-a-trigger-that-did-not-fire-skips-itself)
  and [node types: `when_missing` and derived visual types](#node-types-when_missing-and-visual-types-are-derived).
- **Theming.** The run page templates changed, the design tokens now come from
  the library, and `<html data-theme>` is deprecated. See
  [the run page templates](#theming-the-run-page-templates-changed),
  [the design tokens](#theming-the-design-tokens-come-from-the-library) and
  [`<html data-theme>`](#theming-html-data-theme-is-back-deprecated).
  The editor is the released `@flowdrop/flowdrop` 2.12.0, see
  [the bundled editor](#the-bundled-editor-is-the-released-library-2120).
- **Then 2.7.0-alpha3 to 2.7.0-alpha4**, for the fixes you can see in that release:
  [Fixes you can see](#fixes-you-can-see).
- **Then 2.7.0-alpha4 to 2.7.0-beta1**:
  [trigger ports are always shown](#trigger-ports-are-always-shown),
  [the bundled editor is 2.14.0](#the-bundled-editor-is-the-released-library-2140)
  and [the Calculator fails on bad input](#calculator-fails-on-bad-input).
- **Then 2.7.0-beta1 to 2.7.0**:
  [the bundled editor is 2.15.1](#the-bundled-editor-is-the-released-library-2151).

---

## 2.7.0-alpha2 to 2.7.0-alpha3

Coming from 2.6.0 or 2.7.0-alpha1, read the earlier 2.7.0 sections first; this
one only adds to them.

### No database updates

This alpha has no update hooks and no post-updates. Clear caches (`drush cr`)
so the new library version string reaches the asset URLs.

### The bundled editor is the released library 2.12.0

2.7.0-alpha2 bundled a development build of the next `@flowdrop/flowdrop`
release. This alpha bundles the published 2.12.0, and
`flowdrop_ui_components/lib/flowdrop/package.json` names `^2.12.0`. A site that
builds the library itself should rebuild from 2.12.0; one that uses the
committed build needs nothing.

What changes for people using the editor:

- **Tidy up** lays out the graph (canvas broom, pane menu ⇧⌥T) or one node
  (node menu ⇧S), as one undo step. The Console's `layout beautify` and the
  WebMCP `beautify_layout` tool now run the same sweep rather than a
  spacing-only pass, so scripted calls move cards further than they used to.
- **Loopback edges draw as return lanes** under the loop body. There is no
  setting to turn this off.
- **Layout gaps are multiples of 20 px.** A stored `editor.layoutGapX` /
  `layoutGapY` rounds to the grid; a `--gap-x` / `--gap-y` or a WebMCP gap off
  the grid is refused with `INVALID_ARGUMENT`. If the default settings JSON on
  the UI Settings page (`/admin/flowdrop/config/ui-settings`) sets a gap, use a
  multiple of 20.

For site code: `getStatusColor()`, `getStatusBackgroundColor()` and
`getStatusTextColor()` return a `var(--fd-status-*)` reference, not a hex
colour. Use the value in CSS; code that parses it as hex must read the
`--fd-status-*` tokens instead.

### Theming: `<html data-theme>` is back, deprecated

The development build in 2.7.0-alpha2 set the resolved colour scheme only on
each editor's scope element, so site CSS keyed on `html[data-theme="dark"]`
stopped matching. 2.12.0 mirrors the scheme to `<html data-theme>` again from
every mounted editor, as a deprecated compatibility path that is removed in
3.0. Key dark-mode overrides on `[data-theme="dark"]` without the `html`
qualifier: it matches the editor scope today and keeps matching after 3.0.

---

## 2.7.0-alpha1 to 2.7.0-alpha2

Coming from 2.6.0, read the [2.6.0 to 2.7.0-alpha1](#260-to-270-alpha1) section
first, then this one. Two of its parts are replaced here: the post-update that
declared chat turn ports on the interface no longer exists, and a turn reads the
workflow's Playground settings rather than the interface (see
[Chat binding lives in Playground settings](#chat-binding-lives-in-playground-settings)).

### Run the database updates

Run `drush updatedb`, then `drush cr`. The updates and post-updates are:

- `flowdrop_session_update_10007()`: the `third_party_settings` field on sessions.
- `flowdrop_pipeline_update_10009()`: the `started_by` field on pipelines.
- `flowdrop_ui_components_update_10007()` to `_10010()`: console placement,
  the theme and branding keys, the host colour scheme, the zoom tiers (each
  described below).
- `flowdrop_playground_post_update_move_interface_turn_ports()`: writes the
  chat binding into the Playground settings of every workflow that chats.
- `flowdrop_playground_post_update_mark_playground_sessions()`: marks the
  sessions the Playground created. If the update says sessions were not
  checked, run `drush flowdrop:playground:mark-sessions` after it.
- `flowdrop_chat_post_update_default_run_tools()`: stores `run_tools: true`.
- `flowdrop_trigger_post_update_trigger_event_input()` and
  `flowdrop_trigger_post_update_trigger_payload_ports()`: the reserved `event`
  input and the payload ports on every trigger node type.

If you manage config in code, export after updating (`drush config:export`):
several of these write to config, and the next import would undo them.

### Chat binding lives in Playground settings

Run `drush updatedb`. Since 2.7.0 a workflow **has no chat until somebody sets
it up**. A session turn no longer guesses which node takes the person's
message or which nodes reply (the 2.6 rule: the first node whose id contains
`chat_input.` or `text_input.`; every node whose type contains `chat_output`,
`text_output` or five other substrings). It reads the workflow's chat binding,
and a workflow without one has none: nothing is chosen by node id or node
type.

The binding is stored per workflow, with the workflow, as
`third_party_settings.flowdrop_playground.chat`:

```yaml
third_party_settings:
  flowdrop_playground:
    chat:
      message: message                 # interface input the person's message fills
      history: { input: history, limit: 10 }   # optional; limit 1 to 500, default 10
      session_id: null                 # optional interface input for the session id
      message_id: null                 # optional interface input for the message id
      replies:                         # node ports whose results print as replies
        - { node_id: chat_output.2, port: message }
      sub_workflow_replies: false      # see "Sub-workflows" below
```

Inputs are named by their interface entry name (each entry at most once);
replies name a node and a port, and need not be on the interface. A turn
resolves the binding in this order: the stored settings, else the
interface's deprecated `turn` annotations (below), else no chat. The settings
travel with the workflow in config export and in bundles, make the workflow
depend on `flowdrop_playground`, and are dropped if the Playground is
uninstalled; the module is still optional for sessions, turns and workflows.
The workflow API reads and writes them as `playground.chat` on a workflow
save (`null` clears), and every workflow payload carries
`playground: {chat, resolved, source}` (`source`: `settings`,
`interface_turn` or `none`).

What this means for a workflow with no chat:

- A turn with a `content` message is refused with a 400
  (`error_code: MESSAGE_NOT_ACCEPTED`; `TurnMessageRefusedException`, `@api`)
  before anything is posted. A turn with `inputs` alone still runs, and
  writes no assistant row unless replies are bound.
- The Playground page shows no chat box. The workflow's own form inputs still
  work, and `auto_run` still applies to a workflow that takes no message.

**What the upgrade writes.**
`flowdrop_playground_post_update_move_interface_turn_ports()` walks every
stored workflow once (25 per batch) and writes the settings for each workflow
that chats today, so no site loses a working chat:

- A workflow that declares `turn` on its interface (2.7.0-alpha1 sites, or
  config you wrote) gets the binding those declare, and the `turn` keys (with
  the `meta.limit` a `history` entry owned; every other `meta` key stays) are
  removed from its interface.
- Otherwise a workflow with `chat_input` / `chat_output` nodes gets the
  binding the 2.6 chat found by node **type**: the first chat input's
  `message` input, and its `history`, `sessionId` and `messageId` inputs when
  the node's same-named output is wired or shown on the canvas, are exposed
  as interface inputs where they are not yet (so the contract version moves
  for such a workflow), and each `chat_output`'s `message` port becomes a
  reply by node port. No output entry is added to the interface.
- A workflow that already has Playground settings is left alone, so a second
  run changes nothing.
- Where the 2.6 guess would have chatted differently (the message went to a
  node picked by its id that is not the chat input; a node whose type only
  contains one of the reply substrings printed to the chat), the workflow is
  still moved, and the `flowdrop_playground` log has a warning "now chats
  differently than before the upgrade" naming the difference. Check its
  settings.
- A binding that does not fit its workflow (a reply on a deleted node) is
  logged and left with its interface `turn`, which a turn still reads; the
  rest of the workflows are moved.

**What it leaves without chat.** A workflow that chats only through
`text_input` / `text_output` nodes (or has no chat nodes) gets nothing and has
no chat afterwards; the 2.6 guess would have chatted with a `text_input`. The
workflow doctor lists workflows with chat-shaped nodes and no settings
(info, `PLAYGROUND_CHAT_NOT_SET_UP`; a valid state, not a fault).

**Setting a chat up** (for those, for new workflows, and for config you
deploy after the update, which the post-update did not see). Workflows created
after 2.7.0 start with no chat. Either:

- add `playground.chat` to the workflow save through the workflow API, or
  edit the settings in the exported workflow YAML (shape above); a save is
  refused with a 422 (`invalid_playground_chat`, locator `playground.chat`,
  the problem named) when a name does not fit the workflow; or
- open the workflow doctor: where the workflow has `chat_input` /
  `chat_output` nodes it offers "Set up the chat from the chat nodes"
  (a derivation like the upgrade's). The bundled editor (`@flowdrop/flowdrop`
  2.10.1) has no panel for the settings yet; its Chat turn selector still
  writes the deprecated interface `turn`.

**The workflow doctor.** The `turn_ports` diagnostic and its "Declare the
chat turn ports" remedy are gone; `playground_chat` (flowdrop_playground)
replaces them and reports: the interface still declares `turn` (warning
`PLAYGROUND_TURN_DECLARED`, remedy "move to the Playground settings"); a
message bound and no reply (warning `PLAYGROUND_CHAT_HALF_SET`); an input,
reply node or reply port the settings name is gone (warnings
`PLAYGROUND_INPUT_MISSING`, `PLAYGROUND_REPLY_NODE_MISSING`,
`PLAYGROUND_REPLY_PORT_MISSING`, remedy drops the stale references); and the
info above.

**A save that strands the settings is refused.** A workflow API save whose
Playground settings point at an input, reply node or reply port the saved
workflow does not have is refused with a 422 carrying one of the three
`PLAYGROUND_*_MISSING` codes. Deleting a reply node is fine when the same
save clears or corrects `playground.chat`. Only a problem the save introduces
refuses it: a workflow whose settings already dangled stays editable, and the
doctor reports it.

### Deprecated: `turn` on the workflow interface

2.7.0-alpha1 let an interface entry carry a `turn` key (`message`, `history`,
`session_id`, `message_id` on inputs, `reply` on outputs). The binding moved
into the Playground settings above, so `turn` is **deprecated in 2.7.0 and
removed in 3.0**. Until then it still works: a workflow without Playground
settings is bound by its `turn` annotations, and R15 still holds them to
their shape (`R15_TURN_UNKNOWN`, `R15_TURN_DIRECTION`, `R15_TURN_DUPLICATE`,
`R15_TURN_TYPE`, `R15_TURN_META_INVALID`).

- Validating a workflow that carries `turn` adds one warning,
  `R15_TURN_DEPRECATED`, per entry (`ValidationWarning::getCode()`, new and
  optional); it never blocks a save. A workflow API save that still sends
  `turn` answers with a `deprecations` notice in the success envelope.
- The doctor offers to move it (`PLAYGROUND_TURN_DECLARED`, above).
- The doctor mutation `SetExposureTurn` and the `WorkflowTurnPorts` helper are
  deprecated with `turn` (documented, not tagged `@deprecated`, because the
  module still reads `turn`). `InterfaceTurn` stays: its values are the
  vocabulary of the port fillers. The new mutations are
  `SetThirdPartySetting` (`@api`) and `ClearExposureTurn` (`@internal`).
- The 2.7.0-alpha1 post-update `flowdrop_workflow_post_update_derive_interface_turn_ports()`
  is gone, with no replacement under that name: a site that ran it has `turn`
  on its interface, and the post-update above moves it. Upgrading from 2.6.0
  never ran it.
- `LegacyChatInputLocator` and `LegacyReplyMatcher` (the 2.6 guess, kept in
  alpha1 as a fallback) are deprecated with no callers left.

### Behavior change: how a turn uses the binding

- **Resolver.** `TurnBindingResolverInterface` (`flowdrop_session`, `@api`,
  service `flowdrop_session.turn_binding_resolver`) resolves a `TurnBinding`
  (`@internal`) from a session and a workflow. The turn, a queued or deferred
  turn, an interrupt resume and a child running in its parent's session all
  ask it, so they bind alike. The shipped resolver reads the deprecated
  interface `turn`; `flowdrop_playground` decorates it with the Playground
  settings. Decorate the service to bind differently. Code that called
  `SessionService::findChatInputNode()` or `hasChatInputNode()` asks the
  resolver (`->hasMessage()`).
- **The guess is gone, not deferred.** 2.7.0-alpha1 kept the 2.6 guess for a
  workflow that declared no turn port, to be removed in 3.0. It is removed
  now: such a workflow has no chat. `LegacyChatInputLocator` and
  `LegacyReplyMatcher` are deprecated with no callers, and the warning "Workflow
  … declares no chat turn ports" is no longer logged.
- **No message port, no message.** A workflow whose binding has no `message`
  input (form-only, or never set up) refuses a turn with a message with a 400
  (`error_code: MESSAGE_NOT_ACCEPTED`). Both session doors accept a body with
  `inputs` and no `content`.
- **History.** The bound `history` input gets the newest `limit` user and
  assistant rows written by a person or a workflow (engine rows, Playground
  reports and interrupt questions excluded), counted after that filter, the
  turn's own message included. Nothing is cached in
  `session.metadata.message_history` any more.
- **Replies.** Every bound reply port becomes one assistant row
  (`origin: workflow`). A waited turn's `TurnResult::outputs` has every output
  the interface declares.
- **Code.** To put a value on a bound input of your own, tag a
  `TurnPortFillerInterface` service `flowdrop_session.turn_port_filler`
  (`@api`). A resumed top-level run fires `SessionTurnCompletedEvent` again
  for its turn; a subscriber that assumed one event per turn id must allow a
  later one with the stop's status.

### Sub-workflows: replies follow the parent's settings

The child is never filled from the parent's turn and never bound by the
parent's chat settings. Its replies are posted only when the **parent's**
Playground settings set `sub_workflow_replies: true`, and then as the
child's own settings name them (a child with none posts nothing). By
default the room holds the person's message and the parent's one answer.
2.7.0-alpha1 posted a child's declared `reply` ports always; a child whose
`chat_output` used to print to the parent's chat is no longer printed
(it was usually printed twice: once by the child, once by the parent
answering with it). Set the flag on the parent, and bind the child's reply
in the child's own settings, if you want it. The same goes for a child's
`text_output`, which the 2.6 guess printed into the shared conversation: a
text-only child has no chat after the upgrade. If the parent is meant to
show that text, declare it as an output of the child's interface and wire
the Run Workflow node's port of that name into a `chat_output` the
parent's settings bind as a reply. A Run Workflow node only has the output
ports the child declares.

### Sessions carry per-module settings; session names link to the session page

Run `drush updatedb`, then `drush cr`.

- `flowdrop_session_update_10007()` adds a `third_party_settings` field to
  sessions: a map keyed by module, read and written with core's accessors
  (`getThirdPartySetting()`, `setThirdPartySetting()`,
  `unsetThirdPartySetting()`, `getThirdPartyProviders()`), so a module can
  say something about the sessions it created without a column of its own.
  A creator stamps a session at creation through `RoomSpec::thirdPartySetting()`
  and `RoomRepository::create()` (`RoomSpec` is `@internal`).
- The Playground stamps `flowdrop_playground: {created: true}` on every
  session its API door and its add form create (the add form used to bypass
  `RoomRepository`).
  `flowdrop_playground_post_update_mark_playground_sessions()` marks the
  existing sessions that hold a message with `origin: playground`.
- **Run `drush flowdrop:playground:mark-sessions`** (alias
  `fd:pg:mark-sessions`) after `drush updatedb` when the post-update reports
  "N session(s) not checked". Post-updates of different modules run in no set
  order, so the pass skips sessions whose message origins are not backfilled
  yet and counts them; the command runs the same pass again, marks what is
  left, and warns when origins are still missing (run `drush updatedb`, then
  the command again). It is safe to run any number of times, and a mark does
  not change a session's `changed` time. An unmarked session is never wrong:
  it opens on the plain session page.
- **A session's name in the session lists and the workflow's Sessions tab now
  links to its session page** (`/admin/flowdrop/sessions/{id}`), whoever
  created it; `flowdrop_session` no longer knows the Playground route. Only
  for a session the Playground marked, and only for a user who may open the
  Playground page, `flowdrop_playground` adds an "Open in Playground"
  operation (the row's primary one) and a button in the session page's new
  `header_actions` slot. If you themed or overrode the session list or page
  expecting the Playground link on every row, add it back from
  `hook_entity_operation()`.
- The session page's "Started in Playground" chip now comes from
  `flowdrop_playground` and shows only on marked sessions. `flowdrop_session`
  shows a "Started by" chip only when a workflow call started the session;
  a session created by the API or another module no longer says it was
  started in the Playground.

### Bundle import keeps every module's settings

A bundle carries a workflow's third-party settings, the Playground settings
among them, and the import restores them for **every** provider, installed or
not, so nothing is lost and a module installed later finds its settings. Two
notices (valid results, never a refusal):

- `BUNDLE_THIRD_PARTY_PROVIDER_MISSING` names the providers the site lacks.
  Until the module is installed the workflow depends on a missing module,
  which a config import elsewhere refuses.
- `BUNDLE_CHAT_NOT_SET_UP` appears when the workflow has chat-shaped nodes
  (`chat_input`, `chat_output`, `text_input`, `text_output`) and the bundle
  has no Playground chat settings: it imports without a chat. This replaces
  the alpha1 warning per node that lacked turn ports.

### Runs know their workflow version; the Assistant can read a run

**Runs.** Every run a session starts after this update is stamped with the
workflow as it was: a version (it changes when a node's type, config or
metadata, an edge, an interface port or a module's third-party setting such as
the Playground chat binding changes; moving or renaming a node does not) and a
fingerprint per node. `GET /api/flowdrop/sessions/{uuid}/runs` publishes each
run with its `workflowVersion` and its bounded named `inputs` next to the
workflow's current version. A run started before the update has
`workflowVersion: null` (the Assistant reports "unknown" for what changed since
it). Nothing is migrated and the stamp is not in the pipeline API. The session
row and the message row are unchanged.

**Assistant run tools, a new setting, on by default.** The Assistant gains two
read-only server tools, `site_get_run` and `site_get_node_run`: a run's inputs,
status, failing node and error, outputs, the last chat turns and the nodes
edited since, and one node's input, output and error (long values are cut and
the cut is marked). **They send that run data to your model provider.** Only a
run the user attaches to a message is named to the model (the chat request may
carry `attachedRunId`), and each tool checks the current user's own `view`
access to the run and that it belongs to the workflow being edited; a run that
fails any of those gets one refusal. The setting `run_tools` in
`flowdrop_chat.settings` (checkbox "Run tools" under the Assistant on
`/admin/flowdrop/config/chat`) switches both off; with it off the model is not
offered the tools and a run the user attached is answered with "run tools are
switched off". `flowdrop_chat_post_update_default_run_tools()` stamps `true` on
a site that has no value, the same as a fresh install, so run `drush updatedb`.
**To keep run data away from the provider, untick "Run tools" (or set
`run_tools: false`) and export the config.** A module can offer its own switchable
server tool by implementing `ConditionalServerToolInterface` next to
`ServerToolInterface`.

### Deprecated: the standalone Playground page; the editor opens in Test mode

No database update. Clear caches (`drush cr`): there is a new hook class, a
service and a component prop.

- **The standalone Playground page is deprecated** in flowdrop:2.7.0 and
  removed in flowdrop:3.0.0, where it becomes a redirect to the editor's Test
  mode (the Playground docked into the canvas being edited). The page,
  `/admin/flowdrop/workflows/{id}/session/{session}`, keeps working until
  then and shows a notice ("The standalone Playground is deprecated; test
  workflows in the editor's Test mode.") with an **Open in the editor**
  button. A user who may not open the editor sees the notice without a button.
- **The editor opens in Test mode from a URL:**
  `/admin/flowdrop/workflows/{id}/editor?mode=test`. Only `test` is a mode;
  anything else is the usual Edit mode. The page carries it as
  `data-editor-mode="test"` on the editor container and `editor.js` passes it
  to the library as the `editorMode` mount option. The library opens Test mode
  only for an editable canvas with a saved workflow and no pipeline.
- **"Open in Playground"** (a marked session's row operation and its page
  button) opens the editor in Test mode for a user who may open the editor,
  and the standalone page for everyone else. The session is not passed on
  yet: Test mode runs the workflow's own test session.
- **The editor's navbar task** "Playground Sessions" reads **Test mode** and
  opens that URL. On the other pages of the workflow (Edit settings, Doctor,
  the sessions list) it is still the "Playground Sessions" tab.
- **New setting `test_mode_enabled`** in `flowdrop_ui_components.settings`
  (UI settings form, "Offer Test mode"). No update writes it: a site without
  the key behaves as if it were on, and new installs get `true`. Switched off,
  `?mode=test` is ignored, the editor is sent `features.testMode: false`, the
  navbar task stays the sessions tab and "Open in Playground" keeps the
  standalone page. If you override `flowdrop_ui_components:editor` or
  `flowdrop_ui_components:playground`, the editor takes an optional
  `editor_mode` prop and the playground an optional `deprecation` object
  (`message`, `action_label`, `action_url`).
- **The console placement default changes: bottom drawer.** The Command
  Console now opens as a bottom drawer (`ui.consolePlacement: below`, the editor
  library's own default) instead of in the sidebar. New installs ship `below`.
  The database update `flowdrop_ui_components_update_10007()` changes a stored
  `sidebar` to `below`, and only that: a site that stored `below` or `modal`, or
  no value, is left as it is. To get the sidebar back, set
  `consolePlacement` to `sidebar` in the `ui` object of **Default settings** at
  `/admin/flowdrop/config/ui-settings` (or in `flowdrop_ui_components.settings`
  `default_settings`) and export the config. Editors can also move it
  themselves from the editor's settings modal; a placement an editor already
  chose in the browser is kept.
- **New settings: default theme and branding.** `flowdrop_ui_components_update_10008()`
  adds `theme` (empty) and `branding` (`logo`, `name`, `link`, all empty) to
  `flowdrop_ui_components.settings`; nothing changes for an existing site. Set them
  at `/admin/flowdrop/config/ui-settings` (Appearance) and export the config. The
  **Default theme** select takes precedence over a `ui.theme` entry in **Default
  settings**: if you set one in the JSON before, it keeps applying until you pick
  a theme in the select, and then the select wins. Logo and link accept a path
  starting with a single `/` or an http(s) URL; anything else is refused. The
  Graphite theme names the Inter font and falls back to system-ui without it:
  the library build copies `fonts/inter.css`, the woff2 and its licence into
  `lib/flowdrop/build/fonts/`, and the new `flowdrop_ui_components/inter` library
  (a dependency of the editor and Playground libraries) loads the `@font-face`.
  A site that overrides those libraries needs nothing; one that aggregates
  assets through a custom pipeline should allow the `fonts/` folder.
- **The bundled editor library has Test mode.** This alpha bundles a
  development build of the next library release, so the Edit | Test switch,
  `?mode=test` and the "Test mode" task and links work.

### `SessionService`: the chat-box check points at the binding

`SessionService::findChatInputNode()` and `::hasChatInputNode()`, deprecated in
2.7.0-alpha1, now name `TurnBindingResolverInterface` as their replacement (a
bound `message` input means a chat box), not the interface's turn ports. The
rest of the [`SessionService` deprecation](#deprecated-sessionservice-inject-the-session-contracts)
is unchanged.

### Theming: the design tokens come from the library

`css/design-tokens.css` is deleted. The `flowdrop_ui_components/design-tokens`
library (name and dependents unchanged) now serves the generated
`lib/flowdrop/build/tokens.css`, a copy of the bundled library's `tokens.css`,
and `css/design-tokens-drupal.css`, which defines only tokens the library lacks.

- A site that replaced or removed `css/design-tokens.css` through
  `libraries-override` or `libraries-extend` must target the two new files.
- Custom CSS that relied on a value from the old copy now sees the library's:
  `--fd-navbar-height` is 48px (was 60px), `--fd-node-icon-bg-opacity` is 20%
  (was 40%), `--fd-node-icon-bg-opacity-hover` is 50% (was 60%). Every other
  shared token has the same value in light and dark.
- `--fd-space-10`, `--fd-space-16` and `--fd-header-height` no longer exist.
  Define them in your own theme if you used them.
- Gin's dark mode (`.gin--dark-mode`) still switches the tokens to the dark set.

### Triggers: a trigger that did not fire skips itself

- **Every trigger node type gains a reserved `event` input** (connectable,
  always exposed, required, not configurable), added to existing node types by
  `flowdrop_trigger_post_update_trigger_event_input()`. A firing delivers its
  event to the trigger that fired; the other triggers of the workflow skip,
  with every node that only they feed. Workflows with one trigger behave as
  before.
- **Refused at save and launch:** an edge into a trigger's `event` input
  (validator rule R16), and a launch request that names a reserved input
  (`event:<node id>`), which is answered like any undeclared input.
- **Payload ports:** the trigger publishes `entity`, `original`, `ref`,
  `changed_fields`, `is_new` and `actor` on ports of their own, hidden by
  default (`flowdrop_trigger_post_update_trigger_payload_ports()`). Show them in
  the editor to wire them. An event type plugin's `extractTriggerData()` now
  returns plain data only; a custom event type that returned objects should
  return plain values and may declare its shape with
  `EventPayloadSchemaInterface`.
- **Fired runs start through the launcher** when `flowdrop_workflow_executor`
  is enabled, with the trigger's orchestrator and pipeline scheduling settings,
  and record `started_by` (`{kind: trigger, trigger_config_id,
  trigger_node_id, event}` and the acting user id). Runs started by a call
  record `{kind: call}`.
- **Runs queued before the upgrade** still fire: they are read the old way
  until 3.0.

### Node types: `when_missing`, and visual types are derived

- **`when_missing`** in a node type's `parameter_config`: `fail` (the default,
  also when the key is absent) or `skip`, stored only as `skip` on a required
  parameter. A skipped node is announced like an inactive branch
  (`branch_not_active`) with `skip_reason: input_missing`; listeners of
  `NodeSkippedEvent` see it as any other skip. Nothing changes until a node
  type opts in; the trigger node types do.
- **Visual types are derived:** a node renders as `gateway` when its processor
  branches, as `default` with a tool toggle when it has a tool output, and as
  `default` otherwise (Note and Caption keep theirs). A node type's
  `visual_type` and `supported_visual_types` are ignored and no longer on the
  node type form, but stay in config; nothing is reset. The Visual Types
  settings page has no menu link or dashboard card any more. If you set a
  custom visual type on a node type, it no longer shows.

### Editor: "Match Drupal" colour scheme, zoom tiers, Switch branches

- **Colour scheme follows Drupal.** The shipped `theme.preference` changes from
  `auto` to `host`: the editor follows Gin's dark-mode setting (light without
  Gin). `flowdrop_ui_components_update_10009()` changes a stored `auto` to
  `host` and leaves an explicit `light` or `dark`.
- **Zoom tiers.** `flowdrop_ui_components_update_10010()` adds
  `editor.zoomTiers` (`{"full": 0.45, "outline": 0.25, "map": 0}`) to the
  stored default settings where it is absent. Remove a tier from the object to
  turn it off.
- **Switch branches.** The Switch node's `default_branch` now names one of its
  branches in the editor (a mark on the branch row). Stored config is
  unchanged; a `default_branch` that names no branch behaves as before.
- **Shorter editor task set.** Doctor and, where Test mode is on, Pipelines
  leave the editor's own tasks (the editor has a Problems indicator and a Runs
  list); "Workflow settings" moves to the library's Workflow button and
  Dashboard and Back to the wordmark menu. A site that altered those local
  tasks or menu items for the editor page should check them.

## 2.6.0 to 2.7.0-alpha1

### Run the database updates: the router must be rebuilt

Run the database updates after updating the code:

```bash
drush updb
drush cr
```

The release moves seven API routes (below) and the editor shipped with this
module calls the new paths at once. Until the router is rebuilt, those paths
answer 404, so pause, resume and cancel from the editor fail. A post-update
(`flowdrop_runtime_post_update_move_api_routes`) is pending so `drush updb`
does not skip that; it changes no data.

The same run applies `flowdrop_pipeline_update_10008`, which adds one index,
`flowdrop_pipeline__parent` on `parent_pipeline_id`, for the new sub-pipeline
list on the pipeline page. It changes no data. On MySQL 8 the index builds
online, but it reads the whole pipeline table, so on a large one run the
updates in a maintenance window.

### Deprecated: the signal and snapshot API paths moved

Seven API routes moved under `/api/flowdrop/` so that a refusal thrown before their controller runs
(an access 403, a router 404) is answered as JSON with an `error_code`, like
every other `/api/flowdrop/*` door (#3592420). Route names are unchanged, so
code that builds these URLs with `Url::fromRoute()` follows automatically.
Change record: https://www.drupal.org/node/3628486

| Old path (deprecated) | New path |
|---|---|
| `POST /flowdrop/api/pipelines/{pipeline_id}/cancel` | `POST /api/flowdrop/pipeline/{pipeline_id}/cancel` |
| `POST /flowdrop/api/pipelines/{pipeline_id}/pause` | `POST /api/flowdrop/pipeline/{pipeline_id}/pause` |
| `POST /flowdrop/api/pipelines/{pipeline_id}/resume` | `POST /api/flowdrop/pipeline/{pipeline_id}/resume` |
| `GET /api/flowdrop-runtime/snapshot/{execution_id}` | `GET /api/flowdrop/snapshot/{execution_id}` |
| `DELETE /api/flowdrop-runtime/snapshot/{execution_id}` | `DELETE /api/flowdrop/snapshot/{execution_id}` |
| `POST /api/flowdrop-runtime/snapshot` | `POST /api/flowdrop/snapshot` |
| `GET /api/flowdrop-runtime/snapshots` | `GET /api/flowdrop/snapshots` |

The old paths keep working for the rest of 2.x as deprecated aliases (route
names suffixed `.legacy`) and are **removed in 3.0**. They behave exactly as
before, including how they refuse: a 403 or 404 thrown before the controller
runs there keeps Drupal's default response and carries no `error_code`. Move
any external caller (scripts, integrations, a custom editor) to the new paths.
To find such callers, look for the `Deprecation` response header or for the
`flowdrop` log notice "Deprecated FlowDrop API path … was called" that every
call to an old path now produces; the notice names the path to use instead.

The editor shipped with this module already uses the new signal paths: the
endpoint configuration now declares the `signals` group relative to the API
base, with no `baseUrl` of its own. A host that builds its own endpoint
configuration and sets `signals.baseUrl` to `…/flowdrop/api` keeps working
against the deprecated aliases until 3.0; drop that override to use the new
paths.

### Behavior change: a wrong HTTP method is answered as JSON

A request to an existing `/api/flowdrop/*` path with a method it does not
accept (for example `GET` on a `POST`-only signal route) still answers `405`
with the same `Allow` header, but the body is now JSON instead of Drupal's
error page:

```json
{"error": "Method not allowed", "message": "The requested resource does not accept this HTTP method.", "error_code": "METHOD_NOT_ALLOWED"}
```

A client that matched the old HTML or plain-text body should branch on the
status or on `error_code` instead. The deprecated `.legacy` paths outside
`/api/flowdrop/` are unchanged.

---

### Theming: the run page templates changed

The job page (`/admin/flowdrop/jobs/{id}`) and the pipeline page
(`/admin/flowdrop/pipelines/{id}`) were rebuilt around new components:
`lineage-trail`, `run-header`, `fact-strip`, `dependency-chain`,
`run-card`, `data-inspector` and `run-timeline`. If your theme does not override
`flowdrop-job.html.twig` or `flowdrop-pipeline.html.twig`, there is nothing to
do.

If it does:

- **Your override keeps working through 2.x.** Every variable the old templates
  read is still set (`parent_jobs`, `child_jobs`, `dependent_jobs`,
  `current_job`, `job_counts`, `jobs_data`, `parent_pipeline`, `root_pipeline`,
  the formatted dates, `author_*` and the rest). The components it includes
  (`data-viewer`, `dependency-navigator`, `detail-grid`, `progress-bar`) still
  exist but are deprecated and removed in 3.0.
- **The new variables** (`lineage_crumbs`, `run_status`, `run_chips`,
  `fact_items`, `chain_*`, `record_items`, `inspector_*`, `run_timeline`, …)
  are listed in each template's docblock. Copy the new template and re-apply
  your changes to get the new layout.
- **The libraries changed.** `flowdrop_job/job_detail` no longer depends on
  `data-viewer`, `detail-grid`, `detail-section` or `dependency-navigator`, and
  `flowdrop_pipeline/pipeline_detail` no longer depends on `data-viewer`,
  `detail-grid` or `progress-bar`. An override that still renders those
  components gets their styles through SDC's automatic library. One that
  hand-rolls their markup must attach the library itself.
- **The pipeline page title** is the workflow label now, through the route's
  title callback, not the pipeline label. It falls back to "Pipeline <id>"
  when the viewer may not view the workflow.

**The session and snapshot pages** (`/admin/flowdrop/sessions/{id}`,
`/admin/flowdrop/snapshots/{id}`) have templates for the first time:
`flowdrop-session.html.twig` (`flowdrop_session`) and
`flowdrop-workflow-snapshot.html.twig` (`flowdrop_runtime`). They are used in
the `full` view mode only, so Views rows and other view modes render as before.
No theme can override them yet, so nothing breaks; their variables are listed
in each template's docblock.

- **Titles.** Both pages are titled by the workflow label, through title
  callbacks. They fall back to "Session #<id>" or "Snapshot #<id>" when the
  workflow is gone or the viewer may not view it. The stored name or label is
  dropped from the `full` build and shown under the title instead.
- **`/admin/flowdrop/snapshots/{id}/view` redirects (301)** to the canonical
  snapshot page, so links and bookmarks keep working.
  `SnapshotController::view()` still works, but raises `E_USER_DEPRECATED`
  and is removed in 3.0.
- **Pending interrupts** on the session page come from `flowdrop_interrupt`,
  through `hook_preprocess_flowdrop_session()`, and are checked against each
  interrupt's own view access. A site without `flowdrop_interrupt` shows no
  card.

### Behavior change: lists show only the rows the viewer may view; anonymous is never an owner

The lists, counts and API listings of jobs, pipelines, sessions and
checkpoints now honour "view own": a viewer who holds only "view own …" sees
only the rows they own, and a viewer with none of "view own …", "view any …",
the type's administer permission or "administer flowdrop" sees none. Code
that reads these types at runtime
(queue workers, cron, the StateGraph checkpointer) is not narrowed: it queries
with the access check off.

The anonymous user is never the owner of a job, pipeline or checkpoint (sessions
already worked this way). Runs started by cron or by anonymous visitors are
owned by uid 0, so "view own …" no longer shows them to anonymous, and
the per-entity `view`, `update` and `delete` checks agree. A site that granted
anonymous "view own flowdrop_job", "view own flowdrop_pipeline" or
"view own state_checkpoint" to let visitors see those runs must grant the
matching "view any …" permission instead, or not grant it at all.

### Deprecated: six admin route names; list builders changed

Six hand-written admin routes shared their path with the entity collection
route. They are now deprecated aliases, removed in 3.0:

| Deprecated route name | Use |
|---|---|
| `flowdrop.jobs` | `entity.flowdrop_job.collection` |
| `flowdrop.pipelines` | `entity.flowdrop_pipeline.collection` |
| `flowdrop.config.node_types` | `entity.flowdrop_node_type.collection` |
| `flowdrop.triggers` | `entity.flowdrop_trigger_config.collection` |
| `flowdrop.structure.job_types` | `entity.flowdrop_job_type.collection` |
| `flowdrop.structure.pipeline_types` | `entity.flowdrop_pipeline_type.collection` |

Links built with `Url::fromRoute()` and menu links keep working, and the
paths do not change. Code that **alters** one of the old routes in a route
subscriber no longer reaches the page: alter the entity collection route
instead. Jobs, Pipelines and Node types keep the permissions their old routes
accepted, through the entity types' `collection_permission`.

`PipelineController::listJobs()` is deprecated; its route
(`flowdrop.pipeline.jobs`) redirects to the pipeline page. Generate jobs and
Clear jobs are row operations on the Pipelines list. The pipeline page needs a
pipeline view permission, where the old jobs page needed a job one: a role that
can view jobs but not pipelines now gets a 403 after the redirect. Grant it
`view own flowdrop_pipeline` or `view any flowdrop_pipeline` if it should keep
seeing a run's jobs.

The Snapshots list reads its workflow filter from `workflow`; `workflow_id`
still works until 3.0.

The admin list builders are `@internal`, so there is no BC promise, but if
you extended one: sorting and paging moved into
`FlowDropListBuilderTrait` (content lists: `applyFilters()`, `filterForm()`)
and `FlowDropConfigListBuilderTrait` (config lists: `filterEntities()`,
`sortValue()`), cells into the `flowdrop.list_cells` service (`ListCells`).
`buildExecutionStatusPill()`, `buildEntityReferenceLabel()`, the private
`buildStatusPill()` copies, `getEntityListForPager()` and the
`getEntitySortValue()` methods are gone. Several list builder constructors
take `ListCells` now. `state_checkpoint` has a list builder,
`StateCheckpointListBuilder`.

### Database update: session messages gain an `origin` column

`drush updb` runs `flowdrop_session_update_10006`, which adds an `origin`
column to `flowdrop_session_message` (`ALTER TABLE … ADD COLUMN`, no index;
on a large table run it in a maintenance window), and then the post-update
`flowdrop_session_post_update_backfill_message_origin`, which fills it for
every stored row in batches of 1000. Origin was never recorded before, so the
backfill infers it:

| Stored row | `origin` |
|---|---|
| `metadata.type = interrupt_request` | `interrupt` |
| `metadata.triggered_by = workflow_executor` (the "Execute workflow" trigger rows) | `engine` |
| any other `user` row | `user` |
| any other `assistant` row | `workflow` |
| any other `system` or `log` row | `engine` |

What is guessed: the reporting rows FlowDrop wrote itself ("started", "no
output", job logs, stop/reset/recovery notices, failures) are classified
`engine`. The Playground's observers now write the reporting rows (failures
and the recovery notice included) and stamp `playground` on new ones (see "Behavior change: reporting rows are the
Playground's" below); stored rows are not reclassified. Both
steps only touch rows whose `origin` is still empty, so re-running them is
safe. A row saved without an origin (for example by custom code calling
`FlowDropSessionMessage::create()`) gets the same inferred value on save.

### Deprecated: `PlaygroundContext` and the `playground` execution-context key

The session facts a run carries (`session_id`, `message_id`,
`sequence_number`, `user_id`, `hierarchy`) are now stored as
`execution_context.session` and passed as the `session` orchestration option.
FlowDrop no longer writes `playground`; every FlowDrop reader still accepts it
until 3.0, so pipelines stored before this release keep working.

| Deprecated | Use instead |
|---|---|
| `Drupal\flowdrop_runtime\Event\PlaygroundContext` | `Drupal\flowdrop_runtime\Event\SessionContext` |
| `JobCompletedEvent::getPlaygroundContext()` | `JobCompletedEvent::getSessionContext()` |
| `PipelineCompletedEvent::getPlaygroundContext()` | `PipelineCompletedEvent::getSessionContext()` |
| reading `$pipeline->getExecutionContext()['playground']` | `SessionContext::bag($pipeline->getExecutionContext())` (reads both keys) |
| passing `['playground' => […]]` as orchestration options | `['session' => […]]` (the old name is still accepted and stored as `session`) |

```php
// Before
$sessionId = $event->getPlaygroundContext()?->getSessionId();
$userId = $pipeline->getExecutionContext()['playground']['user_id'] ?? NULL;

// After
$sessionId = $event->getSessionContext()?->getSessionId();
$userId = SessionContext::bag($pipeline->getExecutionContext())['user_id'] ?? NULL;
```

The deprecated methods and class raise `E_USER_DEPRECATED` and are removed
in 3.0. A subscriber or orchestrator that reads `['playground']` directly sees
nothing for runs started after this update: switch it to
`SessionContext::bag()`. On the pipeline API, `execution_data.context` now
carries `session` for new runs and still carries `playground` for runs stored
before.

### Session messages: the writer, `origin` on the wire, `MessageRole::TOOL` removed

- **Writing rows.** `RoomWriterInterface::post($session, MessageDraft)` is the
  one path a session row is created by; inject it by interface name. The role
  verbs on `SessionService` keep working and delegate to it. Two behaviours
  changed: an unknown role string now throws `InvalidArgumentException`
  instead of being stored, and the writer itself never stamps `userName` (the
  role verbs still do, as before).
- **The wire.** Every session message row now ends with an `origin` key
  (`user`, `workflow`, `engine`, `playground`, `interrupt`), and `display` may
  be `hidden`. A client that pins the exact key list of a message row must
  allow `origin`.
- **`MessageRole::TOOL` is removed.** Nothing ever wrote it. Code that
  referenced the constant should use the string or drop the branch.

### Deprecated: `SessionService`; inject the session contracts

`SessionService` (`flowdrop_session.service`) and `SessionServiceInterface`
are deprecated in 2.7.0 and removed in 3.0. The service is now a facade: each
method delegates to one of the session contracts and raises
`E_USER_DEPRECATED`, and fetching the service raises the container's
deprecation notice. Nothing in FlowDrop uses it any more. Inject the
contracts by interface name:

| Deprecated | Use instead |
|---|---|
| `createSession($workflow, $name, $metadata)` | `RoomRepositoryInterface::create(RoomSpec::forWorkflow($workflow)->named($name)->meta($metadata))` |
| `getSession($id)` | `RoomRepositoryInterface::load($id)` (or `loadByUuid()`) |
| `getSessionsForWorkflow($workflowId, $uid, $limit, $offset)` | `RoomRepositoryInterface::find(RoomCriteria::forWorkflow($workflowId)->ownedBy($uid)->range($limit, $offset))` |
| `deleteSession($session)` | `RoomRepositoryInterface::delete($session)` |
| `addUserMessage()`, `addAssistantMessage()`, `addSystemMessage()`, `addLogMessage()`, `postMessage()` | `RoomWriterInterface::post($session, MessageDraft::user()/assistant()/system()/log(...))` |
| `getMessages($id, limit: $n)` / `getLatestMessages($id, $n)` | `RoomReaderInterface::read($session, MessageQuery::earliest($n))` / `MessageQuery::latest($n)` |
| `getMessages($id, $after, $n)` / `getMessages($id, before_sequence: $b)` | `MessageQuery::afterSequence($after, $n)` / `MessageQuery::page($n, $b)` |
| `hasMessagesBefore($id, $seq)` | `RoomReaderInterface::count($session, MessageQuery::page(1, $seq)) > 0` |
| `getAssistantMessageIdsForExecution($id, $pipelineId)` | `read($session, MessageQuery::latest($n)->roles(MessageRole::ASSISTANT)->execution($pipelineId))` |
| `stopExecution()`, `resetSession()` | `SessionRunControlInterface::stop()`, `::reset()` |
| `getExecutionCarrierMessage()`, `stashPendingToolArtifacts()`, `takePendingToolArtifacts()`, `getToolArtifactsForMessage()` | `ToolArtifactParkingInterface::carrier($session, $pipelineId)`, `::stash()`, `::take()`, `::forMessage()` |
| `formatSessionForApi()`, `formatMessagesForApi()`, `formatMessageForApi()` | `SessionApiNormalizer::normalizeSession()`, `::normalizeMessages()`, `::normalizeMessage()` |
| `findChatInputNode()`, `hasChatInputNode()` | the workflow interface's turn ports (a `message` port means a chat box) |
| `getCurrentUserId()` | the `current_user` service |
| `SessionService::MAX_PENDING_TOOL_ARTIFACT_BYTES` | `ToolArtifactParking::MAX_BYTES` |

```php
// Before
$session = $this->sessionService->createSession($workflow, 'Support');
$this->sessionService->addAssistantMessage($session, $text, $nodeId);

// After
$session = $this->roomRepository->create(RoomSpec::forWorkflow($workflow)->named('Support'));
$this->roomWriter->post($session, MessageDraft::assistant($text)->from(Origin::Workflow)->node($nodeId));
```

Things to know when moving:

- **The writer stamps nothing it was not given.** The role verbs added the
  acting user's name to a user row (`metadata.userName`), inferred the origin
  from old metadata markers, and made a row carrying
  `type: interrupt_request` pending. With `post()`, say it in the draft:
  `->meta(['userName' => ...])`, `->from(Origin::Interrupt)`,
  `->status(MessageStatus::Pending)`.
- **Reads are bounded.** A `MessageQuery` returns at most 500 rows, and the
  reader applies no entity access check: it trusts the caller to have
  checked access to the session.
- **`RoomRepositoryInterface::find()` and `count()` are access-checked**, so
  a viewer with only "view own" sees only their own sessions, as the old
  list did.
- **Subclasses** of `SessionService` keep working: the constructor keeps its
  seven original arguments (the contracts are built from them when not
  passed), and `createMessage()` keeps its signature.
- **Constructors of `@internal` classes changed**: `SessionExecutionService`
  (fourth argument is `RoomWriterInterface`), `SessionTurnService` (second
  argument), `DeferredMessageProcessor` (second argument is the
  `MessageProcessorInterface`, not the container), `JobLogSubscriber` and
  `PipelineStatusSubscriber` (since moved to the Playground, below),
  `CronHooks`, `SessionInterruptResolvedSubscriber`,
  `WorkflowExecutionService`, `WorkflowExecutionQueueWorker`,
  `PlaygroundApiController` and `PlaygroundController`. Code that builds
  them through the container is unaffected.
- **The session row's `metadata` is the caller's only.** The keys the server
  keeps on a session for itself (`SessionApiNormalizer::INTERNAL_METADATA_KEYS`)
  are no longer published; a client that read `metadata.message_history` or
  `metadata.workflow_executor_input` from the session endpoint must stop. A
  message row no longer carries a trigger row's sealed `tool_binding`.

### Behavior change: reporting rows are the Playground's

`flowdrop_session` and `flowdrop_interrupt` no longer write reporting rows
into a session. The "started" notice, the per-node job log rows, the run
outcome notice or card, "Workflow execution completed with no output.",
"Execution stopped by user.", the reset notices, cron's "Message processing
timeout after N retries", every "Execution failed" row (a failed turn, a
resume that threw or returned failed; #3592467) and cron's "Session
recovered from stuck '…' state by cron." are posted by observers in
`flowdrop_playground`, with the same wording, role, display and metadata as
before and `origin: playground`. The failure rows and the recovery notice
are posted at every `notice_level` and `persist_job_logs` setting.

- **With the Playground installed** nothing changes for a viewer except the
  `origin` of those rows. One edge: a StateGraph run that pauses for a
  person before any node produced output no longer gets a "no output" row
  above the question.
- **Without the Playground** a room holds only what people and workflows
  wrote (and the interrupt questions) — failures included: **a failed turn
  leaves no row.** A headless client reads the outcome where it already
  lives: the `TurnResult` of a waited turn (a failure throws), the failed
  `SessionTurnResultsEvent` (`status: failed`, `errorType`) or
  `SessionTurnFailedEvent` (`resume_error`, `stuck`, `timeout`), and the
  pipeline's status (the pipeline is the turn record). Code that read the
  reporting or failure rows from a session it drives without the Playground
  must use those instead.
- **New events** in `flowdrop_session` (`@internal`): `SessionTurnResultsEvent`
  (every stop of a run on a session, nested runs and interrupt resumes
  included, with the executing workflow, the declared outputs and the raw
  results), `SessionStoppedEvent`, `SessionResetEvent` and
  `SessionTurnFailedEvent` (cron gave up on a turn, a resume threw, cron
  released a stuck session). `SessionRunControl`, `CronHooks` and the
  interrupt resume announce on them instead of writing. The `@api` turn events
  are unchanged.
- **Moved classes** (`@internal`): `flowdrop_session`'s `JobLogSubscriber` is
  `flowdrop_playground`'s `JobLogObserver`, `PipelineStatusSubscriber` is
  `RunOutcomeObserver`; the started, no-output, stop, reset and timeout notices
  are `SessionNoticeObserver`, the failure rows and the recovery notice
  `TurnFailureObserver`. `SessionRunControl` takes the event dispatcher
  where it took the room writer, and `CronHooks` no longer takes the room
  writer (its first argument); `CronHooks` and
  `SessionInterruptResolvedSubscriber` take an optional event dispatcher (and
  the latter the schema resolver). Code that builds them through the
  container is unaffected.
- **The interrupt inbox** links a session to its Playground page only when
  the Playground is installed, and shows the plain session number otherwise
  (it used to throw `RouteNotFoundException` while rendering).

### Post-update: chat workflows declare their turn ports

A chat session is moving from guessing which node takes the person's message
and which nodes reply (the first node whose id contains `chat_input.` or
`text_input.`; every node whose type contains `chat_output`, `text_output` or
five other substrings) to reading the workflow interface. An interface entry
now says what it is for in a turn with an optional `turn` key: `message`,
`history`, `session_id` or `message_id` on an input (at most one each),
`reply` on an output (any number). `meta.limit` on a `history` entry bounds
the history (default 10). The session reads it from this release on; see
"Behavior change: a chat turn reads the workflow interface" below.

Run `drush updatedb`. `flowdrop_workflow_post_update_derive_interface_turn_ports()`
walks every stored workflow and declares, **by node type only**:

- each `chat_input` node's `message` input as `turn: message`, and its
  `history`, `sessionId` and `messageId` inputs as `history` (with
  `meta: {limit: 10}`), `session_id` and `message_id` when the node's
  same-named output is wired or shown on the canvas. A second `chat_input`'s
  ports are exposed as `message_2`, … without a turn;
- each `chat_output` node's `message` output as `turn: reply` (`reply`,
  `reply_2`, …).

It never changes an entry that has a `turn`, only adds the `turn` to an entry
that already exposes the port, and does nothing on a second run. Each
changed workflow is saved through the schema snapshotter, so its contract
version moves (`0.0.0` → `1.0.0` for a workflow that declared nothing), and
the `flowdrop_workflow` log has one notice per workflow naming what was
declared.

It **skips** a workflow, with a warning in the same log ("Left workflow …
without chat turn ports: …"), when declaring would change how it chats today:
today's guess sends the message to a node that is not the derived chat input
(for example a `text_input.1` placed before the chat input), a node that is
not a `chat_output` (for example a `text_output`) prints to the chat, or a
port to declare is hidden on the canvas. Workflows that chat only through
`text_input` / `text_output` are not touched. These keep working through the
fallback; declare their ports in the editor's interface panel (Chat turn), or
open the workflow doctor and apply "Declare the chat turn ports" on the
`turn_ports` findings, which offers the same derivation.

**Config you deploy.** A workflow imported with `drush config:import` after
the update was not seen by it. Run the doctor on it, or declare the ports in
the exported YAML:

```yaml
input_ports:
  - { name: message, node_id: chat_input.1, port: message, turn: message }
output_ports:
  - { name: reply, node_id: chat_output.1, port: message, turn: reply }
```

**Validation.** Saving a workflow now refuses a bad `turn` or `meta` (R15:
`R15_TURN_UNKNOWN`, `R15_TURN_DIRECTION`, `R15_TURN_DUPLICATE`,
`R15_TURN_TYPE`, `R15_TURN_META_INVALID`). A stored workflow carrying one
still launches.

### Behavior change: a chat turn reads the workflow interface

A session turn now reads the workflow interface and nothing else: the
`message`, `history`, `session_id` and `message_id` turn ports receive the
turn, every `reply` output becomes one assistant row (`origin: workflow`,
`metadata.output` naming the entry). After `drush updatedb` (the post-update
above) a stored chat workflow behaves as before. What authors must do:

- **A workflow the post-update skipped, or config deployed after it**, still
  chats through the deprecated guess, and the `flowdrop_session` log warns
  once per workflow and request ("Workflow … declares no chat turn ports").
  Declare its ports in the editor's interface panel (Chat turn), or apply the
  workflow doctor's "Declare the chat turn ports" remedy. **The guess is
  removed in 3.0**: an undeclared workflow will then receive no message and
  write no reply.
- **A sub-workflow run by a Run Workflow node in its parent's session** never
  gets the guess and is never filled from the parent's turn. If it read
  `message` or `history` from a `chat_input` it did not get from the Run
  Workflow node, map those values through the node instead; if its
  `chat_output` used to print to the parent's chat, declare that output as
  `turn: reply` (it was usually printed twice: once by the child, once by
  the parent answering with it).
- **Declaring any turn port switches the guess off for that workflow.** A
  workflow that declares turn ports but no `message` input is form-only: a
  turn with a message is refused with a 400 (`error_code:
  MESSAGE_NOT_ACCEPTED`), a turn with `inputs` alone runs. Both session doors
  accept a body with `inputs` and no `content`.
- **History**: the `history` port gets the newest `meta.limit` user and
  assistant rows written by a person or a workflow (engine rows, Playground
  reports and interrupt questions excluded), counted after that filter, the
  turn's own message included. Nothing is cached in
  `session.metadata.message_history` any more.
- **Code**: to put a value on a turn port of your own, tag a
  `TurnPortFillerInterface` service `flowdrop_session.turn_port_filler`
  (`@api`). A waited turn's `TurnResult::outputs` has every declared output.
  A resumed top-level run now fires `SessionTurnCompletedEvent` again for
  its turn; a subscriber that assumed one event per turn id must allow a
  later one with the stop's status.

### Sub-workflows: `shareSession`, and no trigger row in the parent's conversation

Run `drush updatedb`. `flowdrop_workflow_executor_post_update_sub_workflow_share_session()`
creates `flowdrop_workflow_executor.settings` with `sub_workflow_share_session: true`,
which is what a Run Workflow node in `job` mode inside a session already did:
run the child in the parent's session. Set it to `false` to give every child a
session of its own unless the node says otherwise; a node type that opens the
`shareSession` gate lets an author decide per node.

Behaviour changes for a child that shares the session:

- No "Execute workflow with input data" system row is written to start it.
  Code that found a child's run through that row (for example
  `ToolArtifactParkingInterface::carrier()` or the deprecated
  `SessionService::getExecutionCarrierMessage()` with the child's pipeline id)
  now finds the child's first reply, or nothing; read the child's pipeline
  (`flowdrop_pipeline` with `parent_pipeline_id`) instead.
- The child receives only its declared inputs. A child that read the parent's
  chat message or history through a `chat_input` / `text_input` node without
  declaring it must declare an input and have the parent wire it.
- A child stopped by a budget or signal pause pauses the parent instead of
  completing it with partial outputs.

Every reply row, and the Playground's "Execution failed" row, now carries
`metadata.workflow_id` (the workflow that wrote it); before, only rows of a workflow other than the session's had it.

### Playground: two reporting settings, one permission removed

Run `drush updatedb`, then `drush cr`.

- `flowdrop_playground_post_update_seed_reporting_keys()` adds
  `persist_job_logs: true` and `notice_level: full` to
  `flowdrop_playground.settings`: what the Playground wrote before. A value
  already set is kept. To write less, set them on the Playground settings form
  (`/admin/flowdrop/config/playground`) or with drush, and export config:
  ```bash
  drush config:set flowdrop_playground.settings persist_job_logs false
  drush config:set flowdrop_playground.settings notice_level outcome_only
  ```
  `outcome_only` drops the "started" notice and keeps every outcome notice;
  `none` drops all notices except the error rows (the cron timeout notice,
  "Execution failed" and the stuck-session recovery notice), which are
  posted at every level. Both keys affect new rows only.
- `flowdrop_playground_post_update_revoke_execute_playground_workflow()`
  revokes `execute playground workflow` from every role. The permission was
  never checked; who may send a message is decided by `execute session
  workflow`, so no user loses access. Re-export your role config after the
  update, or a later config import puts the removed permission back and fails.
- The settings route now admits `administer flowdrop_playground` as well as
  `administer flowdrop`.
- The Playground is optional: nothing else in FlowDrop requires it. Without
  it a session holds no reporting rows, failure rows included (see "Behavior
  change: reporting rows are the Playground's" above).

### Deprecated: the Playground's per-session API paths; the session API moved

Run `drush cr` so the new routes are built.

One session's API now lives in `flowdrop_session` under
`/api/flowdrop/sessions/{uuid}`, whichever client created the session. The
Playground keeps listing and creating sessions for a workflow. The old paths
still answer until 3.0, with a `Deprecation` header and, where it can be
built, a `Link: <new path>; rel="successor-version"`:

| Old (deprecated) | New |
|---|---|
| `GET`/`DELETE /api/flowdrop/playground/sessions/{uuid}` | `GET`/`DELETE /api/flowdrop/sessions/{uuid}` |
| `GET /api/flowdrop/playground/sessions/{uuid}/messages` | `GET /api/flowdrop/sessions/{uuid}/messages` (same query and page) |
| `POST /api/flowdrop/playground/sessions/{uuid}/messages` | `POST /api/flowdrop/sessions/{uuid}/turn` |
| `POST /api/flowdrop/session/{id}/turn` (entity id) | `POST /api/flowdrop/sessions/{uuid}/turn` (UUID) |
| `POST /api/flowdrop/playground/sessions/{uuid}/stop`, `…/reset` | `POST /api/flowdrop/sessions/{uuid}/stop`, `…/reset` |
| `GET /api/flowdrop/playground/sessions/{uuid}/interrupts` | `GET /api/flowdrop/sessions/{uuid}/interrupts` |
| `GET …/playground/sessions/{uuid}/messages/{message_uuid}` and `…/status` | page `GET /api/flowdrop/sessions/{uuid}/messages` |

- The turn route answers **202 with the turn result** (`sessionId`,
  `userMessageId`, `pipelineId`, `status`, …), not the user's message row;
  the row arrives with the next messages poll.
- `@flowdrop/flowdrop` moves to the new paths when the host configures
  `endpoints.sessions`. FlowDrop's own pages do (`FlowDropEndpointConfigService`);
  a host that builds its own endpoint config adds
  `sessions: sessionsEndpoints` from the library.
- **Access is the session entity's on every per-session route**, old and new:
  `view` to read, `delete` to delete, `update` plus `execute session workflow`
  to take a turn, stop or reset. `administer flowdrop_playground` no longer
  bypasses it; grant `administer flowdrop_session` (or the `… any
  flowdrop_session` permissions) to a role that relied on it.
- An unknown session UUID is now a 404 `{error, message, error_code:
  NOT_FOUND}` on every route. An ownership-scoped caller used to get a 403
  for it.
- A deprecated path is logged as a notice on the `flowdrop` channel, once per
  route per day; the log names the caller's path and the new one.
- `PlaygroundErrorCode::EXECUTION_NOT_RUNNING` is deprecated; use
  `SessionErrorCode::EXECUTION_NOT_RUNNING` (same value).

### Post-update: the caption node type and visual type

The bundled editor offers "Add caption" in its canvas right-click menu only
when the site serves a node type whose visual type is `caption`. Two
post-updates bring that to an existing site; `drush updb` runs them:

- `flowdrop_node_processor_post_update_install_caption_node_type()` creates
  the `caption` node type from the shipped config.
- `flowdrop_node_type_post_update_add_caption_visual_type()` adds `caption` to
  the visual types in `flowdrop_node_type.settings`.

Both skip what the site already has, so a node type or visual type of the same
id that you built yourself is kept. If you manage config in code, export
after updating (`drush config:export`), or the next import removes them again.
Disabling the node type hides "Add caption" again.

## 2.6.0-alpha3 to 2.6.0

2.6.0 is the first stable 2.x release. If you are coming from 1.x, upgrade
through 1.6.0 first and read every 2.x section below in order. From alpha3 the
changes are additive: one schema update, one batched post-update, three new
`error_code` values, and a test-only relaxation of the signal API's wording.

### Database update and cache clear

Run `drush updatedb`, then `drush cr`.

- `flowdrop_pipeline_update_10007()` adds the `pipeline_id` reference to the
  `flowdrop_job` table (and, with it, core's `pipeline_id` target index).
- `flowdrop_pipeline_post_update_backfill_job_pipeline_id()` fills the new
  column for existing jobs from the pipeline side, in batches. On a large job
  table run it in a maintenance window like the alpha2 index updates.

### Wire format additions: three interrupt `error_code`s

The 409 refusals from `POST /api/flowdrop/interrupts/{interrupt_id}`, the
callback resolve route (`POST …/interrupts/{interrupt_id}/callback`) and
`POST /flowdrop/api/pipelines/{pipeline_id}/resume` now carry
`RESOLUTION_IN_PROGRESS`, `INTERRUPT_NOT_PENDING` or `INTERRUPT_EXPIRED`.
Status codes and messages are unchanged. Clients that still classify the
signal API's 409s by message substring should switch to `error_code`; the
wording is no longer contract.

---

## 2.6.0-alpha2 to 2.6.0-alpha3

### Database update: stale pending-interrupt pointers on finished runs

`flowdrop_pipeline_post_update_clear_finished_pending_interrupts()` runs with
`drush updatedb` (#3592460). It clears `pending_interrupt_id` from pipelines that have
completed, failed or been cancelled while still pointing at an interrupt — a
pointer that the interrupt cleanup was entitled to delete out from under them,
and which `GET /flowdrop/api/pipelines/{id}/status` was reporting as a live
`pendingInterrupt`. Batched 50 rows per pass, and `changed` is restored so a
repaired row does not look freshly changed to a retention policy.

**Read the warning it prints.** Unfinished pipelines are *not* repaired. A
`paused` run whose slot dangles is not necessarily stuck: the runtime finds its
interrupt by pipeline id, not through the slot, and on the site this was
measured on every such run still held a live `pending` interrupt. Nulling the
slot would destroy the only record of what the run was waiting for without
changing whether the run can resume. The update lists those pipeline ids and
leaves them for you to resume or cancel individually. On the site this was
measured on there were 19 of them, all produced by
`flowdrop_pipeline_post_update_backfill_session_and_pending_interrupt()` in
2.4.x, which copied pending ids out of session metadata without checking the
interrupt still existed.

Going forward the entity maintains the invariant itself: reaching any terminal
status clears the slot, so no new row can acquire one.

### Removed: the retention mode `slim`

`retention.<type>.mode` had three values in `2.6.0-alpha2`. It has two: `off`
and `delete`. Slimming — null the payload columns, keep the row — is withdrawn.

**If you never set `slim`, there is nothing to do.** Every type still ships
`mode: off`, nothing swept before and nothing sweeps now.

**If you did set it,** `flowdrop_post_update_drop_slim_retention_mode()`
rewrites it to `off` when you run `drush updatedb`. Run it: `slim` is gone from
the config schema, so a site that still stores it fails strict config
validation — `drush config:inspect` and configuration imports both complain.
`off` is the honest translation, because `off` is exactly what `slim` did: it
was accepted by the schema and implemented nowhere, so a policy you believed
was governing those rows was keeping them forever.

The reason it is not simply being implemented later: a slim is a *write* to a
row that stays live and readable. It needs a marker field to be expressible at
all, a `setChangedTime()` restore on every save so a swept row does not become
young again, and a UI string saying *payload removed by retention* instead of
rendering an empty output as though the node produced nothing — three pieces of
machinery, each silent when wrong, to recover a fraction of what deleting the
row recovers. `delete` is still accepted so a later release can honour it
without a config migration, and still behaves exactly as `off` today.

---

### Behavior change: an unrecognised `edgeType` is refused at save

Saving a workflow whose edge declares a **non-empty** `data.edgeType` string that
FlowDrop does not recognise is now a validation error — new rule **R14**
(`R14_EDGE_TYPE_UNKNOWN`), locator `edge.{index}`. Previously such a value fell
through silently to handle-based classification, which is how a typo like
`loopbak` became an ordering edge and then hard-failed much later as a forward
cycle, naming the cycle rather than the typo.

**Stored workflows are not broken.** The compiler's handle-based fallback is
unchanged, so a workflow already carrying a bad value still loads, compiles and
runs. What changes is its **next save**, which will be refused until the value is
corrected.

Absent, empty and non-string `edgeType` declarations are unaffected and keep the
handle fallback — that is the intended default, not a defect.

**Launching a stored workflow is explicitly not affected.** `WorkflowLauncher`
re-validates every definition before running it, because a definition can reach
storage without passing the save path at all. R14 is excluded from that gate
(`WorkflowValidatorInterface::SAVE_ONLY_CODES`), so a stored bad value cannot
produce a 422 at launch. **Bundle import and workflow migration do refuse it** —
both are write boundaries and both validate immediately before saving.

**Action:** if you may have stored workflows with a malformed `edgeType`, run the
Workflow Doctor against them before their next edit — it now reports this
condition — or correct the value by hand.

### New setting: the memory value ceiling is configurable

`MemoryManager`'s 1 MiB limit on a serialized memory value is now
`flowdrop_memory.settings:max_value_bytes`, with an optional per-backend override
at `backend_config.<backendId>.max_value_bytes`.

**No action required, and no behaviour change on upgrade:** the default is
`1048576`, exactly the old constant, and an absent key falls back to it.
There is no update hook and nothing to run: an absent key falls back to the
constant at the point it is read.

Raise it if you run agents that accumulate a transcript in a `conversation_buffer`
over large documents — that is the case where the old fixed ceiling killed a
pipeline *after* the agent had already produced its answer. Raise the `entity`
backend's override with more care than `static`'s: it is bounded by its column
type, not just by PHP memory.

## 2.6.0-alpha1 to 2.6.0-alpha2

An audit of what FlowDrop stores per run, not a cleanup of it. Indexes land
first because they only get slower to add; the duplicate `status` declaration
that made account cancellation a no-op is fixed; and retention arrives as a
configuration and a report with every mode `off`. **No stored row is deleted,
nulled or rewritten by anything in this release.** Nine schema updates and two
post-updates; run the schema updates in a maintenance window.

### Database updates: indexes, in a maintenance window

Run `drush updatedb`, then `drush cr`. Seven schema updates add composite
indexes across `flowdrop_job`, `flowdrop_pipeline`, `flowdrop_session`,
`flowdrop_session_message`, `state_checkpoint`, `flowdrop_workflow_snapshot`,
`flowdrop_interrupt` and `flowdrop_memory_record`, and drop seven that could
never narrow a scan:

- `flowdrop_job_update_10001()`, `flowdrop_pipeline_update_10005()`,
  `flowdrop_session_update_10005()`, `flowdrop_stategraph_update_10001()`,
  `flowdrop_runtime_update_10005()`, `flowdrop_interrupt_update_10008()`,
  `flowdrop_memory_update_10002()`.

**Run them in a maintenance window.** Each index is created with `ALTER TABLE …
ADD INDEX`, which holds a metadata lock for its duration; on a site with months
of job, pipeline or session-message history that is minutes, not seconds, and
concurrent writes to those tables block behind it. The hooks are idempotent: a
second run finds no schema difference and does nothing, so an interrupted
update is simply re-run. Between dropping the old index set and recording the
new one a crash leaves that table without its entity-level indexes until the
re-run, which converges.

Each hook works by re-saving the entity type's last-installed definition with
its `storage_schema` handler attached — `SqlContentEntityStorage` resolves the
handler from the installed definition, not from the entity class, which is also
why `flowdrop_memory_record`'s declared indexes never existed on an upgraded
site. A *"Mismatched entity and/or field definitions"* line for any of these
eight entity types on **Reports → Status report** after the update means it did
not complete; re-run `drush updatedb`.

On PostgreSQL the indexes are declared without a key prefix (a prefixed index
there is a functional index no entity query uses); on MySQL and MariaDB short
prefixes make the key length explicit — they do not shrink it, since InnoDB
stores a varchar key at its actual length. Nothing about the queries themselves
changes.

### Database updates: the `published` entity key is removed from pipelines and jobs

`flowdrop_pipeline_update_10006()` and `flowdrop_job_update_10002()` remove
`entity_keys.published = status` from the installed definitions of both entity
types. The key pointed Drupal's published semantics at the `status` lifecycle
field (`pending`, `running`, `completed`, …), which never held a boolean;
neither class implements `EntityPublishedInterface`. No row and no column is
touched: the `status` column stays `NOT NULL`, declared so by each entity's
storage schema now that the key no longer implies it, and the field remains
required. The one exception is a site whose stored schema records `status` as
nullable, which the hook detects and repairs; ordinary sites skip that branch.
Views, entity queries and custom code that read `status` see the same field,
values and column as before.

### Behavior change: blocking an account cancels its unfinished runs

Cancelling a user account with *"Disable the account and unpublish its
content"* (`user_cancel_block_unpublish`) previously did nothing to FlowDrop
pipelines and jobs: the hook queried `status = 1`, which matched no row.

It now cancels the work that account left running. Every pipeline of the
account not in a terminal status (`completed`, `failed`, `cancelled`) and every
job of the account not in a terminal status (`completed`, `failed`,
`cancelled`, `skipped`) is moved to `cancelled` and stamped with a completion
time, in batches of 50. Finished runs are historical record and are left as
they were; other accounts' runs are never touched. Each pipeline cancellation
is announced through the same `PipelineCompletedEvent` path as every other
out-of-band cancellation, so pending inward signals on the dead run are reaped
and a parent workflow waiting on it as a sub-workflow is released rather than
left hanging. For that reason the pipeline half of the hook is implemented by
`flowdrop_runtime`; a site without that module has no execution engine and so
no in-flight runs to stop.

The cancellation is a direct status write rather than an interrupt-driven
cascade, because a blocked account's runs must stop whether or not a runtime
is polling. Four things it deliberately does not do:

- **Outward interrupts are not cancelled.** A job waiting on a human ask is
  cancelled, but its `flowdrop_interrupt` row stays `pending` and the
  pipeline's `pending_interrupt_id` is not cleared; the reaper that runs on the
  announced event cancels inward signals only. The interrupt cleanup sweep
  removes those rows once they pass `cleanup_max_age`.
- **Queued items are not purged.** `PipelineExecutionWorker::processItem()` has
  no terminal-status guard, so an item already queued for a cancelled run is
  still picked up. Pre-existing, and shared with the trigger overlap Terminate
  policy.
- **Sessions are not updated.** `flowdrop_session` implements no
  `hook_user_cancel`, so a session can keep `status = running` and a
  `current_pipeline_id` pointing at a cancelled run.
- **The work runs inline, not through the Batch API.** Memory stays flat, but
  an account with very many unfinished runs makes the cancellation slow.

A site that wants a different policy implements `hook_user_cancel()` in its
own module; the other two cancellation methods are unchanged.

### New: data retention settings and report (nothing is deleted)

`flowdrop.settings` gains a `retention:` group; `flowdrop_post_update_add_retention_settings()`
stamps the defaults onto existing sites, writing only keys that are absent, so a
value you have already chosen survives and the hook is safe to run twice.

| Key | Default | Meaning |
|---|---|---|
| `retention.<type>.mode` | `off` | `off`, `slim` or `delete` |
| `retention.<type>.max_age` | `2592000` (30 days) | success-like terminal rows |
| `retention.<type>.failure_max_age` | `31536000` (365 days) | failure-like terminal rows |
| `retention.state_checkpoint.max_age` | `2592000` (30 days) | checkpoints carry no status; age is the only criterion |

`<type>` is one of `flowdrop_session`, `flowdrop_pipeline`, `flowdrop_job`,
`flowdrop_session_message`, `state_checkpoint`.

**Nothing is deleted or slimmed by this release.** There is no sweeper and no
purge command; `slim` and `delete` are accepted by the schema so a later
release can honour them, and today they behave exactly as `off`. Setting a
mode changes only what the report says.

Inspect what you are storing with `drush flowdrop:retention:report` (add
`--refresh` to recompute; the report is cached until the next build and
invalidated when any of the three settings objects it reads is saved) or read
the *FlowDrop data retention* line on the status report. That line only reads
the cache. Cron rebuilds the report once a day, a read-only warm that deletes
nothing, and rebuilds it on the next run whenever the cache is empty, so a
cache rebuild costs one cron interval, not a day; until the first cron run or a
manual `--refresh` the line reads *Not yet computed*.
Rows that are not terminal — paused, pending, running, idle, awaiting input,
interrupted — are never eligible under any setting, and a pre-2.x `idle`
session is reported as held rather than finished.

Interrupts, workflow snapshots and memory records are not governed by these
settings: they keep their existing cron cleanups and TTL, and the report shows
those policies alongside FlowDrop's own. Their eligibility follows the
sweeper's own configured statuses, so a cancelled snapshot is never reported
as reclaimable.

This is an operational size-and-age report, **not** a GDPR erasure mechanism.
It makes no claim about personal data and offers no subject-level deletion.
`hook_flowdrop_retention_info_alter()` exists but is `@internal` in this
release; its shape settles when the sweeper ships.

See the [changelog](CHANGELOG.md#unreleased) for the full inventory.

---

## 2.5.1 to 2.6.0-alpha1

An agent can finish a workflow in the editor — a browser-resident WebMCP agent
or the editor's own AI Assistant, whose chat turns now call the same editor
tools — and the site decides whether those surfaces exist. Additive API only:
optional keys on the node type and workflow payloads, a 409 for a stale save
that names its revision, one new chat route, no `@api` removals, no permission
changes. Two schema updates, four post-updates, and a cache clear. This is an
alpha: the WebMCP API it targets is itself an origin trial and has moved once
already, so the tool surface may change before 2.6.0.

### Database updates and cache clear

Run `drush updatedb`, then `drush cr`.

- `flowdrop_ui_components_update_10005()` adds `webmcp_tools: true` and
  `webmcp_bridge: false` to `flowdrop_ui_components.settings`. Those are the
  values an upgraded site behaved as before the keys existed, so nothing
  changes until an administrator edits the form. Export configuration
  afterwards if you track it.
- `flowdrop_ui_components_update_10006()` adds `console_enabled: true` and
  `assistant_enabled: true` to `flowdrop_ui_components.settings` — again the
  values an upgraded site behaved as. New installs get console off, assistant
  on.
- `flowdrop_node_type_post_update_install_missing_shipped_node_types()`
  creates every shipped node type whose id is not loadable on the site. See
  the next section for what that means on your site.
- `flowdrop_chat_post_update_normalize_processing_mode()` rewrites a stored
  `processing_mode` no code knows (`legacy` has been seen) to `builtin`, which
  is how such a value already behaved.
- `flowdrop_chat_post_update_default_node_type_index_threshold()` stamps
  `node_type_index_threshold: 30`.
- `flowdrop_chat_post_update_default_tool_turn_settings()` stamps
  `max_tool_rounds: 8`, `agent_prompt_template: ''` and `chat_mode`: `tools`
  for every site except one whose `processing_mode` is `workflow`, which gets
  `dsl` so its processing workflow keeps answering. See the AI Assistant
  section below.

### Behavior change: shipped node types the site lacked appear

`config/install` YAML is imported on module install only, so every node type
a release added since your site was installed has been missing from the
catalog unless a bespoke hook carried it. The post-update installs all of
them in one pass. On a long-lived site expect a noticeable number of new
entries in the node type list — a development site updated from a 1.x-era
install gained 26.

The id is the identity. A site that holds one of these types under a
different id — typically a legacy `flowdrop_node_processor_<name>` id from an
early per-type hook — keeps that type and gains the shipped id alongside it.
Existing workflows keep pointing at the id they reference and keep running;
new nodes added from the palette use whichever of the two the author picks.
This is the same outcome the per-type hooks produced; if you would rather not
carry duplicates, delete the legacy-id type once no workflow references it.
The hook is idempotent and never overwrites a type the site already has.

### Behavior change: the editor exposes WebMCP tools by default

Every workflow editor page now registers the editor's commands as WebMCP
tools with the browser's agent runtime when one exists. Nothing happens in a
browser without the API (all shipping browsers at the time of writing, unless
Chrome's `enable-webmcp-testing` flag is on). Where an agent is present, reads
run at once, every change opens a confirm dialog the person must approve, and
`save` and `run` still go through the normal route permissions.

To switch the tools off site-wide, untick **Expose editor tools to browser
agents** under *Browser agents (WebMCP)* at `/admin/flowdrop/config/ui-settings`
(`webmcp_tools`). The second checkbox, **Load the desktop bridge widget**
(`webmcp_bridge`), is off by default and stays off unless you enable it: it
adds a page widget that relays the tools to a localhost MCP server the user
runs, for developers driving the editor from Claude Code, Claude Desktop or
Cursor. Leave it off on sites whose editors are not developers.

### Behavior change: the AI Assistant calls the editor's tools

With `flowdrop_chat` installed, a message in the AI Assistant panel is now a
**tool-calling turn**: the model receives the editor's tool catalogue (the
same `flowdrop_*` tools WebMCP exposes) and may search and describe node
types, build the flow in one batch, save it, run it and read the result, over
at most `max_tool_rounds` rounds (default 8). Every tool runs in the browser
through the same runtime and confirm gate a WebMCP agent uses: reads run at
once, changes open the confirm dialog, and `save` and `run` go through the
normal route permissions. Tool results travel back over the new door
`POST /api/flowdrop/workflows/{id}/chat/turns/{turnId}/tool-results`, which
needs the `use flowdrop_chat` permission and the CSRF header like the other
chat routes. A stored tool result is cut to 64 KiB and the saved transcript to
768 KiB so a long turn never trips the memory backend's 1 MiB value cap.

Two things to check on an upgraded site:

- **Sites running a processing workflow keep the text mode.** The post-update
  stamps `chat_mode: dsl` where `processing_mode` is `workflow`, because the
  tool-calling turn is answered by the reasoner directly and would bypass that
  workflow. Switch to **Tools** under *Assistant mode* at
  `/admin/flowdrop/config/chat` when the workflow is no longer needed. Every
  other site is stamped `tools`.
- **A large catalogue is indexed, not described.** Above
  `node_type_index_threshold` node types (default 30) the system prompt lists
  a compact index and the model calls `describe_type` before first use; the
  full per-type description is unchanged below the threshold.

Server-side tools are an `@api` extension point: a service tagged
`flowdrop_chat.server_tool` implementing `ServerToolInterface` runs inside the
turn for the current user, with no browser round-trip. The registry ships
empty.

### Site switches: Command Console and AI Assistant

`flowdrop_ui_components.settings` gains `console_enabled` and
`assistant_enabled` (*Editor surfaces* at `/admin/flowdrop/config/ui-settings`).
They decide which tabs of the editor's console group exist; both off removes
the canvas button. The AI Assistant tab is also hidden whenever `flowdrop_chat`
is not installed, whatever the switch says. Upgraded sites keep both on; new
installs get console off, assistant on. These switches are presentation: the
chat routes still answer to a caller with the permission.

The Settings modal no longer offers **Sync to Cloud**, which had no service
behind it in Drupal.

### Wire format additions: `confirmation`, `can`, `revision`, and 409 `CONFLICT`

All additive; clients that ignore unknown keys are unaffected.

- `GET /api/flowdrop/nodes` rows and the enriched nodes of a workflow payload
  may carry `confirmation` (`{policy, source, authorControls, dynamicControls}`)
  and `can` (`{add}`). Both are emitted only when set.
- `GET /api/flowdrop/workflows/{id}` and the editor page payload carry
  `revision` (the workflow's `changed` stamp) and `can` (`{save, run}`),
  mirroring the update and run routes' permissions. They are hints; the
  routes remain the authority.
- `PUT /api/flowdrop/workflows/{id}` now compares a `revision` the client
  sends with the stored stamp and answers **409** with `error_code: CONFLICT`
  and `details: {current, sent}` on mismatch, before mutating anything. A
  request without `revision` behaves exactly as before (last write wins), so
  no existing client breaks; send the loaded `revision` back to opt into the
  check.

See the [changelog](CHANGELOG.md#260-alpha1---2026-09-10) for the full inventory.

---

## 2.5.0 to 2.5.1

Tools become a typed argument of workflow execution, and the runtime's own
bookkeeping is reworked for parallel load. One `@api` addition
(`ToolForwardingConsumerInterface`), one `@internal` service deprecated
(`ToolProjector`, removed in 3.0.0), no `@api` removals. One schema update,
seven post-updates, and a cache clear.

**One behaviour change reaches an existing workflow.** A tool edge into a
node that cannot take tools, or two tools on one consumer whose names collide,
was already refused on the synchronous path; the Job-mode path never ran those
checks and ran the graph with the tools silently ignored. Both paths now
refuse at launch, before any pipeline exists, and say which edge or which
names. A workflow that relied on the silent ignore stops launching until the
wiring is fixed; nothing else about it changes. Likewise a workflow that
exposes two tool-typed ports is refused at launch — route several tool sets
through a ToolBox instead.

### Database updates and cache clear

Run `drush updatedb`, then `drush cr`.

- `flowdrop_pipeline_update_10004()` adds the pipeline's `tool_plan` field.
  A pipeline created before this release has no plan stamped and gets one
  built on first use; a pipeline stamped by this release whose plan cannot
  be read fails its run rather than running in an order the author never saw.
- Seven idempotent post-updates — one each in `flowdrop_job`,
  `flowdrop_pipeline`, `flowdrop_stategraph`, `flowdrop_runtime`,
  `flowdrop_memory`, `flowdrop_interrupt` and `flowdrop_session` — refresh the
  installed definition of a runtime entity type that now declares
  `persistent_cache: FALSE`, and clear the `entity` cache bin. The flag is
  entity-type metadata, not storage schema, so `drush entity:updates` has
  nothing to report; the post-updates are what carry an existing site over.
  The bin is rebuildable, and the rows they drop were permanent items nothing
  would ever have evicted.

The cache clear matters: until it runs, a stale `cache_entity` row for a job
or pipeline written by the previous release is simply never consulted again,
so it does no harm, but it also never goes away on its own.

If you decorate or re-wire `StateGraphOrchestrator` or
`SynchronousOrchestrator` (both `@internal`): they now take a
`ToolCollectionFactoryInterface` where they took a `ToolProjectorInterface`,
in the same constructor position, and `StateGraphOrchestrator` gains a
trailing `ToolPlanBuilderInterface`. Update your service arguments.

### Tools as an argument of execution

A run's tool set is decided once at launch and persisted on the pipeline as
its tool plan, which is the audit truth of which tools a run had and where
each came from. Three doors bind tools to a run:

- **Edges on the canvas**, as before — a tool node wired into a consumer.
- **A PHP caller**, through `WorkflowExecutionService::execute()` or the
  launcher's `LaunchOptions`, binding tool references to a port the workflow
  exposes with `x-data-type: tool`. Guarded by the new restricted permission
  **`bind tools to workflow execution`** and by view access to every workflow
  a reference points into; a refused call creates no run. Grant the permission
  to the roles that call the API with tools; nobody has it after the update.
- **A parent workflow**, through the Run Workflow node: the tools wired into
  it on the parent canvas reach the child as its binding. A child that exposes
  a tool port becomes placeable with a `tool` input; wiring tools into a Run
  Workflow node whose child exposes no tool port is refused at launch.

A tool consumer now waits for the nodes feeding its tools' wired inputs, so
an LLM node that used to start before a feeder it had no authored dependency
on now runs after it. If a workflow depended on the old order it will run
later, not differently.

See the [changelog](CHANGELOG.md#251---2026-09-08) for the full inventory.

---

## 2.4.2 to 2.5.0

Adds one node processor, `text_replace` (**Find and Replace**), and tightens
the shared regex safety guard. No `@api` additions and no `@api` removals. One
database update, and a config re-export if you export config.

**One behaviour change reaches an existing workflow**, and only on a specific
kind of host: if your `php.ini` sets `pcre.backtrack_limit` to `0` or a
negative number — PCRE reads a negative value as *unlimited* — a
`regex_extractor` node was running with **no backtrack guard at all**, because
the guard took the lower of your value and its own and a negative number is
always the lower one. It now falls back to the module's own ceiling of
100,000. A pathological pattern that previously ran unbounded on such a host
(holding the request open) now stops and reports the failure on the node's
`error` output instead — `Regex backtrack limit exceeded` when the backtrack
budget is what trips, `Regex execution failed` when PCRE2's JIT exhausts its
own stack first, which on a large subject is the more likely of the two. On
every other host — including the PHP default of 1,000,000 —
nothing changes. If you were relying on an unlimited backtrack budget for a
genuinely expensive pattern, simplify the pattern or reduce the input; the
ceiling is not configurable.

### Post-update hook and config re-export

Run `drush updatedb`. One idempotent hook carries existing sites forward:
`flowdrop_node_processor_post_update_install_text_replace_node_type()` creates
the `text_replace` node type. The node type ships as `config/install` YAML,
which Drupal imports on module install only, so without this hook an upgraded
site has the plugin and no node type to drive it — the editor catalog never
offers the node, and a workflow anchored to the id fails R9.

If you export config, re-export after running updates.

### New node: Find and Replace

The module could match text and could not rewrite it. `regex_extractor`
returns capture groups, `text_processor` applies five fixed transforms, and
`split_text` cuts a value up; the only substitution available was a Twig
`{{ text|replace({'a': 'b'}) }}` inside a `data_mapper`, which handles literal
pairs and nothing else — neither Drupal's Twig nor Symfony's ExpressionLanguage
exposes a regex replace. If you built a hand-rolled rewrite out of
`regex_extractor` plus data nodes, this node replaces it.

Four things to know before wiring it:

**An unrecognised `mode` refuses.** `mode` is connectable, so its value can
arrive from a model or from data rather than the enum select. `literal` and
`regex` do not do a similar thing slightly differently — they disagree about
what `Find` means — so a `regexp` typo falling back to `literal` would turn `.`
from "any character" into a full stop and still report a successful rewrite.
Case and surrounding whitespace are forgiven (`Regex`, ` regex `); anything
else refuses. An empty value is an unwired port and takes the `literal`
default.

**An empty `search` replaces nothing, in both modes.** Read this one even if
you read nothing else. `str_replace('', …)` already returns the subject
untouched, but the regex `//` is a *valid* pattern matching the zero-width
position between every character — so an unwired or blank `search` in `regex`
mode would splice the replacement through the whole document. The node checks
for the empty search before it reads the mode, so both modes return the
subject with a zero count.

**A pattern that does not compile refuses; it does not pass the text
through.** This is where the node deliberately behaves unlike
`regex_extractor`, which reports a bad pattern as an extra `error` key beside
an empty match list. For a rewriter that reporting style does not work:
text-out-equals-text-in is also exactly what a correct pattern with no matches
produces, so a broken pattern would be indistinguishable from a working one.
A bad pattern therefore throws, and reaches you on the reserved `error` output
port if you wire one — the same channel every other node failure uses. A
pattern that compiled and then failed at run time throws too, and neither
refusal is retryable. Only a genuine compile failure is reported as an invalid
pattern: PCRE2 runs with the JIT enabled, so a catastrophically backtracking
pattern over a large subject exhausts the JIT stack rather than the backtrack
limit, and that is reported as what it is — a run-time failure of a pattern
that compiles perfectly.

**Use `Case sensitive`, not the `i` flag — and in regex mode, add `u` for
accented text.** One setting controls case in both modes, and `i` is refused in
the `Regex flags` field so the two cannot disagree. That field is otherwise a
closed allowlist — `m`, `s`, `x`, `u` — so any other flag is a rejected flag
rather than a mysteriously broken pattern.

How far case-insensitivity reaches differs by mode, and it is worth knowing
before you wire a pattern against non-English text. In **literal** mode it
folds per character, so `café` matches `CAFÉ` with nothing extra to set — and
because that scan is character-based, it requires the text to be valid UTF-8
and refuses text that is not, rather than rewriting the invalid bytes as `?`
on the way through. If you are replacing inside legacy-encoded or binary-ish
text, leave `Case sensitive` ticked: the exact match compares bytes and carries
any input through untouched. In
**regex** mode it folds the way PCRE does — per byte — until you add `u`, so
`café` will *not* match `CAFÉ` without it. `u` is left to you rather than added
automatically because it changes more than case: `.` and `\w` begin counting
characters rather than bytes, so a pattern that works today can quietly change
meaning, and a subject that is not valid UTF-8 fails outright instead of simply
not matching.

Ports: `text` carries the result, `replaced_any` (exposed) is TRUE when
anything changed, and `replaced` (hidden by default) is the count. Wire
`replaced_any` into a Boolean Gateway when a downstream branch should depend on
whether the rewrite matched — `text` alone cannot tell you, since it is a
string either way. Backreferences (`$1`, `${1}`) expand in `regex` mode and are
literal characters in `literal` mode. A non-scalar wired to `text` or
`replace` is JSON-serialized rather than blanked, so a structure reaching
either port stays visible in the output instead of silently deleting what it
matched.

See the [changelog](CHANGELOG.md#250---2026-08-30) for the full inventory.

---

## 2.4.1 to 2.4.2

2.4.2 fixes one HITL bug: every interrupt raised after the first in a session
rendered as an empty "Action Required" bubble with no controls, leaving the run
unanswerable. **No database update is required and no config re-export is
needed.** `drush updb` has nothing to run for this release.

Nothing about authoring, wiring or execution changes. If you drive workflows
only through the UI, there is nothing to do here beyond deploying — the bubbles
that were dead now render.

**Sessions already stuck are not repaired retroactively.** The wrong metadata
was written into the session message when the interrupt was raised, and the fix
corrects what gets written, not what already was. A session sitting at
`awaiting_input` with a blank bubble from before the upgrade stays blank; its
interrupt is still `pending` and still resolvable through
`POST /api/flowdrop/interrupts/{uuid}/resolve`, or the run can be started again.

### Behavior change: a pipeline's `pendingInterrupt.type` publishes the entity type

`GET /flowdrop/api/pipelines/{id}` exposes `pendingInterrupt.type`. That field
was being written by two different code paths that disagreed: the fresh-run path
stamped the *presentation* type (`text`, `confirmation`, `choice`, `form`),
because the variable holding it was reassigned in place before the stamp, while
the resume path stamped the *entity* type (`schema_form`). The same field on the
same pipeline therefore reported different vocabularies depending on whether the
interrupt was the first of the session or a later one.

Both paths now stamp the entity type, so the field is consistent:

```
Before (first interrupt of a session):  {"id": "…", "type": "text"}
Before (any later interrupt):           {"id": "…", "type": "schema_form"}
After  (both):                          {"id": "…", "type": "schema_form"}
```

**If you branch on this field**, `"text"` / `"confirmation"` / `"choice"` /
`"form"` no longer appear there. All four HITL node processors have raised
`schema_form` interrupts since the types were consolidated; the presentation
shape lives in the interrupt's schema, so read it from there:

| Schema | Presentation |
|---|---|
| `presentation: confirmation` | confirmation |
| `type: object` | form |
| `enum`, or `items.enum` | choice |
| `type: string` | text |

The message metadata the UI reads is **unchanged in vocabulary** — it still
carries the translated presentation type under `interrupt_type`, which is the
point of the fix. Only the pipeline field moved.

---

## 2.4.x to 2.4.1

2.4.1 is a rule-conformance patch: no new features, no `@api` additions and no
`@api` removals. **No database update is required and no config re-export is
needed.** `drush updb` has nothing to run for this release.

It is nevertheless not a silent patch. Each entry below is a case where the code
was breaking a rule the module publishes, which means a graph may have been
leaning on the broken behaviour. Read the behaviour changes before deploying;
the wire-format changes are additive.

### Behavior change: a renamed tool node changes the name the model sees

A tool's model-facing name was a slug of the node *type*'s label. It is now a
slug of the author's instance title (the reserved `instanceTitle` config key,
the **Title** field in the node's config panel), falling back to the type label
and then the node id. Its description prefers `instanceDescription` where the
author wrote one.

- **If your tool nodes carry no rename, nothing changes.**
- If they do, the model receives different tool names. A prompt that names a
  tool literally ("call `http_request` with…") needs re-checking against the
  new names.
- A compile-time tool-name collision that only existed because instance titles
  were ignored disappears; conversely, two renames that slug alike ("Web Search"
  and "web-search" both give `web_search`) now collide where the type labels did
  not. A collision is a `CompilationException` at launch, naming both nodes.
- Job labels in the pipeline table, kanban and loop-iteration clones follow the
  same title.

Nothing about routing or execution changes: the internal routing key was always
the node id, never a name.

### Behavior change: an unmatched gateway outcome now throws

A gateway with configured branches that answer no outcome used to fall back to
the literal `"true"`/`"false"`, which names no configured port — so every
outgoing edge was gated off and the run stalled downstream with nothing logged.
It now throws `InvalidNodeConfigurationException` naming the outcome and the
configured branches.

A workflow with this misconfiguration used to hang; it now fails at that node
with an actionable message. Fix the branch values, or remove the configured
branches to use the node's declared defaults (the one case where the literal
fallback still applies).

### Behavior change: unexposed outputs stop being delivered

Output stripping used to be skipped entirely when a processor declared an output
schema with no properties, so an output marked `exposed: FALSE` — on the node
type or hidden by the instance's `ports` override — was delivered regardless,
into the unified `output` port, job records and tool results.

If a downstream node consumed such an output without exposing the port, it stops
arriving. **Expose the port on the instance to keep it.**

### Behavior change: `conversation_buffer` moves two keys to the top level

The `messages` output declares the `messages` lane, whose shape puts
`tool_calls` and `tool_call_id` at the top level of a row. The node emitted them
nested under `metadata` instead, which is why a buffer wired straight into
`reason` produced assistant turns declaring no calls and tool results answering
no id — and a tool loop that re-called or stalled with no warning.

Rows now carry both keys where the lane declares them. If you built a mapper,
expression or custom node that reads `metadata.tool_calls` or
`metadata.tool_call_id` off this output, read the top-level keys instead.

### Behavior change: a case-insensitive regex keeps its pattern

IfElse lowercased both operands before evaluating a `regex` operator, so with
the default `caseSensitive: FALSE` an author's `/^[A-Z]+$/` was rewritten to
`/^[a-z]+$/`. The pattern is now passed through untouched and case-insensitivity
is expressed as the engine's own inline `(?i)` flag.

A condition written to exploit the old rewrite will evaluate differently. A
pattern that should match case-sensitively needs `caseSensitive: TRUE` on the
node, which is what that setting was always for.

### Behavior change: identifiers with a trailing newline are refused

Identifier patterns anchored with `$`, which in PCRE also matches just before a
final newline, so `"port\n"` passed validation and was then used as an array
key. Six validators now anchor with `\z` — port names, exposure names (R4.a)
and an imported bundle's `flow.id`, which becomes a config entity ID, among
them.

A stored workflow or bundle carrying such a name is now refused where it used to
be accepted. Trim the name.

### Behavior change: validation reaches nodes it used to skip

The R6.a config-shape guard read the node-type anchor first and skipped any node
that recorded none, so a note-style node with a non-object `config` (e.g.
`config: 7`) validated clean. The shape guard now runs before the anchor check.

A stored workflow with a malformed `config` on an anchor-less node will now fail
validation. The remaining R6.b–R6.j checks still require a resolvable node type
and are unchanged.

Relatedly, an empty object default (`{}`) on a manifest parameter is now
retained rather than dropped with a warning — as `[]`, since the schema snapshot
it feeds is exported to YAML.

### Requirement: asynchronous runs need a working lock backend

`AsynchronousOrchestrator` now claims a per-run lock named
`flowdrop_pipeline_execution_<id>` across the start handover and the whole of
`executePipeline()`, so two starters can no longer both mark a run started and
enqueue it and two workers can no longer execute the same jobs (firing a
side-effecting node twice).

This uses Drupal's standard `@lock` service — the same backend the interrupt
resolver already claims against — so a default site needs no action. A site that
has replaced the lock backend should confirm it is functional: a run that cannot
acquire its lock declines to start rather than racing.

### Wire format change: thrown API refusals are JSON, and some carry `error_code`

A thrown 400 on `/api/flowdrop/*` used to fall through to core's error handling
and arrive as `text/plain` (HTML on a themed site). It is now JSON, like the
403s and 404s already were.

- **Additive:** no response loses a key. A client that parsed these endpoints
  keeps working.
- Refusals that name a reason now carry `error_code` beside the human `error`
  string, from the shared `ApiErrorCode` vocabulary (`NOT_FOUND`,
  `ACCESS_DENIED`, `INVALID_REQUEST_BODY`, `INVALID_QUERY_PARAMETER`,
  `VALIDATION_FAILED`, `INTERNAL_ERROR`) or from a door-specific constant.
- **A 400 that names no reason carries no `error_code`** rather than a
  fabricated one, so do not treat the key as guaranteed. Nine doors are
  unmigrated and emit uncoded refusals.
- Never classify a refusal by matching substrings of `error`. That is what
  `error_code` exists to replace, and message wording is not contract.
- `GET /api/flowdrop/workflows?search[]=a` (a non-scalar list parameter) now
  answers **400** naming the parameter, where it used to answer
  `500 Failed to fetch workflows`. `search`, `limit` and `offset` all shared
  the defect.
- A bundle whose `flow.id` fails the machine-name shape now answers 422 with a
  populated `details` list (`BUNDLE_FLOW_ID_INVALID` at locator `flow.id`)
  instead of an empty one.

`RefusalCodeInterface`, `ApiBadRequestException` and `ApiErrorCode` are
`@internal` in this release. The shape is still being proven against the doors
that follow, and it is promoted to `@api` in the minor that finishes the
migration — a patch release is not where this module freezes a public contract.

### Wire format change: a missing pipeline `created` publishes `null`

The full pipeline document substituted the request time for a missing `created`
value, publishing a fabricated creation time indistinguishable from a real one —
and disagreeing with `/status`, which already returned `null`. Both now publish
the stamp or `null`. The branch is unreachable in normal use, since `created` is
a core field whose item class stamps it on save.

## 2.3.x to 2.4.0

2.4.0 adds port shapes — the named-data-type extension point — the
`message_from_text` adapter node, and machine-readable `error_code` values on
pipeline signal refusals. No `@api` removals, and the one new extension point
is additive.

**No saved workflow changes behaviour, and none is refused at launch.** Several
ports change lane in this release, and none of that reaches a running graph:
compatibility rules are an authoring affordance, and no server path validates a
connection against port lanes — `WorkflowValidator`, the compiler and the
pipeline never read `dataType`, R7 gates edges on exposure rather than type,
and the runtime routes on handle names (SCH-38; OPEN-7b still holds the
question of whether such an edge should ever be refused). A lane correction
changes what the editor suggests while you draw, and what colour a handle
wears.

What does want review is narrower: two schema keys that were still being read
are not read any more, which is a break for third-party plugin schemas that
wrote them; the lane vocabulary gained a single sink and deprecated its second
spelling; one wire field changes value; and seven lanes change colour on every
canvas. See the [changelog](CHANGELOG.md#240---2026-08-23) for the full
inventory.

### Post-update hook and config re-export

Run `drush updatedb`. One idempotent hook carries existing sites forward:
`flowdrop_node_processor_post_update_install_message_from_text_node_type()`
creates the `message_from_text` node type. The node type ships as
`config/install` YAML, which Drupal imports on module install only, so without
this hook an upgraded site has the plugin and no node type to drive it — the
editor catalog never offers the node, and a workflow anchored to the id fails
R9.

If you export config, re-export after running updates.

### New permission: `administer flowdrop_port_shape`

Port shapes are administered at **Configuration → FlowDrop → Port Shapes**
behind their own permission, deliberately separate from node type
administration: a shape decides which ports an author may wire together, which
is edge-legality administration rather than styling. No role is granted it
automatically. Grant it where you already grant `administer flowdrop_node_type`
if you want the same people to have it.

### Correctness fix: the `reason` node's `messages` input declares the `messages` lane

The `reason` node's `messages` input has carried a conversation since the node
shipped — its own description says so — but it declared `type: 'array'` and
nothing else, so the resolver derived the lane `array`. The handle was a
generic collection wearing a collection's colour, on a port that has never
accepted a generic collection's contents. It now declares
`x-data-type: 'messages'`.

**Nothing to do, and nothing breaks.** A graph that already feeds this port
from an `array` or `json` output keeps launching and running exactly as before
— see the note above on why lanes never reach a running graph. What changes is
what the editor offers while drawing: only `messages`, `mixed` and `any` wire
*into* `messages`, so a generic array or object output is no longer suggested
as a source for this port.

Every shipped producer of the shape still reaches it — `conversation_buffer`,
`conversation_normalize`, `message_assemble` and the new `message_from_text`
all emit `messages`, and `memory_read`'s `value` is `mixed`, which is the
wiring the node's own description documents. If you are wiring a generic
collection into it by hand, `conversation_normalize` is the node that exists to
sit between the two, and it was already the right answer before this release —
the lane now says so.

### Behavior change: `mixed` is the single sink, and `any` is deprecated

`any` and `mixed` were the same idea with two spellings and — the actual defect
— two behaviours: the served payload built a compatibility rule into `any` from
every other lane and none at all into `mixed`, so a `mixed` port refused a
`string` wire while an otherwise identical `any` port accepted one.

`mixed` is now the single sink, wired in both directions. **A `mixed` port that
used to refuse a wire now accepts it** — a widening, so no existing graph
breaks on it.

`any` is deprecated, **not removed**. It is out of the enum but still served
with `enabled: FALSE` and both rule directions, so a third-party plugin, a
`port_config` overlay or an fdnpm consumer still declaring it keeps working.
Nothing FlowDrop ships wears it any more. **It is removed in 3.0.0** — move
declarations to `mixed` before then.

### Correctness fix: seven shipped ports change lane

A property's `type` was doing two unrelated jobs: JSON Schema's structural
claim, closed at seven words, and the editor's port lane, open at about
twenty-five. They overlap on `string`/`number`/`boolean`/`array`, so a lane
name written into `type` looked correct, and the schema-to-lane map answered
every miss with `?? "string"`. Seven shipped ports carried the wrong lane and
no test noticed.

Lanes now have one declaration site. If a canvas shows a handle in a colour you
did not expect, this is why: the port is finally wearing the lane it always
meant. No saved edge is affected — again, lanes do not reach a running graph —
and no action is required. The change is worth knowing about only because a
handle you recognise may have moved colour for this reason rather than for the
palette re-cut below.

### Wire format change: `defaultDataType` is `mixed`

Seven readers disagreed about what an absent `type` meant; all of them now
answer `mixed`. The port configuration endpoint's `defaultDataType` therefore
changes from `string` to `mixed`. If you consume that endpoint directly rather
than through `@flowdrop/flowdrop`, read the new value.

### Behavior change: launch and session-turn endpoints widen

For a port whose schema declares no `type`, a caller may now post an array or
NULL where `is_scalar()` was silently demanded. This is a widening and breaks
no existing caller. The classifier behind those doors still accepts both
vocabularies on purpose; tightening it would be a separate, announced change.

### Visual change: seven lanes change colour

The lane palette had grown by accretion and had stopped carrying information:
`error` and `file`/`file[]` shared red, so a failed run and a PDF read the same
on the canvas; `video` and `messages` sat in one family; `tool` was indigo
against its own amber wire, and `trigger` cyan against theme-flipping ink, so
both control edges changed hue at their own endpoints.

The re-cut: `file`/`file[]` red → teal, `video` teal → fuchsia, `messages`
fuchsia → orange, `array` amber → violet, `trigger` cyan → ink, `tool` indigo
→ amber. **Red is now reserved for `error` and amber for `tool`.**

**The served payload decides this at runtime, so a site that recoloured a lane
in its `port_config` overlay keeps its choice.** If you recoloured `file` to
something that now collides with a moved lane, this is the release to look at
it. Two new tokens exist for theming: `--fd-node-violet` and `--fd-node-ink`.

If you override `--fd-node-*` in a stylesheet that loads after FlowDrop's,
**redeclare the dark block too**. A bare `:root` override loading later wins in
both themes at equal specificity and silently flattens dark mode to the light
values — which is the bug this release fixes in the module's own theme file.

### For module authors: a lane goes in `x-data-type`, not `type`

A plugin schema writing `type: json`, `type: any`, `type: mixed`, `type: tool`
or `type: trigger` **now fails static analysis**. Move the value to
`x-data-type` and leave `type` for JSON Schema's own vocabulary. A port may
declare both: the reserved `error` output declares `x-data-type: 'error'`
alongside `type: 'object'`, which is why the launch boundary is untouched by
its lane. Spec rules SCH-34..SCH-40.

### For module authors: `x-display-order` is no longer read

The pre-2.x spelling of `x-config-order` was honoured for one release behind a
deprecation warning naming the offending property. A config schema still
carrying only the old key now orders at 0, alongside every property that never
declared an order. Rename the key. Spec rule SCH-31.

### For module authors: the nested `flowdrop` authoring-flags key is no longer read

The node-type form read a property's `connectable`, `configurable` and
`required` defaults from a nested `flowdrop` key that no plugin in this repo
has ever written, while twenty-odd properties declared the same flags flat,
where nothing read them. The flat spelling wins, because it is the one that
exists in the declarations.

**This is a break for a third-party plugin schema that did write the nested
key**: its suggested defaults are no longer offered and the node-type form
falls back to unchecked. Move the flags to the top level of the property
schema. Spec rule SCH-2.

### `@api` addition: the port shape extension point

New stable surface, additive: the `PortShape` attribute,
`PortShapePluginInterface`, `PortShapePluginBase` and `PortShapeInterface`.
**Extend `PortShapePluginBase`** rather than implementing the interface bare —
`definition()` returns an `@internal` value object, so a bare implementation
would have to build one, and the base implements it `final` and asks
`schema()`, which is the method a computed shape overrides.

The plugin id **is** the lane id and is deliberately not namespaced by provider
module, because a lane id is a vocabulary word written by hand into port
schemas. Two modules declaring `order` therefore collide, which is the correct
outcome for a shared vocabulary — name a shape after the domain concept, not
the module.

`PortShapeDefinition`, `PortShapeRegistry`, `PortShapePluginManager` and
`PortConfiguration` are `@internal` and stay that way. Note the asymmetry with
the node-processor system, whose plugin manager *is* `@api`: declaring a shape
needs the attribute and the base, not the manager.

**Nothing validates a value against a shape's schema.** A shape gates which
ports may be wired together and tells a reader what travels; enforcement is a
property of a run, not of a type, and it is not built in the 2.x line.

## 2.2.x to 2.3.0

2.3.0 adds the universal `loop_back` port, defined loop extents with a
cross-round staleness barrier, the `messages` data type, the conversation
nodes, typed tool artifacts, the `user` memory scope, the workflow
`interface` API, the workflow migration API, and a dashboard cards API. No
`@api` removals — but it is **not** a nothing-to-review upgrade: one access
tightening changes who may drive a session, loops gained round-consistency
semantics that can turn a silent wrong-round run into a skip or a routed
failure, a blank advanced cron schedule stops firing, declared-required
workflow inputs are enforced at launch, the dashboard now hides cards a user
cannot reach, one job API payload field changed its wire type, and one
`@api` constant list grows. See the
[changelog](CHANGELOG.md#230---2026-08-18) for the full inventory.

### Post-update hooks and config re-export

Run `drush updatedb`. Fourteen idempotent hooks carry existing sites forward.
Only the first one is load-bearing for a running site; the rest repair config
that `config/install` reaches on fresh installs only.

**Skipping this one breaks running workflows:**

- **`flowdrop_workflow_post_update_legalize_loopback_edges`** legalizes
  stored loopback edges against the newly declared `loop_back` port
  (batched, 25 workflows per pass). Validator rule R7 otherwise rejects the
  edge at save and at launch.

**Node types that shipped as code with no editor entity** — skipping these
leaves the plugin unusable, because the editor catalog never offers it:

- **`flowdrop_node_processor_post_update_install_message_node_types`** creates
  `message_assemble` and `conversation_normalize`.
- **`flowdrop_interrupt_update_10007`** creates `decline_synthesize`.
- **`flowdrop_stategraph_post_update_install_state_storage_node_type`** creates
  `state_storage` — documented and runtime-supported since 2.x began, but no
  release ever shipped the editor entity, so nothing could place it. Only a
  genuinely absent entity is created; a site that hand-built one keeps its own.

**Config repairs to shipped node types and categories** — none of these can
overwrite a decision your site made. A hook either writes an entry that is
**absent**, or removes one that no schema declares and that therefore never
carried a decision in the first place. The two that remove are called out
below:

- **`flowdrop_memory_update_10001`** declares `conversation_buffer`'s
  `backend` parameter. Until it runs, an instance that asked for the durable
  `entity` tier silently stayed on ephemeral `static`.
- **`flowdrop_node_processor_post_update_hide_tool_artifacts_output`**,
  **`..._hide_executed_output`** and
  **`flowdrop_memory_post_update_hide_appended_output`** write the exposure
  entry for `tool_artifacts`, `executed` and `appended` so upgraded canvases
  hide the same diagnostic ports fresh ones do. Their `*_any` companions need
  no hook: exposed is already what a missing entry resolves to.
- **`flowdrop_node_processor_post_update_bump_tool_invoke_version`** and
  **`flowdrop_memory_post_update_bump_conversation_buffer_version`** advance
  the stored `plugin_version` from `1.0.0` to `1.1.0`, matching the two
  plugins that gained ports this release. Without them the node type form
  warns about a version mismatch that the hooks above have already resolved.
  A node type on any other version is left alone.
- **`flowdrop_node_category_post_update_remove_dead_enabled_key`** — *removes*
  — strips the dead `enabled` key from every stored
  `flowdrop_node_category.*` config. The key was a `config_export` entry no
  property ever backed; the state that actually gates the served category
  list is `status`, which the category form has always written. The key is
  gone from the schema too, so a site that has not yet run the hook holds
  config the slimmed schema no longer accepts — which is what the hook is
  for. No category changes state — nothing ever read
  `enabled`, and `status` already carries whatever your site set. If you
  shipped or hand-wrote a category config that set `enabled: false` expecting
  it to disable the category, **it never did**: set `status: false` instead.
- **`flowdrop_node_processor_post_update_realign_idea_node_type()`** —
  *removes* — realigns the `idea` node type onto the names its plugin
  actually uses. The shipped node type said `title`/`description` where the
  plugin says `instanceTitle`/`instanceDescription`, and declared two output
  entries the plugin never emits. Both resolvers key config off the
  **plugin's** schema, so all four entries named nothing and were inert. Your
  own edit to the stale parameter travels to the name that replaces it; the
  two phantom output entries are dropped. It also advances the stored
  `plugin_version` from `1.0.0` to `1.1.0`, matching the plugin, whose output
  schema changed this release; only that exact predecessor version is
  advanced, so a hand-built or regenerated node type on any other version is
  left alone. ⚠️ **One consequence no hook repairs:** `Idea` previously
  declared no output properties, and an empty property list short-circuits
  output filtering, so all nine keys it emits were delivered downstream
  regardless of every port being unexposed. The seven real keys are declared
  now and filtering applies to them. The editor's port surface is unchanged
  either way, but if you built a workflow that consumed one of those keys
  downstream without exposing the port, it stops arriving — expose the port
  on the node instance to keep it.

**Confirmation policies for the side-effecting node types** — ⚠️ **review this
one if you run the confirmation gate** (i.e. you have `flowdrop_interrupt`
installed):

- **`flowdrop_memory_post_update_stamp_shipped_confirmation_policies`**,
  **`flowdrop_node_processor_post_update_...`** and
  **`flowdrop_interrupt_post_update_...`** deliver the confirmation policy each
  node type now declares in `config/install`. Every side-effecting type this
  project ships states a policy from 2.3.0 instead of leaving it to be derived
  from `HasSideEffectsInterface`: `ask` for the two that reach outside the site
  (`http_request`, `call_and_wait`), `skip` for the eight that change this
  site's own state (`logger`, `messenger`, `entity_save`, and the five memory
  types including `conversation_buffer`).
- **Who this changes anything for:** sites **installed fresh on 2.1 or 2.2**.
  The 2.2 grandfather never ran there — core registers an installing
  extension's post_updates as already invoked — so those eight types have been
  pausing for operator approval, while every site that *upgraded* through 2.2
  had them stamped `skip` from the start. These hooks converge the two install
  paths on the same behaviour. **If you installed fresh on 2.1/2.2 and have
  been relying on the gate for `entity_save` or the memory nodes, set their
  policy back to Ask on the node type form after updating.**
- Nothing is tightened anywhere, and no explicit choice is touched: a stored
  policy, a narrowed control list, and a 2.1.x tri-state awaiting migration are
  all left exactly as found.
- The same hooks are what carry `conversation_buffer` out of the gate. New in
  2.3.0-alpha1, it postdates the grandfather sweep entirely, so on every site
  it derived to Ask — including twice per turn in the shipped
  `flowdrop_chat_processor_v2` workflow.

**One data repair rides along** (content, not config, so the re-export note
below does not apply to it):

- **`flowdrop_pipeline_post_update_clear_unfinished_completed_stamps`** clears
  the bogus `completed` timestamp every pipeline row acquired at creation
  (the field was declared with the `created` field type, whose item class
  stamps REQUEST_TIME) — the pipeline API published it as `lastExecuted`, a
  finish time for runs that never finished. Only non-terminal rows are
  touched: for those, a stamp is provably illegitimate; a terminal row's
  value is the one its own lifecycle wrote and is left alone.

**If you track config in code, re-export after `updatedb`.** Every other hook
mutates active config — the next `drush config:import` without a
re-export deletes the created node types, reverts the loopback overrides, and
reinstates the keys the two removing hooks stripped — bringing back the exact
launch failure the first hook repairs, on every deploy.

### Access change: driving a session requires `update`

A turn runs under the session **owner's** identity — the owner's `user`
memory scope included — so the turn route and the playground drive callbacks
(send message / stop / reset) now require the session's `update` entity
access instead of `view`. Review two cases before upgrading:

- **An integration or observer role** that drove other users' sessions with
  `view any flowdrop_session` + `execute session workflow` now receives 403.
  If driving foreign sessions is intended, grant `edit any flowdrop_session`
  — and understand that its turns read and write the *owner's* per-user
  memory, which is the point of the model.
- **Anonymous chat no longer works.** Uid 0 never owns a session, so an
  anonymous visitor can create a session but never drive it, and no shipped
  role bridges that. If your site offered anonymous playground chat, it
  stops at 2.3.0 — deliberately (every anonymous visitor would share one
  identity, one conversation ownership model, one memory bucket). Require
  login for chat, or raise the use case upstream before upgrading.

Owners drive their own sessions with no new permission (`update` is granted
on ownership alone; `edit own` is not needed). Ownership does **not** include
reassigning the session's owner field — that stays with `edit any`/administer.
Read-only surfaces (session page, message polling) still need only `view`.

### Behavior change: loops define membership and refuse cross-round input

Loops now have a computed extent, and nodes inside one no longer run on a
mix of rounds (see the changelog's loop entries for the full mechanics).
Two behaviours are visible, **with no grandfather** — the old behaviour was
never contractual:

- A node fed by a **round-behind trigger or error edge is skipped** for that
  round, exactly like an untaken branch — it simply stops appearing in
  results. This is the half you are most likely to meet, and it is silent.
- A node whose **data port cannot be filled in its round fails**, with a
  message naming the port, round and source. With an error edge wired the
  failure routes like any other; without one it fails the run. Merge nodes
  fed by two re-executing sources are the most exposed shape.
- `max_iterations` now bounds **rounds of the loop**, not executions of a
  node, so a loop with N nodes in its body no longer spends its budget N
  times faster than documented. If you raised the cap to compensate, you can
  lower it back.

The workflow doctor reports the two topologies the engine tolerates but
degrades on (irreducibly overlapping loops, a loopback edge that closes no
loop). Run it over workflows that loop before relying on them.

### Behavior change: a blank advanced cron schedule stops firing

⚠️ **Action needed if any site holds this state.** A cron trigger in
advanced mode with an empty `cron_expression` used to fire on **every cron
pass** while the history endpoint reported no next run. It now means "not
scheduled" and stops firing on update. The form cannot produce the state
(the field has a default), but stored config, a migration or the API can.
There is no repair hook — only an author knows what the schedule should have
been; the status report names the affected triggers until they are fixed.

### Behavior change: State Storage `delete` and `clear` refuse

Both were silent no-ops in every release that documented them: graph state
folds through an additive merge reducer, which cannot remove a key. They are
now refused with an explanatory `\RuntimeException` and are gone from the
shipped `operation` enum. To reset a value, `set` it to an empty value.

### Behavior change: StateGraph delivers explicitly emitted wire NULLs

On the StateGraph engine a source emitting `['out' => NULL]` used to vanish
(an `isset()` gate), so the target silently read its config value or schema
default — the same workflow resolving different parameters depending on the
engine. The gate is `array_key_exists()` on every builder now; a wire NULL
beats config and defaults, as it always did on the other engines.

### Behavior change: declared-required workflow inputs are enforced at launch

`required` is now a first-class flag on `port_exposure` entries, and the
launch-time input checker enforces the union of entry-level and
snapshot-level `required`. A launch missing an input the workflow's
interface declares required is **refused** where it previously proceeded.
Also, exposing a port under a runtime-reserved name (`__interrupt_id__`) is
refused at save by new validator rule R4.e — the name collides with the
parameter the runtime injects into every sub-workflow manifest.

### Behavior change: the direct-sync engine refuses loopback workflows

The synchronous (direct-sync) engine walks a DAG exactly once and never
re-enters a node, so a workflow whose compiled graph carries a loopback edge
now gets a typed refusal at launch (422) instead of silently running the
loop body a single time and reporting success. Run looping workflows on the
pipeline or StateGraph engines, which is where they already behaved as
documented.

### Behavior change: the `user` and `session` memory scopes resolve — or refuse

Before 2.3.0 a `user`-scoped memory node always fell through to the shared
**global** address. Now it binds to the session owner's uid, and where no
owner uid exists — queue workers, cron, drush, the launch endpoint,
anonymous-owned sessions — it **refuses**: reads return the default, writes
and deletes no-op, one warning per refusal is logged. Audit workflows that
use the `user` scope outside a session turn: they wrote global before and
write nothing now. Data written under the old behavior stays at the global
address (no migration — it is indistinguishable from genuine global data).

The **`session` scope refuses the same way** where no `session_id` rides the
execution — the same identity-less paths, previously falling through to the
same shared global bucket, one conversation history spliced across every
session and user. Audit workflows that use the `session` scope outside a
session turn exactly as above.

### Behavior change: dashboard cards follow the destination route's access

The FlowDrop dashboard is now assembled from cards each module declares for
itself, and **a card is hidden from a user who cannot access the route it
links to**. Before 2.3.0, anyone holding `administer flowdrop` saw every card
whether or not the link led anywhere they were permitted to go. Nothing is
newly forbidden — the destination routes enforced their own access all along
— but the dashboard now stops advertising what it cannot deliver.

Review one case before upgrading: **a role you gave `administer flowdrop`
without the per-feature permissions behind it** now sees a smaller dashboard.
If your editors navigate by the card grid, grant the permissions the
destinations require rather than treating the missing cards as a regression.

Two cards appear that never rendered before — "Add Workflow" and "Execute
Pipeline" both named identifiers no route matched — and a Trusted Publishers
card is added to the Configuration page. Counts on the dashboard now carry
cache metadata, so they refresh with the entities they count instead of
being served stale under Dynamic Page Cache.

**For module authors:** patching `FlowDropDashboardController` is no longer
how you add a card, and the class has been rewritten (it was `@internal`, so
this is not a deprecation). Declare cards in
`MODULE.flowdrop_dashboard_cards.yml`, and pages and sections in
`MODULE.flowdrop_dashboard.yml`. A card that is just a link needs no PHP at
all. Discovery visits only enabled modules, so an uninstalled module simply
contributes nothing. Cards declare their own cache tags and contexts, and the
builder merges them — declare them, or your card's data will be cached
against the wrong signals.

### Wire format change: `jobs[].pipeline_id`

This affects you only if you consume the FlowDrop job API from your own code.
The `/api/flowdrop/` **paths are unchanged** — they are the contract, and the
job payloads remain additive in key names: the pipeline-scoped list endpoint
gains `execution_time_us`, and the pipeline API's `jobs[]` gains `priority`
and `pipeline_id`. Nothing is removed or renamed, so an existing consumer
keeps working and adopts the new keys on its own schedule.

The one field that changed rather than arrived is **`jobs[].pipeline_id`**:

- **Its type is enforced.** The value is read off a JSON-decoded metadata
  blob, so an externally stamped array or object could previously reach a key
  the docs type as a string. Only `int|string` is honoured now; anything else
  is discarded and logged. If something in your stack writes a structured
  value into `metadata.pipeline_id`, you will now see a log entry and a
  missing field rather than a malformed one.
- **Its value can differ where the owning pipeline has to be resolved.** The
  tiebreak now reports the **most recent** viewable pipeline rather than the
  lowest-id one, and warns when more than one candidate exists. A job with
  two owning pipelines means a broken invariant, so the warning is the point;
  under the shipped rerun path a job has exactly one owner and nothing
  changes.

A sweep across the workspace found no consumer reading this field with a
conflicting type — both OpenAPI specs mention `pipeline_id` only in the
launch response and already type it `string`, and the one external consumer
types `jobs` as opaque records — so no published reference contradicts the
new shape. If you built your own integration directly against this field,
check it before upgrading.

Two behaviors on these endpoints are corrected rather than changed, and need
no action: the pipeline-scoped endpoints used to answer `count: 0` with an
all-zero `status_summary` for every real run, and now report the run's actual
jobs; and errors on the `/api/flowdrop/` surface render as JSON again rather
than as a themed HTML page, so a JSON-parsing client stops receiving markup.
Those same endpoints now also require `view` access to the **pipeline**, not
just a job permission, and answer `403` where they previously did not — grant
pipeline access to any integration role that reads them.

### `@api` tightening: `artifacts` is a forbidden port name

`ReservedName::ARTIFACTS` joins `forbiddenPortNames()`: the key is the
engine's tool-artifact channel, read off the raw output regardless of
exposure. A third-party node type or plugin declaring a dynamic port
literally named `artifacts` is refused at process time from 2.3.0. To find a
collision before upgrading, grep your exported config and custom plugins:

```bash
grep -rn '"artifacts"' config/ web/modules/custom/
```

Rename such a port; the reserved key itself keeps working as the artifact
channel.

### For module authors: `ConversationBuffer` constructor

`ConversationBuffer` (`@internal`) gained a required
`Psr\Log\LoggerInterface` constructor parameter. A subclass or hand-built
instantiation needs the extra argument; plugin-manager consumers are
unaffected.

---

## 2.1.x to 2.2.0

2.2.0 is a **minor, non-breaking release**: no removals, no requirement
changes, no `@api` surface changes (every new class is `@internal`). It
rebuilds the confirmation model as **governance** — the 2.1.0
`requires_confirmation` tri-state becomes a `confirmation` settings map on
every node type — and hardens the gate itself (atomic consent, expiry,
fail-closed derivation, secret redaction, ownership, a dedicated permission).
See the [changelog](CHANGELOG.md#220---2026-08-09) for the full inventory.

**Nothing that ran unattended before 2.2.0 pauses after it, and no stored
waiver stops working.** The upgrade path is designed to be safe from *any*
2.x — you do not need to have run 2.1.0's post-update first.

### The confirmation governance map

Each node type now carries:

```yaml
confirmation:
  policy: ask | skip | ~            # ~ (unset) = derive from the executor
                                    #   plugin's HasSideEffectsInterface at
                                    #   gate time (fail closed)
  author_controls: [waive, require] # what an instance-level author choice may do
  dynamic_controls: [require]       # what a runtime input may do
```

- A node type that never stored the map resolves to the defaults —
  `author_controls: [waive, require]`, `dynamic_controls: []` — reproducing
  2.1.x authoring freedom with no dynamic surface until the admin opts in.
- The 2.1.0 one-way ratchet ("Always" cannot be waived) is now the *default
  checkbox state*, not an engine law: "Always" is `policy: ask` with `waive`
  unchecked. Same safety posture, owned by the admin.
- **Governance can revoke.** A stored instance choice whose control the admin
  has since unchecked is ignored at gate time — unchecking `waive` re-gates
  every instance that had waived, with no config migration.
- Granting the dynamic `require` control declares a reserved
  `requiresConfirmation` input port on the node. The escalation is
  **arm-only**: a truthy runtime value adds an approval, a falsy one never
  removes one, so upstream data (model-filled tool arguments included) can
  only escalate.

### Post-Update Step and config re-export

Run `drush updatedb` after updating the code. Two **order-independent**
post-updates run, each touching only the node types it actually migrates:

- **`flowdrop_node_type_post_update_grandfather_requires_confirmation`** —
  rewritten in place for 2.2 (only sites that never ran the 2.1.0 version
  still execute it): stamps `confirmation.policy: skip` on exactly the node
  types whose behavior the fail-closed derivation would have flipped,
  preserving pre-update reality. A type whose executor plugin cannot be
  resolved at update time is deliberately **not** stamped — it keeps deriving,
  which fails closed if the plugin's module comes back.
- **`flowdrop_node_type_post_update_migrate_confirmation_governance`** —
  carries a stored 2.1.x tri-state over with its meaning intact:

  | 2.1.x `requires_confirmation` | 2.2 `confirmation` |
  | --- | --- |
  | `true` ("Always") | `policy: ask`, `author_controls: [require]` — `waive` withheld, so the lock survives as governance |
  | `false` ("Never") | `policy: skip`, defaults otherwise |
  | unset ("Default") | `policy` unset — keeps deriving |

  Instance-level `requiresConfirmation` booleans stored by 2.1.x workflows
  keep working unchanged: they read as the author choice, subject to the
  migrated controls, which allow exactly what 2.1.x allowed.

**Re-export config afterwards** (`drush cex`) if you track it in code — the
standard post-`updatedb` step. The diff: `requires_confirmation` is replaced
by the `confirmation` map (the legacy key stays *readable* for import
tolerance but is no longer exported; saves shed it).

**Imports are covered forever, not just this deployment.** A 2.1-era export
imported onto an already-updated site (a new environment build, a site copy)
never hits the one-shot post-updates — `FlowDropNodeType::preSave()` folds a
legacy value with no `confirmation` map forward with the same translation and
sheds the key. A present map always wins over a stray legacy value. Module
authors shipping node types in `config/install` should move to the
`confirmation` map; a shipped `requires_confirmation` keeps working through
the same fold.

### New permission: `administer flowdrop confirmation policy`

The confirmation fieldset on the node-type form is now gated by its own
permission (`restrict access: true`), split from
`administer flowdrop_node_type`: being able to rename a node type must not
imply being able to disarm its gate. **After updating, grant it to the roles
that should govern confirmation** — no role holds it out of the box, so until
you do, only admins see the fieldset. An editor without the grant can still
save node types; the stored `confirmation` map survives such a save
byte-identical.

### New behavior: gate questions expire

In 2.1.0 a pending gate interrupt lived forever; an abandoned gated run held
an inbox entry permanently. Every gate question now carries the new
**`gate_expiry`** TTL (`flowdrop_interrupt.settings`, default 72 hours). Two
expiry paths, **both fail closed**, different blast radius:

- **Cron sweeper, persisted run:** the interrupt expires and the run is
  **cancelled** (terminal, announced) — days of silence mean no operator is
  attending this run, and resuming a stale agent loop to hand the model a
  denial has little value. This is deliberately cancellation, not decline.
- **Found expired on re-entry** (stateless/tool re-entry): the gate takes the
  **decline** path — the node does not execute, the denial routes down the
  error channel like any operator decline.

Late approval of an overdue question was already refused. If you raise
`gate_expiry`, keep it below `cleanup_max_age` (default 7 days): the same
threshold would let one cron run expire a question and delete it before the
cancellation is processed.

### New behavior: who owns a gate question

Gate interrupts are now assigned to the **execution initiator** (the job
owner) rather than whoever's context happened to persist them — previously a
queue worker persisted them as uid 0, where no `*_own` permission ever
matched and the question appeared in no inbox. A run with **no** initiator
(cron, webhook, anonymous trigger) raises its question **unassigned**, and
the interrupt inbox shows unassigned *gate* rows to holders of
`resolve any flowdrop interrupts` — the one relaxation of the inbox's hard
own-uid scope. Assigned rows stay scoped to their owner, and unassigned
non-gate interrupts stay invisible.

**Operationally:** if you run gated workflows from cron, webhooks, or
anonymous triggers, make sure some attending role holds
`resolve any flowdrop interrupts` — otherwise those runs' questions wait out
`gate_expiry` unseen and the runs are cancelled (fail closed, never silently
approved).

### Trust boundary: what the gate does and does not guarantee

State of the boundary, plainly, so the support questions have written answers:

- **The gate is exactly as strong as who can edit governance and workflows.**
  Confirmation policy is gated by `administer flowdrop confirmation policy`;
  workflows (and therefore instance-level waivers, where granted) by workflow
  editing. The gate protects against *unreviewed executions* — it is not a
  security boundary against a malicious workflow author or admin.
- **A consumed consent can be lost to a crash.** Consent is consumed *before*
  the node executes (fail closed); a crash in the window between consume and
  execution burns the approval, and the operator is asked again on the next
  entry. If someone reports "I approved it twice", this is why — the
  alternative (consume after execution) could execute twice on one approval,
  which is the failure the gate exists to prevent.
- **Consume-once is as strong as your lock backend.** The atomic check-consume
  runs under Drupal's `lock` service, whose backend is swappable per site. On
  the default database lock backend the guarantee holds within one database;
  an exotic or misconfigured backend weakens it accordingly.
- **The prompt is not secret-free — by design.** 2.2 redacts *config-borne
  secrets* (`${{ secrets.* }}` substitutions) from the persisted prompt.
  Edge-connected inputs and data produced by upstream nodes are still shown
  as-is: the operator should see what is actually being sent. Do not treat
  the interrupt inbox as safe for eyes that may not see the workflow's data.
- **The consent hash is recomputable by design, and therefore unsalted.**
  It must bind an approval to one exact call, so anyone who can read
  interrupt rows and knows the other arguments can brute-force a
  *low-entropy* secret against it. Secrets with real entropy are unaffected;
  interrupt-row read access is the boundary to mind.
- **Expiry ends runs.** An expired gate question on a persisted run cancels
  the run outright (see above) — an unattended gated run is terminated, never
  silently approved and never left paused forever.
- **Unassigned questions rely on an attending resolve-any holder.** The
  ownership model above fails closed when nobody attends, at the cost of the
  run.

---

## 2.0.0 to 2.1.0

2.1.0 is a **minor, non-breaking release**: no removals, no requirement changes,
no `@api` surface changes (every new class is `@internal`). It adds the
[confirmation gate](CHANGELOG.md#210---2026-08-09) — operator approval before a
side-effecting node executes — and one post-update whose entire job is to keep
your existing workflows behaving exactly as they did before the upgrade.

### Post-Update Step

Run `drush updatedb` after updating the code. One post-update runs:

- **`flowdrop_node_type_post_update_grandfather_requires_confirmation`** — the
  gate's default for an *undecided* node type is fail-closed: it derives from
  whether the executor plugin declares side effects, which on an existing site
  would have flipped every logger / messenger / entity-save / HTTP workflow from
  "runs unattended" to "pauses for an operator". The post-update stamps an
  explicit "never require" on exactly the node types whose behavior would have
  flipped (undecided **and** side-effecting), preserving pre-update reality.
  Node types where the admin already chose, and undecided types of
  side-effect-free plugins, are untouched. Since the 2.2 governance rework the
  hook is rewritten in place and stamps that decision in its current shape —
  `confirmation.policy: skip` rather than the original
  `requires_confirmation: false` — and saves only the node types it stamps.
  Same meaning either way. If you track config in code, **re-export after
  updating** (`drush cex`).

**Nothing that ran unattended before 2.1.0 pauses after it.** If you *want*
approval on an existing node type, opt in afterwards by editing the node type —
in 2.1.0 via the **Require operator confirmation** select, since 2.2 via the
confirmation governance fieldset (see [2.1.x to 2.2.0](#21x-to-220)).

### New behavior: the confirmation gate, and who it applies to

On a **fresh 2.1.0 install** (or for node types created after the update), a
node type that has not chosen derives its answer from the plugin's
`HasSideEffectsInterface` — side-effecting nodes pause for approval by default.
Approvals land in the existing interrupt inbox, are bound to the node's resolved
arguments, and are consumed once per execution; a decline routes down the node's
error edge (or back to the invoking agent as a tool error) rather than failing
the run. Full semantics in the
[developer guide](docs/development/flowdrop-node-processor.md) and RT-GATE-1..7
in the specification registry.

### For module authors: shipped node types and `requires_confirmation`

The key is nullable and **absent means "derive from the plugin"**. If your module
ships node types in `config/install`, decide per type: leave the key out to get
the fail-closed derived default on new installs, or ship an explicit
`requires_confirmation: false` for a node whose side effects are routine enough
that gating it by default would be noise. Note that on sites that installed your
module *before* upgrading to FlowDrop 2.1.0, the grandfather post-update stamps
"never require" (as of 2.2, `confirmation.policy: skip`) on your undecided
side-effecting types along with everyone else's — the derived default only ever
reaches installs that were born on ≥ 2.1.0.

---

## 1.x to 2.0.0

2.0.0 removes the API surface deprecated across the 1.x line. None of these *removals* affect stored workflows, pipelines, or config — they are PHP API and routing changes that affect custom code (orchestrator subclasses, modules calling the removed services, exhaustive `match()` over `@api` enums) and one bookmarked URL. Separately, one **stored format change** slims workflow node metadata to its source of truth (see [Stored format change](#stored-format-change-workflow-node-metadata-slimmed-to-its-source-of-truth)); it migrates via a database update and needs no manual action for UI authors. If you only author workflows through the UI and never wrote PHP against FlowDrop's services, the things that affect you are the [`timeout` behavior change](#behavior-change-the-stategraph-loop-now-enforces-timeout), the [node-failure behavior change](#behavior-change-a-failed-node-now-fails-the-run-and-auto-retry-is-off-by-default), and the [database updates](#post-update-steps) — plus a re-export if you [track workflow config in code](#stored-format-change-workflow-node-metadata-slimmed-to-its-source-of-truth).

Each removed API was deprecated with a `@trigger_error()` shim in 1.x — run your test suite (or browse the site) on the latest 1.x with deprecation reporting on to find call sites before upgrading.

### Requirement change: Drupal 11.3

2.0.0 raises the minimum Drupal core requirement from `^11.2` to `^11.3` (`core_version_requirement` in every `*.info.yml`, and the `drupal/core` constraint in `composer.json`). The bundled `flowdrop_ui_components` build targets the module-loading behavior introduced in 11.3. Update your site to Drupal 11.3 or later before installing FlowDrop 2.0.0; `composer update` will refuse to resolve 2.0.0 on an older core.

### Removed: `SessionService::sendMessage()`

(`flowdrop_session`, deprecated 1.6.0.) Use `SessionTurnService::executeTurn()` for a full chat turn (post + execute, with the concurrent-turn guard and turn events), or `SessionService::postMessage()` to append a message to the room without executing.

```php
// Before
$sessionService->sendMessage($session, $content);

// After — post and execute a turn (TurnOptions is optional)
$sessionTurnService->executeTurn($session->id(), $content);

// After — append to the room only, no execution
$sessionService->postMessage($session, $content);
```

The private scheduling helpers and the then-unused `@queue` / deferred-scheduler constructor dependencies were dropped with it, so `SessionService`'s constructor signature is narrower. If you instantiated it directly (rather than via the container) update the call. See <https://www.drupal.org/node/3593549>.

### Removed: `InterruptManagerInterface::createInterrupt()` and `InterruptRequiredException::$interrupt`

(`flowdrop_interrupt`, deprecated 1.4.0.) Create interrupts by throwing `InterruptRequiredException` with an `InterruptMessageInterface`; for synchronous creation, build an `InterruptCreationData` and call `InterruptFactoryInterface::create()`.

```php
// Before
$interrupt = $interruptManager->createInterrupt($pipeline, $node, $data);
throw (new InterruptRequiredException())->setInterrupt($interrupt);

// After — the normal node-processor path
throw new InterruptRequiredException($interruptMessage);

// After — synchronous creation
$interrupt = $interruptFactory->create(new InterruptCreationData(/* … */));
```

The public `$interrupt` property is gone; read the entity via `getInterrupt()` and the message via `getInterruptMessage()` on the exception. See <https://www.drupal.org/project/flowdrop/issues/3591539>.

### Removed: `AgentExecutorInterface` and `AgentTraceInterface`

(`flowdrop_runtime`, deprecated 1.6.0.) Agent nodes now execute through the standard node-execution path like any other node. `SynchronousOrchestrator`'s optional `$agentExecutor` constructor argument and its `executeAgentNode()` dispatch path are gone.

To run agentic / tool-using logic, implement `\Drupal\flowdrop\Plugin\FlowDropNodeProcessor\ToolsAwareInterface` on your node processor. Tools wired to the node via `tool_availability` edges are injected with `setTools()`, and you return your result from `process()` like any other processor — there is no separate executor, `DependencyGraph`, or `WorkflowDTO` in plugin code.

```php
// After — a tool-using processor
class MyAgentProcessor extends AbstractFlowDropNodeProcessor implements ToolsAwareInterface {
  use ToolsAwareTrait; // provides setTools() + access to the injected tools

  public function process(ParameterBagInterface $params): array {
    // The wired tools are available via the trait; invoke them through the
    // injected invoker and return your result array.
  }
}
```

No shipped code wired an `AgentExecutorInterface`, so existing workflows are unaffected at runtime. See <https://www.drupal.org/node/3593582>.

### Removed: legacy `PipelineStorageInterface` orchestrator constructor argument

(`flowdrop_runtime`, deprecated 1.4.0.) The first constructor argument of `AbstractOrchestratorBase` — and its `SynchronousOrchestrator`, `AsynchronousOrchestrator`, `SynchronousPipelineOrchestrator`, and `flowdrop_stategraph` `StateGraphOrchestrator` subclasses — no longer accepts a `PipelineStorageInterface`. Pass a `PipelineStorageRegistryInterface`. The internal `LegacyPipelineStorageRegistryAdapter` shim is deleted.

```php
// Before — direct instantiation in a test or custom service
$orchestrator = new SynchronousPipelineOrchestrator($pipelineStorage, $jobStorage, /* … */);

// After
$orchestrator = new SynchronousPipelineOrchestrator($pipelineStorageRegistry, $jobStorage, /* … */);
```

All shipped service definitions already inject `@flowdrop_runtime.pipeline_storage_registry`, so container-built orchestrators need no change. This only affects code that constructs an orchestrator directly (most commonly unit tests) or a custom orchestrator subclass that re-declared the union type — narrow it to `PipelineStorageRegistryInterface`. See <https://www.drupal.org/project/flowdrop/issues/1>.

### Removed: StateGraph ApprovalGate subsystem

(`flowdrop_stategraph`, deprecated 1.6.0.) The `approval_gate` node plugin and the entire ApprovalGate surface — `ApprovalGateInterface`, `ApprovalStatus`, `ApprovalGateHandler`, the `flowdrop_stategraph.approval_gate_handler` service, `ApprovalRequiredException`, and the three `ApprovalGate*Event` classes — are removed.

Use the `flowdrop_interrupt` HITL system instead: the `confirmation` node (simple approve/reject) or `form_input` node (approval with notes), backed by interrupt entities with a REST resolution endpoint. Replace `approval_gate` nodes in existing workflows with one of these before upgrading. `StateGraphOrchestrator` still catches `InterruptExceptionInterface`, so the modern interrupt path is unaffected; it no longer advertises the `approval_gates` capability. See <https://www.drupal.org/node/3593796>.

### Removed: legacy `/playground` route

(`flowdrop_playground`.) The back-compat 302 redirect at `/admin/flowdrop/workflows/{workflow}/playground` is gone now that the playground uses per-session URLs. External bookmarks to `/playground` will 404; users land on the workflow's sessions list at `/admin/flowdrop/workflows/{workflow}/session`. Repoint any hardcoded links. `playgroundPage` / `playgroundTitle` / `resolveLegacySession` are dropped from `PlaygroundController`.

### Removed: four unused SDC components in `flowdrop_ui_components`

The `button`, `content-card`, `flowdrop-logo`, and `search-toolbar` single-directory components (and the `content-card` CSS library) are removed — nothing in FlowDrop rendered them. If your theme or module included one of them via `{{ include('flowdrop_ui_components:...') }}`, copy the component into your own theme/module. The FlowDrop logo SVG asset (`assets/flowdrop-logo.svg`) is unaffected.

### Removed: the `flowdrop_iterator` extension seam in `flowdrop_runtime`

The runtime's special-type iterator pathway — `IteratorExecutorInterface`, the optional `flowdrop_runtime.iterator_executor` injection, `ExecutionNode::SPECIAL_TYPE_ITERATOR` / `isIterator()`, `ExecutionGraph::getIteratorNodes()`, and `NodeExecutionResult::isIteratorResult()` — is removed. It existed for a planned `flowdrop_iterator` module that was never built; no implementation of the interface ever existed, so the only reachable behavior was an "Iterator node requires the flowdrop_iterator module" exception. Loops are handled by the `foreach` node (see below).

### Removed: `iterator_start`, `iterator_next`, `iterator_collect`, and `loop_control` node processors

(`flowdrop_stategraph`.) The legacy iterator triad and `loop_control` processors are removed. No node types were ever shipped for them, so only site-created node types referencing those plugin IDs are affected. Use the `foreach` node instead — it covers the whole pattern in one node: initialize from an `items` array, wire the loop body back into its `loop_back` port, and read `collected_results` on completion.

### Removed: `IteratorHelperInterface` and `ArrayIteratorHelper`

(`flowdrop_stategraph`.) The `flowdrop_stategraph.array_iterator_helper` service had no consumers — the `foreach` node manages its own iteration through `IteratorState` and graph state. If you injected the service or type-hinted `IteratorHelperInterface`, use the `foreach` node's loop mechanics (or `IteratorState` directly) instead. `IteratorExhaustedException` (thrown only by the removed helper) is gone with it.

### Removed: `InterruptPersistenceInterface` and `DrupalInterruptPersistence`

(`flowdrop_interrupt`.) The `flowdrop_interrupt.persistence` service was never injected anywhere — interrupt state is persisted by `InterruptManagerInterface` (backed by interrupt entities), which is the supported path. If you type-hinted `InterruptPersistenceInterface` or called the service directly, use `InterruptManagerInterface` instead.

### `@api` additions that affect third-party code

These are additive, not removals, but break code that exhaustively handles the `@api` types:

- **`InterruptType` enum gains a `Timer` case.** An exhaustive `match()` over `InterruptType` without a `default` arm will now throw `UnhandledMatchError` — add a `Timer` arm (or a `default`).
- **`FlowDropInterruptInterface` gains `getScheduledAt()` / `setScheduledAt()`.** As with core entity interfaces, only the shipped entity is expected to implement it; a third-party class that implements the interface directly must add the two methods.

#### Newly stabilized `@api` surface

2.0.0 marks the following as `@api`, so you may now build against them with a BC guarantee (see the [BC policy](reference/api/bc-policy.md)). These are purely additive — nothing to change on upgrade:

- `WorkflowLauncherInterface` (launch a run from any context)
- `SessionTurnServiceInterface` (the chat-turn verb)
- `WorkflowDefinitionInterface` (read contract for a saved workflow)
- `WorkflowValidatorInterface` (shared structural validation)
- `ToolPassthroughInterface`, `BranchingNodeProcessorInterface`, `HasSideEffectsInterface` (node-processor capability markers)
- `EdgePortClassifier` (edge classification utility)
- `ResolvedInterruptInterface` (resolved-interrupt DTO contract)

### Behavior change: the StateGraph loop now enforces `timeout`

(`flowdrop_stategraph`.) The orchestration settings form has always defaulted `timeout` to 300 seconds, but the StateGraph loop never enforced it until now. **Workflows that previously ran longer than five minutes will now pause at the budget** (a resumable pause via the system Pause signal, not a failure). If you have long-running StateGraph workflows, raise `timeout` in the workflow's orchestrator settings or set it to `0` (no limit) rather than relying on repeated resumes.

### Behavior change: a failed node now fails the run, and auto-retry is off by default

(`flowdrop_runtime`, `flowdrop_pipeline`.) 2.0.0 introduces opt-in [node failure handling](CHANGELOG.md) (retry, an `error` output port, and error routing). Enabling that meant correcting two behaviors that were quietly wrong before. **No stored data changes and there is no database update** — what changes is how your existing workflows *execute*.

**1. A failed node now fails the run.** Before 2.0.0, when a node processor threw a `\RuntimeException` the runtime swallowed it into an error-status result and the orchestrator marked the job `COMPLETED` anyway. The run continued as though the node had succeeded — downstream nodes received whatever empty or partial output the failed node left behind, and the failure was invisible. As of 2.0.0 a node that fails *fails its job*:

- If the node has an outgoing **error edge** (an edge drawn from its `error` output port), the failure is routed down that edge to your handler and the run continues — see the node-failure-handling entry in the [changelog](CHANGELOG.md).
- If it has **no error edge**, the job fails and the run fails — the same way any uncaught node failure has always ended a run.

**2. Retry is opt-in.** Per-node retry budget now defaults to **0** (previously an implicit **3**). It is authored per node via the **"Max retries"** field in the editor — an injected reserved `maxRetries` config property present on every executable node — and engages only for failures a processor explicitly marks retryable (by throwing `RetryableNodeProcessingException` or an exception implementing `RetryableExceptionInterface`). The budget is read into the job's `max_retries` field at generation (snake_case `max_retries` in raw config is tolerated as a fallback). The job-entity `preSave` logic that silently rewrote a stored `0` into `3` has been removed.

**What this means for an upgraded site.** A node that used to flake intermittently — and was silently retried up to three times, then silently "completed" even when it never succeeded — will now **fail the run on its first error**. If you were (knowingly or not) relying on that masking:

- To restore retries on a node, set its **Max retries** field in the editor (the injected `maxRetries` config property), and make sure the node processor throws a retryable exception for transient errors (retry only re-runs nodes whose processor opts in; a node must be idempotent, because retry re-runs it from the top). Retries are **immediate — there is no delay or backoff between attempts**, so they only help failures that clear on a same-instant re-run; for failures that need a wait first (network timeouts, upstream 5xx, rate limiting), wire the node's **error** port to a Timer/Delay node instead of relying on `max_retries`.
- To handle a failure gracefully instead of failing the run, wire the node's **error** output port to a handler (logging, a fallback path, cleanup).
- To get the old "ignore the failure and keep going" behavior, you must now make it explicit — there is no implicit swallow.

This affects the synchronous, synchronous-pipeline, and StateGraph orchestrators, and the queue-backed asynchronous orchestrator (which executes through the synchronous pipeline orchestrator and so inherits the same behavior).

### Behavior change: port exposure is semantic and enforced by the engine

(`flowdrop_workflow`, `flowdrop_runtime`.) In 2.0.0 a node port is either **exposed** or **not exposed**, and exposure is now meaningful to the engine — not just an editor cosmetic. A not-exposed port is hidden on the canvas, **not wireable, and not runtime-overridable**. Exposure is stored per instance in the injected reserved `ports` config key (see [reserved-names](docs/development/reserved-names.md)); a port the author never touched keeps its metadata default (`exposedByDefault`, which is `true` for ordinary ports). **No stored data changes and there is no database update** — what changes is what the engine accepts and how it resolves values. Three enforcement points, all reading through `\Drupal\flowdrop\Utility\PortExposure`:

- **Save/import/launch validation (`WorkflowValidator`, rule R7).** An edge into a not-exposed input port — or out of a not-exposed output port — is now a blocking validation error (`R7_EDGE_TARGET_NOT_EXPOSED` / `R7_EDGE_SOURCE_NOT_EXPOSED`). The editor already withholds the handle for a not-exposed port, so UI-authored workflows are unaffected; this catches hand-edited or stale imported JSON. The full validator (all rules) also runs at **programmatic/API launch** (`WorkflowLauncher::launch()` — the public launch service, behind `POST /api/flowdrop/workflow/{id}/run`), so a definition that reached storage without save-validation — built through the entity API, or applied via config import — fails fast instead of running to a silently wrong result. An invalid definition throws `WorkflowLaunchValidationException`, which the HTTP endpoint maps to `422` with the same `{code, message, locator}` detail as the save path. (This gate is on the launcher only; the in-editor run/resume surfaces and sub-workflow/tool invocation go through other entry points and rely on the runtime's defensive exposure handling rather than a hard pre-flight.) The reserved `error` output ships **not-exposed**, so wiring an error edge requires exposing that port first (do this in the editor's port panel, or set `config.ports.outputs[].exposed = true`).
- **Parameter resolution (`ParameterResolver`).** A not-exposed connectable param no longer accepts a runtime/LLM value — the author's configured value wins. (Exposed params behave exactly as before.)
- **Tool projection (`ToolParameterScope`).** For a node exposed as an LLM tool, a not-exposed connectable input is treated as pinned: omitted from the model-facing schema and stripped from model args. The pin signal is **exposure**, not value presence — so a param can be pinned while empty, or exposed while carrying a default the model may override. (This path is new in 2.0.0; there is no 1.x behavior to migrate.)

**Action required only if** you author or import workflow JSON outside the editor and have edges touching ports you intend to leave hidden, or you wire the `error` port: expose those ports in the `ports` config (or via the editor) so the edges validate.

### Stored format change: workflow node metadata slimmed to its source of truth

(`flowdrop_workflow`, `flowdrop_node_type`.) A saved workflow node used to carry a `data.metadata` block that duplicated its node type: `executor_plugin`, `name`, `inputs`/`outputs` ports, config defaults, the visual `type`, plus a node-level React Flow `type`. That block was an editor-produced **cache** — authoritative behavior always lives on the node type entity + the processor plugin's parameter schema. 2.0.0 makes that the single source of truth: a node now persists only its node-type anchor (`data.metadata.node_type_id`) plus genuine per-instance input (`data.config`, `data.label`, `position`, and the third-party `data.extensions` bag). The derived fields are stripped on save, re-injected on read for the editor, and re-resolved at execution. The `flowdrop_workflow.node_metadata` config schema is tightened to `{ node_type_id }` to match.

Two further identity cleanups land in the same pass:

- **The node-type anchor was renamed `data.metadata.id` → `data.metadata.node_type_id`.** The old `id` key read ambiguously next to the top-level node `id` (the *instance* id) and is the same concept the execution engine already calls `node_type_id`. Runtime code reads `node_type_id` exclusively — there is **no** fallback to the legacy `id`. The single rename seam is `FlowDropWorkflow::preSave()`, which renames the key on every non-config-sync save; the database update below brings every stored workflow forward. A workflow that re-enters active config *after* the update ran still carrying the legacy `id` (a `drush cim` of old YAML) fails loudly when a reader touches it (an assertion in dev/CI; a misresolved node otherwise) rather than silently misrouting — re-save it, or run the recovery step below.
- **The redundant `data.nodeId` field was removed.** It always duplicated the top-level node `id`; the editor now derives node handle ids from the node's own `id` directly.

In the same pass, transient editor canvas state (`selected`, `dragging`, `deletable`) is dropped on save — it only reflects the editor's pointer state at the instant of save, and the editor re-supplies it on load. The `measured` layout cache (node width/height) is deliberately kept, since it speeds up edge routing, fit-view and auto-layout on the next load.

This is transparent if you author workflows through the UI — there is no manual step for UI authors. The `flowdrop_workflow_post_update_slim_node_identity` database update resaves every stored workflow into the new shape on `drush updb`; workflows not covered by it (e.g. a fresh import) slim on their next save.

**Action required only if:**

- **You read derived node metadata from a stored or exported workflow in custom PHP** — e.g. `$node['data']['metadata']['executor_plugin']`, `['inputs']`, `['outputs']`, or `['name']`. Those keys are no longer persisted. Resolve them from the node type instead: load the `flowdrop_node_type` config entity by `$node['data']['metadata']['node_type_id']` and call `getExecutorPlugin()`, or use the `flowdrop_node_type.metadata_resolver` service (`resolveExecutorPlugin($nodeTypeId)` for the plugin id, `buildForNodeTypeId($nodeTypeId)` for full metadata, or `enrichNodes($nodes)` to re-inject the cache for read-time display). FlowDrop's own readers were migrated; this only affects code you wrote against the stored shape.
- **You track workflow config in code (`drush cex`)** — a YAML exported from 1.x (or hand-authored) still carries the fat metadata, which now produces "missing schema" warnings under the tightened schema on `drush cim`. Re-save each workflow (UI save, or re-export) to slim it; the strip runs on every non-config-sync save. Config sync itself is exempt from the strip (imported config is preserved verbatim), so legacy YAML keeps working until re-saved — it just won't validate cleanly until then. **Recovery:** if config sync re-imports 1.x YAML *after* `drush updb` has run, visit `/admin/flowdrop/workflows/migrate-node-identity` (an `@internal`, admin-only confirm form) to re-save every workflow back into the slim shape in one pass.
- **You consume the `@api` `NodeMetadata` DTO directly** — `NodeMetadata::toArray()` now keys the anchor as `node_type_id` (was `id`); `NodeMetadata::fromArray()` reads `node_type_id` (a legacy `id`-only array asserts). The object property `NodeMetadata::$id` is unchanged. This is independent of the stored shape above: it affects code that calls the DTO directly.

Exported **bundles** are unaffected: a bundle is a portable transport artifact, so export re-inflates the full metadata into the envelope (it must be self-describing for a site that lacks the node types), and the import re-slims it on save.

### For module authors: regenerate shipped node-type and workflow config dependencies

(`flowdrop_node_type`, `flowdrop_workflow`. **Affects any module — contrib or custom — that ships `flowdrop_node_type.*` or `flowdrop_workflow.*` config in `config/install`.**)

A config entity's `dependencies` block is a **snapshot** recomputed only on a non-sync save; config sync (module install) imports it verbatim and never recalculates. Many node-type install files written before per-node-type provider tracking carry an empty `dependencies: {  }` block, which now ships a broken dependency graph. In 2.0.0 this matters because:

- **A workflow now declares a `config` dependency on each node type it references** (`FlowDropWorkflow::calculateDependencies()`), and relies on that node type to carry the `module` dependency on its executor plugin's provider. An empty node-type dependency block breaks the chain — uninstalling the provider module no longer cascades to the workflow, and the node type can be left orphaned.
- **A node type must ship in a module that depends (directly or transitively) on the module providing its executor plugin.** FlowDrop's own `foreach` node type was mis-homed for exactly this reason (its `flowdrop_stategraph:foreach` plugin lives in a module `flowdrop_node_processor` does not depend on) and has been moved to `flowdrop_stategraph`.

**Action required if you ship node types or workflows in `config/install`:**

1. **Regenerate every dependency block** from a fresh recalculation, rather than hand-editing. The reliable way is to install the config on a working site, then re-save and re-export each entity so `calculateDependencies()` runs:

   ```php
   // drush php:script — recompute deps from each install file's own data
   // and write only the dependencies block back, leaving the rest untouched.
   $etm = \Drupal::entityTypeManager();
   foreach (['flowdrop_node_type', 'flowdrop_workflow'] as $etid) {
     foreach ($etm->getStorage($etid)->loadMultiple() as $entity) {
       $entity->calculateDependencies();
       // ...write $entity->getDependencies() into your config/install YAML...
     }
   }
   ```

2. **Verify each declared dependency is satisfiable** within the shipping module's dependency closure: every `module` dep, and the provider of every `config` dep, must be reachable from the module's `.info.yml` dependencies. A node type whose plugin lives in module *X* requires its shipping module to depend on *X*; a workflow referencing node types from module *Y* requires a dependency on *Y*.

3. **Never hand-edit a `dependencies` block** afterward — it will drift from what a save produces. FlowDrop guards its own config with `ConfigDependencyIntegrityTest`; consider an equivalent test in your module.

There is no automatic migration for config shipped by other modules — FlowDrop only regenerates its own. The runtime tolerates a stale block (deps are re-resolved at execution), so this is about a correct **install/uninstall dependency graph**, not runtime behavior.

### Post-Update Steps

```bash
drush updatedb   # database updates listed below
drush cr
```

Database updates in this release:

- **`flowdrop_session_update_10003`** — drops the orphaned legacy `flowdrop_playground_session` / `flowdrop_playground_message` tables. Guarded, so a no-op on sites that never had them.
- **`flowdrop_interrupt` update 10004** — adds the `scheduled_at` base field to the interrupt entity, backing the new Delay / Schedule timer nodes.
- **`flowdrop_workflow_post_update_slim_node_identity`** — resaves every stored workflow so its nodes adopt the slim node-identity format (`data.metadata.node_type_id`, no `data.nodeId`). Batched, idempotent.

After updating, replace any `approval_gate` nodes (see above) and re-export workflow config if you track it in code.

---

## 1.0.0-beta1 to 1.0.0-beta2

### WorkflowExecutionServiceInterface::execute() Mode Parameter (Breaking)

The `$mode` parameter type has changed from `string` to `WorkflowExecutionMode` enum. Code passing string literals or constants will cause a fatal type error.

```php
use Drupal\flowdrop_workflow_executor\Enum\WorkflowExecutionMode;

// Before (broken in beta2)
$service->execute($workflow, $inputData, 'job');
$service->execute($workflow, $inputData, 'job_async');
$service->execute($workflow, $inputData, 'job_fire_forget');

// After
$service->execute($workflow, $inputData, WorkflowExecutionMode::Job);
$service->execute($workflow, $inputData, WorkflowExecutionMode::JobAsync);
$service->execute($workflow, $inputData, WorkflowExecutionMode::JobFireForget);
```

The enum is in `Drupal\flowdrop_workflow_executor\Enum\WorkflowExecutionMode` and carries the same string values (`'job'`, `'job_async'`, `'job_fire_forget'`) as the former constants, so serialized values and config are unaffected — only PHP call sites need updating.

### FlowDropEventTypeInterface::getCategory() Return Type (Breaking)

`FlowDropEventTypeInterface::getCategory()` now declares a typed return of `EventCategory` enum instead of `string`. Any code that type-checks the return value as `string`, passes it where a `string` is expected, or compares it with `===` against a string literal will break.

```php
use Drupal\flowdrop_trigger\Enum\EventCategory;

// Before (broken in beta2)
$category = $eventType->getCategory(); // returned e.g. 'entity'
if ($category === 'entity') { ... }

// After
$category = $eventType->getCategory(); // returns EventCategory enum case
if ($category === EventCategory::Entity) { ... }

// Available cases:
// EventCategory::Entity  ('entity')
// EventCategory::User    ('user')
// EventCategory::Form    ('form')
// EventCategory::Cron    ('cron')
```

If your custom event type plugin previously returned a string from `getCategory()`, update it to return the appropriate `EventCategory` case.

### Post-Update Steps

```bash
drush cr
```

No database updates are required for this release.

---

## 1.0.0-alpha5 to 1.0.0-beta1

No breaking changes. This release focuses on stabilization, documentation, and annotation policy fixes.

### Post-Update Steps

```bash
drush cr
```

No database updates are required for this release.

---

## 1.0.0-alpha4 to 1.0.0-alpha5

### Typed Event System (Breaking)

All FlowDrop event dispatching has migrated from Symfony's `GenericEvent` to 26 purpose-built event classes with `readonly` properties. If you have custom event subscribers listening to FlowDrop events, you must update them.

**Type hint changes:**

```php
// Before
use Symfony\Component\EventDispatcher\GenericEvent;

public function onNodeCompleted(GenericEvent $event): void {
    $nodeId = $event->getArgument('node_id');
    $result = $event->getArgument('result');
}

// After
use Drupal\flowdrop_runtime\Event\NodeCompletedEvent;

public function onNodeCompleted(NodeCompletedEvent $event): void {
    $nodeId = $event->nodeId;
    $result = $event->result;
}
```

**Event name strings are unchanged** — if you subscribe using string event names (e.g., `flowdrop_runtime.node.completed`), those still work. Each event class also provides a `NAME` constant (e.g., `NodeCompletedEvent::NAME`).

**Complete list of new event classes:**

| Module | Event Class | Event Name |
|---|---|---|
| `flowdrop_interrupt` | `InterruptCancelledEvent` | `flowdrop_interrupt.cancelled` |
| `flowdrop_interrupt` | `InterruptCreatedEvent` | `flowdrop_interrupt.created` |
| `flowdrop_interrupt` | `InterruptExpiredEvent` | `flowdrop_interrupt.expired` |
| `flowdrop_interrupt` | `InterruptResolvedEvent` | `flowdrop_interrupt.resolved` |
| `flowdrop_pipeline` | `JobCreatedEvent` | `flowdrop.job.created` |
| `flowdrop_pipeline` | `PipelineJobsGeneratedEvent` | `flowdrop.pipeline.jobs_generated` |
| `flowdrop_runtime` | `MonitoringStartedEvent` | `flowdrop_runtime.monitoring.started` |
| `flowdrop_runtime` | `NodeCompletedEvent` | `flowdrop_runtime.node.completed` |
| `flowdrop_runtime` | `NodePostExecuteEvent` | `flowdrop.node.post_execute` |
| `flowdrop_runtime` | `NodePreExecuteEvent` | `flowdrop.node.pre_execute` |
| `flowdrop_runtime` | `NodeSkippedEvent` | `flowdrop.node.skipped` |
| `flowdrop_runtime` | `PipelineCreatedEvent` | `flowdrop.pipeline.created` |
| `flowdrop_runtime` | `RealTimeBroadcastEvent` | `flowdrop_runtime.real_time_event` |
| `flowdrop_runtime` | `WorkflowCompletedEvent` | `flowdrop.workflow.completed` |
| `flowdrop_runtime` | `WorkflowInterruptedEvent` | `flowdrop.workflow.interrupted` |
| `flowdrop_trigger` | `TriggerPostExecuteEvent` | `flowdrop_trigger.post_execute` |
| `flowdrop_trigger` | `TriggerPreExecuteEvent` | `flowdrop_trigger.pre_execute` |

### Internal Services Made Private (Breaking)

32 services across 6 modules have been marked `public: false`. If your custom code accesses any of these via `\Drupal::service()` or `$container->get()`, switch to dependency injection.

**Affected services:**

- `flowdrop_interrupt`: `logger.channel.flowdrop_interrupt`, `flowdrop_interrupt.persistence`, `flowdrop_interrupt.interrupt_resolved_subscriber`, `flowdrop_interrupt.session_interrupt_resolved_subscriber`
- `flowdrop_orchestration`: `flowdrop_orchestration.helper`
- `flowdrop_runtime`: `flowdrop_runtime.execution_logger`, `flowdrop_runtime.event_broadcaster`, `flowdrop_runtime.workflow_compiler`, `flowdrop_runtime.storage.drupal_pipeline`, `flowdrop_runtime.storage.drupal_job`, `flowdrop_runtime.storage.inmemory_pipeline`, `flowdrop_runtime.storage.inmemory_job`, `flowdrop_runtime.parameter_resolver`, `flowdrop_runtime.data_flow_manager`, `flowdrop_runtime.json_path`, `flowdrop_runtime.workflow_state_manager`, `flowdrop_runtime.entity_snapshot_storage`, `flowdrop_runtime.error_handler`, `flowdrop_runtime.queue.pipeline_execution`, `flowdrop_runtime.queue.job_execution`
- `flowdrop_session`: `flowdrop_session.execution_service`, `flowdrop_session.deferred_message_processor`, `logger.channel.flowdrop_session`
- `flowdrop_stategraph`: `flowdrop_stategraph.state_manager`, `flowdrop_stategraph.checkpointer_factory`, `flowdrop_stategraph.memory_checkpointer`, `flowdrop_stategraph.entity_checkpointer`, `flowdrop_stategraph.conditional_edge_evaluator`, `flowdrop_stategraph.array_iterator_helper`, `flowdrop_stategraph.orchestrator`

**Migration example:**

```php
// Before (will fail)
$jsonPath = \Drupal::service('flowdrop_runtime.json_path');

// After (use dependency injection)
public function __construct(
    private readonly JsonPathServiceInterface $jsonPath,
) {}
```

### Constructor Signature Changes (Breaking)

Three class constructors were changed. If you subclass any of these, update the `parent::__construct()` call:

| Class | Removed Parameter |
|---|---|
| `StateGraphOrchestrator` | `$configFactory` |
| `FlowDropEndpointConfigService` | Entire constructor removed |

### Exception Hierarchy

All module-level exception classes now extend `FlowDropException` (which itself extends `\RuntimeException`). Existing `catch (\RuntimeException $e)` blocks will continue to work. You can now also catch all FlowDrop errors with `catch (FlowDropException $e)`.

`WorkflowValidationException` has been removed (was unused dead code).

### New Typed Constants

Use the new `@api` constant classes instead of hardcoded strings when building workflow edge data:

```php
use Drupal\flowdrop\Constants\PortDirection;
use Drupal\flowdrop\Constants\EdgeKeys;

$edge[EdgeKeys::SOURCE_HANDLE] = PortDirection::OUTPUT;
```

### Post-Update Steps

```bash
drush cr
```

No database updates are required for this release.

---

## 1.0.0-alpha3 to 1.0.0-alpha4

### API Response Standardization

All API endpoints now return a consistent response envelope:

```json
// Success
{ "success": true, "data": { ... } }

// Error
{ "success": false, "error": "Error message" }

// Paginated
{ "success": true, "data": [...], "pagination": { "total": 100, "limit": 50, "offset": 0, "has_more": true } }
```

**Breaking changes:**
- The `message` field has been removed from all API responses. Use `data` for payload and `error` for errors.
- The `code` field has been removed from error responses. Use HTTP status codes instead.
- The `count` field has been removed from list responses. Use `data.length` client-side or the `pagination` object.
- **WorkflowsController**: Pagination moved from HTTP headers (`X-Total-Count`, `X-Page-Size`, `X-Page-Offset`) to the response body `pagination` object.
- **WorkflowsController**: Hardcoded CORS headers (`Access-Control-Allow-*`) removed. Configure CORS at the server/Drupal level instead.
- **PlaygroundApiController**: The `hasMore` pagination field replaced by the standard `pagination` object.
- **SnapshotApiController**: Pagination format standardized to match the new `pagination` object.

All controllers now use `ApiResponseTrait` from `Drupal\flowdrop\Controller\Api`.

### Entity Changes

- **`FlowDropInterruptInterface`** now extends `EntityChangedInterface` in addition to `ContentEntityInterface` and `EntityOwnerInterface`. Code that type-checks against `FlowDropInterruptInterface` is unaffected. Code that relied on the interface *not* extending `EntityChangedInterface` may need updating.
- **`FlowDropInterrupt`** entity definition converted from `@ContentEntityType` annotation to `#[ContentEntityType]` PHP attribute. No behavioral change.
- **`StateCheckpoint`** class renamed to **`FlowDropStateCheckpoint`**. The entity type ID (`state_checkpoint`) and database table are unchanged. Update `use` statements:
  - `Drupal\flowdrop_stategraph\Entity\StateCheckpoint` → `Drupal\flowdrop_stategraph\Entity\FlowDropStateCheckpoint`
  - `Drupal\flowdrop_stategraph\Entity\StateCheckpointInterface` → `Drupal\flowdrop_stategraph\Entity\FlowDropStateCheckpointInterface`
  - `Drupal\flowdrop_stategraph\Access\StateCheckpointAccessControlHandler` → `Drupal\flowdrop_stategraph\Access\FlowDropStateCheckpointAccessControlHandler`

### Frontend Breaking Changes

**Custom event names** — Update all event listeners:

| Old | New |
|-----|-----|
| `schemaform:change` | `flowdrop:schemaform:change` |
| `schemaform:save` | `flowdrop:schemaform:save` |
| `schemaform:cancel` | `flowdrop:schemaform:cancel` |
| `schemaform:init` | `flowdrop:schemaform:init` |
| `fd-plugin-selected` | `flowdrop:plugin-selector:selected` |

**Drupal behavior names** — Update any code that references behaviors directly:

| Old | New |
|-----|-----|
| `Drupal.behaviors.fdPluginSelector` | `Drupal.behaviors.flowdropPluginSelector` |
| `Drupal.behaviors.fdDepNav` | `Drupal.behaviors.flowdropDependencyNavigator` |

**Data attributes** — Update any CSS or JS that targets these attributes:

| Old | New |
|-----|-----|
| `data-fd-plugin-selector` | `data-flowdrop-plugin-selector` |
| `data-fd-initialized` | `data-flowdrop-initialized` |
| `data-fd-target-input` | `data-flowdrop-target-input` |
| `data-fd-plugin-radio` | `data-flowdrop-plugin-radio` |
| `data-fd-dep-nav` | `data-flowdrop-dependency-navigator` |
| `data-fd-collapse-toggle` | `data-flowdrop-collapse-toggle` |
| `data-fd-copy-json` | `data-flowdrop-copy-json` |
| `data-fd-json` | `data-flowdrop-json` |
| `data-schema-form-initialized` | `data-flowdrop-initialized` |

### Schema Form JS API

The non-functional `mountSchemaForm.update()` method has been removed. If your code called `.update()` on a mounted schema form instance, remove those calls. To re-render with new data, destroy the instance and re-mount.

### Orchestrator ID Detection

Hardcoded orchestrator ID checks (e.g., `if ($executorId === 'synchronous_pipeline')`) have been replaced with capability-based detection via `OrchestratorHelper` methods. If your custom code checks orchestrator IDs directly, migrate to using `OrchestratorHelper::supportsCapability()` or similar helper methods.

### Post-Update Steps

```bash
drush cr
```

No database updates are required for this release.

---

## 1.0.0-alpha2 to 1.0.0-alpha3

### Namespace Changes

Several interfaces and DTOs were relocated to resolve circular dependencies and improve module organization. Update `use` statements:

| Old namespace | New namespace |
|---|---|
| `Drupal\flowdrop_runtime\Service\JsonPath\JsonPathServiceInterface` | `Drupal\flowdrop\Service\JsonPath\JsonPathServiceInterface` |
| `Drupal\flowdrop_orchestration\PipelineExecutorInterface` | `Drupal\flowdrop_runtime\Service\Orchestrator\PipelineExecutorInterface` |
| `Drupal\flowdrop_runtime\DTO\Snapshot\WorkflowSnapshot` | `Drupal\flowdrop_orchestration\DTO\Snapshot\WorkflowSnapshot` |
| `Drupal\flowdrop_runtime\DTO\Snapshot\NodeSnapshot` | `Drupal\flowdrop_orchestration\DTO\Snapshot\NodeSnapshot` |
| `Drupal\flowdrop_interrupt\Exception\InterruptExceptionInterface` | `Drupal\flowdrop_orchestration\Exception\InterruptExceptionInterface` |
| `Drupal\flowdrop_stategraph\DTO\Message` | `Drupal\flowdrop_orchestration\DTO\Snapshot\Message` |
| `Drupal\flowdrop_stategraph\DTO\IteratorState` | `Drupal\flowdrop_orchestration\DTO\Snapshot\IteratorState` |
| `Drupal\flowdrop_runtime\Service\Interrupt\DrupalInterruptPersistence` | `Drupal\flowdrop_interrupt\Service\DrupalInterruptPersistence` |

### Service ID Changes

| Old service ID | New service ID |
|---|---|
| `flowdrop_runtime.interrupt_persistence` | `flowdrop_interrupt.persistence` |

### API Changes

- **`FlowDropWorkflowSnapshot::createFromWorkflowSnapshot()`** now requires a second `EntityStorageInterface $storage` parameter. If you call this method directly, update the call site to pass the storage handler.

### Deprecations

- **`FlowDropPipeline::getReadyJobs()`** is deprecated. Use `JobGenerationService::getReadyJobs()` instead. Will be removed in 1.0.0.

### Internal Refactoring (non-breaking for most users)

These changes are non-breaking for users consuming public APIs, but may affect code that depends on internal implementation details:

- **Procedural hooks converted to PHP 8 attribute-based hook classes** across 7 modules (`flowdrop_workflow`, `flowdrop_job`, `flowdrop_pipeline`, `flowdrop_runtime`, `flowdrop_session`, `flowdrop_interrupt`, `flowdrop_playground`). If you have custom code that patches or extends these `.module` hook functions, update to use the new hook class approach.
- **Magic strings replaced with constant classes**: `PipelineStatus`, `JobStatus`, and `Permissions` constants. If you were using the raw string values directly, consider switching to the constants for forward compatibility.
- **`TriggerManager` split** into `EventFilterService`, `OrchestrationRequestBuilder`, and `TriggerExecutor`. The public `TriggerManagerInterface` remains unchanged.
- **`SessionService` split** by extracting `SessionExecutionService`. The public `SessionServiceInterface` remains unchanged.

### Post-Update Steps

```bash
drush cr
```

No database updates are required for this release.

---

## 1.0.0-alpha1 to 1.0.0-alpha2

### Permission System Overhaul

This release replaces flat permission machine names with granular own/any variants for all content entities. **You must reassign permissions after updating.**

#### Content Entity Permission Changes

| Old permission | New permissions |
|---|---|
| `view flowdrop_job` | `view own flowdrop_job`, `view any flowdrop_job` |
| `edit flowdrop_job` | `edit own flowdrop_job`, `edit any flowdrop_job` |
| `delete flowdrop_job` | `delete own flowdrop_job`, `delete any flowdrop_job` |
| `view flowdrop_pipeline` | `view own flowdrop_pipeline`, `view any flowdrop_pipeline` |
| `edit flowdrop_pipeline` | `edit own flowdrop_pipeline`, `edit any flowdrop_pipeline` |
| `delete flowdrop_pipeline` | `delete own flowdrop_pipeline`, `delete any flowdrop_pipeline` |
| `view flowdrop_workflow_snapshot` | `view own flowdrop_workflow_snapshot`, `view any flowdrop_workflow_snapshot` |
| `edit flowdrop_workflow_snapshot` | `edit own flowdrop_workflow_snapshot`, `edit any flowdrop_workflow_snapshot` |
| `delete flowdrop_workflow_snapshot` | `delete own flowdrop_workflow_snapshot`, `delete any flowdrop_workflow_snapshot` |
| `view state_checkpoint` | `view own state_checkpoint`, `view any state_checkpoint` |
| `edit state_checkpoint` | `edit own state_checkpoint`, `edit any state_checkpoint` |
| `delete state_checkpoint` | `delete own state_checkpoint`, `delete any state_checkpoint` |
| `view flowdrop interrupts` | `view own flowdrop_interrupt`, `view any flowdrop_interrupt` |
| `resolve flowdrop interrupts` | `resolve own flowdrop_interrupt`, `resolve any flowdrop_interrupt` |
| `cancel flowdrop interrupts` | `cancel own flowdrop_interrupt`, `cancel any flowdrop_interrupt` |

#### New Config Entity View Permissions

Non-admin users can now view config entities without full admin access. Assign these as needed:

- `view flowdrop_workflow` — View workflows and their details
- `view flowdrop_node_type` — View node types and their details
- `view flowdrop_node_category` — View node categories

#### Super-Admin Bypass

All access control handlers now check `administer flowdrop` as the first bypass. Users with this permission automatically have full access to all entities across all modules.

### Post-Update Steps

```bash
drush cr
```

After clearing cache, navigate to **People > Permissions** (`/admin/people/permissions`) and reassign the new granular permissions to your roles. No database updates are required.

---

## 0.6.x to 1.0.0-alpha1

### Overview

FlowDrop 1.0 introduces significant architectural changes to prepare for a stable release. Two new modules have been extracted, several interfaces and DTOs have moved to new namespaces, and entity type IDs have been renamed for consistency.

### New Module Dependencies

Two new stable modules were extracted and must be enabled:

```bash
drush en flowdrop_session flowdrop_orchestration
drush cr
```

**`flowdrop_session`** — Extracted from `flowdrop_playground`. Provides session and message entities used by the execution engine. Required by `flowdrop_interrupt`, `flowdrop_playground`, and `flowdrop_workflow_executor`.

**`flowdrop_orchestration`** — Extracted from `flowdrop_runtime`. Provides orchestrator interfaces, DTOs, plugin manager, and helper. Required by `flowdrop_runtime`, `flowdrop_trigger`, and `flowdrop_stategraph`.

### Drupal Version Requirement

Drupal 10 is no longer supported. All modules now require `^11.2`.

### Entity Type Renames

| Old entity type ID | New entity type ID |
|---|---|
| `flowdrop_playground_session` | `flowdrop_session` |
| `flowdrop_playground_message` | `flowdrop_session_message` |

Run `drush updatedb` to migrate existing data. If you have custom code referencing these entity type IDs, update them.

### Service ID Changes

| Old service ID | New service ID |
|---|---|
| `flowdrop_playground.service` | `flowdrop_session.service` |
| `flowdrop_runtime.orchestrator_manager` | `flowdrop_orchestration.plugin_manager` |
| `flowdrop_runtime.orchestrator_helper` | `flowdrop_orchestration.helper` |
| `flowdrop_session.interrupt_resolved_subscriber` | `flowdrop_interrupt.session_interrupt_resolved_subscriber` |

### Namespace Changes

If you have custom code that imports any of the following classes, update the `use` statements:

| Old namespace | New namespace |
|---|---|
| `Drupal\flowdrop_runtime\Exception\InterruptExceptionInterface` | `Drupal\flowdrop_orchestration\Exception\InterruptExceptionInterface` |
| `Drupal\flowdrop_runtime\Service\Interrupt\InterruptPersistenceInterface` | `Drupal\flowdrop_interrupt\Service\InterruptPersistenceInterface` |
| `Drupal\flowdrop_runtime\Service\Interrupt\InterruptState` | `Drupal\flowdrop_interrupt\DTO\InterruptState` |
| `Drupal\flowdrop_runtime\Attribute\Orchestrator` | `Drupal\flowdrop_orchestration\Attribute\Orchestrator` |
| `Drupal\flowdrop_runtime\Service\Orchestrator\OrchestratorInterface` | `Drupal\flowdrop_orchestration\Service\Orchestrator\OrchestratorInterface` |
| `Drupal\flowdrop_runtime\Service\Orchestrator\OrchestratorHelperInterface` | `Drupal\flowdrop_orchestration\Service\Orchestrator\OrchestratorHelperInterface` |
| `Drupal\flowdrop_runtime\Service\Orchestrator\OrchestratorPluginManager` | `Drupal\flowdrop_orchestration\Service\Orchestrator\OrchestratorPluginManager` |
| `Drupal\flowdrop_runtime\Plugin\Orchestrator\OrchestratorPluginInterface` | `Drupal\flowdrop_orchestration\Plugin\Orchestrator\OrchestratorPluginInterface` |
| `Drupal\flowdrop_runtime\Plugin\Orchestrator\OrchestratorPluginBase` | `Drupal\flowdrop_orchestration\Plugin\Orchestrator\OrchestratorPluginBase` |
| `Drupal\flowdrop_runtime\DTO\Orchestrator\OrchestrationRequest` | `Drupal\flowdrop_orchestration\DTO\Orchestrator\OrchestrationRequest` |
| `Drupal\flowdrop_runtime\DTO\Orchestrator\OrchestrationResponse` | `Drupal\flowdrop_orchestration\DTO\Orchestrator\OrchestrationResponse` |
| `Drupal\flowdrop_playground\Entity\FlowDropPlaygroundSession*` | `Drupal\flowdrop_session\Entity\FlowDropSession*` |
| `Drupal\flowdrop_playground\Entity\FlowDropPlaygroundMessage*` | `Drupal\flowdrop_session\Entity\FlowDropSessionMessage*` |
| `Drupal\flowdrop_playground\Service\PlaygroundService` | `Drupal\flowdrop_session\Service\SessionService` |
| `Drupal\flowdrop_session\EventSubscriber\InterruptResolvedSubscriber` | `Drupal\flowdrop_interrupt\EventSubscriber\SessionInterruptResolvedSubscriber` |

### Permission Machine Name Changes

| Old permission | New permission |
|---|---|
| `view any flowdrop_playground_session` | `view any flowdrop_session` |
| `view own flowdrop_playground_session` | `view own flowdrop_session` |
| `create flowdrop_playground_session` | `create flowdrop_session` |
| `delete any flowdrop_playground_session` | `delete any flowdrop_session` |
| `delete own flowdrop_playground_session` | `delete own flowdrop_session` |

### Custom Orchestrator Plugins

If you have custom orchestrator plugins, update:

1. Change the `use` statement for the `#[Orchestrator]` attribute from `Drupal\flowdrop_runtime\Attribute\Orchestrator` to `Drupal\flowdrop_orchestration\Attribute\Orchestrator`.
2. Change base class imports from `Drupal\flowdrop_runtime\Plugin\Orchestrator\OrchestratorPluginBase` to `Drupal\flowdrop_orchestration\Plugin\Orchestrator\OrchestratorPluginBase`.
3. Update any `OrchestrationRequest`/`OrchestrationResponse` imports to the `Drupal\flowdrop_orchestration\DTO\Orchestrator\` namespace.

### API Stability Annotations

All PHP classes now carry one of two annotation levels:

- **`@api`** = Stable public API with full semver BC guarantees
- **`@internal`** = No BC promise, may change in any release (implementation details)

See [docs/reference/api/bc-policy.md](docs/reference/api/bc-policy.md) for the full policy.

---

## Pre-1.0 to 1.0.0

### Database Updates

Run the following after updating to the latest codebase:

```bash
drush updatedb -y
# Or via UI: /update.php
```

#### Required Update Hooks

| Module | Hook | Description |
|--------|------|-------------|
| `flowdrop_runtime` | `10001` | Installs `flowdrop_workflow_snapshot` entity type |
| `flowdrop_pipeline` | `10001` | Adds `snapshot_id` field to `flowdrop_pipeline` entity |

### API Changes

#### 1. ValidationResult is Immutable

**Before (BROKEN):**

```php
$result = ValidationResult::success();
$result->addError("field", "Error message"); // Method does not exist!
```

**After:**

```php
// Option 1: Use static factory methods
return ValidationResult::error("field", "Error message");

// Option 2: Collect errors and create at end
$errors = [];
if ($condition) {
    $errors[] = new ValidationError("field", "Error message");
}
return empty($errors) 
    ? ValidationResult::success() 
    : ValidationResult::failure($errors);

// Option 3: Merge multiple results
$result1 = ValidationResult::error("field1", "Error 1");
$result2 = ValidationResult::error("field2", "Error 2");
return $result1->merge($result2);
```

#### 2. Orchestrator Plugin System

**Before (0.4.2 and earlier):**

Orchestrators were discovered via tagged services in `services.yml`.

**After (0.4.3+):**

Orchestrators use PHP 8 attribute-based plugin discovery:

```php
namespace Drupal\my_module\Plugin\Orchestrator;

use Drupal\flowdrop_runtime\Attribute\Orchestrator;
use Drupal\flowdrop_runtime\Plugin\Orchestrator\OrchestratorPluginBase;

#[Orchestrator(
    id: "my_orchestrator",
    label: new TranslatableMarkup("My Orchestrator"),
    description: new TranslatableMarkup("Description here"),
)]
class MyOrchestratorPlugin extends OrchestratorPluginBase {
    public function execute(OrchestrationRequest $request): OrchestrationResponse {
        // Implementation
    }
}
```

#### 3. NodeProcessorInterface::execute() Removed

**Before (0.3.x):**

```php
public function execute(array $params): array;
```

**After (0.4.0+):**

```php
public function process(ParameterBagInterface $params): array;
```

#### 4. WorkflowSnapshot Integration

The snapshot system is now integrated into all orchestrators. If you have custom orchestrators, ensure they:

1. Generate snapshots after execution
2. Save snapshots via `WorkflowStateManager`
3. Include snapshots in response metadata

```php
// In your orchestrator's execute method:
$snapshot = $this->workflowStateManager->generateSnapshot(
    $workflow,
    $executionId,
    $nodeStates,
    $initialInput
);
$snapshot = $this->workflowStateManager->save($snapshot);

return new OrchestrationResponse(
    success: true,
    data: $result,
    metadata: ["snapshot" => $snapshot]
);
```

#### 5. Pipeline-Snapshot Linking

Pipelines now maintain a reference to their associated workflow snapshot:

```php
// Get snapshot from pipeline
$pipeline = $pipelineStorage->load($id);
$snapshot = $pipeline->getSnapshot();

// Set snapshot on pipeline
$pipeline->setSnapshotId($snapshotEntity->id());
$pipeline->save();
```

### Configuration Changes

#### Trigger Configuration

Trigger categories now default to **disabled**. Enable explicitly in settings:

```yaml
# config/install/flowdrop_trigger.settings.yml
triggers:
  entity:
    enabled: true
  form:
    enabled: true
  user:
    enabled: false
```

---

## Version 0.4.x Changes

### 0.4.3

- **BREAKING**: Orchestrator discovery changed from tagged services to plugin system
- All orchestrators now require `#[Orchestrator]` attribute
- Orchestrator plugins must be in `Plugin/Orchestrator` namespace

### 0.4.1

- Trigger categories default to disabled (security improvement)
- TriggerManager now uses DependencySerializationTrait

### 0.4.0

- **BREAKING**: `NodeProcessorInterface::execute()` removed
- Use `process(ParameterBagInterface $params)` instead
- EntityTrigger split from base Trigger class

---

## Version 0.3.x Changes

### 0.3.0

- `flowdrop_ui` module removed, functionality moved to `flowdrop_ui_components`
- New SDC component architecture for UI elements

---

## Upgrade Checklist

### Upgrading from 1.0.0-beta1 to 1.0.0-beta2

- [ ] Replace string literals passed as `$mode` to `WorkflowExecutionServiceInterface::execute()` with the corresponding `WorkflowExecutionMode` enum case (`::Job`, `::JobAsync`, `::JobFireForget`)
- [ ] Update custom event type plugins: change `getCategory()` return type from `string` to `EventCategory` and return an `EventCategory` enum case
- [ ] Update any call sites that compare `getCategory()` against string literals to compare against `EventCategory` cases
- [ ] Clear cache: `drush cr`

### Upgrading from 1.0.0-alpha5 to 1.0.0-beta1

- [ ] Clear cache: `drush cr`

### Upgrading from 1.0.0-alpha4 to 1.0.0-alpha5

- [ ] Update custom event subscribers: change `GenericEvent` type hints to the specific typed event class (see event table above)
- [ ] Update event property access: replace `$event->getArgument('key')` / `$event->getSubject()` with direct `$event->property` access
- [ ] Replace `\Drupal::service()` calls for any of the 32 services made private with dependency injection
- [ ] Update subclasses of `StateGraphOrchestrator` or `FlowDropEndpointConfigService` for changed constructor signatures
- [ ] Replace `catch (WorkflowValidationException)` if used (class has been removed)
- [ ] Optionally use new `catch (FlowDropException $e)` to catch all FlowDrop errors
- [ ] Optionally use `PortDirection` and `EdgeKeys` constants instead of hardcoded strings
- [ ] Clear cache: `drush cr`

### Upgrading from 1.0.0-alpha3 to 1.0.0-alpha4

- [ ] Update any JS code consuming API responses to use `{ success, data, error }` envelope (removed `message`, `code`, `count` fields)
- [ ] Update pagination logic: use response body `pagination` object instead of `X-Total-Count` / `X-Page-Size` / `X-Page-Offset` headers
- [ ] Configure CORS at the server/Drupal level (hardcoded CORS headers removed from controllers)
- [ ] Update `use` statements for renamed entity classes (see entity changes table above)
- [ ] Update frontend event listeners: `schemaform:*` → `flowdrop:schemaform:*`, `fd-plugin-selected` → `flowdrop:plugin-selector:selected`
- [ ] Update CSS/JS targeting data attributes: `data-fd-*` → `data-flowdrop-*`
- [ ] Update behavior references: `fdPluginSelector` → `flowdropPluginSelector`, `fdDepNav` → `flowdropDependencyNavigator`
- [ ] Remove any calls to `mountSchemaForm.update()` — destroy and re-mount instead
- [ ] Replace hardcoded orchestrator ID checks with `OrchestratorHelper` capability-based detection
- [ ] Clear cache: `drush cr`

### Upgrading from 1.0.0-alpha2 to 1.0.0-alpha3

- [ ] Update `use` statements for moved interfaces and DTOs (see namespace table above)
- [ ] Update service references from `flowdrop_runtime.interrupt_persistence` to `flowdrop_interrupt.persistence`
- [ ] Update calls to `FlowDropWorkflowSnapshot::createFromWorkflowSnapshot()` to pass `$storage` parameter
- [ ] Replace deprecated `FlowDropPipeline::getReadyJobs()` with `JobGenerationService::getReadyJobs()`
- [ ] If patching procedural hooks, migrate to the new PHP 8 hook class approach
- [ ] Clear cache: `drush cr`

### Upgrading from 1.0.0-alpha1 to 1.0.0-alpha2

- [ ] Clear cache: `drush cr`
- [ ] Reassign permissions at **People > Permissions** — all flat permissions replaced with own/any variants
- [ ] Update custom code referencing old flat permission machine names (see permission table above)
- [ ] Assign new config entity view permissions (`view flowdrop_workflow`, `view flowdrop_node_type`, `view flowdrop_node_category`) as needed

### Upgrading from 0.6.x to 1.0.0-alpha1

- [ ] Enable new modules: `drush en flowdrop_session flowdrop_orchestration`
- [ ] Run database updates: `drush updatedb`
- [ ] Clear cache: `drush cr`
- [ ] Update custom code referencing old entity type IDs (`flowdrop_playground_session` / `flowdrop_playground_message`)
- [ ] Update custom code referencing old service IDs (`flowdrop_playground.service`, `flowdrop_runtime.orchestrator_*`)
- [ ] Update `use` statements for moved interfaces and DTOs (see namespace table above)
- [ ] Update permission references if used in custom code or config
- [ ] Update custom orchestrator plugins to use `flowdrop_orchestration` namespace
- [ ] Review [bc-policy.md](docs/reference/api/bc-policy.md) to understand `@api` / `@internal` annotations

### General upgrade checklist

- [ ] All custom orchestrators use plugin system with `#[Orchestrator]` attribute
- [ ] All custom node processors use `process()` instead of `execute()`
- [ ] ValidationResult usage follows immutable pattern
- [ ] Trigger configuration explicitly enables required categories
- [ ] Database updates run successfully (`drush updatedb`)
- [ ] Cache cleared after upgrade (`drush cr`)

## Getting Help

If you encounter issues during upgrade:

1. Check the [CHANGELOG.md](CHANGELOG.md) for detailed release notes
2. Review module-specific READMEs in `modules/*/README.md`
3. Check technical documentation in `docs/development/`

---

*Last updated: March 2026*
