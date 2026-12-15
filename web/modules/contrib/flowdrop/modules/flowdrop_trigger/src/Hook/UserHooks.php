<?php

declare(strict_types=1);

namespace Drupal\flowdrop_trigger\Hook;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Session\AccountInterface;
use Drupal\flowdrop_trigger\Service\TriggerManagerInterface;
use Drupal\user\UserInterface;

/**
 * Implements user hooks for FlowDrop ecosystem.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
class UserHooks {

  /**
   * Constructs a new UserHooks object.
   */
  public function __construct(
    readonly protected TriggerManagerInterface $triggerEvent,
    readonly protected EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * Implements hook_user_login().
   */
  #[Hook('user_login')]
  public function userLogin(UserInterface $account): void {
    $this->triggerEvent->processEvent('user.login', $account);
  }

  /**
   * Implements hook_user_logout().
   */
  #[Hook('user_logout')]
  public function userLogout(AccountInterface $account): void {
    $user = $this
      ->entityTypeManager
      ->getStorage('user')
      ->load($account->id());
    if ($user !== NULL) {
      $this->triggerEvent->processEvent('user.logout', $user);
    }
  }

  /**
   * Implements hook_user_cancel().
   *
   * @param array<string, mixed> $edit
   *   The array of form values submitted by the user.
   * @param \Drupal\user\UserInterface $account
   *   The user object on which the operation is performed.
   * @param string $method
   *   A string identifying which cancellation method to use.
   */
  #[Hook('user_cancel')]
  public function userCancel(array $edit, UserInterface $account, string $method): void {
    $this->triggerEvent->processEvent('user.cancel', $account);
  }

}
