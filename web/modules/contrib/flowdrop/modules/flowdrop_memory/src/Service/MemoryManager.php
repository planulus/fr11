<?php

declare(strict_types=1);

namespace Drupal\flowdrop_memory\Service;

use Drupal\Component\Serialization\Json;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\flowdrop_memory\Exception\MemoryBackendException;
use Drupal\flowdrop_memory\Plugin\MemoryBackend\MemoryBackendInterface;
use Psr\Log\LoggerInterface;

/**
 * Central service for reading and writing workflow memory.
 *
 * Resolves the active backend by the explicit backend ID passed by the caller
 * (typically from a node processor parameter configured by the site admin).
 * Backend instances are cached per backend ID within the request.
 *
 * Inject this service into node processors and custom services that need
 * access to workflow memory:
 *
 * @code
 * public function __construct(private readonly MemoryManager $memory) {}
 *
 * $this->memory->set('pipeline', $pipelineId, 'counter', 42, NULL, 'entity');
 * $value = $this->memory->get('pipeline', $pipelineId, 'counter', 0, 'entity');
 * @endcode
 *
 * @api
 */
class MemoryManager {

  /**
   * Default maximum allowed size for a serialized value in bytes (1 MB).
   *
   * This is the published default only. The effective limit is read from
   * `flowdrop_memory.settings:max_value_bytes` (falling back to this
   * constant when absent) and can be overridden per backend at
   * `flowdrop_memory.settings:backend_config.<backendId>.max_value_bytes`.
   * Use `getMaxValueBytes()` to resolve the effective limit rather than
   * comparing against this constant directly.
   */
  const MAX_VALUE_BYTES = 1_048_576;

  /**
   * Cache of instantiated backend instances, keyed by backend plugin ID.
   *
   * @var array<string, \Drupal\flowdrop_memory\Plugin\MemoryBackend\MemoryBackendInterface>
   */
  private array $backendCache = [];

  /**
   * Tracks which malformed config keys have already been warned about.
   *
   * Keyed by the dotted config key (e.g. `max_value_bytes`,
   * `backend_config.entity.max_value_bytes`). The resolution is deliberately
   * NOT memoised — see getMaxValueBytes() — so a misconfigured value would
   * otherwise log once per memory write, which on a busy pipeline run means
   * hundreds of identical lines. One warning per key per request is enough to
   * tell the operator, and the next request warns again while the config is
   * still wrong.
   *
   * @var array<string, true>
   */
  private array $warnedConfigKeys = [];

  /**
   * Constructs a new MemoryManager.
   *
   * @param \Drupal\flowdrop_memory\Service\MemoryBackendPluginManager $pluginManager
   *   The memory backend plugin manager.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory (used for backend-specific configuration only).
   * @param \Psr\Log\LoggerInterface $logger
   *   The flowdrop_memory logger channel.
   */
  public function __construct(
    private readonly MemoryBackendPluginManager $pluginManager,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly LoggerInterface $logger,
  ) {}

  /**
   * Returns the backend instance for a given backend plugin ID.
   *
   * Backend-specific configuration (e.g. cache bin for the cached backend)
   * is read from flowdrop_memory.settings → backend_config.<backendId>.
   *
   * @param string $backendId
   *   The memory backend plugin ID (e.g. 'static', 'cached', 'entity').
   *
   * @return \Drupal\flowdrop_memory\Plugin\MemoryBackend\MemoryBackendInterface
   *   The resolved and instantiated backend plugin.
   */
  public function getBackend(string $backendId = 'static'): MemoryBackendInterface {
    if (isset($this->backendCache[$backendId])) {
      return $this->backendCache[$backendId];
    }

    $config = $this->configFactory->get('flowdrop_memory.settings');
    $backendConfig = [];
    $raw = $config->get('backend_config.' . $backendId);
    if (is_array($raw)) {
      foreach ($raw as $key => $value) {
        $backendConfig[(string) $key] = $value;
      }
    }
    $backend = $this->pluginManager->createInstance($backendId, $backendConfig);
    $this->backendCache[$backendId] = $backend;

    return $backend;
  }

