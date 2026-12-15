<?php

declare(strict_types=1);

namespace Drupal\flowdrop_ai_provider\Routing;

use Drupal\Core\Routing\RouteSubscriberBase;
use Symfony\Component\Routing\RouteCollection;

/**
 * Alters the AI settings overview route to accept sub-permissions.
 *
 * The contrib AI module's parent route (/admin/config/ai) requires the broad
 * "administer ai" permission. This prevents users who only hold granular
 * permissions (e.g. "manage ai prompts") from seeing the overview page and
 * its child links. This subscriber widens the requirement using Drupal's OR
 * syntax so that either permission grants access to the overview page.
 *
 * @internal
 */
final class AiSettingsRouteSubscriber extends RouteSubscriberBase {

  /**
   * {@inheritdoc}
   */
  protected function alterRoutes(RouteCollection $collection): void {
    $route = $collection->get('ai.settings.menu');
    if ($route === NULL) {
      return;
    }

    $current = $route->getRequirement('_permission');
    if ($current === NULL) {
      return;
    }

    // Only alter when the route still uses the original single permission.
    // The '+' operator means OR in Drupal's permission access check.
    if (!str_contains($current, 'manage ai prompts')) {
      $route->setRequirement('_permission', $current . '+manage ai prompts');
    }
  }

}
