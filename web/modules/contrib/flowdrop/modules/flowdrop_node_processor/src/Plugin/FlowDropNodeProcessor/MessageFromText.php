<?php

declare(strict_types=1);

namespace Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\flowdrop\Attribute\FlowDropNodeProcessor;
use Drupal\flowdrop\DTO\ParameterBagInterface;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\AbstractFlowDropNodeProcessor;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Message From Text node processor.
 *
 * The string→message adapter: it turns a plain text value and a role into one
 * chat message. Every other message-shaped port in the module consumes a
 * message LIST, and the shipped producers of that shape are all conversation
 * stores (`conversation_buffer`, {@see ConversationNormalize},
 * {@see MessageAssemble}) — so a bare string had nowhere to go. The string
 * producers an author actually has on the canvas (`prompt_template`'s
 * `prompt`, a `text_input`, any `text_processor` output) could not reach the
 * `reason` node's `messages` input at all without hand-building the row in a
 * data node. This node is that missing edge, and nothing more.
 *
 * ROLE-GATED PAIRING ID: `tool_call_id` is attached only to a `tool`-role
 * message. The id is what pairs a tool RESULT to the assistant turn that
 * declared it ({@see \Drupal\flowdrop\DTO\Reason\ToolPairing}); on any other
 * role it names no pairing, no provider reads it, and carrying it through
 * would put a row in the buffer whose id looks answerable and is not.
 *
 * NO TEXT, NO MESSAGE: empty text emits an EMPTY list rather than a row with
 * blank content — the same choice {@see MessageAssemble} makes for an unwired
 * port (contribute nothing, never a placeholder). An empty turn is not a
 * neutral addition: it would satisfy the `reason` node's "no messages to
 * reason over" guard while giving the model nothing, turning an unwired port
 * into a silent inference on an empty prompt. A `tool`-role row with no text
 * is no exception — an unanswered call is ToolPairing's to synthesize, and it
 * does so with a message that says it was interrupted.
 *
 * This node does NOT validate sequence or repair pairing across a list; that
 * is {@see ConversationNormalize}'s job. It emits one well-shaped row — and
 * what "well-shaped" means is declared by the `messages` port shape
 * (`flowdrop_node_type.flowdrop_port_shape.messages`), not by this class.
 *
 * @see \Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor\MessageAssemble
 * @see \Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor\ConversationNormalize
 * @see \Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor\Reason
 *
 * @internal This class is not part of the public API and may change without
 *   notice.
 */
#[FlowDropNodeProcessor(
  id: "message_from_text",
  label: new TranslatableMarkup("Message from Text"),
  description: "Build one chat message from a text value and a role — the string-to-message adapter for agent loops",
  version: "1.0.0"
)]
class MessageFromText extends AbstractFlowDropNodeProcessor {

  /**
   * The roles a provider-sendable message may carry.
   *
   * Closed on purpose: the four roles every shipped reasoner understands. An
   * unrecognised value falls back to `user` rather than travelling to a
   * provider that will reject the whole request — the same "unknown
   * declaration falls through to the default" stance EDGE-5 takes for edge
   * types.
   */
  private const ROLES = ['user', 'assistant', 'system', 'tool'];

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
   *
   * @return array<string, mixed>
   *   The one-element `messages` list and the same row as `message`.
   */
  public function process(ParameterBagInterface $params): array {
    $content = self::coerceContent($params->get('text'));
    if ($content === '') {
      return ['messages' => [], 'message' => []];
    }

    $role = $params->getString('role', 'user');
    $role = in_array($role, self::ROLES, TRUE) ? $role : 'user';

    $message = ['role' => $role, 'content' => $content];

    // See the class docblock: the pairing id belongs to a tool result only.
    if ($role === 'tool') {
      $toolCallId = trim($params->getString('tool_call_id', ''));
      if ($toolCallId !== '') {
        $message['tool_call_id'] = $toolCallId;
      }
    }

    return [
      // The list is the primary port: `messages` is one-way compatible with
      // `array`/`json`, so it wires into every message-list consumer, while a
      // `json` port would wire into none of them.
      'messages' => [$message],
      'message' => $message,
    ];
  }

  /**
   * Coerces an incoming text value to message content.
   *
   * `content` must end up a string — every consumer reads it as prose. The
   * coercion mirrors {@see ConversationNormalize::coerceMessage()} so the two
   * cannot disagree about what a value means: a scalar casts, and a non-scalar
   * (the parts-style `[{type: text, …}]` array a multimodal producer emits) is
   * JSON-serialized rather than blanked, so the structure survives as text.
   * Content that cannot be encoded at all falls back to the empty string,
   * which this node reads as "no message".
   *
   * @param mixed $raw
   *   The raw value on the `text` port.
   *
   * @return string
   *   The message content, or the empty string.
   */
  private static function coerceContent(mixed $raw): string {
    if ($raw === NULL) {
      return '';
    }
    if (is_scalar($raw)) {
      return (string) $raw;
    }
    $encoded = json_encode($raw);
    return $encoded === FALSE ? '' : $encoded;
  }

  /**
   * {@inheritdoc}
   */
  public function getParameterSchema(): array {
    return [
      'type' => 'object',
      'properties' => [
        'text' => [
          'type' => 'string',
          'title' => 'Text',
          'description' => 'The message content. Wire a prompt template, a text input or any string output here. Empty text emits no message at all.',
          'default' => '',
          'format' => 'multiline',
        ],
        'role' => [
          'type' => 'string',
          'title' => 'Role',
          'description' => 'Who the message is from. `user` is the turn a reason node answers; `system` instructions are usually better placed in the reason node\'s own System Prompt.',
          'default' => 'user',
          'enum' => self::ROLES,
        ],
        'tool_call_id' => [
          'type' => 'string',
          'title' => 'Tool Call ID',
          'description' => 'Pairs a tool RESULT to the assistant turn that requested it. Used only when the role is `tool`; ignored otherwise.',
          'default' => '',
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
          'description' => 'A one-element list holding the message — wire it into a reason node, an assemble node or a normalize node. Empty when there is no text.',
          'x-data-type' => 'messages',
        ],
        'message' => [
          'type' => 'object',
          'title' => 'Message',
          'description' => 'The same row as a single object, for consumers that take one message rather than a list. Empty when there is no text.',
        ],
      ],
    ];
  }

}
