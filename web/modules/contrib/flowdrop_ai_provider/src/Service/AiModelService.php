<?php

declare(strict_types=1);

namespace Drupal\flowdrop_ai_provider\Service;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\ai\AiProviderPluginManager;
use Drupal\ai\Utility\PseudoOperationTypes;

/**
 * Service for managing AI models.
 */
class AiModelService {

  /**
   * The logger factory.
   *
   * @var \Drupal\Core\Logger\LoggerChannelFactoryInterface
   */
  protected LoggerChannelFactoryInterface $loggerFactory;

  /**
   * The AI provider plugin manager.
   *
   * @var \Drupal\ai\AiProviderPluginManager
   */
  protected AiProviderPluginManager $aiProviderManager;

  /**
   * In-memory cache keyed by operation_type:capabilities_hash.
   *
   * @var array
   */
  protected array $modelCache = [];

  /**
   * Drupal persistent cache backend.
   *
   * @var \Drupal\Core\Cache\CacheBackendInterface
   */
  protected CacheBackendInterface $cache;

  /**
   * Cache lifetime for model lists, in seconds (1 hour).
   *
   * Bounds how long a stale model list can survive when the change that
   * invalidates it isn't visible to any cache tag — see the set() call in
   * getModelsForOperationType().
   */
  protected const MODEL_CACHE_TTL = 3600;

  public function __construct(
    LoggerChannelFactoryInterface $logger_factory,
    AiProviderPluginManager $ai_provider_manager,
    CacheBackendInterface $cache,
  ) {
    $this->loggerFactory = $logger_factory;
    $this->aiProviderManager = $ai_provider_manager;
    $this->cache = $cache;
  }

  /**
   * Get all available AI models for a specific operation type.
   *
   * @param string $operation_type
   *   The operation type (e.g., 'chat', 'text_to_speech', 'embeddings').
   * @param array $capabilities
   *   Optional capabilities to filter by.
   *
   * @return array
   *   Array of available AI models.
   */
  public function getAvailableModels(string $operation_type = 'chat', array $capabilities = []): array {
    return $this->getModelsForOperationType($operation_type, $capabilities);
  }

  /**
   * Get a specific AI model by ID for a given operation type.
   *
   * @param string $model_id
   *   The model ID.
   * @param string $operation_type
   *   The operation type (optional, will search across all if not specified).
   *
   * @return array|null
   *   The model configuration or null if not found.
   */
  public function getModel(string $model_id, string $operation_type = ''): ?array {
    // Fast path: check the site-configured default before triggering a full
    // provider scan (which may call remote APIs on a cold cache).
    if (!empty($operation_type)) {
      $default = $this->aiProviderManager->getDefaultProviderForOperationType($operation_type);
      if (!empty($default) && ($default['model_id'] ?? '') === $model_id) {
        return [
          'id' => $model_id,
          'name' => $model_id,
          'provider' => $default['provider_id'],
          'operation_type' => $operation_type,
        ];
      }
    }

    // If operation type specified, search within that operation type.
    if (!empty($operation_type)) {
      $models = $this->getModelsForOperationType($operation_type);
      return $models[$model_id] ?? NULL;
    }

    // Search through cached models across all operation types.
    foreach ($this->modelCache as $cached_models) {
      if (isset($cached_models[$model_id])) {
        return $cached_models[$model_id];
      }
    }

    // Fallback: search across all providers for this model ID.
    $provider_definitions = $this->aiProviderManager->getDefinitions();
    foreach ($provider_definitions as $provider_id => $provider_definition) {
      try {
        $provider = $this->aiProviderManager->createInstance($provider_id);
        $supported_operations = $provider->getSupportedOperationTypes();

        foreach ($supported_operations as $op_type) {
          $models = $this->getModelsForOperationType($op_type);
          if (isset($models[$model_id])) {
            return $models[$model_id];
          }
        }
      }
      catch (\Exception $e) {
        continue;
      }
    }

    return NULL;
  }

  /**
   * Check if a model supports a specific operation type.
   *
   * @param string $model_id
   *   The model ID.
   * @param string $operation_type
   *   The operation type to check.
   *
   * @return bool
   *   TRUE if the model supports the operation type, FALSE otherwise.
   */
  public function supportsOperationType(string $model_id, string $operation_type): bool {
    $models = $this->getModelsForOperationType($operation_type);
    return isset($models[$model_id]);
  }

