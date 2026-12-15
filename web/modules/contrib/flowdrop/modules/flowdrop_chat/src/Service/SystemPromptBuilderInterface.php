<?php

declare(strict_types=1);

namespace Drupal\flowdrop_chat\Service;

/**
 * Builds system prompts for the FlowDrop chat LLM.
 *
 * @internal
 */
interface SystemPromptBuilderInterface {

  /**
   * Build the system prompt with injected context.
   *
   * @param array<mixed>|string|null $workflowState
   *   The current workflow state as a decoded array, a JSON string, or NULL
   *   when no workflow context is available.
   * @param array<int, array{role: string, content: string}> $chatHistory
   *   The chat history as an array of role/content pairs.
   *
   * @return string
   *   The fully interpolated system prompt.
   */
  public function build(array|string|null $workflowState, array $chatHistory): string;

  /**
   * Builds the system prompt using pre-supplied node types JSON.
   *
   * Identical to build() but accepts a pre-built node types JSON string instead
   * of fetching from the node type manager. Intended for workflow nodes that
   * fetch node types separately (e.g. GetNodeTypes executor).
   *
   * @param array<mixed>|string|null $workflowState
   *   The current workflow state.
   * @param string $nodeTypesJson
   *   Pre-built slimmed node types JSON (from GetNodeTypes node output).
   * @param string $template
   *   Optional template override. Empty string falls back to built-in default.
   *
   * @return string
   *   The fully interpolated system prompt (without history section).
   */
  public function buildWithNodeTypesJson(array|string|null $workflowState, string $nodeTypesJson, string $template = ''): string;

  /**
   * Returns all available node types as a slimmed JSON string.
   *
   * Fetches all node type definitions and reduces them to only the fields
   * the LLM needs (id, name, type, category, inputs, outputs, configSchema),
   * stripping descriptions, defaults, icons, tags, and other noise. When the
   * count exceeds the node_type_index_threshold setting, each entry is a
   * compact index record (id, name, category, summary) instead, and the
   * assistant is expected to `describe <type>` before using one.
   *
   * @param string[] $exclude
   *   Optional list of node type IDs to exclude from the output.
   *
   * @return string
   *   A JSON-encoded array of slimmed node type objects.
   */
  public function getSlimNodeTypesJson(array $exclude = []): string;

  /**
   * Builds the system prompt of a tool-calling turn.
   *
   * Teaches order, not grammar (chat tool-loop plan, D7): the role, the call
   * order (search/describe → batch → save → run → run_status), the semantic
   * rules the tool schemas cannot carry, and a compact summary of the
   * workflow. No DSL grammar, no type catalogue — the tools describe
   * themselves and `describe_type` answers the rest on demand.
   *
   * @param string $workflowSummary
   *   The compact workflow summary from summarizeWorkflowState().
   * @param bool $finalRound
   *   TRUE when the round bound is reached and the model has no tools left:
   *   the prompt then says to answer in text and tell the user how to go on.
   *
   * @return string
   *   The system prompt.
   */
  public function buildAgentPrompt(string $workflowSummary, bool $finalRound = FALSE): string;

  /**
   * Summarises a workflow state for the agent prompt.
   *
   * One line per node (id, type, configured keys) and per edge; capped so a
   * large canvas stays a few hundred bytes. Node type ports and schemas are
   * not included — `describe_type` is for that.
   *
   * @param array<mixed>|string|null $workflowState
   *   The state as the panel sends it (nodes with id/type/data, edges).
   *
   * @return string
   *   The summary, never empty.
   */
  public function summarizeWorkflowState(array|string|null $workflowState): string;

}
