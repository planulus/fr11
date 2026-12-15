<?php

declare(strict_types=1);

namespace Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\flowdrop\Attribute\FlowDropNodeProcessor;
use Drupal\flowdrop\DTO\ParameterBagInterface;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\AbstractFlowDropNodeProcessor;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\HasSideEffectsInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Executor for Messenger nodes.
 *
 * Displays messages using Drupal's messenger service. Supports status,
 * warning, and error message types.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
#[FlowDropNodeProcessor(
  id: "messenger",
  label: new TranslatableMarkup("Messenger"),
  description: "Display messages using Drupal's messenger service",
  version: "1.0.0"
)]
class Messenger extends AbstractFlowDropNodeProcessor implements HasSideEffectsInterface {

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
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
    );
  }

  /**
   * {@inheritdoc}
   */
  public function process(ParameterBagInterface $params): array {
    // Get message text.
    $message = $params->get("message", "");

    // Convert message to string if it's not already.
    if (!is_string($message)) {
      if (is_numeric($message)) {
        $message = (string) $message;
      }
      elseif (is_array($message) || is_object($message)) {
        // Encoding fails on unrepresentable input (recursion, NAN); name the
        // type rather than displaying an empty message.
        $encoded = json_encode($message, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        $message = $encoded !== FALSE ? $encoded : sprintf("<unencodable %s>", get_debug_type($message));
      }
      else {
        // Remaining types are bool/null (resources have no representation).
        $message = is_scalar($message) ? (string) $message : "";
      }
    }

    // Get message type, default to "status".
    $type = $params->getString("type", "status");

    // Display the message using the appropriate messenger method.
    switch ($type) {
      case "warning":
        $this->messenger()->addWarning($message);
        break;

      case "error":
        $this->messenger()->addError($message);
        break;

      case "status":
      default:
        $this->messenger()->addStatus($message);
        break;
    }

    // Return output indicating the message was displayed.
    return [
      "message" => $message,
      "type" => $type,
      "displayed" => TRUE,
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getParameterSchema(): array {
    return [
      "type" => "object",
      "properties" => [
        "message" => [
          "type" => "string",
          "title" => "Message",
          "description" => "The message text to display",
          "required" => TRUE,
        ],
        "type" => [
          "type" => "string",
          "title" => "Message Type",
          "description" => "The type of message to display",
          "default" => "status",
          "enum" => ["status", "warning", "error"],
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
        "message" => [
          "type" => "string",
          "description" => "The message that was displayed",
        ],
        "type" => [
          "type" => "string",
          "description" => "The message type that was used",
        ],
        "displayed" => [
          "type" => "boolean",
          "description" => "Whether the message was successfully displayed",
        ],
      ],
    ];
  }

}
