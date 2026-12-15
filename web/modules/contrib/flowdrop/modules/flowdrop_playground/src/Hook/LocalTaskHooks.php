<?php

declare(strict_types=1);

namespace Drupal\flowdrop_playground\Hook;

use Drupal\Core\Cache\RefinableCacheableDependencyInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Url;
use Drupal\flowdrop_playground\Link\TestModeLink;

/**
 * Drops the editor's Playground task where Test mode replaces it (#3592465).
 *
 * The "Playground Sessions" task is a tab of the workflow's Drupal pages and
 * keeps pointing at the sessions list there. The editor shows the same task
 * in its navbar. Where the site offers Test mode the editor has its own
 * Edit | Test switch (the Playground lives there now; the standalone page is
 * deprecated and removed in 3.0), so the task leaves the editor's own task
 * set instead of duplicating the switch. Where Test mode is off, or the user
 * may not open the editor, the task stays.
 *
 * @internal
 *   This class is not part of the public API and may change without notice.
 */
final class LocalTaskHooks {

  /**
   * The local task plugin id of the Playground tab.
   */
  private const TASK_ID = 'flowdrop_playground.workflow.editor.playground';

  public function __construct(
    private readonly TestModeLink $testModeLink,
  ) {}

  /**
   * Removes the Playground task from the editor's own task set.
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
    $task = is_array($tabs) ? ($tabs[self::TASK_ID] ?? NULL) : NULL;
    $link = is_array($task) ? ($task['#link'] ?? NULL) : NULL;
    $current = is_array($link) ? ($link['url'] ?? NULL) : NULL;
    if (!is_array($levels) || !is_array($tabs) || !is_array($task) || !is_array($link) || !$current instanceof Url) {
      return;
    }
    $cacheability->addCacheTags(['config:flowdrop_ui_components.settings']);
    $workflowId = $current->getRouteParameters()['flowdrop_workflow'] ?? '';
    $access = NULL;
    $url = is_string($workflowId) ? $this->testModeLink->forWorkflow($workflowId, $access) : NULL;
    if ($access !== NULL) {
      $cacheability->addCacheableDependency($access);
    }
    if ($url === NULL) {
      return;
    }
    // The editor's Edit | Test switch is the way into Test mode, so a "Test
    // mode" entry in the Tasks group would only duplicate it.
    unset($tabs[self::TASK_ID]);
    $levels[0] = $tabs;
    $data['tabs'] = $levels;
  }

}