  /**
   * Check if a model supports chat functionality.
   *
   * @param string $model_id
   *   The model ID.
   *
   * @return bool
   *   TRUE if the model supports chat, FALSE otherwise.
   */
  public function supportsChat(string $model_id): bool {
    return $this->supportsOperationType($model_id, 'chat');
  }

  /**
   * Get models by provider and operation type.
   *
   * @param string $provider
   *   The provider name.
   * @param string $operation_type
   *   The operation type.
   *
   * @return array
   *   Array of models from the specified provider.
   */
  public function getModelsByProvider(string $provider, string $operation_type = ''): array {
    if (empty($operation_type)) {
      // Get all models across all operation types for this provider.
      $all_models = [];
      $provider_definitions = $this->aiProviderManager->getDefinitions();

      if (!isset($provider_definitions[$provider])) {
        return [];
      }

      try {
        $provider_instance = $this->aiProviderManager->createInstance($provider);
        $supported_operations = $provider_instance->getSupportedOperationTypes();

        foreach ($supported_operations as $op_type) {
          $models = $this->getModelsForOperationType($op_type);
          foreach ($models as $model_id => $model_info) {
            if ($model_info['provider'] === $provider) {
              $all_models[$model_id] = $model_info;
            }
          }
        }
      }
      catch (\Exception $e) {
        return [];
      }

      return $all_models;
    }

    // Get models for specific operation type.
    $models = $this->getModelsForOperationType($operation_type);
    return array_filter($models, function ($model) use ($provider) {
      return $model['provider'] === $provider;
    });
  }

  /**
   * Validate model configuration.
   *
   * @param array $config
   *   The model configuration to validate.
   * @param string $operation_type
   *   The operation type (optional).
   *
   * @return bool
   *   TRUE if valid, FALSE otherwise.
   */
  public function validateModelConfig(array $config, string $operation_type = ''): bool {
    if (empty($config['model'])) {
      return FALSE;
    }

    $model = $this->getModel($config['model'], $operation_type);
    if (!$model) {
      return FALSE;
    }

    // Basic validation - model exists and is accessible.
    return TRUE;
  }

  /**
   * Get default configuration for a model.
   *
   * @param string $model_id
   *   The model ID.
   * @param string $operation_type
   *   The operation type (optional).
   *
   * @return array
   *   Default configuration for the model.
   */
  public function getDefaultConfig(string $model_id, string $operation_type = ''): array {
    $model = $this->getModel($model_id, $operation_type);
    if (!$model) {
      return [];
    }

    return [
      'model' => $model_id,
      'provider' => $model['provider'],
      'operation_type' => $model['operation_type'] ?? $operation_type,
    ];
  }

  /**
   * Get the default model ID for a given operation type.
   *
   * @param string $operation_type
   *   The operation type (e.g., 'chat', 'completion').
   *
   * @return string|null
   *   The default model ID or null if not configured.
   */
  public function getDefaultModelForOperationType(string $operation_type): ?string {
    $default_config = $this->aiProviderManager->getDefaultProviderForOperationType($operation_type);
    return $default_config['model_id'] ?? NULL;
  }

