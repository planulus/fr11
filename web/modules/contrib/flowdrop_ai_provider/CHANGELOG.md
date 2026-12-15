# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added

- **Token usage on the Chat and Simple Chat outputs.** A new
  `usage` object returns `input`, `output`, `total`, `reasoning`, `cached`
  and `cache_write`, each an integer or null when the provider does not report
  it. See [#3635027](https://www.drupal.org/i/3635027).
- **Run tags on the AI provider calls.** The nodes tag their calls with
  `flowdrop`, `flowdrop_workflow:<id>`, `flowdrop_execution:<id>` and
  `flowdrop_node:<id>`, so a logger can attribute a call to a FlowDrop run.
- **Submodule `flowdrop_ai_provider_metering`.** With AI Metering (^1.1)
  installed, it adds `usage.cost`, an estimate in USD priced with AI Metering,
  and groups the calls of one run in AI Metering. Its run totals do not
  include calls from the Reason node or from the guardrail plugins in the
  Guardrails node.

### Deprecated

- **`tokens_used` on the Chat and Simple Chat outputs.** Deprecated in 2.2.0
  and removed in 3.0.0. Use `usage.total`.

### Changed

- **The Decision node returns the same `usage` object as the Chat node,**
  with the cost when the metering submodule is enabled. Before, it returned
  only `input`, `output` and `total`. See
  [#3635027](https://www.drupal.org/i/3635027).
- **Requires `drupal/ai` `^1.5`.** The `usage` output reads the
  `cachedWrite` token count, which `TokenUsageDto` has since ai 1.5.0.
- **A post update adds the `usage` output to the Chat and Simple Chat node
  types on existing sites,** as an exposed port.
- **Requires `drupal/flowdrop` `^2.7`** (was `^2.6`). The FlowDrop Workflow
  chat processor now uses the session contracts FlowDrop 2.7 added
  (`RoomRepositoryInterface`, `RoomReaderInterface`) instead of the
  `flowdrop_session.service` service, which FlowDrop 2.7.0 deprecated and
  3.0.0 removes.

### Fixed

- **The FlowDrop Workflow chat processor reads the newest session
  messages.** The reply and the pending interrupt question came from the
  oldest 100 messages of the session, so a conversation past 100 messages
  answered with an old reply.

## [2.1.0] - 2026-10-04

A minor release because the minimum FlowDrop version goes up: a site still on
FlowDrop 2.0–2.5 must update FlowDrop to 2.6 or later before it can install
this release. Nothing else in it requires action.

### Changed

- **API refusals carry an `error_code`.** The AI prompt and guardrail-set
  endpoints now pass a FlowDrop refusal code with every error: `NOT_FOUND`
  for an unknown guardrail set, `INVALID_REQUEST_BODY` for a missing label or
  prompt text and for an unknown prompt type, and `INTERNAL_ERROR` for the
  500 backstops. Statuses and messages are unchanged; the key is additive.
  FlowDrop 2.7.0 deprecates calling its error helpers without a code, so
  without this every refusal here would raise a deprecation.
- **Requires `drupal/flowdrop` `^2.6`** (was `^2`), the first stable 2.x and a
  release that ships `ApiErrorCode`.

### Fixed

- **Tool schemas with nested `required` lists or `anyOf` value types reach
  the provider intact.** The FlowDrop editor's AI Assistant passes its WebMCP
  tools to the reasoner as real JSON Schema (flowdrop
  [#3592451](https://www.drupal.org/i/3592451)), and two shapes broke the
  conversion. A nested object's `required` list of child names made
  `ToolsPropertyInput::setRequired()` fatal; it is now folded into the
  children's descriptions and stripped, as the top level already was. A
  property with only `anyOf` alternatives and no `type` (a value that may be
  a string, number, boolean, object or array) was rendered as
  `type: {anyOf: […]}`, which Anthropic rejects as invalid JSON Schema
  2020-12; its type list is now derived from the alternatives and rendered
  as a plain `type: [...]`.

## [2.0.0] - 2026-07-27

The first release for FlowDrop 2.x. It requires `drupal/flowdrop` `^2` and
does not run on FlowDrop 1.x. Run `drush updb` after updating: updates 10005
to 10007 import a new node type, bring existing node types in line with their
processors, and rewire edges to renamed output ports.

### Added

- **A drupal/ai backend for FlowDrop's Reason node.** `ChatReasoner`
  implements FlowDrop's `ChatReasonerInterface` and replaces the
  `flowdrop.chat_reasoner` service, so a Reason node runs against a
  configured AI provider once this module is installed. It calls the
  provider with function calling enabled, and folds JSON Schema `required`
  lists into descriptions so Anthropic accepts the tool input schema.
- **Session History node.** Loads the recent user and assistant messages of
  a FlowDrop session, always including the newest exchanges, in the shape
  the Chat node's history input takes (4 user/assistant pairs by default).
  Log and system messages do not count against the budget, and the
  triggering message is left out when `message_id` is wired, since it
  arrives separately.
- **"Remember conversation" for the FlowDrop Workflow chatbot processor.**
  When enabled, the chatbot thread is mapped to one FlowDrop session across
  messages, so the workflow's Chat Input node receives the conversation
  history. A pending human-in-the-loop interrupt is always resumed on its own
  session, whatever the setting.
- **Unusable AI node types are hidden from the editor.** The editor's node
  list no longer offers a node type whose AI operation type has no
  configured provider, since a workflow using it would fail when it runs.
  Node types that need no provider (session history, guardrails, the
  vector-database nodes) are never hidden. The node type form for an
  unusable node type shows only the provider warning.

### Changed

- **Requires FlowDrop 2.** `drupal/flowdrop` `^2`, `drupal/core` `^11.3` and
  `drupal/ai_agents` `^1.3.2` are now runtime requirements (they were
  development-only), and the module declares Drupal 12 compatibility.
- **Several output ports were renamed to what the processors emit, and now
  carry a list of file arrays instead of a string.** Audio to Audio, Speech
  to Speech and Text to Speech: `audio` → `audio_files`. Image to Video and
  Image and Audio to Video: `video` → `video_files`. Image to Image: `image`
  → `images`. Moderation: `results` → `information`. Update 10007 moves
  existing edges to the new ports and lists the workflows it changed; check
  the nodes downstream of them, which now receive a list.
- **Node output is JSON-serializable.** FlowDrop 2 refuses node output that
  is not, so every processor unwraps the ai module's response objects
  itself.
- **The AI prompt and guardrail-set field widgets work with FlowDrop 2's
  editor,** which scopes the field registry to an editor instance, and they
  now register in the playground as well as the editor.

### Fixed

- **The Chat node's configuration and output schema without a chat provider**
  ([#3610537](https://www.drupal.org/i/3610537)). With no provider
  configured, the node's parameter schema collapsed to a single error field
  and its output schema broke with it. Both now keep their full shape, with
  empty model and operation-type lists.

### Upgrade

- Update 10005 imports the Session History node type on existing sites.
- Update 10006 adds parameters and outputs a node type's shipped
  configuration has and the site lacks, and removes ones the processor no
  longer produces. Flags you changed on parameters both versions have are
  kept.
- Update 10007 repoints edges at the renamed output ports (see **Changed**).

## [1.1.0] - 2026-07-12

### Changed

- **Dependencies are declared as runtime requirements.** `drupal/flowdrop`,
  `drupal/ai_agents` (`^1.3.2`) and `drupal/core` (`^11.3`, was `^11.2`) moved
  from `require-dev` to `require`, so Composer installs FlowDrop with the
  module. Note that the `drupal/flowdrop` constraint declared here is `^2`.
  The code is otherwise that of 1.1.0-alpha1.

## [1.1.0-alpha1] - 2026-06-20

### Added

- **`operation_type` option on the Chat and Simple Chat nodes**: a new optional
  setting that lets you pick which Drupal AI operation type a node uses to choose
  its model when you leave the **Model** field empty. The dropdown lists the
  chat-family types — plain `chat` plus the capability tiers such as **Chat with
  Tools/Function Calling** and **Chat with Image Vision** — and defaults to
  `chat`. Picking a tier resolves a model that supports that capability.

  How it behaves:
  - Leave **Model** set → that exact model is used, as before.
  - Leave **Model** empty → the node picks a default model for the chosen
    operation type (its configured default, or the first capable model).
  - Don't touch the new setting → everything works exactly as it did before
    (it falls back to `chat`).

### Fixed

- **Embeddings node type** ([#3589171](https://www.drupal.org/i/3589171)).
