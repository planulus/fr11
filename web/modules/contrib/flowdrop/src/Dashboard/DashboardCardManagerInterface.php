<?php

declare(strict_types=1);

namespace Drupal\flowdrop\Dashboard;

use Drupal\Component\Plugin\PluginManagerInterface;

/**
 * Interface for the dashboard card plugin manager.
 *
 * @api
 */
interface DashboardCardManagerInterface extends PluginManagerInterface {

  /**
   * Returns the cards belonging to a section, sorted by weight.
   *
   * Availability and access are not evaluated here — that is the builder's job,
   * because both carry cacheability that has to be bubbled into the page.
   *
   * @param string $sectionId
   *   The section ID.
   *
   * @return array<string, \Drupal\flowdrop\Dashboard\DashboardCardInterface>
   *   Card instances keyed by plugin ID, ordered by weight.
   */
  public function getCardsForSection(string $sectionId): array;

}
