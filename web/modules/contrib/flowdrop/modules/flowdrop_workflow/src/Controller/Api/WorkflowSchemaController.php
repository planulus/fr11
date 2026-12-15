<?php

declare(strict_types=1);

namespace Drupal\flowdrop_workflow\Controller\Api;

use Drupal\Component\Plugin\Exception\PluginException;
use Drupal\Core\Cache\CacheableJsonResponse;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Controller\ControllerBase;
use Drupal\flowdrop\Controller\Api\ApiErrorCode;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\FlowDropNodeProcessorInterface;
use Drupal\flowdrop\Service\FlowDropNodeProcessorPluginManager;
use Drupal\flowdrop\Utility\NodeAnchor;
use Drupal\flowdrop_node_type\Service\NodeMetadataResolver;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Serves the GET /api/flowdrop/workflows/{id}/schema endpoint.
 *
 * Returns the workflow's stored FlowDrop Schema snapshot plus the schema
 * version. ETag is the schema_version, suffixed `+annotated` for the
 * annotated variant so the two bodies never share one tag; clients can issue
 * If-None-Match for cheap 304s. ?annotated=1 fills any title / description the
 * workflow author left blank from the live source plugins, for UI consumers —
 * author-supplied annotations already baked into the snapshot are preserved.
 *
 * @internal
 */
final class WorkflowSchemaController extends ControllerBase {

