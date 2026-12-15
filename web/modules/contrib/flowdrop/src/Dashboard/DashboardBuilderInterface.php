<?php

declare(strict_types=1);

namespace Drupal\flowdrop\Dashboard;

/**
 * Builds FlowDrop dashboard pages.
 *
 * @api
 */
interface DashboardBuilderInterface {

  /**
   * Builds the render array for a dashboard page.
   *
   * Unknown page IDs build an empty page rather than failing: a route may
   * outlive the module that declared its sections.
   *
   * @param string $pageId
   *   The page ID.
   *
   * @return array<string, mixed>
   *   The render array, carrying the merged cacheability of every card and
   *   section consulted.
   */
  public function buildPage(string $pageId): array;

}
