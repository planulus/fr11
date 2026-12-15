<?php

declare(strict_types=1);

namespace Drupal\webprofiler\Access;

use Drupal\Core\Session\AccessPolicyInterface;
use Drupal\Core\Session\AccessPolicyProcessorInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\CalculatedPermissionsInterface;

/**
 * Wraps the access policy processor.
 */
class AccessPolicyProcessorWrapper implements AccessPolicyProcessorInterface {

  /**
   * AccessPolicyProcessorWrapper constructor.
   *
   * @param \Drupal\Core\Session\AccessPolicyProcessorInterface $accessPolicyProcessor
   *   The access policy processor.
   * @param \Closure(): \Drupal\webprofiler\DataCollector\UserDataCollector $userDataCollector
   *   Returns the user data collector. The collector is built on first use,
   *   because its dependencies, such as authentication providers that check
   *   permissions, need this processor.
   */
  public function __construct(
    private readonly AccessPolicyProcessorInterface $accessPolicyProcessor,
    private readonly \Closure $userDataCollector,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public function addAccessPolicy(AccessPolicyInterface $access_policy): void {
    $this->accessPolicyProcessor->addAccessPolicy($access_policy);
  }

  /**
   * {@inheritdoc}
   */
  public function processAccessPolicies(AccountInterface $account, string $scope = AccessPolicyInterface::SCOPE_DRUPAL): CalculatedPermissionsInterface {
    $calculated_permission = $this->accessPolicyProcessor->processAccessPolicies($account, $scope);

    return new CalculatedPermissionsWrapper($calculated_permission, ($this->userDataCollector)());
  }

}
