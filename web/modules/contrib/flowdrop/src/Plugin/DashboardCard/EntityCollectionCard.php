<?php

declare(strict_types=1);

namespace Drupal\flowdrop\Plugin\DashboardCard;

use Drupal\Core\Cache\Cache;
use Drupal\Core\Database\DatabaseExceptionWrapper;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\Query\QueryInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Url;
use Drupal\flowdrop\Dashboard\DashboardCardBase;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * A dashboard card that counts an entity type's collection.
 *
 * Declaring `entity_type` is enough; the collection route, the count, and the
 * cache tags all follow from the entity type definition:
 *
 * @code
 * flowdrop_workflow.workflows:
 *   class: Drupal\flowdrop\Plugin\DashboardCard\EntityCollectionCard
 *   sections: [flowdrop.stats, flowdrop.manage]
 *   entity_type: flowdrop_workflow
 *   title: 'Workflows'
 *   description: 'Create and manage workflow definitions'
 *   icon: workflow
 * @endcode
 *
 * If the entity type is not installed the card reports no URL and drops out
 * of the dashboard, which is how a module that ships an optional entity type
 * avoids needing a module-existence check anywhere.
 *
 * Subclass to count something narrower than "every entity of this type" — see
 * the pending-interrupt card in flowdrop_interrupt.
 */
class EntityCollectionCard extends DashboardCardBase implements ContainerFactoryPluginInterface {

  /**
   * Constructs an EntityCollectionCard.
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
   *   The FlowDrop logger channel.
   */
  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected LoggerInterface $logger,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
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
    );
  }

  /**
   * {@inheritdoc}
   */
  public function url(): ?Url {
    if ($this->entityType() === NULL) {
      return NULL;
    }

    // An explicit route wins: a few collections live at a curated path rather
    // than the entity system's default one.
    $declared = parent::url();
    if ($declared !== NULL) {
      return $declared;
    }

    $entityTypeId = $this->entityTypeId();

    return $entityTypeId === NULL ? NULL : Url::fromRoute('entity.' . $entityTypeId . '.collection');
  }

  /**
   * {@inheritdoc}
   */
  public function count(): ?int {
    $query = $this->countQuery();
    if ($query === NULL) {
      return NULL;
    }

    try {
      return (int) $query->count()->execute();
    }
    catch (DatabaseExceptionWrapper $e) {
      // A missing table means an update hook did not finish. Report no count
      // rather than a confident zero, and leave a trace — the old behaviour
      // rendered "0" and looked healthy.
      $this->logger->warning('Dashboard card @card could not count @entity_type: @message', [
        '@card' => $this->getPluginId(),
        '@entity_type' => (string) $this->entityTypeId(),
        '@message' => $e->getMessage(),
      ]);

      return NULL;
    }
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheTags(): array {
    $entityType = $this->entityType();

    return Cache::mergeTags(
      parent::getCacheTags(),
      $entityType === NULL ? [] : array_values($entityType->getListCacheTags()),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheContexts(): array {
    $entityType = $this->entityType();

    return Cache::mergeContexts(
      parent::getCacheContexts(),
      $entityType === NULL ? [] : array_values($entityType->getListCacheContexts()),
    );
  }

  /**
   * Builds the query whose result becomes the card's count.
   *
   * Override to count a subset. Returning NULL means "no count available",
   * which drops the card from stat sections and the badge from link sections.
   *
   * @return \Drupal\Core\Entity\Query\QueryInterface|null
   *   The query, or NULL.
   */
  protected function countQuery(): ?QueryInterface {
    $entityTypeId = $this->entityTypeId();
    if ($entityTypeId === NULL || $this->entityType() === NULL) {
      return NULL;
    }

    return $this->entityTypeManager
      ->getStorage($entityTypeId)
      ->getQuery()
      ->accessCheck(TRUE);
  }

  /**
   * Returns the declared entity type ID.
   *
   * @return string|null
   *   The entity type ID, or NULL if the card declares none.
   */
  protected function entityTypeId(): ?string {
    $entityTypeId = $this->definition()['entity_type'] ?? NULL;

    return is_string($entityTypeId) && $entityTypeId !== '' ? $entityTypeId : NULL;
  }

  /**
   * Returns the entity type definition, if it is installed.
   *
   * @return \Drupal\Core\Entity\EntityTypeInterface|null
   *   The definition, or NULL when the entity type is not installed.
   */
  protected function entityType(): ?EntityTypeInterface {
    $entityTypeId = $this->entityTypeId();

    return $entityTypeId === NULL
      ? NULL
      : $this->entityTypeManager->getDefinition($entityTypeId, FALSE);
  }

}
