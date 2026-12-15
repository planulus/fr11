<?php

declare(strict_types=1);

namespace Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\flowdrop\Attribute\FlowDropNodeProcessor;
use Drupal\flowdrop\DTO\ParameterBagInterface;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\AbstractFlowDropNodeProcessor;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Idea node processor for BPMN-like conceptual flow diagrams.
 *
 * This node type allows users to chain conceptual ideas together without
 * committing to specific implementations. Useful for brainstorming,
 * planning workflows, and creating high-level process diagrams.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
#[FlowDropNodeProcessor(
  id: "idea",
  label: new TranslatableMarkup("Idea"),
  description: "Conceptual idea node for BPMN-like flow diagrams",
  version: "1.1.0"
)]
final class Idea extends AbstractFlowDropNodeProcessor {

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
    // Idea nodes are primarily visual/conceptual.
    // They pass through their configuration as output data.
    return [
      "instanceTitle" => $params->get("instanceTitle", "New Idea"),
      "instanceDescription" => $params->get("instanceDescription", ""),
      "icon" => $params->get("icon", "mdi:lightbulb-outline"),
      "color" => $params->get("color", "#6366f1"),
      "enableLeftPort" => $params->get("enableLeftPort", TRUE),
      "enableRightPort" => $params->get("enableRightPort", TRUE),
      "enableTopPort" => $params->get("enableTopPort", FALSE),
      "enableBottomPort" => $params->get("enableBottomPort", FALSE),
      "message" => "Idea node content available for reference",
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getParameterSchema(): array {
    return [
      "type" => "object",
      "properties" => [
        "instanceTitle" => [
          "type" => "string",
          "title" => "Title",
          "description" => "The main title or name of your idea",
          "default" => "New Idea",
          "x-config-order" => -2,
        ],
        "instanceDescription" => [
          "type" => "string",
          "title" => "Description",
          "description" => "Detailed description of the idea or concept",
          "format" => "multiline",
          "default" => "Describe your idea here...",
          "x-config-order" => -1,
        ],
        "icon" => [
          "type" => "string",
          "title" => "Icon",
          "description" => "Custom icon for the idea (Iconify format, e.g., mdi:brain)",
          "default" => "mdi:lightbulb-outline",
        ],
        "color" => [
          "type" => "string",
          "title" => "Accent Color",
          "description" => "Accent color for visual grouping (hex format)",
          "default" => "#6366f1",
        ],
        "enableLeftPort" => [
          "type" => "boolean",
          "title" => "Enable Left Port",
          "description" => "Show connection port on the left side (input)",
          "default" => TRUE,
        ],
        "enableRightPort" => [
          "type" => "boolean",
          "title" => "Enable Right Port",
          "description" => "Show connection port on the right side (output)",
          "default" => TRUE,
        ],
        "enableTopPort" => [
          "type" => "boolean",
          "title" => "Enable Top Port",
          "description" => "Show connection port on the top (input)",
          "default" => FALSE,
        ],
        "enableBottomPort" => [
          "type" => "boolean",
          "title" => "Enable Bottom Port",
          "description" => "Show connection port on the bottom (output)",
          "default" => FALSE,
        ],
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getOutputSchema(): array {
    // Declaring nothing here is not "this node has no output contract" — it
    // is an exposure hole. Output filtering iterates these properties, and an
    // empty list short-circuits the pass entirely, so every key process()
    // returns is delivered no matter what the node type's `outputs` say. The
    // seven keys below are exactly the non-reserved ones process() emits;
    // instanceTitle and instanceDescription are deliberately absent, being
    // reserved config names that must never become ports.
    return [
      "type" => "object",
      "properties" => [
        "icon" => [
          "type" => "string",
          "description" => "The idea's icon, in Iconify format",
        ],
        "color" => [
          "type" => "string",
          "description" => "The idea's accent color, in hex format",
        ],
        "enableLeftPort" => [
          "type" => "boolean",
          "description" => "Whether the left-side port is shown",
        ],
        "enableRightPort" => [
          "type" => "boolean",
          "description" => "Whether the right-side port is shown",
        ],
        "enableTopPort" => [
          "type" => "boolean",
          "description" => "Whether the top port is shown",
        ],
        "enableBottomPort" => [
          "type" => "boolean",
          "description" => "Whether the bottom port is shown",
        ],
        "message" => [
          "type" => "string",
          "description" => "A constant note that the idea's content is available for reference",
        ],
      ],
    ];
  }

}