  /**
   * Get available models for a specific operation type.
   *
   * This checks which providers support the operation type and only returns
   * models from those providers.
   *
   * @param string $operation_type
   *   The operation type (e.g., 'chat', 'text_to_speech', 'embeddings').
   * @param array $capabilities
   *   Optional capabilities to filter by.
   *
   * @return array
   *   Array of available models for the operation type.
   */
  public function getModelsForOperationType(string $operation_type, array $capabilities = []): array {
    $cache_key = $operation_type . ':' . md5(serialize($capabilities));

    // 1. In-memory cache (same request).
    if (isset($this->modelCache[$cache_key])) {
      return $this->modelCache[$cache_key];
    }

    // 2. Persistent Drupal cache (survives request boundaries, cleared on
    //    drush cr or provider config changes).
    $drupal_cache_key = 'flowdrop_ai_provider.models.' . $cache_key;
    $cached = $this->cache->get($drupal_cache_key);
    if ($cached !== FALSE) {
      $this->modelCache[$cache_key] = $cached->data;
      return $cached->data;
    }

    $models = [];
    $provider_definitions = $this->aiProviderManager->getDefinitions();

    foreach ($provider_definitions as $provider_id => $provider_definition) {
      try {
        // Create provider instance.
        $provider = $this->aiProviderManager->createInstance($provider_id);

        // Check if provider supports this operation type.
        if (!$provider->isUsable($operation_type, $capabilities)) {
          continue;
        }

        // Get configured models for this operation type.
        $provider_models = $provider->getConfiguredModels($operation_type, $capabilities);

        foreach ($provider_models as $model_id => $model_name) {
          // Build model configuration.
          $models[$model_id] = [
            'id' => $model_id,
            'name' => $model_name,
            'provider' => $provider_id,
            'operation_type' => $operation_type,
          ];
        }
      }
      catch (\Exception $e) {
        // Log error but continue with other providers.
        $this->loggerFactory->get('flowdrop_ai_provider')->error(
          'Failed to load models from provider @provider for operation @operation: @error',
          [
            '@provider' => $provider_id,
            '@operation' => $operation_type,
            '@error' => $e->getMessage(),
          ]
        );
      }
    }

    // Write to both caches.
    //
    // Two independent invalidation paths, because neither covers everything:
    // - 'config:ai.settings' is invalidated by the config system itself, so
    //   changing the default provider/model for an operation type takes effect
    //   immediately. ('ai_provider_models' is kept as a manual handle, but
    //   nothing invalidates it on its own.)
    // - The TTL bounds staleness for changes no tag here can see — a model
    //   added to an individual provider's own settings (ai_provider_*.settings)
    //   — so the list self-heals within the hour instead of surviving until the
    //   next cache rebuild.
    $this->modelCache[$cache_key] = $models;
    $this->cache->set(
      $drupal_cache_key,
      $models,
      time() + self::MODEL_CACHE_TTL,
      ['ai_provider_models', 'config:ai.settings'],
    );
    return $models;
  }

  /**
   * Get AI operation types as select-field options.
   *
   * Merges the real operation types registered by the provider manager with the
   * capability-filtered pseudo types (chat_with_tools, chat_with_image_vision,
   * …) — mirroring how the AI settings form composes the list — so an author
   * can pick a capability tier, not just the bare 'chat' type.
   *
   * @param string|null $actual_type
   *   When set, only return types whose underlying operation is this one. Pass
   *   'chat' for chat nodes so the list never offers a type they cannot run.
   *   NULL returns every type.
   *
   * @return array
   *   A list of options, each an array with 'value' (operation type id) and
   *   'label' (human-readable label) keys.
   */
  public function getOperationTypeOptions(?string $actual_type = NULL): array {
    $options = [];
    foreach ($this->getMergedOperationTypeDefinitions() as $definition) {
      if ($actual_type !== NULL && $definition['actual_type'] !== $actual_type) {
        continue;
      }
      $options[] = [
        'value' => $definition['id'],
        'label' => $definition['label'],
      ];
    }
    return $options;
  }

  /**
   * Resolve a model for an operation type, applying the empty-model fallback.
   *
   * Single entry point both chat nodes use, so the fallback logic — and the
   * pseudo-operation-type handling — lives in one tested place. An explicit
   * model id wins; otherwise the model is resolved from the chosen operation
   * type, honoring pseudo types by resolving their underlying operation and
   * capability filter.
   *
   * @param string $operation_type
   *   The operation type id (real or pseudo). Empty resolves to 'chat'.
   * @param string $model_id
   *   An explicit model id, or '' to resolve a default.
   *
   * @return array|null
   *   The resolved model configuration (id, name, provider, operation_type), or
   *   NULL when nothing could be resolved.
   */
  public function resolveModel(string $operation_type, string $model_id = ''): ?array {
    $operation_type = $operation_type !== '' ? $operation_type : 'chat';
    ['actual_type' => $actual_type, 'capabilities' => $capabilities] = $this->resolveOperationType($operation_type);

    // An explicit model always wins; verify it against the underlying type.
    if ($model_id !== '') {
      return $this->getModel($model_id, $actual_type);
    }

    // Site-configured default for the (possibly pseudo) type, then its
    // underlying type, then the first model with the required capabilities.
    $model_id = $this->getDefaultModelForOperationType($operation_type) ?? '';
    if ($model_id === '' && $actual_type !== $operation_type) {
      $model_id = $this->getDefaultModelForOperationType($actual_type) ?? '';
    }
    if ($model_id === '') {
      $model_ids = array_keys($this->getAvailableModels($actual_type, $capabilities));
      $model_id = $model_ids[0] ?? '';
    }

    return $model_id !== '' ? $this->getModel($model_id, $actual_type) : NULL;
  }

