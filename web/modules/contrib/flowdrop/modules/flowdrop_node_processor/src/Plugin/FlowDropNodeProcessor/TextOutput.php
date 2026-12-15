<?php

declare(strict_types=1);

namespace Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor;

use Drupal\Component\Utility\Unicode;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Component\Serialization\Json;
use Drupal\flowdrop\Attribute\FlowDropNodeProcessor;
use Drupal\flowdrop\DTO\ParameterBagInterface;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\AbstractFlowDropNodeProcessor;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Executor for Text Output nodes.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
#[FlowDropNodeProcessor(
  id: "text_output",
  label: new TranslatableMarkup("Text Output"),
  description: "Basic text output",
  version: "1.0.0"
)]
class TextOutput extends AbstractFlowDropNodeProcessor {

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
    $text = "";

    $textParam = $params->get("text");
    if ($textParam !== NULL && $textParam !== "") {
      $text = $textParam;
    }

    // Convert array to string if necessary.
    if (is_array($text) || is_object($text)) {
      $text = JSON::encode($text);
    }

    // Ensure text is a string.
    $text = is_scalar($text) || $text instanceof \Stringable ? (string) $text : "";

    // Apply max length if configured. Counted in BYTES, not code points:
    // sites are already running against this cap in production and recounting
    // it would silently change what they emit. See getParameterSchema().
    // The cut still has to land on a character boundary: a byte cap that
    // splits a multibyte sequence emits invalid UTF-8, which a utf8mb4 column
    // refuses (MySQL 1366) when the text is stored as a session message.
    // Unicode::truncateBytes() cuts by bytes and backs off to the last
    // complete character, so the output is never longer than the cap and at
    // most 3 bytes shorter.
    $maxLength = $params->getInt("maxLength", 1000);
    if (strlen($text) > $maxLength) {
      $text = Unicode::truncateBytes($text, $maxLength) . "...";
    }

    return [
      "text" => $text,
      "length" => strlen($text),
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getParameterSchema(): array {
    return [
      "type" => "object",
      "properties" => [
        "text" => [
          "type" => "string",
          "title" => "Text Input",
          "description" => "The text to output",
        ],
        "maxLength" => [
          "type" => "integer",
          "title" => "Maximum Length",
          "description" => "Maximum length of output text, in bytes",
          "default" => 1000,
          "minimum" => 1,
        ],
        "format" => [
          "type" => "string",
          "title" => "Text Format",
          "description" => "Text formatting option",
          "default" => "plain",
          "enum" => ["plain", "html", "markdown"],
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
        "text" => [
          "type" => "string",
          "title" => "Text",
          "description" => "The processed text output",
        ],
        "length" => [
          "type" => "integer",
          "title" => "Length",
          "description" => "The length of the output text",
        ],
      ],
    ];
  }

}
