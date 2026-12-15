<?php

declare(strict_types=1);

namespace Drupal\flowdrop\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\flowdrop\Dashboard\DashboardBuilderInterface;
use Drupal\flowdrop\Dashboard\DashboardLayoutRepositoryInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Renders the FlowDrop dashboard pages.
 *
 * Every dashboard page routes here. What appears on a page is not decided by
 * this class but by the sections and cards modules declare, so adding a page
 * means adding a route with a `page` default and declaring sections for it —
 * no change here.
 *
 * @internal This class is not part of the public API and may change without notice.
 *
 * @see \Drupal\flowdrop\Dashboard\DashboardCardInterface
 * @see flowdrop.api.php
 */
final class FlowDropDashboardController extends ControllerBase {

  /**
   * Constructs a FlowDropDashboardController.
   *
   * @param \Drupal\flowdrop\Dashboard\DashboardBuilderInterface $dashboardBuilder
   *   The dashboard builder.
   * @param \Drupal\flowdrop\Dashboard\DashboardLayoutRepositoryInterface $dashboardLayout
   *   The page and section repository.
   */
  public function __construct(
    private readonly DashboardBuilderInterface $dashboardBuilder,
    private readonly DashboardLayoutRepositoryInterface $dashboardLayout,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('flowdrop.dashboard_builder'),
      $container->get('flowdrop.dashboard_layout'),
    );
  }

  /**
   * Renders a dashboard page.
   *
   * @param string $page
   *   The page ID, supplied by the route's defaults.
   *
   * @return array<string, mixed>
   *   A render array for the page.
   */
  public function page(string $page): array {
    return $this->dashboardBuilder->buildPage($page);
  }

  /**
   * Returns the title of a dashboard page.
   *
   * @param string $page
   *   The page ID, supplied by the route's defaults.
   *
   * @return string|\Drupal\Core\StringTranslation\TranslatableMarkup
   *   The declared page title, or an empty string when the page is not
   *   declared. The route's own `_title` remains the fallback.
   */
  public function pageTitle(string $page): string|TranslatableMarkup {
    $definition = $this->dashboardLayout->getPage($page);

    return $definition === NULL ? '' : $definition->title;
  }

}