  public function __construct(
    private readonly FlowDropNodeProcessorPluginManager $pluginManager,
    private readonly NodeMetadataResolver $metadataResolver,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('flowdrop.node_processor_plugin_manager'),
      $container->get('flowdrop_node_type.metadata_resolver'),
    );
  }

  /**
   * Endpoint handler.
   */
  public function getSchema(string $id, Request $request): JsonResponse {
    $workflow = $this->entityTypeManager()
      ->getStorage('flowdrop_workflow')
      ->load($id);

    if (!$workflow instanceof WorkflowDefinitionInterface) {
      // The door's own `{error}` body; `error_code` is added beside it
      // (API-8) and no `message` is invented for it.
      return new JsonResponse([
        'error' => 'Workflow not found.',
        'error_code' => ApiErrorCode::NOT_FOUND,
      ], Response::HTTP_NOT_FOUND);
    }

    $version = $workflow->getSchemaVersion();
    // `?annotated=1` serves a different body from the same schema version, so
    // the variant is part of the entity tag. Keying the ETag on the version
    // alone made the two variants share one tag: a client holding the plain
    // body's ETag asked for the annotated one and was told 304, so it kept
    // serving a body with the annotations missing (and the reverse). The
    // Drupal cache contexts below already vary on the query argument; the
    // ETag was the one layer that did not.
    $annotated = $request->query->getBoolean('annotated');
    $etag = '"' . $version . ($annotated ? '+annotated' : '') . '"';

    $ifNoneMatch = $request->headers->get('If-None-Match');
    if ($ifNoneMatch !== NULL && $ifNoneMatch === $etag) {
      $notModified = new JsonResponse(NULL, Response::HTTP_NOT_MODIFIED);
      $notModified->headers->set('ETag', $etag);
      return $notModified;
    }

    $parameterSchema = $workflow->getParameterSchema();
    $outputSchema = $workflow->getOutputSchema();

    if ($annotated) {
      $parameterSchema = $this->reattachAnnotations($workflow, $parameterSchema, $workflow->getInputPorts(), 'input');
      $outputSchema = $this->reattachAnnotations($workflow, $outputSchema, $workflow->getOutputPorts(), 'output');
    }

    $payload = [
      'schema_version' => $version,
      'parameter_schema' => $parameterSchema,
      'output_schema' => $outputSchema,
    ];

    $cacheMetadata = new CacheableMetadata();
    $cacheMetadata->addCacheTags(['config:flowdrop_workflow.flowdrop_workflow.' . $id]);
    $cacheMetadata->addCacheContexts(['url.query_args:annotated']);
    if ($annotated) {
      $cacheMetadata->addCacheContexts(['languages:language_interface']);
    }

    $response = new CacheableJsonResponse($payload, Response::HTTP_OK);
    $response->addCacheableDependency($cacheMetadata);
    $response->headers->set('ETag', $etag);
    if ($annotated) {
      $response->headers->set('Cache-Control', 'no-cache');
    }
    else {
      $response->headers->set('Cache-Control', 'public, max-age=60');
    }
    return $response;
  }

  /**
   * Fills blank annotation keys (title, description) from live source plugins.
   *
   * Author-supplied annotations already present on the snapshot are left
   * untouched (author wins); only annotations the author omitted are filled
   * from the source plugin.
   *
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The owning workflow.
   * @param array<string, mixed>|null $snapshot
   *   The stored schema snapshot to enrich.
   * @param list<array{name: string, node_id: string, port: string, title?: string, description?: string, examples?: list<mixed>}> $ports
   *   The exposure entries to consult for live annotations.
   * @param string $direction
   *   The direction (input or output).
   *
   * @return array<string, mixed>|null
   *   The annotated snapshot, or NULL when the input was NULL.
   */
  private function reattachAnnotations(
    WorkflowDefinitionInterface $workflow,
    ?array $snapshot,
    array $ports,
    string $direction,
  ): ?array {
    if ($snapshot === NULL) {
      return NULL;
    }

    $nodesById = [];
    foreach ($workflow->getNodes() as $node) {
      $nodeId = $node['id'] ?? NULL;
      if (is_string($nodeId) && $nodeId !== '') {
        $nodesById[$nodeId] = $node;
      }
    }

    $properties = is_array($snapshot['properties'] ?? NULL) ? $snapshot['properties'] : [];
    foreach ($ports as $entry) {
      $name = $entry['name'] ?? '';
      $nodeId = $entry['node_id'] ?? '';
      $port = $entry['port'] ?? '';
      if ($name === '' || $nodeId === '' || $port === '' || !isset($properties[$name], $nodesById[$nodeId])) {
        continue;
      }

      $nodeTypeId = NodeAnchor::read($nodesById[$nodeId]);
      $pluginId = (is_string($nodeTypeId) && $nodeTypeId !== ''
        ? $this->metadataResolver->resolveExecutorPlugin($nodeTypeId)
        : NULL) ?? '';
      if ($pluginId === '') {
        continue;
      }

      try {
        $plugin = $this->pluginManager->createInstance($pluginId);
      }
      catch (PluginException) {
        continue;
      }

      if (!$plugin instanceof FlowDropNodeProcessorInterface) {
        continue;
      }

      $sourceSchema = $direction === 'input' ? $plugin->getParameterSchema() : $plugin->getOutputSchema();
      $sourceProperties = is_array($sourceSchema['properties'] ?? NULL) ? $sourceSchema['properties'] : [];
      $sourcePort = $sourceProperties[$port] ?? NULL;
      if (!is_array($sourcePort)) {
        continue;
      }

      // Fill-if-absent: the author owns the workflow-boundary contract, so a
      // title/description they supplied (already baked into the snapshot by
      // WorkflowSchemaBuilder) wins. The source plugin only fills annotations
      // the author left blank.
      $fragment = $properties[$name] ?? NULL;
      if (!is_array($fragment)) {
        // The snapshot writer only stores array fragments; nothing to
        // annotate on a malformed one.
        continue;
      }
      foreach (['title', 'description'] as $annotation) {
        $existing = $fragment[$annotation] ?? NULL;
        $authored = is_string($existing) && $existing !== '';
        if (!$authored && isset($sourcePort[$annotation])) {
          $sourceAnnotation = $sourcePort[$annotation];
          $fragment[$annotation] = is_scalar($sourceAnnotation) || $sourceAnnotation instanceof \Stringable
            ? (string) $sourceAnnotation
            : '';
        }
      }
      $properties[$name] = $fragment;
    }
    $snapshot['properties'] = $properties;
    return $snapshot;
  }

}
