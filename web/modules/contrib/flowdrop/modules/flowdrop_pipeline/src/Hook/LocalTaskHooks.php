<?php

declare(strict_types=1);

namespace Drupal\flowdrop_pipeline\Hook;

use Drupal\Core\Cache\RefinableCacheableDependencyInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Hook\Attribute\Hook;

/**
 * Drops the editor's Pipelines task where the editor has its own Runs list.
 *
 * The "Pipelines" task is a tab of the workflow's Drupal pages and stays one
 * there. The editor's navbar lists the tasks of its own task set in the Save
 * menu. Where the site offers Test mode the editor has a Runs list of its own
 * (the pipelines API, with an "Open in admin" link to the Drupal page), so the
 * task leaves the editor's own task set instead of sending the user out. The
 * Runs list lives in Test mode: where the site switched Test mode off it is
 * not reachable and the task stays.
 *
 * @internal
 *   This class is not part of the public API and may change without notice.
 */
final class LocalTaskHooks {

  /**
   * The local task plugin id of the Pipelines tab.
   */
  private const TASK_ID = 'flowdrop.workflow.pipelines.tab';

  public function __construct(
    private readonly ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * Removes the Pipelines task from the editor's own task set.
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
    // The same switch as the editor's (a missing key means on). Read from
    // config by name: this module does not depend on flowdrop_ui_components.
    $config = $this->configFactory->get('flowdrop_ui_components.settings');
    $cacheability->addCacheableDependency($config);
    if (!(bool) ($config->get('test_mode_enabled') ?? TRUE)) {
      return;
    }
    unset($tabs[self::TASK_ID]);
    $levels[0] = $tabs;
    $data['tabs'] = $levels;
  }

}
