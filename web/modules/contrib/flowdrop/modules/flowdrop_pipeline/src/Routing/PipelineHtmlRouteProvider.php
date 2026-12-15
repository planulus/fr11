<?php

declare(strict_types=1);

namespace Drupal\flowdrop_pipeline\Routing;

use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\Routing\AdminHtmlRouteProvider;
use Symfony\Component\Routing\Route;

/**
 * Titles the pipeline page by its workflow rather than its stored label.
 *
 * The stored label is a UTC timestamp, stamped on purpose so that people can
 * search for it; as a page title it names nothing. The canonical route's title
 * callback is PipelineController::viewTitle().
 *
 * @internal This class is not part of the public API and may change without notice.
 */
final class PipelineHtmlRouteProvider extends AdminHtmlRouteProvider {

  /**
   * {@inheritdoc}
   */
  protected function getCanonicalRoute(EntityTypeInterface $entity_type): ?Route {
    $route = parent::getCanonicalRoute($entity_type);
    $route?->setDefault('_title_callback', '\Drupal\flowdrop_pipeline\Controller\PipelineController::viewTitle');
    return $route;
  }

}
