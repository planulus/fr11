<?php

declare(strict_types=1);

namespace Drupal\flowdrop_runtime;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityViewBuilder;

/**
 * Themes the snapshot page, and only the snapshot page.
 *
 * Core sets `#theme` to the entity type ID for every view mode once the theme
 * hook exists. The `flowdrop_workflow_snapshot` template is the full page, so
 * the other view modes (teaser, a Views row, an embed) keep core's field
 * rendering.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
final class SnapshotViewBuilder extends EntityViewBuilder {

  /**
   * {@inheritdoc}
   *
   * @return array<mixed>
   *   The default build, without `#theme` outside the full view mode.
   */
  protected function getBuildDefaults(EntityInterface $entity, $view_mode): array {
    $build = parent::getBuildDefaults($entity, $view_mode);
    if ($view_mode !== 'full') {
      unset($build['#theme']);
    }
    return $build;
  }

}
