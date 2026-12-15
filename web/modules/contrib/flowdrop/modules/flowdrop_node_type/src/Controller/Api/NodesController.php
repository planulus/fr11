<?php

declare(strict_types=1);

namespace Drupal\flowdrop_node_type\Controller\Api;

use Drupal\Core\Cache\CacheableJsonResponse;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Controller\ControllerBase;
use Drupal\flowdrop\Controller\Api\ApiErrorCode;
use Drupal\flowdrop\Controller\Api\ApiResponseTrait;
use Drupal\flowdrop_node_type\FlowDropNodeTypeInterface;
use Drupal\flowdrop_node_type\Service\NodeMetadataResolver;
use Drupal\flowdrop_node_type\Service\PortConfigurationInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Controller for node type API endpoints.
 *
 * Node metadata (ports, config schema, defaults, executor plugin, visual type)
 * is derived from the live node type + plugin schema by
 * \Drupal\flowdrop_node_type\Service\NodeMetadataResolver, the single source of
 * truth shared with the workflow read path.
 *
 * @internal This class is not part of the public API and may change without notice.
 *
 * @see docs/development/flowdrop-node-processor.md
 */
final class NodesController extends ControllerBase {

  use ApiResponseTrait;

  public function __construct(
    protected readonly NodeMetadataResolver $metadataResolver,
    protected readonly PortConfigurationInterface $portConfiguration,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get("flowdrop_node_type.metadata_resolver"),
      $container->get("flowdrop_node_type.port_configuration"),
    );
  }

  /**
   * Get all node types.
   *
   * Returns node types sorted alphabetically by category name in ascending
   * order (A-Z), then by node name within each category (also A-Z).
   *
   * @return \Drupal\Core\Cache\CacheableJsonResponse
   *   JSON response with all node types.
   */
  public function getNodes(): CacheableJsonResponse {
    // Build cache metadata for the response.
    $cacheMetadata = new CacheableMetadata();
    $cacheMetadata->addCacheContexts([
      'user.permissions',
      'languages:language_interface',
    ]);
    // Add list cache tag - invalidated when any node type is added/removed.
    $cacheMetadata->addCacheTags(['config:flowdrop_node_type_list']);

    try {
      $storage = $this->entityTypeManager()->getStorage("flowdrop_node_type");
      $entities = $storage->loadMultiple();

      $nodes = [];
      foreach ($entities as $entity) {
        if ($entity instanceof FlowDropNodeTypeInterface && $entity->isEnabled()) {
          // Add cache tag for each individual entity.
          $cacheMetadata->addCacheableDependency($entity);

          $nodeMetadata = $this->metadataResolver->buildForNodeType($entity, $cacheMetadata);
          if ($nodeMetadata !== NULL) {
            $nodes[] = $nodeMetadata->toArray();
          }
        }
      }

      // Sort nodes alphabetically by category name (ascending A-Z),
      // then by node name within each category.
      usort($nodes, static function (array $a, array $b): int {
        $categoryA = $a["category"] ?? "";
        $categoryB = $b["category"] ?? "";
        $categoryComparison = strcasecmp($categoryA, $categoryB);

        // If categories are the same, sort by node name.
        if ($categoryComparison === 0) {
          $nameA = $a["name"] ?? "";
          $nameB = $b["name"] ?? "";
          return strcasecmp($nameA, $nameB);
        }

        return $categoryComparison;
      });

      return $this->cacheableSuccessResponse($nodes, $cacheMetadata);
    }
    catch (\Exception $e) {
      $this->getLogger('flowdrop_node_type')->error('Failed to fetch node types: @message', [
        '@message' => $e->getMessage(),
      ]);
      return $this->cacheableErrorResponse('Failed to fetch node types', Response::HTTP_INTERNAL_SERVER_ERROR, $cacheMetadata, ApiErrorCode::INTERNAL_ERROR);
    }
  }

  /**
   * Get node type metadata.
   *
   * @param string $node_type_id
   *   The node type ID.
   *
   * @return \Drupal\Core\Cache\CacheableJsonResponse
   *   JSON response with node type metadata.
   */
  public function getNodeMetadata(string $node_type_id): CacheableJsonResponse {
    // Build cache metadata for the response.
    $cacheMetadata = new CacheableMetadata();
    $cacheMetadata->addCacheContexts([
      'user.permissions',
      'languages:language_interface',
    ]);

    try {
      $entity = $this->entityTypeManager()->getStorage("flowdrop_node_type")->load($node_type_id);

      if (!$entity instanceof FlowDropNodeTypeInterface) {
        // Cache the 404 response but invalidate if this entity is created.
        $cacheMetadata->addCacheTags(['config:flowdrop_node_type_list']);
        return $this->cacheableErrorResponse("Node type not found", Response::HTTP_NOT_FOUND, $cacheMetadata, ApiErrorCode::NOT_FOUND);
      }

      // Add cache dependency on the entity.
      $cacheMetadata->addCacheableDependency($entity);

      $nodeMetadata = $this->metadataResolver->buildForNodeType($entity, $cacheMetadata);
      if ($nodeMetadata === NULL) {
        return $this->cacheableErrorResponse("Failed to build node metadata", Response::HTTP_INTERNAL_SERVER_ERROR, $cacheMetadata, ApiErrorCode::INTERNAL_ERROR);
      }

      return $this->cacheableSuccessResponse([
        "node_type_id" => $node_type_id,
        "metadata" => $nodeMetadata->toArray(),
      ], $cacheMetadata);
    }
    catch (\Exception $e) {
      $this->getLogger('flowdrop_node_type')->error('Failed to fetch node metadata for @id: @message', [
        '@id' => $node_type_id,
        '@message' => $e->getMessage(),
      ]);
      return $this->cacheableErrorResponse('Failed to fetch node metadata', Response::HTTP_INTERNAL_SERVER_ERROR, $cacheMetadata, ApiErrorCode::INTERNAL_ERROR);
    }
  }

  /**
   * Get node types by category.
   *
   * @param string $category
   *   The category to filter by (plural form from API).
   *
   * @return \Drupal\Core\Cache\CacheableJsonResponse
   *   JSON response with filtered node types.
   */
  public function getNodesByCategory(string $category): CacheableJsonResponse {
    // Build cache metadata for the response.
    $cacheMetadata = new CacheableMetadata();
    $cacheMetadata->addCacheContexts([
      'user.permissions',
      'languages:language_interface',
    ]);
    // Add list cache tag - invalidated when any node type is added/removed.
    $cacheMetadata->addCacheTags(['config:flowdrop_node_type_list']);

    try {

      $storage = $this->entityTypeManager()->getStorage("flowdrop_node_type");
      $ids = $storage->getQuery()
        ->condition("category", $category)
        ->accessCheck(TRUE)
        ->execute();
      $entities = $storage->loadMultiple($ids);

      $nodes = [];
      foreach ($entities as $entity) {
        if ($entity instanceof FlowDropNodeTypeInterface && $entity->isEnabled()) {
          // Add cache dependency on each entity.
          $cacheMetadata->addCacheableDependency($entity);

          $nodeMetadata = $this->metadataResolver->buildForNodeType($entity, $cacheMetadata);
          if ($nodeMetadata !== NULL) {
            $nodes[] = $nodeMetadata->toArray();
          }
        }
      }

      return $this->cacheableSuccessResponse($nodes, $cacheMetadata);
    }
    catch (\Exception $e) {
      $this->getLogger('flowdrop_node_type')->error('Failed to fetch nodes by category @category: @message', [
        '@category' => $category,
        '@message' => $e->getMessage(),
      ]);
      return $this->cacheableErrorResponse('Failed to fetch nodes by category', Response::HTTP_INTERNAL_SERVER_ERROR, $cacheMetadata, ApiErrorCode::INTERNAL_ERROR);
    }
  }

  /**
   * Get port configuration for the FlowDrop system.
   *
   * The payload itself is built by the port-configuration service, because the
   * metadata resolver reads the same vocabulary: what a port may DECLARE and
   * what the editor knows how to CONNECT have to be one list (SCH-41).
   *
   * @return \Drupal\Core\Cache\CacheableJsonResponse
   *   JSON response with port configuration.
   */
  public function getPortConfiguration(): CacheableJsonResponse {
    $cacheMetadata = new CacheableMetadata();
    $cacheMetadata->addCacheContexts([
      'user.permissions',
      'languages:language_interface',
    ]);
    $cacheMetadata->addCacheTags($this->portConfiguration->cacheTags());

    return $this->cacheableSuccessResponse($this->portConfiguration->build(), $cacheMetadata);
  }

}