  /**
   * Resolve an operation type id to its underlying type and capability filter.
   *
   * Real operation types map to themselves with no filter; pseudo types map to
   * their `actual_type` plus the capabilities that define them.
   *
   * @param string $operation_type
   *   The operation type id (real or pseudo).
   *
   * @return array
   *   An array with 'actual_type' (string) and 'capabilities' (array) keys.
   */
  protected function resolveOperationType(string $operation_type): array {
    foreach ($this->getMergedOperationTypeDefinitions() as $definition) {
      if ($definition['id'] === $operation_type) {
        return [
          'actual_type' => $definition['actual_type'],
          'capabilities' => $definition['capabilities'],
        ];
      }
    }
    // Unknown id: treat it as a real type with no capability filter.
    return ['actual_type' => $operation_type, 'capabilities' => []];
  }

  /**
   * Get the merged, normalized real + pseudo operation type definitions.
   *
   * @return array
   *   A list of definitions, each with 'id', 'label', 'actual_type' and
   *   'capabilities' keys.
   */
  protected function getMergedOperationTypeDefinitions(): array {
    $definitions = [];
    foreach ($this->getProviderOperationTypes() as $id => $info) {
      $definitions[] = [
        'id' => $info['id'] ?? $id,
        'label' => (string) ($info['label'] ?? $id),
        'actual_type' => $info['actual_type'] ?? ($info['id'] ?? $id),
        'capabilities' => $info['filter'] ?? [],
      ];
    }
    foreach (PseudoOperationTypes::getDefaultPseudoOperationTypes() as $info) {
      $definitions[] = [
        'id' => $info['id'],
        'label' => (string) $info['label'],
        'actual_type' => $info['actual_type'] ?? $info['id'],
        'capabilities' => $info['filter'] ?? [],
      ];
    }
    return $definitions;
  }

  /**
   * Get the real operation types registered by the provider manager.
   *
   * Seam over the (final) provider manager so the merge/filter logic can be
   * exercised in isolation.
   *
   * @return array
   *   Operation type definitions keyed by id, as returned by the AI provider
   *   plugin manager.
   */
  protected function getProviderOperationTypes(): array {
    return $this->aiProviderManager->getOperationTypes();
  }

  /**
   * Check whether an ID is an operation type registered by drupal/ai.
   *
   * Distinct from hasProvidersForOperationType(): this asks whether the
   * operation type *exists*, not whether anything can currently run it. A node
   * naming something that is not an operation type at all (session history,
   * guardrails, the vector-database nodes) depends on no provider.
   *
   * @param string $operation_type
   *   The candidate operation type ID.
   *
   * @return bool
   *   TRUE if the provider manager registers this operation type.
   */
  public function isOperationType(string $operation_type): bool {
    foreach ($this->getProviderOperationTypes() as $key => $definition) {
      if ($key === $operation_type
        || (is_array($definition) && ($definition['id'] ?? NULL) === $operation_type)
      ) {
        return TRUE;
      }
    }

    return FALSE;
  }

  /**
   * Check if any providers support a specific operation type.
   *
   * @param string $operation_type
   *   The operation type to check.
   * @param array $capabilities
   *   Optional capabilities to filter by.
   *
   * @return bool
   *   TRUE if at least one provider supports the operation type.
   */
  public function hasProvidersForOperationType(string $operation_type, array $capabilities = []): bool {
    // Leverage the cached model list instead of re-instantiating providers.
    $models = $this->getModelsForOperationType($operation_type, $capabilities);
    return !empty($models);
  }

}
