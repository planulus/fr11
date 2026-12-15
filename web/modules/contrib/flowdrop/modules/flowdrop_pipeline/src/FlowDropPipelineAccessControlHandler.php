<?php

declare(strict_types=1);

namespace Drupal\flowdrop_pipeline;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Entity\EntityAccessControlHandler;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\flowdrop\Constants\Permissions as FlowDropPermissions;
use Drupal\user\EntityOwnerInterface;
use Drupal\flowdrop_pipeline\Constants\Permissions;

/**
 * Defines the access control handler for the flowdrop pipeline entity type.
 *
 * Handles permission checks for viewing, editing, and deleting pipelines
 * with support for ownership-based access control.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
final class FlowDropPipelineAccessControlHandler extends EntityAccessControlHandler {

  /**
   * {@inheritdoc}
   */
  protected function checkAccess(EntityInterface $entity, $operation, AccountInterface $account): AccessResultInterface {
    $operation = (string) $operation;

    // Global super-admin bypass.
    if ($account->hasPermission(FlowDropPermissions::ADMINISTER_FLOWDROP)) {
      return AccessResult::allowed()->cachePerPermissions();
    }

    // Entity type admin bypass. An entity type need not declare an admin
    // permission, in which case there is nothing to bypass with.
    $adminPermission = $this->entityType->getAdminPermission();
    if ($adminPermission !== FALSE && $account->hasPermission($adminPermission)) {
      return AccessResult::allowed()->cachePerPermissions();
    }

    if (!$entity instanceof EntityOwnerInterface) {
      return AccessResult::neutral();
    }

    switch ($operation) {
      case 'view':
        if ($account->hasPermission(Permissions::VIEW_ANY)) {
          return AccessResult::allowed()->cachePerPermissions();
        }
        if ($account->hasPermission(Permissions::VIEW_OWN)) {
          $is_owner = self::isRealOwner($entity, $account);
          return AccessResult::allowedIf($is_owner)
            ->cachePerPermissions()
            ->cachePerUser()
            ->addCacheableDependency($entity);
        }
        return AccessResult::forbidden()->cachePerPermissions();

      case 'update':
        if ($account->hasPermission(Permissions::EDIT_ANY)) {
          return AccessResult::allowed()->cachePerPermissions();
        }
        if ($account->hasPermission(Permissions::EDIT_OWN)) {
          $is_owner = self::isRealOwner($entity, $account);
          return AccessResult::allowedIf($is_owner)
            ->cachePerPermissions()
            ->cachePerUser()
            ->addCacheableDependency($entity);
        }
        return AccessResult::forbidden()->cachePerPermissions();

      case 'delete':
        if ($account->hasPermission(Permissions::DELETE_ANY)) {
          return AccessResult::allowed()->cachePerPermissions();
        }
        if ($account->hasPermission(Permissions::DELETE_OWN)) {
          $is_owner = self::isRealOwner($entity, $account);
          return AccessResult::allowedIf($is_owner)
            ->cachePerPermissions()
            ->cachePerUser()
            ->addCacheableDependency($entity);
        }
        return AccessResult::forbidden()->cachePerPermissions();

      default:
        return AccessResult::neutral();
    }
  }

  /**
   * Tells whether the account is the entity's owner, anonymous excluded.
   *
   * @param \Drupal\user\EntityOwnerInterface $entity
   *   The owned entity.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The acting account.
   *
   * @return bool
   *   TRUE when both ids are the same positive uid. Uid 0 (anonymous) is
   *   never an owner: it is the absence of an identity, not one identity
   *   shared by every anonymous visitor.
   */
  private static function isRealOwner(EntityOwnerInterface $entity, AccountInterface $account): bool {
    // Cast both sides: entity keys come back from storage as strings.
    $owner_id = (int) $entity->getOwnerId();
    return $owner_id > 0 && $owner_id === (int) $account->id();
  }

  /**
   * {@inheritdoc}
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The user for which to check access.
   * @param array<string, mixed> $context
   *   An array of key-value pairs to pass additional context when needed.
   * @param string|null $entity_bundle
   *   (optional) The bundle of the entity.
   */
  protected function checkCreateAccess(AccountInterface $account, array $context, $entity_bundle = NULL): AccessResultInterface {
    if ($account->hasPermission(FlowDropPermissions::ADMINISTER_FLOWDROP)) {
      return AccessResult::allowed()->cachePerPermissions();
    }

    return AccessResult::allowedIfHasPermissions(
      $account,
      [Permissions::CREATE, Permissions::ADMINISTER_TYPES],
      'OR'
    );
  }

}
