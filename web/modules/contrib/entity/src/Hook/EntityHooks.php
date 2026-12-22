<?php

namespace Drupal\entity\Hook;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\entity\BundlePlugin\BundlePluginProvider;
use Drupal\entity\QueryAccess\ViewsQueryAlter;
use Drupal\views\Plugin\views\query\Sql;
use Drupal\views\Plugin\views\query\QueryPluginBase;
use Drupal\views\ViewExecutable;
use Drupal\entity\QueryAccess\EntityQueryAlter;
use Drupal\Core\Database\Query\SelectInterface;
use Drupal\Core\Database\Query\AlterableInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\Sql\SqlEntityStorageInterface;
use Drupal\Core\Config\Entity\ConfigEntityInterface;
use Drupal\entity\BundlePlugin\BundlePluginHandler;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Hook\Attribute\Hook;

/**
 * Hook implementations for entity.
 */
class EntityHooks {

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected BundlePluginProvider $bundlePluginProvider,
  ) {

  }

  /**
   * Implements hook_entity_operation().
   */
  #[Hook('entity_operation')]
  public function entityOperation(EntityInterface $entity, CacheableMetadata $cacheability = new CacheableMetadata()): array {
    $operations = [];
    $entity_type = $entity->getEntityType();
    if ($entity_type->hasLinkTemplate('duplicate-form')) {
      $access = $entity->access('duplicate', NULL, TRUE);
      $cacheability->addCacheableDependency($access);
      if ($access->isAllowed()) {
        $operations['duplicate'] = [
          'title' => t('Duplicate'),
          'weight' => 40,
          'url' => $entity->toUrl('duplicate-form'),
        ];
      }
    }
    return $operations;
  }

  /**
   * Implements hook_entity_type_build().
   */
  #[Hook('entity_type_build')]
  public function entityTypeBuild(array &$entity_types) {
    foreach ($entity_types as $entity_type) {
      if ($entity_type->get('bundle_plugin_type')) {
        if (!$entity_type->hasKey('bundle')) {
          throw new \LogicException(sprintf('The %s entity type uses a bundle plugin type but has no bundle key.', $entity_type->id()));
        }
        if (!$entity_type->hasHandlerClass('bundle_plugin')) {
          $entity_type->setHandlerClass('bundle_plugin', BundlePluginHandler::class);
        }
      }
    }
  }

  /**
   * Implements hook_entity_type_alter().
   */
  #[Hook('entity_type_alter')]
  public function entityTypeAlter(array &$entity_types) {
    /** @var \Drupal\Core\Entity\EntityTypeInterface[] $entity_types */
    foreach ($entity_types as $entity_type_id => $entity_type) {
      // Sets a default query_access handler for all entity types that have
      // none.
      if (!$entity_type->hasHandlerClass('query_access')) {
        // Query access does not apply to config entities.
        if (!$entity_type->entityClassImplements(ConfigEntityInterface::class)) {
          // Query access only works for SQL storages.
          if (is_subclass_of($entity_type->getStorageClass(), SqlEntityStorageInterface::class)) {
            $entity_type->setHandlerClass('query_access', 'Drupal\entity\QueryAccess\EventOnlyQueryAccessHandler');
          }
        }
      }
    }
  }

  /**
   * Implements hook_entity_bundle_info().
   */
  #[Hook('entity_bundle_info')]
  public function entityBundleInfo() {
    $bundles = [];
    foreach ($this->bundlePluginProvider->getBundlePluginEntityTypes() as $entity_type) {
      /** @var \Drupal\entity\BundlePlugin\BundlePluginHandler $bundle_handler */
      $bundle_handler = $this->entityTypeManager->getHandler($entity_type->id(), 'bundle_plugin');
      $bundles[$entity_type->id()] = $bundle_handler->getBundleInfo();
    }
    return $bundles;
  }

  /**
   * Implements hook_entity_field_storage_info().
   */
  #[Hook('entity_field_storage_info')]
  public function entityFieldStorageInfo(EntityTypeInterface $entity_type) {
    if ($entity_type->hasHandlerClass('bundle_plugin')) {
      /** @var \Drupal\entity\BundlePlugin\BundlePluginHandler $bundle_handler */
      $bundle_handler = $this->entityTypeManager->getHandler($entity_type->id(), 'bundle_plugin');
      return $bundle_handler->getFieldStorageDefinitions();
    }
  }

  /**
   * Implements hook_entity_bundle_field_info().
   */
  #[Hook('entity_bundle_field_info')]
  public function entityBundleFieldInfo(EntityTypeInterface $entity_type, $bundle) {
    if ($entity_type->hasHandlerClass('bundle_plugin')) {
      /** @var \Drupal\entity\BundlePlugin\BundlePluginHandler $bundle_handler */
      $bundle_handler = $this->entityTypeManager->getHandler($entity_type->id(), 'bundle_plugin');
      return $bundle_handler->getFieldDefinitions($bundle);
    }
  }

  /**
   * Implements hook_query_TAG_alter().
   */
  #[Hook('query_entity_query_alter')]
  public function queryEntityQueryAlter(AlterableInterface $query) {
    if (!$query instanceof SelectInterface) {
      return;
    }
    $entity_type_id = $query->getMetaData('entity_type');
    if ($query->hasTag($entity_type_id . '_access')) {
      $entity_type = $this->entityTypeManager->getDefinition($entity_type_id);
      // @phpstan-ignore globalDrupalDependencyInjection.useDependencyInjection
      \Drupal::service('class_resolver')->getInstanceFromDefinition(EntityQueryAlter::class)->alter($query, $entity_type);
    }
  }

  /**
   * Implements hook_views_query_alter().
   */
  #[Hook('views_query_alter')]
  public function viewsQueryAlter(ViewExecutable $view, QueryPluginBase $query) {
    if ($query instanceof Sql && empty($query->options['disable_sql_rewrite'])) {
      // @phpstan-ignore globalDrupalDependencyInjection.useDependencyInjection
      \Drupal::service('class_resolver')->getInstanceFromDefinition(ViewsQueryAlter::class)->alter($query, $view);
    }
  }

}
