<?php

declare(strict_types=1);

namespace Drupal\flowdrop_chat\Turn\Tool;

use Drupal\Core\Session\AccountInterface;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;

/**
 * The `site_get_node_run` tool: one node's input, output and error in a run.
 *
 * @internal
 */
final class GetNodeRunTool extends AbstractRunTool {

  /**
   * {@inheritdoc}
   */
  public function getName(): string {
    return 'get_node_run';
  }

  /**
   * {@inheritdoc}
   */
  public function getDescription(): string {
    return 'Reads what one node received, produced and failed with in a run of this workflow. Long values are cut and say so. A node in a loop ran several times: `occurrence` picks which (1-based, default the last) and the result says how many there were.' . self::UNTRUSTED;
  }

  /**
   * {@inheritdoc}
   */
  public function getInputSchema(): array {
    return [
      'type' => 'object',
      'properties' => [
        'run_id' => [
          'type' => 'string',
          'description' => 'The id of the run, digits only.',
        ],
        'node_id' => [
          'type' => 'string',
          'description' => 'The id of the node, as site_get_run lists it (for example "text_input.1").',
        ],
        'occurrence' => [
          'type' => 'integer',
          'minimum' => 1,
          'description' => 'Which time the node ran, 1-based; omit for the last.',
        ],
      ],
      'required' => ['run_id', 'node_id'],
      'additionalProperties' => FALSE,
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function execute(array $args, WorkflowDefinitionInterface $workflow, AccountInterface $account): mixed {
    $pipeline = $this->loadRun($args, $workflow, $account);
    $nodeId = $args['node_id'] ?? NULL;
    if (!is_string($nodeId) || trim($nodeId) === '') {
      throw new \RuntimeException('node_id is required: the id of a node, as site_get_run lists it.');
    }
    $occurrence = $args['occurrence'] ?? NULL;
    $node = $this->runs->nodeRun(
      $pipeline,
      trim($nodeId),
      is_int($occurrence) || (is_string($occurrence) && ctype_digit($occurrence)) ? (int) $occurrence : NULL,
    );
    if ($node === NULL) {
      throw new \RuntimeException(sprintf('The node "%s" did not run in this run. site_get_run lists the nodes that did.', trim($nodeId)));
    }
    return $node;
  }

}
