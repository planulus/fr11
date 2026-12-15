<?php

declare(strict_types=1);

namespace Drupal\flowdrop_runtime\Hook;

use Drupal\Core\Entity\Display\EntityViewDisplayInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Hook\Attribute\Hook;

/**
 * Entity hook implementations for the flowdrop_runtime module.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
final class EntityHooks {

  /**
   * Implements hook_ENTITY_TYPE_view_alter() for flowdrop_workflow_snapshot.
   *
   * Core titles an entity page by the rendered label field whenever the build
   * has one, and that title wins over the route's title callback. The stored
   * label is not a title (SnapshotController::viewTitle() uses the workflow),
   * so the field is dropped from the full build and the callback decides.
   * Other view modes keep it.
   *
   * @param array<string, mixed> $build
   *   The render array of the entity view.
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The snapshot.
   * @param \Drupal\Core\Entity\Display\EntityViewDisplayInterface $display
   *   The view display in use.
   */
  #[Hook('flowdrop_workflow_snapshot_view_alter')]
  public function snapshotViewAlter(array &$build, EntityInterface $entity, EntityViewDisplayInterface $display): void {
    if (($build['#view_mode'] ?? NULL) === 'full') {
      unset($build['label']);
    }
  }

}
