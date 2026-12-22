<?php

declare(strict_types=1);

namespace Drupal\ai_api_explorer\Access;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Entity\EntityAccessControlHandler;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\ai_api_explorer\Entity\ExplorerRunInterface;

/**
 * Access to explorer runs: only the owner, while they may use the explorers.
 */
final class ExplorerRunAccessControlHandler extends EntityAccessControlHandler {

  /**
   * {@inheritdoc}
   */
  protected function checkAccess(EntityInterface $entity, $operation, AccountInterface $account): AccessResultInterface {
    assert($entity instanceof ExplorerRunInterface);
    if ($account->hasPermission('administer ai api explorer') && $operation === 'delete') {
      return AccessResult::allowed()->cachePerPermissions();
    }
    // Every anonymous visitor is user 0, so a run can never be theirs.
    return AccessResult::allowedIf($account->isAuthenticated() && $account->hasPermission('access ai prompt') && (int) $entity->getOwnerId() === (int) $account->id())
      ->cachePerPermissions()
      ->cachePerUser()
      ->addCacheableDependency($entity);
  }

  /**
   * {@inheritdoc}
   */
  protected function checkCreateAccess(AccountInterface $account, array $context, $entity_bundle = NULL): AccessResultInterface {
    return AccessResult::allowedIf($account->isAuthenticated() && $account->hasPermission('access ai prompt'))->cachePerPermissions();
  }

}
