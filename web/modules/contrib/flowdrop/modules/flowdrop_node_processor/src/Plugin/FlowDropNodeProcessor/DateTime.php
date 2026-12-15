<?php

declare(strict_types=1);

namespace Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\flowdrop\Attribute\FlowDropNodeProcessor;
use Drupal\flowdrop\DTO\ParameterBagInterface;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\AbstractFlowDropNodeProcessor;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Executor for DateTime nodes.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
#[FlowDropNodeProcessor(
  id: "date_time",
  label: new TranslatableMarkup("Date Time"),
  description: "Date and time operations",
  version: "1.0.0"
)]
class DateTime extends AbstractFlowDropNodeProcessor {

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
    $format = $params->getString("format", "Y-m-d H:i:s");
    $timezone = $params->getString("timezone", "UTC");
    $operation = $params->get("operation", "current");

    try {
      $now = new \DateTime("now", new \DateTimeZone($timezone));
    }
    catch (\Exception $exception) {
      // \DateTimeZone rejects an unrecognised identifier with a plain
      // \Exception, which is not a \RuntimeException and so escapes the
      // error-edge channel and fails the whole run instead of taking the
      // edge. A mistyped timezone is ordinary bad config, so signal it the
      // way every other processor signals bad input.
      throw new \RuntimeException(sprintf('Unknown timezone "%s".', $timezone), 0, $exception);
    }

    $result = "";
    switch ($operation) {
      case "current":
        $result = $now->format($format);
        break;

      case "timestamp":
        $result = $now->getTimestamp();
        break;

      case "iso":
        $result = $now->format("c");
        break;

      case "unix":
        $result = time();
        break;
    }

    return [
      "datetime" => $result,
      "timestamp" => $now->getTimestamp(),
      "format" => $format,
      "timezone" => $timezone,
      "operation" => $operation,
      "iso" => $now->format("c"),
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getParameterSchema(): array {
    return [
      "type" => "object",
      "properties" => [
        "datetime" => [
          "type" => "string",
          "title" => "DateTime",
          "description" => "Optional datetime input to process",
        ],
        "operation" => [
          "type" => "string",
          "title" => "Operation",
          "description" => "DateTime operation",
          "default" => "current",
          "enum" => [
            "current",
            "timestamp",
            "iso",
            "unix",
          ],
        ],
        "format" => [
          "type" => "string",
          "title" => "Format",
          "description" => "PHP date format string",
          "default" => "Y-m-d H:i:s",
        ],
        "timezone" => [
          "type" => "string",
          "title" => "Timezone",
          "description" => "Timezone to use",
          "default" => "UTC",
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
        "datetime" => [
          "type" => "string",
          "description" => "The formatted datetime",
        ],
        "timestamp" => [
          "type" => "integer",
          "description" => "The Unix timestamp",
        ],
        "format" => [
          "type" => "string",
          "description" => "The format used",
        ],
        "timezone" => [
          "type" => "string",
          "description" => "The timezone used",
        ],
        "operation" => [
          "type" => "string",
          "description" => "The operation performed",
        ],
        "iso" => [
          "type" => "string",
          "description" => "ISO 8601 formatted datetime",
        ],
      ],
    ];
  }

}
