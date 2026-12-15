<?php

declare(strict_types=1);

namespace Drupal\flowdrop_workflow;

use Drupal\Core\Session\AccountInterface;

/**
 * What the current user may do with a workflow, as the payloads publish it.
 *
 * Both read surfaces the editor loads a workflow from — the JSON API
 * (WorkflowsController) and the editor page itself (WorkflowController) —
 * publish the same `can` block, so the answer lives in one place. The values
 * mirror the `_permission` lists of `flowdrop_workflow.api.workflows.update`
 * (save) and `flowdrop_workflow_executor.api.workflow.run` (run) exactly and
 * must move with them if either route's permissions change. They are a
 * preemption hint for the client (the browser-agent tools answer FORBIDDEN
 * before asking the person); the routes stay the authority.
 *
 * @internal
 */
final class WorkflowAffordances {

  /**
   * The `can` block for a user: `['save' => bool, 'run' => bool]`.
   *
   * @return array{save: bool, run: bool}
   *   The affordances.
   */
  public static function forUser(AccountInterface $account): array {
    $admin = $account->hasPermission('administer flowdrop_workflow')
      || $account->hasPermission('administer flowdrop');
    return [
      'save' => $admin || $account->hasPermission('edit flowdrop_workflow'),
      'run' => $admin || $account->hasPermission('execute flowdrop_workflow'),
    ];
  }

}
