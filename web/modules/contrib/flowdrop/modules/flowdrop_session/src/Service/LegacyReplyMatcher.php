<?php

declare(strict_types=1);

namespace Drupal\flowdrop_session\Service;

use Drupal\flowdrop\Utility\NodeAnchor;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;

/**
 * Guesses a run's replies from its node types: the deprecated fallback.
 *
 * The engine's old rule, kept in one place for a workflow whose interface
 * declares no chat turn port: every result of a node whose TYPE id contains
 * one of seven fragments is a reply, and its text is the first of seven
 * output keys present (then the first non-metadata key, then the whole
 * output as JSON). A workflow that declares its turn ports gets its replies
 * from its `reply` outputs instead. Removed in 3.0.
 *
 * @deprecated in flowdrop:2.7.0 and is removed from flowdrop:3.0.0. Replies are the
 *   node ports a workflow's Playground settings name
 *   (TurnBindingResolverInterface); nothing is guessed from node types.
 *
 * @see https://www.drupal.org/project/flowdrop/issues/3592465
 *
 * @internal This class is not part of the public API and may change without
 *   notice.
 */
final class LegacyReplyMatcher {

  /**
   * Node type id fragments that mark a chat/text output node.
   */
  private const array OUTPUT_PATTERNS = [
    'chat_output',
    'chatoutput',
    'text_output',
    'textoutput',
    'message_output',
    'chat_message',
    'response_output',
  ];

  /**
   * Output keys read for the reply text, in priority order.
   */
  private const array CONTENT_KEYS = [
    'message',
    'text',
    'output',
    'content',
    'value',
    'result',
    'response',
  ];

  /**
   * The workflow's nodes the rule takes for output nodes.
   *
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow.
   *
   * @return array<string, string>
   *   Node type id (lower case), keyed by node instance id.
   */
  public static function outputNodes(WorkflowDefinitionInterface $workflow): array {
    $outputNodes = [];
    foreach ($workflow->getNodes() as $node) {
      if (!is_array($node) || !isset($node['id'])) {
        continue;
      }
      $nodeTypeId = strtolower(NodeAnchor::readMetadata($node['data']['metadata'] ?? []));
      foreach (self::OUTPUT_PATTERNS as $pattern) {
        if (str_contains($nodeTypeId, $pattern)) {
          $outputNodes[(string) $node['id']] = $nodeTypeId;
          break;
        }
      }
    }
    return $outputNodes;
  }

  /**
   * The text the rule reads from one node output.
   *
   * @param mixed $output
   *   The node output.
   *
   * @return string|null
   *   The text, or NULL when the output carries none.
   */
  public static function content(mixed $output): ?string {
    if (is_string($output)) {
      return $output;
    }
    if (!is_array($output)) {
      return NULL;
    }
    foreach (self::CONTENT_KEYS as $key) {
      if (isset($output[$key])) {
        return self::valueToString($output[$key]);
      }
    }
    // No standard key: the first non-metadata key.
    foreach ($output as $key => $value) {
      if (str_starts_with((string) $key, '_') || $key === 'success' || $key === 'error' || $key === 'format') {
        continue;
      }
      return self::valueToString($value);
    }
    $encoded = json_encode($output, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    return $encoded !== FALSE ? $encoded : NULL;
  }

  /**
   * Converts a value to the reply text.
   *
   * @param mixed $value
   *   The value.
   *
   * @return string
   *   Strings as they are, numbers and booleans spelled out, a list of
   *   strings one per line, other arrays as pretty JSON.
   */
  public static function valueToString(mixed $value): string {
    if (is_string($value)) {
      return $value;
    }
    if (is_numeric($value)) {
      return (string) $value;
    }
    if (is_bool($value)) {
      return $value ? 'true' : 'false';
    }
    if (is_array($value)) {
      if (array_is_list($value) && $value !== [] && is_string($value[0])) {
        return implode("\n", array_map(
          static fn (mixed $item): string => is_scalar($item) || $item instanceof \Stringable ? (string) $item : '',
          $value,
        ));
      }
      $encoded = json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
      return $encoded !== FALSE ? $encoded : sprintf('<unencodable %s>', get_debug_type($value));
    }
    if ($value instanceof \Stringable) {
      return (string) $value;
    }
    // NULL keeps its historical '' rendering; any other leftover type names
    // itself instead of rendering nothing.
    return $value === NULL ? '' : sprintf('<unencodable %s>', get_debug_type($value));
  }

}
