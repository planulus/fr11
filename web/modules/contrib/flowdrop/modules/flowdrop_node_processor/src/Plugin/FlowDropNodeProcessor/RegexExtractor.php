<?php

declare(strict_types=1);

namespace Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\flowdrop\Attribute\FlowDropNodeProcessor;
use Drupal\flowdrop\DTO\ParameterBagInterface;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\AbstractFlowDropNodeProcessor;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Executor for Regex Extractor nodes.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
#[FlowDropNodeProcessor(
  id: "regex_extractor",
  label: new TranslatableMarkup("Regex Extractor"),
  description: "Extract data using regular expressions",
  version: "1.0.0"
)]
class RegexExtractor extends AbstractFlowDropNodeProcessor {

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
    $pattern = $params->get("pattern", "");
    if (!is_string($pattern)) {
      $pattern = is_scalar($pattern) ? (string) $pattern : "";
    }
    $flags = $params->get("flags", "");
    if (!is_string($flags)) {
      $flags = is_scalar($flags) ? (string) $flags : "";
    }
    $matchAll = $params->get("matchAll", FALSE);
    $text = $params->get("text") ?: "";
    if (!is_string($text)) {
      $text = is_scalar($text) ? (string) $text : "";
    }

    $matches = [];
    $error = NULL;
    if (!empty($pattern) && !empty($text)) {
      $regex = "/" . $pattern . "/" . $flags;

      // Use a reduced backtrack limit to prevent ReDoS. The ceiling is the
      // LOWER of the host's limit and this class's own, so a host that has
      // already tightened the bound keeps its choice — but a host value of 0
      // or a negative number is not a bound at all: PCRE reads a negative
      // limit as UNLIMITED, and min() handed that straight back, switching
      // off the one guard between a pathological pattern and a request that
      // never returns. The host's value is also restored as the RAW string it
      // was read as: round-tripping it through (int) would write back any
      // value the cast does not reproduce ALTERED, leaving every later preg_*
      // call in the request under a limit this node invented.
      $previousLimit = (string) ini_get("pcre.backtrack_limit");
      $hostLimit = (int) $previousLimit;
      ini_set("pcre.backtrack_limit", (string) ($hostLimit > 0 ? min($hostLimit, 100000) : 100000));

      try {
        if ($matchAll) {
          $result = @preg_match_all($regex, $text, $matches, PREG_SET_ORDER);
        }
        else {
          $result = @preg_match($regex, $text, $matches);
        }

        if ($result === FALSE) {
          $pcreError = preg_last_error();
          $matches = [];
          $error = match ($pcreError) {
            PREG_BACKTRACK_LIMIT_ERROR => "Regex backtrack limit exceeded. Simplify the pattern or reduce input size.",
            PREG_RECURSION_LIMIT_ERROR => "Regex recursion limit exceeded.",
            PREG_INTERNAL_ERROR => "Internal regex error occurred.",
            default => "Regex execution failed.",
          };
        }
      }
      finally {
        ini_set("pcre.backtrack_limit", $previousLimit);
      }
    }

    $output = [
      "matches" => $matches,
      "pattern" => $pattern,
      "flags" => $flags,
      "match_all" => $matchAll,
      "total_matches" => count($matches),
    ];

    if ($error !== NULL) {
      $output["error"] = $error;
    }

    return $output;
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
          "title" => "Text",
          "description" => "The text to extract from",
        ],
        "pattern" => [
          "type" => "string",
          "title" => "Pattern",
          "description" => "The regex pattern to match",
          "default" => "",
        ],
        "flags" => [
          "type" => "string",
          "title" => "Flags",
          "description" => "Regex flags (i, m, s, x, etc.)",
          "default" => "",
        ],
        "matchAll" => [
          "type" => "boolean",
          "title" => "Match All",
          "description" => "Whether to match all occurrences",
          "default" => FALSE,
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
        "matches" => [
          "type" => "array",
          "description" => "The regex matches",
        ],
        "pattern" => [
          "type" => "string",
          "description" => "The regex pattern used",
        ],
        "flags" => [
          "type" => "string",
          "description" => "The regex flags used",
        ],
        "match_all" => [
          "type" => "boolean",
          "description" => "Whether to match all occurrences",
        ],
        "total_matches" => [
          "type" => "integer",
          "description" => "The total number of matches",
        ],
      ],
    ];
  }

}
