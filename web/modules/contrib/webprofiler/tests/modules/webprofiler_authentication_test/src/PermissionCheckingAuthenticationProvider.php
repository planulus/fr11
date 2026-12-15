<?php

declare(strict_types=1);

namespace Drupal\webprofiler_authentication_test;

use Drupal\Core\Authentication\AuthenticationProviderInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\PermissionCheckerInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Authentication provider that depends on the permission checker.
 *
 * Simple OAuth's provider takes the same service. It never applies.
 */
class PermissionCheckingAuthenticationProvider implements AuthenticationProviderInterface {

  /**
   * Constructs a PermissionCheckingAuthenticationProvider.
   *
   * @param \Drupal\Core\Session\PermissionCheckerInterface $permissionChecker
   *   The permission checker.
   */
  public function __construct(
    protected readonly PermissionCheckerInterface $permissionChecker,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public function applies(Request $request): bool {
    return FALSE;
  }

  /**
   * {@inheritdoc}
   */
  public function authenticate(Request $request): ?AccountInterface {
    return NULL;
  }

}
