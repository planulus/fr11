<?php

declare(strict_types=1);

namespace Drupal\flowdrop_session\Access;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Entity\EntityAccessControlHandler;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\flowdrop\Constants\Permissions as FlowDropPermissions;
use Drupal\flowdrop_session\Constants\Permissions;
use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;

/**
 * Access controller for the Session entity.
 *
 * Handles permission checks for viewing, editing, and deleting sessions
 * with support for ownership-based access control.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
class FlowDropSessionAccessControlHandler extends EntityAccessControlHandler {

  /**
   * {@inheritdoc}
   */
  protected function checkAccess(EntityInterface $entity, mixed $operation, AccountInterface $account): AccessResultInterface {
    $operation = (string) $operation;
    if (!$entity instanceof FlowDropSessionInterface) {
      return AccessResult::neutral();
    }

    // Global super-admin bypass.
    if ($account->hasPermission(FlowDropPermissions::ADMINISTER_FLOWDROP)) {
      return AccessResult::allowed()->cachePerPermissions();
    }

    // Entity type admin bypass.
    if ($account->hasPermission(Permissions::ADMINISTER)) {
      return AccessResult::allowed()->cachePerPermissions();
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

      case 'update':
        if ($account->hasPermission(Permissions::EDIT_ANY)) {
          return AccessResult::allowed()->cachePerPermissions();
        }
        // Ownership alone grants update, WITHOUT requiring "edit own":
        // running a chat turn mutates the session (status, activity,
        // message sequence) and the turn route is gated on `update`, so
        // requiring a separate edit permission here would lock every chat
        // user out of their own conversation. "edit own" therefore stays a
        // valid but no longer necessary grant for the same reach.
        //
        // Anonymous is not an owner: EntityOwnerTrait reports uid 0 for it,
        // so an owner check that accepted 0 would hand every anonymous
        // visitor write access to every anonymous-owned session — one
        // shared conversation, one shared per-user memory bucket. Both
        // sides must be a real, positive uid.
        return AccessResult::allowedIf(self::isRealOwner($entity, $account))
          ->cachePerPermissions()
          ->cachePerUser()
          ->addCacheableDependency($entity);

      case 'delete':
        if ($account->hasPermission(Permissions::DELETE_ANY)) {
          return AccessResult::allowed()->cachePerPermissions();
        }
        if ($account->hasPermission(Permissions::DELETE_OWN)) {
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
   * {@inheritdoc}
   *
   * Ownership alone grants entity `update` because the turn route needs it —
   * but driving a conversation must not include re-homing it. Writing the
   * owner field re-binds the session's per-user memory principal and hands
   * the session (and future turns run under it) to another account, so it
   * stays with the edit-any/administer tier. Every other field keeps the
   * default update reach — deliberately, see the spec registry (MEM-9).
   *
   * @param string $operation
   *   The operation: 'view' or 'edit'.
   * @param \Drupal\Core\Field\FieldDefinitionInterface $field_definition
   *   The field definition.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The acting account.
   * @param \Drupal\Core\Field\FieldItemListInterface<\Drupal\Core\Field\FieldItemInterface>|null $items
   *   The field values, when checking a concrete entity's field.
   */
  protected function checkFieldAccess(mixed $operation, FieldDefinitionInterface $field_definition, AccountInterface $account, ?FieldItemListInterface $items = NULL): AccessResultInterface {
    if ((string) $operation === 'edit' && $field_definition->getName() === 'uid') {
      $may_rehome = $account->hasPermission(FlowDropPermissions::ADMINISTER_FLOWDROP)
        || $account->hasPermission(Permissions::ADMINISTER)
        || $account->hasPermission(Permissions::EDIT_ANY);
      if (!$may_rehome) {
        return AccessResult::forbidden('Only the edit-any/administer tier may change a session owner.')
          ->cachePerPermissions();
      }
    }
    return parent::checkFieldAccess($operation, $field_definition, $account, $items);
  }

  /**
   * Tells whether the account is the session's owner, anonymous excluded.
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionInterface $entity
   *   The session.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The acting account.
   *
   * @return bool
   *   TRUE when both ids are the same positive uid. Uid 0 (anonymous) is
   *   never an owner — it is the absence of an identity, not one identity
   *   shared by every anonymous visitor.
   */
  private static function isRealOwner(FlowDropSessionInterface $entity, AccountInterface $account): bool {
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
  protected function checkCreateAccess(AccountInterface $account, array $context, mixed $entity_bundle = NULL): AccessResultInterface {
    if ($account->hasPermission(FlowDropPermissions::ADMINISTER_FLOWDROP)) {
      return AccessResult::allowed()->cachePerPermissions();
    }

    if ($account->hasPermission(Permissions::ADMINISTER)) {
      return AccessResult::allowed()->cachePerPermissions();
    }

    if ($account->hasPermission(Permissions::CREATE)) {
      return AccessResult::allowed()->cachePerPermissions();
    }

    return AccessResult::forbidden()->cachePerPermissions();
  }

}
