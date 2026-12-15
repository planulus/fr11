<?php

declare(strict_types=1);

namespace Drupal\flowdrop_session\Routing;

use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\Routing\AdminHtmlRouteProvider;
use Symfony\Component\Routing\Route;

/**
 * Titles the session page by its workflow rather than its stored name.
 *
 * The stored name is whatever the session was created with (often a thread
 * name such as "playground_session_1072") and names nothing a reader knows.
 * The canonical route's title callback is SessionController::viewTitle().
 *
 * @internal This class is not part of the public API and may change without notice.
 */
final class SessionHtmlRouteProvider extends AdminHtmlRouteProvider {

  /**
   * {@inheritdoc}
   */
  protected function getCanonicalRoute(EntityTypeInterface $entity_type): ?Route {
    $route = parent::getCanonicalRoute($entity_type);
    $route?->setDefault('_title_callback', '\Drupal\flowdrop_session\Controller\SessionController::viewTitle');
    return $route;
  }

}
