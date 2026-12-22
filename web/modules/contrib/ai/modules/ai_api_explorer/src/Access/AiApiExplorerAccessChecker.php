<?php

declare(strict_types=1);

namespace Drupal\ai_api_explorer\Access;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Routing\Access\AccessInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\ai_api_explorer\AiApiExplorerPluginManager;
use Psr\Log\LoggerInterface;

/**
 * Checks if passed parameter matches the route configuration.
 */
final class AiApiExplorerAccessChecker implements AccessInterface {

  public function __construct(
    private readonly AiApiExplorerPluginManager $pluginManager,
    private readonly LoggerInterface $logger,
  ) {
  }

  /**
   * Checks the access to Ai API Explorer Forms.
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The logged-in user.
   * @param string|null $plugin_id
   *   The plugin being checked.
   *
   * @return \Drupal\Core\Access\AccessResult
   *   The access result.
   */
  public function access(AccountInterface $account, ?string $plugin_id = NULL): AccessResult {
    try {
      $definition = $this->pluginManager->getDefinition($plugin_id);
      /** @var \Drupal\ai_api_explorer\AiApiExplorerInterface $plugin */
      $plugin = $this->pluginManager->createInstance($plugin_id, $definition);
      // Explorers without a provider explain how to set one up, so access
      // only depends on the account.
      return AccessResult::allowedIf($plugin->hasAccess($account))->cachePerPermissions();
    }
    catch (\Throwable $exception) {
      // The explorers list shows the broken explorer and the reason; its own
      // page is denied rather than a fatal error.
      $this->logger->error('The @explorer explorer could not be loaded: @message', [
        '@explorer' => (string) $plugin_id,
        '@message' => $exception->getMessage(),
      ]);
      return AccessResult::forbidden('The explorer could not be loaded.')->setCacheMaxAge(0);
    }
  }

}
