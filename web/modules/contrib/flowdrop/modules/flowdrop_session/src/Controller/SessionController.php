<?php

declare(strict_types=1);

namespace Drupal\flowdrop_session\Controller;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Controller\ControllerBase;
use Drupal\flowdrop\Utility\RunPresenter;
use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;

/**
 * Controller for the session page.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
final class SessionController extends ControllerBase {

  /**
   * Title callback for the session page.
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionInterface $flowdrop_session
   *   The session.
   *
   * @return array<mixed>
   *   The title as a render array: the workflow label, or "Session <id>" when
   *   the workflow is gone or the viewer may not view it. The stored session
   *   name is never the title.
   */
  public function viewTitle(FlowDropSessionInterface $flowdrop_session): array {
    $cacheability = new CacheableMetadata();
    $cacheability->addCacheableDependency($flowdrop_session);
    $workflow = $flowdrop_session->getWorkflow();
    $label = RunPresenter::workflowLabel($workflow, $cacheability);
    $title = ['#plain_text' => $label ?? (string) $this->t('Session #@id', ['@id' => $flowdrop_session->id() ?? ''])];
    $cacheability->applyTo($title);
    return $title;
  }

}
