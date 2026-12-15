<?php

declare(strict_types=1);

namespace Drupal\flowdrop_runtime\Routing;

use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\Routing\AdminHtmlRouteProvider;
use Symfony\Component\Routing\Route;

/**
 * Titles the snapshot page by its workflow rather than its stored label.
 *
 * The canonical route's title callback is SnapshotController::viewTitle().
 *
 * @internal This class is not part of the public API and may change without notice.
 */
final class SnapshotHtmlRouteProvider extends AdminHtmlRouteProvider {

  /**
   * {@inheritdoc}
   */
  protected function getCanonicalRoute(EntityTypeInterface $entity_type): ?Route {
    $route = parent::getCanonicalRoute($entity_type);
    $route?->setDefault('_title_callback', '\Drupal\flowdrop_runtime\Controller\SnapshotController::viewTitle');
    return $route;
  }

}
