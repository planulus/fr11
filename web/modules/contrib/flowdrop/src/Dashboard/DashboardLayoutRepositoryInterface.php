<?php

declare(strict_types=1);

namespace Drupal\flowdrop\Dashboard;

/**
 * Provides the declared dashboard pages and sections.
 *
 * @api
 */
interface DashboardLayoutRepositoryInterface {

  /**
   * Returns every declared page, keyed by ID.
   *
   * @return array<string, \Drupal\flowdrop\Dashboard\DashboardPage>
   *   The pages.
   */
  public function getPages(): array;

  /**
   * Returns a single page.
   *
   * @param string $pageId
   *   The page ID.
   *
   * @return \Drupal\flowdrop\Dashboard\DashboardPage|null
   *   The page, or NULL if no module declares it.
   */
  public function getPage(string $pageId): ?DashboardPage;

  /**
   * Returns the sections of a page, sorted by weight.
   *
   * @param string $pageId
   *   The page ID.
   *
   * @return array<string, \Drupal\flowdrop\Dashboard\DashboardSection>
   *   The sections, keyed by ID, ordered by weight.
   */
  public function getSectionsForPage(string $pageId): array;

}
