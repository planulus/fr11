<?php

declare(strict_types=1);

namespace Drupal\ai_api_explorer;

use Drupal\ai\AiProviderPluginManager;
use Psr\Log\LoggerInterface;

/**
 * Finds which providers can serve which operation types, provider by provider.
 *
 * The provider manager checks every provider in one loop, so one provider
 * that throws hides the others. This checks each provider on its own and
 * remembers and logs the ones that failed, once per request.
 */
class ExplorerAvailability {

  /**
   * Usable provider labels keyed by operation type and provider ID.
   *
   * @var array<string, array<string, string>>|null
   */
  protected ?array $usable = NULL;

  /**
   * Providers that threw, keyed by ID.
   *
   * Each has the label, the message and the operation types it supports,
   * when it got that far.
   *
   * @var array<string, array{label: string, message: string, operation_types: string[]}>
   */
  protected array $failures = [];

  public function __construct(
    protected AiProviderPluginManager $providerManager,
    protected LoggerInterface $logger,
  ) {
  }

  /**
   * Returns the providers that can serve an operation type right now.
   *
   * @param string $operation_type
   *   The operation type ID.
   *
   * @return string[]
   *   Provider labels keyed by provider ID.
   */
  public function getProviders(string $operation_type): array {
    $this->check();
    return $this->usable[$operation_type] ?? [];
  }

  /**
   * Returns the providers that threw while being checked.
   *
   * @return array
   *   Arrays with the label and the message, keyed by provider ID.
   */
  public function getFailures(): array {
    $this->check();
    return $this->failures;
  }

  /**
   * Checks every provider once.
   */
  protected function check(): void {
    if ($this->usable !== NULL) {
      return;
    }
    $this->usable = [];
    foreach ($this->providerManager->getDefinitions() as $id => $definition) {
      $label = (string) ($definition['label'] ?? $id);
      $supported = [];
      try {
        $provider = $this->providerManager->createInstance($id);
        $supported = $provider->getSupportedOperationTypes();
        foreach ($supported as $operation_type) {
          if ($provider->isUsable($operation_type)) {
            $this->usable[$operation_type][$id] = $label;
          }
        }
      }
      catch (\Throwable $exception) {
        $this->failures[$id] = [
          'label' => $label,
          'message' => $exception->getMessage(),
          'operation_types' => $supported,
        ];
        $this->logger->error('The @provider provider failed while checking which operation types it can serve: @message', [
          '@provider' => $label,
          '@message' => $exception->getMessage(),
        ]);
      }
    }
  }

}
