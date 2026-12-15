<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_memory\Unit\Plugin\FlowDropNodeProcessor;

use Drupal\flowdrop_memory\Plugin\FlowDropNodeProcessor\ScopeResolutionTrait;
use Psr\Log\LoggerInterface;

/**
 * A minimal ScopeResolutionTrait consumer exposing its protected methods.
 *
 * A named class rather than an anonymous one so the test can declare the
 * property's type and reach these methods through it.
 *
 * @see \Drupal\Tests\flowdrop_memory\Unit\Plugin\FlowDropNodeProcessor\ScopeResolutionTraitTest
 */
final class ScopeResolutionTraitConsumer {

  use ScopeResolutionTrait;

  /**
   * Public wrapper for the protected resolveScopeId method.
   *
   * @param string $scope
   *   The memory scope name.
   *
   * @return string|null
   *   The resolved scope ID, or NULL when the scope refuses to resolve.
   */
  public function resolve(string $scope): ?string {
    return $this->resolveScopeId($scope);
  }

  /**
   * Public wrapper for the protected logScopeRefusal method.
   *
   * @param \Psr\Log\LoggerInterface $logger
   *   The logger to warn on.
   * @param string $scope
   *   The refused scope name.
   * @param string $operation
   *   The skipped operation.
   */
  public function logRefusal(LoggerInterface $logger, string $scope, string $operation): void {
    $this->logScopeRefusal($logger, $scope, $operation);
  }

}
