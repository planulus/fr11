<?php

declare(strict_types=1);

namespace Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\flowdrop\Attribute\FlowDropNodeProcessor;
use Drupal\flowdrop\DTO\ParameterBagInterface;
use Drupal\flowdrop\DTO\Reason\ReasonMessage;
use Drupal\flowdrop\DTO\Reason\ToolPairing;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\AbstractFlowDropNodeProcessor;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Conversation Normalize node processor.
 *
 * Enforces provider sequence rules over an assembled `messages` list — in
 * practice the `conversation_buffer` node's `messages` output or a
 * {@see MessageAssemble} output, the two shipped `messages`-typed producers
 * (a `memory_read` of the same buffer key emits `mixed`, which the port type
 * system deliberately does not wire into `messages`). The steps run in this
 * order:
 *
 * 1. SHAPE: each entry is coerced to the flat row the `messages` lane
 *    declares — `flowdrop_node_type.flowdrop_port_shape.messages` is where
 *    that row's fields live, rather than in this sentence and two others —
 *    which is the same shape {@see ReasonMessage::fromArray()} and the
 *    `reason` node's `messages` input expect (both flat rows and the
 *    ConversationBuffer's `{role, content, metadata}` rows are accepted). A
 *    non-array or roleless entry is dropped; a non-scalar `content`
 *    (parts-style multimodal arrays) is JSON-serialized, never blanked.
 * 2. SYSTEM: system messages are moved to the front, preserving relative
 *   order among themselves and among the rest — `flowdrop_ai_provider`'s
 *   `ChatReasoner` (the only shipped reasoner) drops ALL history `system`
 *   turns regardless of position (its own leading system prompt is passed
 *   separately), so reordering rather than dropping keeps this node useful to
 *   a reasoner that DOES replay them. Never drops.
 * 3. PAIRING: an assistant `tool_calls` entry with no following matching
 *    tool result gets a synthesized "interrupted" result (delegated to
 *    {@see ToolPairing}, the SAME repair the `reason` node applies mid-loop,
 *    so the two paths can't drift); an orphan tool-role message (no
 *    declaring call) is dropped. The float in step 2 cannot change any of
 *    that — pairing is id-based, and a system turn is never a party to it —
 *    so the two are outcome-independent in either order.
 * 4. GUARANTEE: the output never starts with an orphaned tool-role message —
 *   step 3 already drops id-unmatched orphans, but a malformed input where a
 *   tool result precedes the assistant turn that declares its id would
 *   survive id-matching; any leading tool-role entry is stripped as a final
 *   guard. Because that strip can leave the declaring assistant turn
 *   unanswered, step 3 is re-run afterwards (it is idempotent) so the output
 *   is provider-sendable rather than merely orphan-free.
 *
 * The `dropped` output counts every entry removed by steps 1, 3 and 4
 * (step 2 never drops, only reorders) — for observability, since a workflow
 * that silently loses history is hard to debug from the canvas alone.
 *
 * Scope of "provider-sendable": what {@see ToolPairing} guarantees — every
 * kept tool_call declared once and answered exactly once, synthetics adjacent
 * to their declaring turn, no orphans/duplicates, no leading tool row. A
 * pre-existing REAL result the input displaced from its call (an interleaved
 * user turn between them) is NOT moved; providers that demand strict
 * adjacency reject that shape, which the shipped producers never emit.
 *
 * @see \Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor\MessageAssemble
 * @see \Drupal\flowdrop\DTO\Reason\ToolPairing
 * @see \Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor\Reason
 *
 * @internal This class is not part of the public API and may change without
 *   notice.
 */
#[FlowDropNodeProcessor(
  id: "conversation_normalize",
  label: new TranslatableMarkup("Normalize Conversation"),
  description: "Enforce provider sequence rules over an assembled message list: shape coercion, tool-pairing repair, leading-only system messages",
  version: "1.0.0"
)]
class ConversationNormalize extends AbstractFlowDropNodeProcessor {

