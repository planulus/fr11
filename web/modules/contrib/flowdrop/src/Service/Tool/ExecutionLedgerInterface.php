<?php

declare(strict_types=1);

namespace Drupal\flowdrop\Service\Tool;

/**
 * Records which tool calls have already run this pipeline, by call id.
 *
 * A tool call's `tool_call_id` is unique per call by construction, so "has
 * this id already executed?" is a total answer to "would running it again be
 * a duplicate side effect?" — no name/args comparison needed, and none
 * attempted. Each claim records the call's RESULT (the tool-role content the
 * model read, and whether the call succeeded) so a suppressed repeat can
 * re-emit the identical tool-role message instead of leaving the declared
 * call unanswered: a node execution that paused mid-batch (a gated later
 * call raised an interrupt) never delivered its outputs downstream, so on
 * the post-approval re-ask the already-executed call's pairing exists ONLY
 * in this ledger. A repeat of a COMPLETED execution re-emits the same
 * message harmlessly — `conversation_buffer` dedupes appends by
 * `tool_call_id`.
 *
 * The reasoning boundary of the guarantee: {@see
 * \Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor\ToolInvoke}
 * consults this BEFORE invoking a call and claims the id only once the call
 * has actually RETURNED — not before, since a gated tool call can instead
 * pause the whole node to ask a human, and that must reach a later retry
 * unclaimed (see `ToolInvoke::process()`) — so a node execution that is
 * scheduled twice for the same batch (a fan-in clone re-running an
 * already-completed predecessor's calls) runs every call at most once.
 *
 * The default binding, {@see NullExecutionLedger}, always answers "not yet
 * executed" and never persists a claim — so core stays self-contained (a
 * `tool_invoke` node works with no memory backend installed) and dedup is
 * opt-in: installing `flowdrop_memory` overrides the `flowdrop.execution_
 * ledger` service with a pipeline-scoped, persisted implementation. Mirrors
 * the `flowdrop.chat_reasoner` null-default-plus-override pattern.
 *
 * @api
 */
interface ExecutionLedgerInterface {

  /**
   * The recorded outcome of a tool call id, or NULL if it never executed.
   *
   * @param string $scopeId
   *   The run/pipeline id the ledger is scoped to. An empty string means no
   *   resolvable scope; implementations MUST treat that as "never executed"
   *   (never claim, never block) rather than degrade into a shared bucket.
   * @param string $toolCallId
   *   The tool call id to check. An empty string (a provider that omits an
   *   id) MUST also answer NULL — an unkeyed call cannot be guarded.
   *
   * @return array{content: string, success: bool}|null
   *   The recorded result — `content` is the tool-role message content the
   *   first execution produced, `success` its outcome — or NULL when this
   *   scope has not recorded this id as executed.
   */
  public function getExecuted(string $scopeId, string $toolCallId): ?array;

  /**
   * Claims a tool call id as executed within the given scope.
   *
   * A no-op for an empty scope id or an empty tool call id, for the same
   * reason {@see self::getExecuted()} refuses them.
   *
   * @param string $scopeId
   *   The run/pipeline id the ledger is scoped to.
   * @param string $toolCallId
   *   The tool call id to claim.
   * @param string $content
   *   The tool-role message content the call produced (success prose or the
   *   recoverable "Error: …" string) — re-emitted verbatim for a repeat.
   * @param bool $success
   *   Whether the call succeeded, so a repeat's re-emission can factor into
   *   the batch's `ok` the same way the original execution did.
   */
  public function markExecuted(string $scopeId, string $toolCallId, string $content, bool $success): void;

}
