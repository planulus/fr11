<?php

declare(strict_types=1);

namespace Drupal\flowdrop_playground\Hook;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Url;
use Drupal\flowdrop_playground\Link\TestModeLink;
use Drupal\flowdrop_playground\PlaygroundSessionMark;
use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;

/**
 * Links from the session pages into the Playground (#3592465).
 *
 * And the "Started in Playground" chip on a marked session's page, which
 * flowdrop_session cannot know about.
 *
 * The session module knows nothing about the Playground: its lists and its
 * page link to the canonical session page only. The Playground adds its own
 * way in, and only for the sessions it created (they carry its mark), so a
 * session that never was a Playground chat is never offered as one. The link
 * shows only to a user who may open the Playground route.
 *
 * The standalone Playground is deprecated (#3592465, removed in 3.0): where
 * the user may open the editor and the site offers Test mode, "Open in
 * Playground" opens the workflow in the editor's Test mode instead. Other
 * users keep the standalone page. The session itself is not passed on yet:
 * Test mode picks up the workflow's test session, not this one.
 *
 * @internal
 *   This class is not part of the public API and may change without notice.
 */
final class SessionLinkHooks {

  use StringTranslationTrait;

  public function __construct(
    private readonly TestModeLink $testModeLink,
  ) {}

  /**
   * Adds "Open in Playground" to the operations of a marked session.
   *
   * The negative weight makes it the primary operation of its row, as it was
   * when flowdrop_session built it.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The entity the operations are for.
   * @param \Drupal\Core\Cache\CacheableMetadata|null $cacheability
   *   Cacheability metadata to add to when the operations vary by context.
   *
   * @return array<string, array<string, mixed>>
   *   The operations to add.
   */
  #[Hook('entity_operation')]
  public function entityOperation(EntityInterface $entity, ?CacheableMetadata $cacheability = NULL): array {
    if (!$entity instanceof FlowDropSessionInterface) {
      return [];
    }
    // Whether the link shows, and where it goes, depends on who is looking
    // and on the site's Test mode switch.
    $varies = new CacheableMetadata();
    $url = $this->playgroundUrl($entity, $varies);
    $cacheability?->addCacheableDependency($varies);
    if ($url === NULL) {
      return [];
    }
    return [
      'playground' => [
        'title' => $this->t('Open in Playground'),
        'weight' => -10,
        'url' => $url,
      ],
    ];
  }

  /**
   * Adds "Started in Playground" and the "Open in Playground" button.
   *
   * Both only on a session the Playground marked. The chip goes after the
   * failure chip, where flowdrop_session puts its own "Started by" chip.
   *
   * @param array<string, mixed> $variables
   *   The template variables of the `flowdrop_session` theme hook.
   */
  #[Hook('preprocess_flowdrop_session')]
  public function preprocessSession(array &$variables): void {
    $session = $variables['session'] ?? NULL;
    if (!$session instanceof FlowDropSessionInterface || !PlaygroundSessionMark::isMarked($session)) {
      return;
    }
    $chips = is_array($variables['run_chips'] ?? NULL) ? array_values($variables['run_chips']) : [];
    $at = isset($chips[0]) && is_array($chips[0]) && !empty($chips[0]['error']) ? 1 : 0;
    array_splice($chips, $at, 0, [['label' => (string) $this->t('Started in Playground')]]);
    $variables['run_chips'] = $chips;

    // Whether the button shows, and where it goes, depends on who is looking
    // and on the site's Test mode switch.
    $cacheability = CacheableMetadata::createFromRenderArray($variables);
    $url = $this->playgroundUrl($session, $cacheability);
    if ($url !== NULL) {
      $actions = is_array($variables['header_actions'] ?? NULL) ? $variables['header_actions'] : [];
      $actions['playground'] = [
        '#type' => 'link',
        '#title' => $this->t('Open in Playground'),
        '#url' => $url,
        '#attributes' => ['class' => ['button', 'button--small']],
      ];
      $variables['header_actions'] = $actions;
    }
    $build = [];
    $cacheability->applyTo($build);
    $variables['#cache'] = $build['#cache'];
  }

  /**
   * Builds the Playground URL of a marked session.
   *
   * The editor's Test mode when the user may open it, else the standalone
   * page, which is deprecated but still there until 3.0.
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionInterface $session
   *   The session.
   * @param \Drupal\Core\Cache\CacheableMetadata $cacheability
   *   Receives what the answer varies by: the access results that were checked
   *   and the UI settings that switch Test mode.
   *
   * @return \Drupal\Core\Url|null
   *   The URL, or NULL when the session is not marked, its workflow is gone
   *   or the current user may not open any Playground route.
   */
  private function playgroundUrl(FlowDropSessionInterface $session, CacheableMetadata $cacheability): ?Url {
    $workflowId = $session->getWorkflowId();
    if (!PlaygroundSessionMark::isMarked($session) || $workflowId === '' || $session->getWorkflow() === NULL) {
      return NULL;
    }
    $cacheability->addCacheTags(['config:flowdrop_ui_components.settings']);
    $testMode = $this->testModeLink->forWorkflow($workflowId, $editorAccess);
    if ($editorAccess !== NULL) {
      $cacheability->addCacheableDependency($editorAccess);
    }
    if ($testMode !== NULL) {
      return $testMode;
    }
    $url = Url::fromRoute('flowdrop_playground.workflow.session.page', [
      'flowdrop_workflow' => $workflowId,
      'flowdrop_session' => $session->id(),
    ]);
    $access = $url->access(NULL, TRUE);
    $cacheability->addCacheableDependency($access);
    return $access->isAllowed() ? $url : NULL;
  }

}
