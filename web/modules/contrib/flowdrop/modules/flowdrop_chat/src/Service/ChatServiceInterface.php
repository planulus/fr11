<?php

declare(strict_types=1);

namespace Drupal\flowdrop_chat\Service;

/**
 * Interface for the FlowDrop chat orchestration service.
 *
 * Two doors. `chat()` is the legacy text turn: one prompt, one reply holding
 * a ```flowdrop block the panel previews and applies. `startTurn()` /
 * `continueTurn()` are the tool-calling turn: the panel sends its tool
 * catalogue, the reasoner answers tool calls, the panel runs them and posts
 * the results, and the loop runs until the assistant answers in text.
 *
 * @internal
 */
interface ChatServiceInterface {

  /**
   * Process a chat message through the legacy text flow.
   *
   * Loads/saves history, builds system prompt, calls LLM, and returns response.
   *
   * @param string $workflowId
   *   The workflow ID.
   * @param string $message
   *   The user message.
   * @param array<mixed>|string|null $workflowState
   *   The current workflow state as a decoded array, a JSON string, or NULL
   *   when no workflow context is available.
   *
   * @return array{content: string, conversationId: string}
   *   The LLM response and conversation identifier.
   */
  public function chat(string $workflowId, string $message, array|string|null $workflowState): array;

  /**
   * Opens a tool-calling turn for a user message and advances it.
   *
   * When the site's chat mode is the legacy text mode this answers exactly
   * like {@see chat()} — no `turnId` — and the panel falls back to that mode.
   *
   * @param string $workflowId
   *   The workflow ID.
   * @param string $message
   *   The user message.
   * @param array<mixed>|string|null $workflowState
   *   The current workflow state, summarised into the prompt.
   * @param array<mixed> $tools
   *   The panel's tool catalogue: records of {name, description,
   *   input_schema, readOnly}; invalid records are dropped.
   * @param string|null $attachedRunId
   *   The id of a run the user attached to the message (digits), or NULL. It
   *   is named in the turn's prompt so the model can read it with the run
   *   tools; it grants no access, the tools check the user's own.
   *
   * @return array<string, mixed>
   *   The turn response: {turnId, toolCalls, done: false} when the browser
   *   must run tools, {turnId, content, done: true} when the turn ended;
   *   `conversationId` on both. Without `turnId` when in text mode.
   */
  public function startTurn(string $workflowId, string $message, array|string|null $workflowState, array $tools, ?string $attachedRunId = NULL): array;

  /**
   * Continues an open turn with the results of the browser's tool calls.
   *
   * @param string $workflowId
   *   The workflow ID.
   * @param string $turnId
   *   The turn to continue.
   * @param array<int, array{toolCallId: string, content: string, isError?: bool}> $results
   *   One result per pending call.
   *
   * @return array<string, mixed>
   *   The turn response, as for {@see startTurn()}.
   *
   * @throws \Drupal\flowdrop_chat\Exception\ChatTurnNotFoundException
   *   When no such turn is open for this conversation.
   * @throws \Drupal\flowdrop_chat\Exception\ChatTurnInvalidResultsException
   *   When a result names a call the turn is not waiting on.
   */
  public function continueTurn(string $workflowId, string $turnId, array $results): array;

  /**
   * Get the chat history for a workflow.
   *
   * Tool rounds are collapsed into the assistant turn that made them, as a
   * one-line summary, so the panel renders plain {role, content} pairs.
   *
   * @param string $workflowId
   *   The workflow ID.
   *
   * @return array<int, array{role: string, content: string}>
   *   The chat history.
   */
  public function getHistory(string $workflowId): array;

  /**
   * Clear the chat history for a workflow.
   *
   * @param string $workflowId
   *   The workflow ID.
   */
  public function clearHistory(string $workflowId): void;

}