  /**
   * Returns the effective maximum serialized value size in bytes.
   *
   * Resolves `flowdrop_memory.settings:max_value_bytes` (falling back to
   * `self::MAX_VALUE_BYTES` when the key is absent), then, when a backend ID
   * is given, applies a per-backend override from
   * `backend_config.<backendId>.max_value_bytes` if one is set. Callers that
   * want to trim or roll a value before writing it — rather than discovering
   * the ceiling via `MemoryBackendException` — should call this first.
   *
   * @param string|null $backendId
   *   The memory backend plugin ID to resolve a per-backend override for, or
   *   NULL to return only the flat setting.
   *
   * @return int
   *   The effective maximum serialized value size, in bytes.
   */
  public function getMaxValueBytes(?string $backendId = NULL): int {
    // Deliberately not memoised. `ConfigFactory::get()` is itself statically
    // cached and invalidates correctly on save, which is what every other
    // config-reading service in this module relies on; memoising the derived
    // int on this service as well would buy one array lookup per write and
    // cost a ConfigEvents::SAVE subscriber to invalidate it, plus a caching
    // pattern that exists nowhere else in this codebase.
    return $backendId === NULL
      ? $this->resolveFlatMaxValueBytes()
      : $this->resolveMaxValueBytesForBackend($backendId);
  }

  /**
   * Resolves the flat `max_value_bytes` setting, with no backend override.
   *
   * @return int
   *   The effective maximum serialized value size, in bytes.
   */
  private function resolveFlatMaxValueBytes(): int {
    $config = $this->configFactory->get('flowdrop_memory.settings');
    return $this->readConfiguredBytes($config->get('max_value_bytes'), 'max_value_bytes')
      ?? self::MAX_VALUE_BYTES;
  }

  /**
   * Resolves the effective limit for one backend, override included.
   *
   * @param string $backendId
   *   The memory backend plugin ID.
   *
   * @return int
   *   The effective maximum serialized value size, in bytes.
   */
  private function resolveMaxValueBytesForBackend(string $backendId): int {
    $config = $this->configFactory->get('flowdrop_memory.settings');
    $limit = $this->readConfiguredBytes($config->get('max_value_bytes'), 'max_value_bytes')
      ?? self::MAX_VALUE_BYTES;

    $overrideKey = 'backend_config.' . $backendId . '.max_value_bytes';
    $override = $this->readConfiguredBytes($config->get($overrideKey), $overrideKey);
    if ($override !== NULL) {
      $limit = $override;
    }

    return $limit;
  }

  /**
   * Reads one config value as a byte count, warning once if it is unusable.
   *
   * A `settings.php` override is not schema-validated, so a stored value can
   * be present but the wrong shape — a numeric string from an environment
   * variable, or outright garbage. A present-but-unusable value is treated
   * like the retention mode `slim` was: silently falling back to a safe
   * default is worse than being loud about it, because the site keeps
   * running but not with the operator's intended setting. Rather than
   * hard-failing every memory write over a misconfigured integer — which
   * would be worse than the bug it guards, since this runs on a path that
   * already throws `MemoryBackendException` for oversized values — a numeric
   * string is accepted (an int is the common case; `is_numeric` also covers
   * a config value round-tripped through YAML/env as a string), and only a
   * genuinely unusable value (non-numeric, present) is warned about and
   * dropped to NULL for the caller to default.
   *
   * @param mixed $value
   *   The raw config value.
   * @param string $configKey
   *   The dotted config key, for the warning and to dedupe repeats.
   *
   * @return int|null
   *   The value as an int, or NULL if absent or unusable.
   */
  private function readConfiguredBytes(mixed $value, string $configKey): ?int {
    if (is_int($value)) {
      return $value;
    }
    if (is_numeric($value)) {
      return (int) $value;
    }
    if ($value !== NULL && !isset($this->warnedConfigKeys[$configKey])) {
      $this->warnedConfigKeys[$configKey] = TRUE;
      $this->logger->warning(
        'flowdrop_memory.settings:@key is set but is not a usable integer (%type given); falling back to the default.',
        ['@key' => $configKey, '%type' => get_debug_type($value)],
      );
    }
    return NULL;
  }

