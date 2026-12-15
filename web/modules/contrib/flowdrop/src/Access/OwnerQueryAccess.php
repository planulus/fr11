<?php

declare(strict_types=1);

namespace Drupal\flowdrop\Access;

use Drupal\Core\Database\Query\AlterableInterface;
use Drupal\Core\Database\Query\SelectInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\flowdrop\Constants\Permissions;

/**
 * Makes entity list queries honour "view own" for owned FlowDrop entities.
 *
 * An entity query with accessCheck(TRUE) is tagged `<entity_type>_access`,
 * and nothing filters rows until a module alters that tag. Each owning
 * module's query alter hook hands its query to this class, which narrows it
 * to the rows the entity type's access handler would allow for `view`, so
 * admin lists, counts and API listings show only the rows the viewer may
 * view.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
final class OwnerQueryAccess {

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly AccountInterface $currentUser,
  ) {}

  /**
   * Narrows a tagged entity query to the rows the viewer may view.
   *
   * @param \Drupal\Core\Database\Query\AlterableInterface $query
   *   The query tagged `<entity_type>_access`.
   * @param string $entityTypeId
   *   The entity type the query reads.
   * @param string[] $bypassPermissions
   *   Permissions that show every row, besides "administer flowdrop".
   * @param string $viewOwnPermission
   *   The "view own" permission of the entity type.
   */
  public function restrictToViewable(AlterableInterface $query, string $entityTypeId, array $bypassPermissions, string $viewOwnPermission): void {
    if (!$query instanceof SelectInterface) {
      return;
    }

    $account = $query->getMetaData('account');
    if (!$account instanceof AccountInterface) {
      $account = $this->currentUser;
    }

    foreach ([Permissions::ADMINISTER_FLOWDROP, ...$bypassPermissions] as $permission) {
      if ($account->hasPermission($permission)) {
        return;
      }
    }

    $accountId = (int) $account->id();
    // Anonymous (uid 0) is the absence of an identity, never an owner, so it
    // matches no row, as in the access handlers.
    if ($accountId <= 0 || !$account->hasPermission($viewOwnPermission)) {
      $query->alwaysFalse();
      return;
    }

    $ownerKey = $this->entityTypeManager->getDefinition($entityTypeId)->getKey('owner');
    if ($ownerKey === FALSE) {
      $query->alwaysFalse();
      return;
    }
    // The owner is a column of the entity type's base table, which the SQL
    // entity query aliases as "base_table".
    $query->condition('base_table.' . $ownerKey, $accountId);
  }

}
