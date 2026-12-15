<?php

declare(strict_types=1);

namespace Drupal\flowdrop\Dashboard;

/**
 * Resolves dashboard icon names to SVG markup.
 *
 * Modules declare icons in `MODULE.flowdrop_dashboard_icons.yml` as a flat map
 * of name to a module-relative path:
 *
 * @code
 * workflow: icons/workflow.svg
 * @endcode
 *
 * Cards then reference the name. Keeping the markup in files rather than in PHP
 * means icons are themeable, diffable, and reusable, and it leaves a clean path
 * to core's Icon API later: the SVG files are already what an icon pack needs.
 *
 * @api
 */
interface DashboardIconRepositoryInterface {

  /**
   * Returns the SVG markup for an icon name.
   *
   * Unknown names return NULL rather than throwing: a mistyped icon should cost
   * a missing glyph, not a broken dashboard.
   *
   * @param string $name
   *   The icon name.
   *
   * @return string|null
   *   The SVG markup, or NULL if no module declares that name.
   */
  public function getIcon(string $name): ?string;

  /**
   * Returns every declared icon name.
   *
   * @return list<string>
   *   The icon names, sorted.
   */
  public function getIconNames(): array;

}