  /**
   * Retrieves a value from memory.
   *
   * @param string $scope
   *   The memory scope.
   * @param string $scope_id
   *   The scope identifier.
   * @param string $key
   *   The memory key.
   * @param mixed $default
   *   Default value if the key does not exist.
   * @param string $backendId
   *   The memory backend plugin ID to use.
   *
   * @return mixed
   *   The stored value or $default.
   */
  public function get(string $scope, string $scope_id, string $key, mixed $default = NULL, string $backendId = 'static'): mixed {
    return $this->getBackend($backendId)->get($scope, $scope_id, $key, $default);
  }

  /**
   * Stores a value in memory.
   *
   * @param string $scope
   *   The memory scope.
   * @param string $scope_id
   *   The scope identifier.
   * @param string $key
   *   The memory key.
   * @param mixed $value
   *   The value to store. Must be JSON-serializable and under the effective
   *   limit returned by getMaxValueBytes($backendId).
   * @param int|null $ttl
   *   Time-to-live in seconds, or NULL for no expiry.
   * @param string $backendId
   *   The memory backend plugin ID to use.
   *
   * @throws \Drupal\flowdrop_memory\Exception\MemoryBackendException
   *   If the serialized value exceeds the effective limit.
   */
  public function set(string $scope, string $scope_id, string $key, mixed $value, ?int $ttl = NULL, string $backendId = 'static'): void {
    try {
      $serialized = Json::encode($value);
    }
    catch (\Throwable $e) {
      throw new MemoryBackendException(sprintf(
        'Memory value for key "%s" in scope "%s" could not be serialized to JSON: %s',
        $key,
        $scope,
        $e->getMessage(),
      ), 0, $e);
    }
    $maxBytes = $this->getMaxValueBytes($backendId);
    if (strlen($serialized) > $maxBytes) {
      throw new MemoryBackendException(sprintf(
        'Memory value for key "%s" in scope "%s" exceeds the maximum allowed size of %d bytes (%d bytes given).',
        $key,
        $scope,
        $maxBytes,
        strlen($serialized),
      ));
    }
    $this->getBackend($backendId)->set($scope, $scope_id, $key, $value, $ttl);
  }

  /**
   * Deletes a value from memory.
   *
   * @param string $scope
   *   The memory scope.
   * @param string $scope_id
   *   The scope identifier.
   * @param string $key
   *   The memory key to delete.
   * @param string $backendId
   *   The memory backend plugin ID to use.
   */
  public function delete(string $scope, string $scope_id, string $key, string $backendId = 'static'): void {
    $this->getBackend($backendId)->delete($scope, $scope_id, $key);
  }

  /**
   * Checks whether a key exists in memory.
   *
   * @param string $scope
   *   The memory scope.
   * @param string $scope_id
   *   The scope identifier.
   * @param string $key
   *   The memory key.
   * @param string $backendId
   *   The memory backend plugin ID to use.
   *
   * @return bool
   *   TRUE if the key exists and has not expired.
   */
  public function has(string $scope, string $scope_id, string $key, string $backendId = 'static'): bool {
    return $this->getBackend($backendId)->has($scope, $scope_id, $key);
  }

  /**
   * Lists all keys for a given scope.
   *
   * @param string $scope
   *   The memory scope.
   * @param string $scope_id
   *   The scope identifier.
   * @param string $backendId
   *   The memory backend plugin ID to use.
   *
   * @return array<string>
   *   Array of key names.
   */
  public function keys(string $scope, string $scope_id, string $backendId = 'static'): array {
    return $this->getBackend($backendId)->keys($scope, $scope_id);
  }

  /**
   * Deletes all keys for a given scope.
   *
   * @param string $scope
   *   The memory scope.
   * @param string $scope_id
   *   The scope identifier.
   * @param string $backendId
   *   The memory backend plugin ID to use.
   */
  public function clearScope(string $scope, string $scope_id, string $backendId = 'static'): void {
    $this->getBackend($backendId)->clearScope($scope, $scope_id);
  }

}
