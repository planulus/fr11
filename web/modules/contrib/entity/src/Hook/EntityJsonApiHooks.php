<?php

namespace Drupal\entity\Hook;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Session\AccountInterface;
use Drupal\entity\QueryAccess\Condition;
use Drupal\jsonapi\JsonApiFilter;

/**
 * JSON:API hooks for entity module.
 */
class EntityJsonApiHooks {

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
  ) {

  }

  /**
   * Implements hook_jsonapi_entity_filter_access().
   *
   * Controls access to JSON:API filtering for entity types with a query_access
   * handler. Only maps condition groups consisting of "owner" and/or
   * "published" field conditions.
   */
  #[Hook('jsonapi_entity_filter_access')]
  public function jsonapiEntityFilterAccess(EntityTypeInterface $entity_type, AccountInterface $account) {
    if (!$entity_type->hasHandlerClass('query_access')) {
      return [];
    }
    /** @var \Drupal\entity\QueryAccess\QueryAccessHandlerInterface $query_access */
    $query_access = $this->entityTypeManager->getHandler($entity_type->id(), 'query_access');
    $conditions = $query_access->getConditions('view', $account);
    if ($conditions->isAlwaysFalse()) {
      return [];
    }
    $allowed = AccessResult::allowed()->addCacheableDependency($conditions);
    $result = [];
    if ($conditions->count() === 1 || $conditions->getConjunction() === 'OR') {
      $published_key = $entity_type->getKey('published');
      $owner_key = $entity_type->getKey('owner');
      foreach ($conditions->getConditions() as $condition) {
        if (!$condition instanceof Condition) {
          // Nested condition groups imply logic that is too complex to be
          // mapped.
          return [];
        }
        if ($published_key && $condition->getField() === $published_key && $condition->getOperator() === '=' && (string) $condition->getValue() === '1') {
          $result[class_exists(JsonApiFilter::class) ? JsonApiFilter::AMONG_PUBLISHED : JSONAPI_FILTER_AMONG_PUBLISHED] = $allowed;
        }
        elseif ($owner_key && $condition->getField() === $owner_key && $condition->getOperator() === '=' && $condition->getValue() === $account->id()) {
          $result[class_exists(JsonApiFilter::class) ? JsonApiFilter::AMONG_OWN : JSONAPI_FILTER_AMONG_OWN] = $allowed;
        }
        else {
          // Unsupported condition, no access can be granted.
          return [];
        }
      }
    }
    return $result;
  }

}
