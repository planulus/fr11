<?php

declare(strict_types=1);

namespace Drupal\flowdrop_write_pressure_test\Hook;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\flowdrop_job\FlowDropJobInterface;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface;
use Drupal\flowdrop_write_pressure_test\SaveLog;

/**
 * Logs every FlowDrop content entity save with its status transition.
 *
 * Presave is the one point every save passes exactly once — after the
 * storage has loaded the stored copy as the original, before any row is
 * written — so the transition logged is the one the save persists. It can
 * also refuse one in-run pipeline save on request
 * (SaveLog::refuseInRunPipelineSave()), which stands in for a process dying
 * just before that save.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
final class SaveLogHooks {

  /**
   * Implements hook_entity_presave().
   */
  #[Hook('entity_presave')]
  public function entityPresave(EntityInterface $entity): void {
    if (!$entity instanceof ContentEntityInterface) {
      return;
    }
    $type = $entity->getEntityTypeId();
    if (!str_starts_with($type, 'flowdrop_') && $type !== 'state_checkpoint') {
      return;
    }
    $new = $entity->isNew();
    $original = $new ? NULL : $entity->getOriginal();
    $from = self::status($original);
    $to = self::status($entity);
    SaveLog::recordSave($type, $new, $from, $to);
    if ($type === 'flowdrop_pipeline' && $from === 'running' && $to === 'running'
      && SaveLog::isRefusedInRunPipelineSave()) {
      throw new \RuntimeException('Refused in-run pipeline save (simulated crash window).');
    }
  }

  /**
   * The status of a job or pipeline; NULL for anything else.
   */
  private static function status(?EntityInterface $entity): ?string {
    return match (TRUE) {
      $entity instanceof FlowDropJobInterface, $entity instanceof FlowDropPipelineRuntimeInterface => $entity->getStatus(),
      default => NULL,
    };
  }

}
