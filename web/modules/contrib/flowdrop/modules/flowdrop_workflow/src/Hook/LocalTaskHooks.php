<?php

declare(strict_types=1);

namespace Drupal\flowdrop_workflow\Hook;

use Drupal\Core\Cache\RefinableCacheableDependencyInterface;
use Drupal\Core\Hook\Attribute\Hook;

/**
 * Drops the editor's Doctor task where the editor has its own Doctor.
 *
 * The "Doctor" task is a tab of the workflow's Drupal pages (edit form,
 * pipelines page, the Doctor page itself) and stays one there; it is also the
 * way in when a workflow cannot load in the editor. The editor's navbar lists
 * the tasks of its own task set in the Save menu. Its Problems indicator is
 * the same Doctor in-app (diagnose and remedy endpoints, always offered in
 * 2.x), so the task leaves the editor's own task set instead of sending the
 * user out to an admin page.
 *
 * @internal
 *   This class is not part of the public API and may change without notice.
 */
final class LocalTaskHooks {

  /**
   * The local task plugin id of the Doctor tab.
   */
  private const TASK_ID = 'flowdrop.workflow.doctor.tab';

  /**
   * Removes the Doctor task from the editor's own task set.
   *
   * @param array<string, mixed> $data
   *   The local tasks, keyed by 'tabs' and 'cacheability'.
   * @param string $route_name
   *   The route the tasks are built for.
   * @param \Drupal\Core\Cache\RefinableCacheableDependencyInterface $cacheability
   *   Cacheability metadata of the tasks.
   */
  #[Hook('menu_local_tasks_alter')]
  public function alter(array &$data, string $route_name, RefinableCacheableDependencyInterface &$cacheability): void {
    if ($route_name !== 'flowdrop.workflow.editor') {
      return;
    }
    $levels = $data['tabs'] ?? NULL;
    $tabs = is_array($levels) ? ($levels[0] ?? NULL) : NULL;
    if (!is_array($levels) || !is_array($tabs) || !array_key_exists(self::TASK_ID, $tabs)) {
      return;
    }
    // The in-app Doctor is always offered, so nothing varies the outcome.
    unset($tabs[self::TASK_ID]);
    $levels[0] = $tabs;
    $data['tabs'] = $levels;
  }

}
