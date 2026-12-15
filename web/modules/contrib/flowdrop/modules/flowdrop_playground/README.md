# FlowDrop Playground

Provides an interactive playground for testing FlowDrop workflows with a chat-based interface.

**Optional.** Nothing else in FlowDrop requires this module. Without it,
sessions, turns and workflows work the same; a session just holds no
Playground reporting rows. Uninstalling it deletes only its own settings.

All PHP classes in this module are `@internal`. See the [BC Policy](../../docs/reference/api/bc-policy.md) for details.

## REST API

### Session Endpoints

| Method | Path | Description |
|--------|------|-------------|
| GET | `/api/flowdrop/workflows/{workflow_id}/playground/sessions` | List sessions for workflow |
| POST | `/api/flowdrop/workflows/{workflow_id}/playground/sessions` | Create new session |

One session's own API (read, delete, messages, turn, stop, reset) lives in
`flowdrop_session` under `/api/flowdrop/sessions/{uuid}`.

### Deprecated per-session endpoints (removed in 3.0)

Aliases of the session API, answering as before, with a `Deprecation`
header and a successor `Link` on every response. Access is the session
entity's (`_entity_access`).

| Method | Path | Use instead |
|--------|------|-------------|
| GET, DELETE | `/api/flowdrop/playground/sessions/{session_id}` | `/api/flowdrop/sessions/{uuid}` |
| GET | `/api/flowdrop/playground/sessions/{session_id}/messages` | `/api/flowdrop/sessions/{uuid}/messages` |
| POST | `/api/flowdrop/playground/sessions/{session_id}/messages` | `/api/flowdrop/sessions/{uuid}/turn` |
| GET | `/api/flowdrop/playground/sessions/{session_id}/messages/{message_id}` and `…/status` | `/api/flowdrop/sessions/{uuid}/messages` |
| POST | `/api/flowdrop/playground/sessions/{session_id}/stop`, `…/reset` | `/api/flowdrop/sessions/{uuid}/stop`, `…/reset` |

## Playground settings: a workflow's chat

A workflow has **no chat until somebody sets it up**: nothing is guessed from
node ids or types. The binding is stored with the workflow as
`third_party_settings.flowdrop_playground.chat` (versioned, exported and
bundled with it, and a config dependency on this module; uninstalling the
module drops it):

```yaml
third_party_settings:
  flowdrop_playground:
    chat:
      message: message                         # interface input the person's message fills
      history: { input: history, limit: 10 }   # optional; limit 1 to 500, default 10
      session_id: null                         # optional interface input for the session id
      message_id: null                         # optional interface input for the message id
      replies:                                 # node ports whose results print as replies
        - { node_id: chat_output.2, port: message }
      sub_workflow_replies: false              # children in this workflow's session post their own replies
```

Inputs are interface entry names, each bound at most once; a reply names a
node and a port and need not be on the interface. A turn resolves the binding
as the stored settings, else the interface's deprecated `turn` annotations
(removed in 3.0), else none (`PlaygroundTurnBindingResolver` decorates
`flowdrop_session.turn_binding_resolver`). Without a bound `message` input a
message is refused (400, `MESSAGE_NOT_ACCEPTED`) and the Playground page
shows no chat box; the workflow's form inputs still work.

- **Read and write:** every workflow payload (the workflow API and the editor
  page) carries `playground: {chat, resolved, source}`; a workflow create or
  update takes `playground.chat` (an object, or `null` to clear). A value that
  does not fit the workflow is a 422 (`invalid_playground_chat`) and nothing is
  saved. A save whose settings point at an input, reply node or reply port the
  saved workflow lacks is refused with `PLAYGROUND_INPUT_MISSING`,
  `PLAYGROUND_REPLY_NODE_MISSING` or `PLAYGROUND_REPLY_PORT_MISSING`, but only
  when the save introduces the problem.
- **Upgrade:** `flowdrop_playground_post_update_move_interface_turn_ports()`
  writes the settings for every workflow that chats today (from its interface
  `turn`, which it removes, or from its `chat_input` / `chat_output` nodes).
  Workflows with only `text_input` / `text_output` nodes get none. See
  UPGRADE.md.
- **Workflow doctor:** the `playground_chat` diagnostic reports a leftover
  interface `turn` (`PLAYGROUND_TURN_DECLARED`), half-set settings
  (`PLAYGROUND_CHAT_HALF_SET`), stale references (the three
  `PLAYGROUND_*_MISSING` codes) and chat-shaped nodes with no settings (info,
  `PLAYGROUND_CHAT_NOT_SET_UP`), with remedies where they can be derived.

## Session marks

The Playground's session API door and add form stamp
`flowdrop_playground: {created: true}` in the new session's third-party
settings. Sessions that existed before are marked by
`flowdrop_playground_post_update_mark_playground_sessions()` (any session with
a message of `origin: playground`). The mark decides where the Playground
shows up on the session UI: a session's name always links to its session page,
and only a marked session gets the "Open in Playground" operation, the button
on the session page and the "Started in Playground" chip.

```bash
drush flowdrop:playground:mark-sessions   # alias: drush fd:pg:mark-sessions
```

Run it after `drush updatedb` when the post-update reports "N session(s) not
checked": the post-update skips sessions whose message origins are not
backfilled yet (post-updates of different modules run in no set order). The
command marks every unmarked session that holds a Playground message, warns
when origins are still missing, and is safe to run any number of times. It
does not change a session's `changed` time.

## Reporting rows

The session service writes no rows of its own beyond the conversation,
not even for a failure. The
Playground's observers post what its console shows into the session, with
`origin: playground`: the "started" notice, one log row per finished job,
the run outcome notice (or a card for a failed, paused or cancelled run),
"Workflow execution completed with no output.", the stop, reset and
cron-timeout notices, "Execution failed" for a failed turn or resume, and
cron's stuck-session recovery notice. `persist_job_logs` and `notice_level`
(below) filter them, except the error rows: the cron-timeout notice, the failure rows and the recovery notice. They subscribe to `JobCompletedEvent`,
`PipelineCompletedEvent` and the `flowdrop_session` events
(`SessionTurnStartedEvent`, `SessionTurnResultsEvent`, `SessionStoppedEvent`,
`SessionResetEvent`, `SessionTurnFailedEvent`). Without this module a
session holds only what people and the workflow wrote.

## UI Routes

| Path | Description |
|------|-------------|
| `/admin/flowdrop/workflows/{workflow}/playground` | Playground page |
| `/admin/flowdrop/config/playground` | Settings form |

## Configuration

**Config:** `flowdrop_playground.settings`

- `auto_run` (boolean, default `false`) - Auto-run workflows on load when their chat binding has no `message` input (form-only workflows, workflows with no chat set up, or Run workflows)
- `persist_job_logs` (boolean, default `true`) - Post one log row per finished job
- `notice_level` (`full` | `outcome_only` | `none`, default `full`) - Which notices to post: all; all but "started"; none

The settings form at `/admin/flowdrop/config/playground` edits all three. `persist_job_logs` and `notice_level` (the reporting keys) filter the rows described under "Reporting rows"; the per-workflow chat is not in this config but in the workflow's Playground settings above.

## Permissions

| Permission | Description |
|------------|-------------|
| `administer flowdrop_playground` | Edit the settings (the route also admits `administer flowdrop`); bypasses ownership on the Playground session API |

Sending a message checks `execute session workflow` from `flowdrop_session`.
