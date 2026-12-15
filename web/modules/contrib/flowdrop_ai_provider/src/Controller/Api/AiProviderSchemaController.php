<?php

declare(strict_types=1);

namespace Drupal\flowdrop_ai_provider\Controller\Api;

use Drupal\Core\Controller\ControllerBase;
use Drupal\flowdrop\Controller\Api\ApiResponseTrait;
use Drupal\flowdrop\Service\FlowDropNodeProcessorPluginManager;
use Drupal\Core\Config\Entity\ConfigEntityInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * Returns a fresh configSchema for any flowdrop_ai_provider node processor.
 *
 * Called by the FlowDrop editor (via ConfigEditProviderInterface /
 * DynamicSchemaEndpoint) each time a node's config panel opens. Because
 * this endpoint runs without page-level caching, the model/provider dropdowns
 * always reflect the current Drupal AI configuration.
 *
 * GET /api/flowdrop/ai-provider/config-schema?plugin=flowdrop_ai_provider:chat
 */
final class AiProviderSchemaController extends ControllerBase {

  use ApiResponseTrait;

  public function __construct(
    protected readonly FlowDropNodeProcessorPluginManager $pluginManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('flowdrop.node_processor_plugin_manager'),
    );
  }

  /**
   * GET /api/flowdrop/ai-provider/config-schema.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The incoming request; expects a 'plugin' query parameter containing the
   *   full executor plugin ID (e.g. 'flowdrop_ai_provider:chat').
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   JSON with 'schema' (configurable params only) and 'defaults' keys.
   *
   * @throws \Symfony\Component\HttpKernel\Exception\BadRequestHttpException
   *   When the plugin parameter is missing or invalid.
   */
  public function schema(Request $request): JsonResponse {
    $plugin_id = (string) ($request->query->get('plugin', ''));

    if (empty($plugin_id)) {
      throw new BadRequestHttpException(
        'Missing required query parameter: plugin'
      );
    }

    if (!$this->pluginManager->hasDefinition($plugin_id)) {
      throw new BadRequestHttpException(
        "Unknown plugin: {$plugin_id}"
      );
    }

    try {
      $plugin = $this->pluginManager->createInstance($plugin_id);
    }
    catch (\Exception $e) {
      throw new BadRequestHttpException(
        "Failed to instantiate plugin {$plugin_id}: "
        . $e->getMessage()
      );
    }

    $param_schema = $plugin->getParameterSchema();
    $entity_params = $this->loadEntityParams($plugin_id);

    [$config_schema, $defaults] = $this->buildConfigSchema(
      $param_schema,
      $entity_params,
    );

    return $this->successResponse([
      'schema' => $config_schema,
      'defaults' => $defaults,
    ]);
  }

  /**
   * Load the node type entity's parameter configuration for a plugin.
   *
   * Derives the entity ID from the plugin ID using the convention:
   * 'flowdrop_ai_provider:chat' → 'flowdrop_ai_provider_chat'.
   *
   * @param string $plugin_id
   *   Full executor plugin ID.
   *
   * @return array
   *   Parameter configuration array from the FlowDropNodeType entity,
   *   or empty array if the entity cannot be loaded.
   */
  private function loadEntityParams(string $plugin_id): array {
    // Derive entity ID by replacing ':' with '_'.
    $entity_id = str_replace(':', '_', $plugin_id);

    try {
      $entity = $this->entityTypeManager()
        ->getStorage('flowdrop_node_type')
        ->load($entity_id);

      if ($entity instanceof ConfigEntityInterface) {
        $parameters = $entity->get('parameters');
        return is_array($parameters) ? $parameters : [];
      }
    }
    catch (\Exception $e) {
      $this->getLogger('flowdrop_ai_provider')->warning(
        'AiProviderSchemaController: could not load node type @id: @error',
        ['@id' => $entity_id, '@error' => $e->getMessage()],
      );
    }

    return [];
  }

  /**
   * Derive configSchema and defaults from a parameter schema + entity config.
   *
   * Mirrors the logic in NodesController::deriveSchemas(): a parameter is
   * included in the config form only when its entity config has
   * configurable=TRUE (default: FALSE when no entity config exists).
   *
   * @param array $param_schema
   *   Full parameter schema from the plugin's getParameterSchema().
   * @param array $entity_params
   *   Per-parameter entity configuration (connectable, configurable, default).
   *
   * @return array
   *   Two-element array: [configSchema array, defaults array].
   */
  private function buildConfigSchema(
    array $param_schema,
    array $entity_params,
  ): array {
    $config_properties = [];
    $defaults = [];

    foreach ($param_schema['properties'] ?? [] as $name => $prop) {
      // Skip hidden parameters — they are injected by the runtime.
      $format = $prop['format'] ?? NULL;
      if ($format === 'hidden' || ($prop['hidden'] ?? FALSE) === TRUE) {
        continue;
      }

      $entity_cfg = $entity_params[$name] ?? [];
      $configurable = $entity_cfg['configurable'] ?? FALSE;

      if (!$configurable) {
        continue;
      }

      $config_properties[$name] = $prop;

      $default = $entity_cfg['default'] ?? $prop['default'] ?? NULL;
      if ($default !== NULL) {
        $defaults[$name] = $default;
      }
    }

    return [
      ['type' => 'object', 'properties' => $config_properties],
      $defaults,
    ];
  }

}
