<?php

declare(strict_types=1);

namespace Drupal\flowdrop_interrupt\Access;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Entity\EntityAccessControlHandler;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\flowdrop\Constants\Permissions as FlowDropPermissions;
use Drupal\flowdrop_interrupt\Constants\Permissions;
use Drupal\user\EntityOwnerInterface;

/**
 * Access control handler for FlowDrop Interrupt entities.
 *
 * Handles permission checks for viewing, resolving, and cancelling interrupts
 * with support for ownership-based access control.
 *
 * @internal
 *   This class is not part of the public API and may change without notice.
 */
class FlowDropInterruptAccessControlHandler extends EntityAccessControlHandler {

  /**
   * {@inheritdoc}
   */
  protected function checkAccess(EntityInterface $entity, $operation, AccountInterface $account): AccessResultInterface {
    $operation = (string) $operation;

    // Global super-admin bypass.
    if ($account->hasPermission(FlowDropPermissions::ADMINISTER_FLOWDROP)) {
      return AccessResult::allowed()->cachePerPermissions();
    }

    // Entity type admin bypass.
    if ($account->hasPermission(Permissions::ADMINISTER)) {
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
          return AccessResult::allowedIf(self::isRealOwner($entity, $account))
            ->cachePerPermissions()
            ->cachePerUser()
            ->addCacheableDependency($entity);
        }
        return AccessResult::forbidden()->cachePerPermissions();

      case 'resolve':
        if ($account->hasPermission(Permissions::RESOLVE_ANY)) {
          return AccessResult::allowed()->cachePerPermissions();
        }
        if ($account->hasPermission(Permissions::RESOLVE_OWN)) {
          return AccessResult::allowedIf(self::isRealOwner($entity, $account))
            ->cachePerPermissions()
            ->cachePerUser()
            ->addCacheableDependency($entity);
        }
        return AccessResult::forbidden()->cachePerPermissions();

      case 'cancel':
        if ($account->hasPermission(Permissions::CANCEL_ANY)) {
          return AccessResult::allowed()->cachePerPermissions();
        }
        if ($account->hasPermission(Permissions::CANCEL_OWN)) {
          return AccessResult::allowedIf(self::isRealOwner($entity, $account))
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
   * Tells whether the account is the interrupt's owner, anonymous excluded.
   *
   * @param \Drupal\user\EntityOwnerInterface $entity
   *   The interrupt.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The acting account.
   *
   * @return bool
   *   TRUE when both ids are the same positive uid. Uid 0 (anonymous) is
   *   never an owner — it is the absence of an identity, not one identity
   *   shared by every anonymous visitor.
   */
  private static function isRealOwner(EntityOwnerInterface $entity, AccountInterface $account): bool {
    // Cast both sides: entity keys come back from storage as strings (the
    // MySQL driver stringifies fetches), so a strict comparison without
    // the cast denies every owner.
    $owner_id = (int) $entity->getOwnerId();
    $account_id = (int) $account->id();
    return $owner_id > 0 && $owner_id === $account_id;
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

    return AccessResult::allowedIfHasPermission($account, Permissions::ADMINISTER);
  }

}
