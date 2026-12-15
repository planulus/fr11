<?php

declare(strict_types=1);

namespace Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\flowdrop\Attribute\FlowDropNodeProcessor;
use Drupal\flowdrop\DTO\ParameterBagInterface;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\AbstractFlowDropNodeProcessor;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\DynamicPortTrait;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Message Assemble node processor.
 *
 * Exposes several user-defined `messages`-typed input ports and flattens
 * their incoming values into one ordered `messages` output. Declared port
 * order is message order: each connected port contributes its list in turn,
 * so wiring a `memory_read` first and a fresh `role`/`content` turn second
 * assembles "history, then the new turn" in one node.
 *
 * This is deliberately the OPPOSITE of {@see MergeNode}'s array mode for
 * unconnected ports: Merge keeps a NULL placeholder so array indices stay
 * aligned to port declaration order (arity is the point). Here a port
 * contributes MESSAGES, not a positional slot — an unwired port has no
 * messages to contribute, so it adds nothing at all; a NULL placeholder would
 * corrupt the assembled list with a non-message entry.
 *
 * A connected port's value is accepted two ways:
 * - a list of message-shaped arrays (each appended in order), or
 * - a single message object (a bare `{role, ...}` array) — wrapped as a
 *   one-element list.
 *
 * A bare STRING on a port is not message-shaped and is dropped, deliberately —
 * a port here contributes messages, and guessing a role for a loose string is
 * the caller's decision, not this node's. {@see MessageFromText} is where that
 * decision is made explicit; wire it between a text producer and a port here.
 *
 * This node does NOT validate or repair message shape (accept both flat and
 * buffer-shaped rows, heal tool pairing, etc.) — that is
 * {@see ConversationNormalize}'s job. Wire this node's output into it when the
 * assembled list needs to be provider-sendable.
 *
 * @see \Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor\ConversationNormalize
 * @see \Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor\MessageFromText
 * @see \Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor\MergeNode
 *
 * @internal This class is not part of the public API and may change without
 *   notice.
 */
#[FlowDropNodeProcessor(
  id: "message_assemble",
  label: new TranslatableMarkup("Assemble Messages"),
  description: "Combine several message-list inputs into one ordered list, in declared port order",
  version: "1.0.0"
)]
class MessageAssemble extends AbstractFlowDropNodeProcessor {
  use DynamicPortTrait;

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
   *   A single "messages" key holding the flattened, declared-order list.
   */
  public function process(ParameterBagInterface $params): array {
    [$inputDefs] = $this->extractDynamicPortDefs($params);
    // No dynamic outputs: this node has a single static "messages" output.
    $this->validatePortNames($inputDefs, []);
    $values = $this->collectDynamicInputValues($params);

    $messages = [];
    foreach ($inputDefs as $def) {
      if (!is_array($def)) {
        continue;
      }
      $name = $def["name"] ?? "";
      if (!is_string($name) || $name === "") {
        continue;
      }

      $value = $values[$name] ?? NULL;
      // Unwired/NULL ports contribute NOTHING — no placeholder, unlike Merge.
      if ($value === NULL) {
        continue;
      }

      if (is_array($value)) {
        if (array_is_list($value)) {
          // A list of message-shaped rows: append each array element.
          foreach ($value as $item) {
            if (is_array($item)) {
              $messages[] = $item;
            }
          }
        }
        else {
          // A single message object (associative array, e.g. {role: ...}).
          $messages[] = $value;
        }
      }
      // A non-array, non-NULL value (e.g. a bare string) is not
      // message-shaped and is dropped rather than corrupting the list.
    }

    return ["messages" => $messages];
  }

  /**
   * {@inheritdoc}
   */
  public function getParameterSchema(): array {
    return [
      "type" => "object",
      "properties" => [
        // Inputs only — the single output port is static (see getOutputSchema).
        ...$this->buildDynamicInputsSchema(),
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
          "title" => "Messages",
          "description" => "The flattened list of messages, in declared input-port order.",
          "x-data-type" => "messages",
        ],
      ],
    ];
  }

}
