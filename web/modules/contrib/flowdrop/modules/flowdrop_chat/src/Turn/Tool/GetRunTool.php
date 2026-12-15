<?php

declare(strict_types=1);

namespace Drupal\flowdrop_chat\Turn\Tool;

use Drupal\Core\Session\AccountInterface;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;

/**
 * The `site_get_run` tool: one run of this workflow, in a bounded summary.
 *
 * Inputs, the workflow version the run ran on and the nodes edited since,
 * status, the failing node and its error, the node list, outputs and the last
 * chat turns. Every value comes from SessionRunReader, which cuts long values
 * and says so; the chat service caps the whole result again.
 *
 * @internal
 */
final class GetRunTool extends AbstractRunTool {

  /**
   * {@inheritdoc}
   */
  public function getName(): string {
    return 'get_run';
  }

  /**
   * {@inheritdoc}
   */
  public function getDescription(): string {
    return 'Reads one test run of this workflow: its status, the inputs it started with, the workflow version it ran on and which nodes were edited since (`changedSince`; `known` false means the run predates version stamps), the failing node and its error, the nodes that ran, the outputs and the last chat turns. Long values are cut and say so. Use it to answer "why did this run fail" or "what did it do"; call site_get_node_run for one node\'s full input and output.' . self::UNTRUSTED;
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
          'description' => 'The id of the run, digits only (the user attached it to the message).',
        ],
      ],
      'required' => ['run_id'],
      'additionalProperties' => FALSE,
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function execute(array $args, WorkflowDefinitionInterface $workflow, AccountInterface $account): mixed {
    return $this->runs->detail($this->loadRun($args, $workflow, $account), $workflow);
  }

}
