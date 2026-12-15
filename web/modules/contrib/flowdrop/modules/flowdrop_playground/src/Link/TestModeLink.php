<?php

declare(strict_types=1);

namespace Drupal\flowdrop_playground\Link;

use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Url;
use Drupal\flowdrop_ui_components\Helper\EditorMode;

/**
 * Where the Playground's links to a workflow lead: the editor's Test mode.
 *
 * The standalone Playground page is deprecated (removed in 3.0). What it
 * offered is the editor's Test mode, so every way into "the Playground of this
 * workflow" points there. The editor opens in Test mode from `?mode=test`
 * (see EditorMode).
 *
 * Opening Test mode takes access to the editor route, which is more than
 * viewing a session takes: a caller gets NULL and keeps the standalone page
 * for such a user. The same holds when the site switched Test mode off.
 *
 * @internal
 *   This class is not part of the public API and may change without notice.
 */
final class TestModeLink {

  public function __construct(
    private readonly ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * Whether the site offers Test mode in the editor.
   */
  public function isOffered(): bool {
    return EditorMode::isTestModeEnabled($this->configFactory->get('flowdrop_ui_components.settings'));
  }

  /**
   * The URL of a workflow's editor in Test mode, when the user may open it.
   *
   * @param string $workflowId
   *   The workflow id.
   * @param \Drupal\Core\Access\AccessResultInterface|null $access
   *   Receives the access result of the editor route, when it was checked.
   *
   * @return \Drupal\Core\Url|null
   *   The URL, or NULL when the site does not offer Test mode or the current
   *   user may not open the editor.
   */
  public function forWorkflow(string $workflowId, ?AccessResultInterface &$access = NULL): ?Url {
    $access = NULL;
    if ($workflowId === '' || !$this->isOffered()) {
      return NULL;
    }
    $url = EditorMode::testModeUrl($workflowId);
    $access = $url->access(NULL, TRUE);
    return $access->isAllowed() ? $url : NULL;
  }

  /**
   * The URL that opens a workflow in the editor, Test mode where offered.
   *
   * For the button on the deprecated standalone page: where the site switched
   * Test mode off the button still leads to the editor, in Edit mode.
   *
   * @param string $workflowId
   *   The workflow id.
   *
   * @return \Drupal\Core\Url|null
   *   The URL, or NULL when the current user may not open the editor.
   */
  public function openInEditor(string $workflowId): ?Url {
    if ($workflowId === '') {
      return NULL;
    }
    $url = $this->isOffered()
      ? EditorMode::testModeUrl($workflowId)
      : Url::fromRoute('flowdrop.workflow.editor', ['flowdrop_workflow' => $workflowId]);
    return $url->access() ? $url : NULL;
  }

}
