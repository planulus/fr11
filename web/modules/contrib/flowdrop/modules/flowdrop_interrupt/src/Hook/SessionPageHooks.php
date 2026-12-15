<?php

declare(strict_types=1);

namespace Drupal\flowdrop_interrupt\Hook;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Database\Connection;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\flowdrop\Utility\RunTime;
use Drupal\flowdrop_interrupt\Entity\FlowDropInterruptInterface;
use Drupal\flowdrop_interrupt\Enum\InterruptStatus;
use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;

/**
 * Adds the pending interrupts to the session page.
 *
 * The session page belongs to flowdrop_session, which cannot depend on this
 * module; this module depends on it. So the interrupt card's data is built
 * here, where the interrupt's own access rules apply.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
final class SessionPageHooks {

  public function __construct(
    private readonly Connection $database,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly DateFormatterInterface $dateFormatter,
  ) {}

  /**
   * Implements hook_preprocess_HOOK() for flowdrop_session.
   *
   * Sets `interrupts`: one entry per pending interrupt of the session that
   * the viewer may view, with type, node, message and created. The card is
   * read-only; there is no interrupt page to link to.
   *
   * @param array<string, mixed> $variables
   *   The template variables.
   */
  #[Hook('preprocess_flowdrop_session')]
  public function preprocessSession(array &$variables): void {
    $session = $variables['session'] ?? NULL;
    if (!$session instanceof FlowDropSessionInterface) {
      return;
    }
    $variables['interrupts'] = [];
    $storage = $this->entityTypeManager->getStorage('flowdrop_interrupt');
    $cacheability = CacheableMetadata::createFromRenderArray($variables);
    // A new or resolved interrupt changes the card.
    $cacheability->addCacheTags($storage->getEntityType()->getListCacheTags());

    // The base table is read directly, as the interrupt inbox does: the stored
    // definition of session_id can still name an entity type that is gone, and
    // an entity query would fail resolving it.
    $ids = $this->database->select('flowdrop_interrupt', 'i')
      ->fields('i', ['id'])
      ->condition('i.session_id', $session->id())
      ->condition('i.status', InterruptStatus::Pending->value)
      ->orderBy('i.id')
      ->execute()
      ?->fetchCol() ?? [];
    $ids = array_map('intval', array_filter($ids, 'is_numeric'));

    $items = [];
    foreach ($storage->loadMultiple($ids) as $interrupt) {
      if (!$interrupt instanceof FlowDropInterruptInterface) {
        continue;
      }
      $access = $interrupt->access('view', NULL, TRUE);
      $cacheability->addCacheableDependency($access);
      $cacheability->addCacheableDependency($interrupt);
      if (!$access->isAllowed()) {
        continue;
      }
      $items[] = [
        'type' => $interrupt->getType()->label(),
        'node' => $interrupt->getNodeId(),
        'message' => $interrupt->getMessage(),
        'created' => RunTime::format($this->dateFormatter, $interrupt->getCreatedTime()),
      ];
    }
    $variables['interrupts'] = $items;

    // applyTo() on a scratch array: on $variables it would widen the
    // parameter's declared shape for static analysis.
    $build = [];
    $cacheability->applyTo($build);
    $variables['#cache'] = $build['#cache'];
  }

}
