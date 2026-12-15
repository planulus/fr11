<?php

declare(strict_types=1);

namespace Drupal\flowdrop_interrupt\Plugin\FlowDropNodeProcessor;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\flowdrop\Attribute\FlowDropNodeProcessor;
use Drupal\flowdrop\DTO\ParameterBagInterface;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\AbstractFlowDropNodeProcessor;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Synthesizes "declined" tool results for tool calls the user refused.
 *
 * A HITL guardrail's decline branch hands a Reason node's `tool_calls` here
 * rather than to the tool executor. Whatever wrote the assistant turn
 * already declared those calls, so the conversation stays well-formed BY
 * TOPOLOGY only if every declared id is answered: a provider rejects an
 * assistant `tool_calls` turn whose calls have no paired tool results, and a
 * decline must not brick the thread. For each entry carrying a non-empty
 * `tool_call_id`, this node emits one tool-role message so the scratchpad
 * `conversation_buffer` node can append a provider-valid pairing — this node
 * only synthesizes the message, it never writes to the buffer itself.
 *
 * `synthesized_any` plays the role a boolean gateway needs on the decline
 * branch: wired into it, the loop only re-enters when a refusal was actually
 * recorded, so a decline branch that received nothing declinable does not
 * spuriously re-enter.
 *
 * This is deliberately NOT built on {@see
 * \Drupal\flowdrop\DTO\Reason\ToolPairing}: that machinery repairs a
 * replayed conversation's pairing for calls that went DANGLING (requested,
 * then interrupted before answering) or duplicated, operating over typed
 * `ReasonMessage` objects with an outcome-agnostic "interrupted" wording. A
 * decline is neither dangling nor a repair — it is a first-class, known
 * outcome (the user said no) on a plain associative-array `tool_calls` list,
 * and the message it needs says so explicitly rather than staying
 * outcome-agnostic. Reusing `ToolPairing` here would mean converting to and
 * from `ReasonMessage` for no shared logic, and would produce the wrong
 * wording. See docblock on that class for its actual scope.
 *
 * No storage, no context, no side effects — a list in, a list out.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
#[FlowDropNodeProcessor(
  id: "decline_synthesize",
  label: new TranslatableMarkup("Decline Synthesize"),
  description: "Synthesizes one refusal tool-result message per declined tool call",
  version: "1.0.0"
)]
class DeclineSynthesizeNode extends AbstractFlowDropNodeProcessor {

  /**
   * {@inheritdoc}
   *
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The service container.
   * @param array<string, mixed> $configuration
   *   A configuration array containing information about the plugin instance.
   * @param string $plugin_id
   *   The plugin_id for the plugin instance.
   * @param mixed $plugin_definition
   *   The plugin implementation definition.
   */
  public static function create(
    ContainerInterface $container,
    array $configuration,
    $plugin_id,
    $plugin_definition,
  ): static {
    return new static($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   */
  public function process(ParameterBagInterface $params): array {
    $template = $params->getString(
      "decline_message",
      "Not executed: the user declined the approval for {name}. Do not retry; acknowledge the refusal.",
    );

    $messages = [];
    foreach ($params->getArray("tool_calls", []) as $call) {
      if (!is_array($call)) {
        continue;
      }
      $rawId = $call["tool_call_id"] ?? '';
      $id = is_scalar($rawId) || $rawId instanceof \Stringable ? (string) $rawId : '';
      if ($id === '') {
        continue;
      }
      $rawName = $call["name"] ?? "the tool";
      $name = is_scalar($rawName) || $rawName instanceof \Stringable ? (string) $rawName : "the tool";
      $messages[] = [
        "role" => "tool",
        "content" => str_replace("{name}", $name, $template),
        "tool_call_id" => $id,
      ];
    }

    return [
      "messages" => $messages,
      "synthesized_any" => $messages !== [],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getParameterSchema(): array {
    return [
      "type" => "object",
      "properties" => [
        "tool_calls" => [
          "type" => "array",
          "title" => "Tool calls",
          "description" => "A Reason node's tool_calls, arriving on the guardrail's decline branch. Each entry with a tool_call_id becomes one declined tool result.",
        ],
        "decline_message" => [
          "type" => "string",
          "title" => "Decline message",
          "description" => "The tool-result content synthesized for each declined call. Use {name} as a placeholder for the tool's name.",
          "default" => "Not executed: the user declined the approval for {name}. Do not retry; acknowledge the refusal.",
          "format" => "multiline",
        ],
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getOutputSchema(): array {
    return [
      "type" => "object",
      "properties" => [
        "messages" => [
          "type" => "array",
          "description" => "The synthesized tool-role refusal messages — wire into the scratchpad conversation_buffer's message input so the declined calls stay paired.",
        ],
        "synthesized_any" => [
          "type" => "boolean",
          "description" => "Whether any refusal was synthesized. Wire into the decline branch's Boolean Gateway: the loop only re-enters when a refusal was recorded.",
        ],
      ],
    ];
  }

}
