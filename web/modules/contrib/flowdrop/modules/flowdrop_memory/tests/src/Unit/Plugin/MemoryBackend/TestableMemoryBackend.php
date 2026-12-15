<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_memory\Unit\Plugin\MemoryBackend;

use Drupal\flowdrop_memory\Plugin\MemoryBackend\AbstractMemoryBackend;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * A concrete AbstractMemoryBackend exposing its protected key builders.
 *
 * The storage operations are inert: this double exists only to reach the key
 * building helpers on the abstract base. It is a named class rather than an
 * anonymous one so the test can declare the property's type and reach these
 * methods through it.
 *
 * @see \Drupal\Tests\flowdrop_memory\Unit\Plugin\MemoryBackend\AbstractMemoryBackendTest
 */
final class TestableMemoryBackend extends AbstractMemoryBackend {

  /**
   * {@inheritdoc}
   */
  public function get(string $scope, string $scope_id, string $key, mixed $default = NULL): mixed {
    return $default;
  }

  /**
   * {@inheritdoc}
   */
  public function set(string $scope, string $scope_id, string $key, mixed $value, ?int $ttl = NULL): void {}

  /**
   * {@inheritdoc}
   */
  public function delete(string $scope, string $scope_id, string $key): void {}

  /**
   * {@inheritdoc}
   */
  public function has(string $scope, string $scope_id, string $key): bool {
    return FALSE;
  }

  /**
   * {@inheritdoc}
   */
  public function keys(string $scope, string $scope_id): array {
    return [];
  }

  /**
   * {@inheritdoc}
   */
  public function clearScope(string $scope, string $scope_id): void {}

  /**
   * {@inheritdoc}
   *
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The service container.
   * @param array<string, mixed> $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    return new static($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * Public wrapper for the protected buildStorageKey method.
   *
   * @param string $scope
   *   The memory scope name.
   * @param string $scope_id
   *   The scope ID.
   * @param string $key
   *   The memory key.
   *
   * @return string
   *   The fully qualified storage key.
   */
  public function publicBuildStorageKey(string $scope, string $scope_id, string $key): string {
    return $this->buildStorageKey($scope, $scope_id, $key);
  }

  /**
   * Public wrapper for the protected buildScopePrefix method.
   *
   * @param string $scope
   *   The memory scope name.
   * @param string $scope_id
   *   The scope ID.
   *
   * @return string
   *   The scope prefix shared by every key in that scope.
   */
  public function publicBuildScopePrefix(string $scope, string $scope_id): string {
    return $this->buildScopePrefix($scope, $scope_id);
  }

}
