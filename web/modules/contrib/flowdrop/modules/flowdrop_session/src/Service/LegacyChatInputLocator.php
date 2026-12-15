<?php

declare(strict_types=1);

namespace Drupal\flowdrop_session\Service;

use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use Psr\Log\LoggerInterface;

/**
 * Guesses a workflow's chat input node from its node ids.
 *
 * The engine's old rule, kept only as the deprecated fallback for a
 * workflow whose interface declares no chat turn port: TurnInputBuilder
 * sends such a turn's message to the node it finds, and the Playground page
 * shows a chat box when there is one. Removed in 3.0 with the fallback.
 *
 * @deprecated in flowdrop:2.7.0 and is removed from flowdrop:3.0.0. A workflow has no
 *   chat until its Playground settings say so (TurnBindingResolverInterface);
 *   nothing is guessed from node ids.
 *
 * @see https://www.drupal.org/project/flowdrop/issues/3592465
 *
 * @internal This class is not part of the public API and may change without
 *   notice.
 */
final class LegacyChatInputLocator {

  /**
   * Node id fragments that mark a chat input.
   *
   * The trailing dot keeps "chat_input_custom.1" from matching.
   */
  private const array PATTERNS = ['chat_input.', 'text_input.'];

  /**
   * Finds the first node whose instance id looks like a chat input.
   *
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow.
   * @param \Psr\Log\LoggerInterface|null $logger
   *   Told when more than one node matches.
   *
   * @return array<string, mixed>|null
   *   The node array, or NULL when none matches.
   */
  public static function find(WorkflowDefinitionInterface $workflow, ?LoggerInterface $logger = NULL): ?array {
    $matches = [];
    foreach ($workflow->getNodes() as $node) {
      if (!is_array($node) || !isset($node['id'])) {
        continue;
      }
      // The node INSTANCE id (e.g. "chat_input.1"), not its type.
      $nodeInstanceId = strtolower((string) $node['id']);
      foreach (self::PATTERNS as $pattern) {
        if (str_contains($nodeInstanceId, $pattern)) {
          $matches[] = $node;
          break;
        }
      }
    }

    if ($matches === []) {
      return NULL;
    }
    if (count($matches) > 1) {
      $logger?->warning('Multiple ChatInput nodes found in workflow @id, using first', [
        '@id' => $workflow->id(),
      ]);
    }
    return $matches[0];
  }

}