  /**
   * {@inheritdoc}
   *
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The service container.
   * @param array<string, mixed> $configuration
   *   A configuration array containing information about the plugin instance.
   * @param string $plugin_id
   *   The plugin ID for the plugin instance.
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
    $raw = $params->getArray('messages', []);

    $dropped = 0;
    $coerced = [];
    foreach ($raw as $item) {
      if (!is_array($item)) {
        $dropped++;
        continue;
      }
      $message = self::coerceMessage($item);
      if ($message === NULL) {
        $dropped++;
        continue;
      }
      $coerced[] = $message;
    }

    // Rule 2: system messages float to the front, each group keeping its
    // relative order. Never drops.
    $systemMessages = [];
    $rest = [];
    foreach ($coerced as $message) {
      if ($message['role'] === 'system') {
        $systemMessages[] = $message;
      }
      else {
        $rest[] = $message;
      }
    }
    $reordered = array_merge($systemMessages, $rest);

    // Rule 3: heal/drop tool pairing, delegated to the shared ToolPairing
    // repair, which reports its own drop count alongside the healed list.
    $repaired = ToolPairing::repair(
      array_map([ReasonMessage::class, 'fromArray'], $reordered),
    );
    $dropped += $repaired->getDroppedCount();
    $final = array_map(
      static fn (ReasonMessage $message): array => $message->toArray(),
      $repaired->getMessages(),
    );

    // Rule 4: never start with an orphaned tool-role message.
    $stripped = FALSE;
    while (($final[0]['role'] ?? NULL) === 'tool') {
      array_shift($final);
      $dropped++;
      $stripped = TRUE;
    }

    // Stripping a leading tool result can un-answer the assistant turn that
    // declared its id (the result preceded the call, so rule 3 saw the pair as
    // matched and kept both) — which is the very shape rule 3 exists to
    // prevent. Re-run the repair; it is idempotent, so it only touches what
    // the strip just broke.
    if ($stripped) {
      $repaired = ToolPairing::repair(
        array_map([ReasonMessage::class, 'fromArray'], $final),
      );
      $dropped += $repaired->getDroppedCount();
      $final = array_map(
        static fn (ReasonMessage $message): array => $message->toArray(),
        $repaired->getMessages(),
      );
    }

    return [
      'messages' => array_values($final),
      'dropped' => $dropped,
    ];
  }

  /**
   * Coerces one raw entry to the flat shape.
   *
   * Accepts both the flat `{role, content, tool_calls?, tool_call_id?}` shape
   * and the `conversation_buffer`-shaped `{role, content, metadata}` row
   * (metadata-nested `tool_calls`/`tool_call_id` are lifted to the top
   * level).
   *
   * `content` must end up a string — {@see ReasonMessage} carries prose, and
   * every downstream consumer reads it as such. A NON-scalar content (the
   * parts-style `[{type: text, …}, {type: image_url, …}]` array standard in
   * OpenAI/Anthropic payloads) is therefore JSON-SERIALIZED rather than
   * discarded: the multimodal structure is not interpreted here, but it
   * survives as text instead of silently becoming an empty turn. Content that
   * cannot be encoded at all (a resource, a recursive structure) falls back to
   * the empty string.
   *
   * @param array<mixed, mixed> $item
   *   A raw message row.
   *
   * @return array<string, mixed>|null
   *   The coerced `{role, content, tool_calls?, tool_call_id?}` row, or NULL
   *   when the row has no usable `role`.
   */
  private static function coerceMessage(array $item): ?array {
    $role = $item['role'] ?? NULL;
    if (!is_string($role) || $role === '') {
      return NULL;
    }

    $rawContent = $item['content'] ?? '';
    if (is_scalar($rawContent)) {
      $content = (string) $rawContent;
    }
    else {
      $encoded = json_encode($rawContent);
      $content = $encoded === FALSE ? '' : $encoded;
    }

    $metadata = (isset($item['metadata']) && is_array($item['metadata'])) ? $item['metadata'] : [];
    $toolCalls = $item['tool_calls'] ?? $metadata['tool_calls'] ?? NULL;
    $toolCallId = $item['tool_call_id'] ?? $metadata['tool_call_id'] ?? NULL;

    $out = ['role' => $role, 'content' => $content];
    if (is_array($toolCalls) && $toolCalls !== []) {
      $out['tool_calls'] = $toolCalls;
    }
    if (is_scalar($toolCallId) && $toolCallId !== '') {
      $out['tool_call_id'] = (string) $toolCallId;
    }

    return $out;
  }

  /**
   * {@inheritdoc}
   */
  public function getParameterSchema(): array {
    return [
      'type' => 'object',
      'properties' => [
        'messages' => [
          'type' => 'array',
          'title' => 'Messages',
          'description' => 'The assembled conversation to normalize. Accepts flat {role, content, tool_calls?, tool_call_id?} rows or buffer-shaped {role, content, metadata} rows. Non-string content (parts-style multimodal arrays) is JSON-serialized into the text content, not dropped.',
          'default' => [],
          'x-data-type' => 'messages',
        ],
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getOutputSchema(): array {
    return [
      'type' => 'object',
      'properties' => [
        'messages' => [
          'type' => 'array',
          'title' => 'Messages',
          'description' => 'The normalized, provider-sendable conversation: flat {role, content, tool_calls?, tool_call_id?} rows, leading system messages only, tool pairing healed.',
          'x-data-type' => 'messages',
        ],
        'dropped' => [
          'type' => 'integer',
          'title' => 'Dropped',
          'description' => 'How many input entries were removed: non-message rows, orphan/duplicate tool results, id-less/empty tool-call turns, and a leading tool-role orphan.',
        ],
      ],
    ];
  }

}
