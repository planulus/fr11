<?php

declare(strict_types=1);

namespace Drupal\flowdrop_interrupt\Plugin\DashboardCard;

use Drupal\Core\Cache\Cache;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\Query\QueryInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\flowdrop\Plugin\DashboardCard\EntityCollectionCard;
use Drupal\flowdrop_interrupt\Enum\InterruptStatus;
use Drupal\flowdrop_interrupt\Service\InterruptHandlerPluginManager;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Counts the current user's pending human-in-the-loop interrupts.
 *
 * Counts only HITL types — the same set the inbox lists. Operational sentinels
 * (sub-workflow execution, pipeline completion) are resolved by the runtime, so
 * counting them here would make the card disagree with the page it links to.
 *
 * This card lives in flowdrop_interrupt rather than in the base module, which
 * is what lets it inject the handler manager normally instead of reaching for
 * it through \Drupal::service() behind a module-existence check.
 */
final class PendingInterruptCard extends EntityCollectionCard {

  /**
   * Constructs a PendingInterruptCard.
   *
   * @param array<string, mixed> $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Psr\Log\LoggerInterface $logger
   *   The logger channel.
   * @param \Drupal\flowdrop_interrupt\Service\InterruptHandlerPluginManager $handlerManager
   *   The interrupt handler plugin manager.
   * @param \Drupal\Core\Session\AccountInterface $currentUser
   *   The current user.
   */
  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    EntityTypeManagerInterface $entityTypeManager,
    LoggerInterface $logger,
    protected InterruptHandlerPluginManager $handlerManager,
    protected AccountInterface $currentUser,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition, $entityTypeManager, $logger);
  }

  /**
   * {@inheritdoc}
   *
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The service container.
   * @param array<string, mixed> $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   */
  public static function create(
    ContainerInterface $container,
    array $configuration,
    $plugin_id,
    $plugin_definition,
  ): static {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('entity_type.manager'),
      $container->get('logger.channel.flowdrop'),
      $container->get('plugin.manager.flowdrop_interrupt_handler'),
      $container->get('current_user'),
    );
  }

  /**
   * {@inheritdoc}
   */
  protected function countQuery(): ?QueryInterface {
    $hitlTypeIds = $this->handlerManager->getHitlTypeIds();
    if ($hitlTypeIds === []) {
      return NULL;
    }

    $query = parent::countQuery();
    if ($query === NULL) {
      return NULL;
    }

    return $query
      ->condition('uid', (int) $this->currentUser->id())
      ->condition('status', InterruptStatus::Pending->value)
      ->condition('type', $hitlTypeIds, 'IN');
  }

  /**
   * {@inheritdoc}
   */
  public function variant(): string {
    // Anything waiting on a human is worth flagging.
    return ($this->count() ?? 0) > 0 ? 'warning' : parent::variant();
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheContexts(): array {
    // The count is per-user, not merely per-permission-set.
    return Cache::mergeContexts(parent::getCacheContexts(), ['user']);
  }

}
