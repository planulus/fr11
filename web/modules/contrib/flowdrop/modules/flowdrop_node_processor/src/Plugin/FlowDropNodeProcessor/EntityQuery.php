<?php

declare(strict_types=1);

namespace Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\flowdrop\Attribute\FlowDropNodeProcessor;
use Drupal\flowdrop\DTO\ParameterBagInterface;
use Drupal\flowdrop\Exception\InvalidNodeConfigurationException;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\AbstractFlowDropNodeProcessor;
use Drupal\flowdrop\Service\EntitySerializer;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Entity Query node processor for FlowDrop workflows.
 *
 * This plugin enables querying Drupal entities within a workflow.
 * Useful for batch processing, content validation, and data pipelines.
 * Results can be passed to ForEach loops for iteration.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
#[FlowDropNodeProcessor(
  id: "entity_query",
  label: new TranslatableMarkup("Entity Query"),
  description: "Query Drupal entities (nodes, terms, users, etc.) with configurable conditions",
  version: "1.0.0"
)]
class EntityQuery extends AbstractFlowDropNodeProcessor {
  /**
   * Allowed operators for EntityQuery conditions.
   */
  private const ALLOWED_OPERATORS = [
    '=', '<>', '!=', '<', '>', '>=', '<=',
    'IN', 'NOT IN', 'LIKE', 'NOT LIKE',
    'BETWEEN', 'IS NULL', 'IS NOT NULL',
    'CONTAINS', 'STARTS_WITH', 'ENDS_WITH',
  ];

  /**
   * Constructs an EntityQuery object.
   *
   * @param array<string, mixed> $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\flowdrop\Service\EntitySerializer $entitySerializer
   *   The entity serializer.
   */
  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected EntitySerializer $entitySerializer,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   *
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The service container.
   * @param array<string, mixed> $configuration
   *   A configuration array containing information about the plugin instance.
   * @param string $plugin_id
   *   The plugin ID for the plugin instance.
   * @param mixed $plugin_definition
   *   The plugin implementation definition.
   */
  public static function create(
    ContainerInterface $container,
    array $configuration,
    $plugin_id,
    $plugin_definition,
  ): static {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get("entity_type.manager"),
      $container->get("flowdrop.entity_serializer")
    );
  }

  /**
   * {@inheritdoc}
   */
  public function process(ParameterBagInterface $params): array {
    $entityType = $params->getString("entity_type", "node");
    $bundle = $params->getString("bundle", "");
    $limit = $params->getInt("limit", 100);
    $offset = $params->getInt("offset", 0);
    $publishedOnly = $params->getBool("published_only", TRUE);
    $changedAfter = $params->getInt("changed_after", 0);
    $sortField = $params->getString("sort_field", "changed");
    $sortDirection = strtoupper($params->getString("sort_direction", "DESC"));
    if (!in_array($sortDirection, ['ASC', 'DESC'], TRUE)) {
      $sortDirection = 'DESC';
    }
    $loadEntities = $params->getBool("load_entities", FALSE);
    $conditions = $params->getArray("conditions", []);

    try {
      $storage = $this->entityTypeManager->getStorage($entityType);
      $accessCheck = $params->getBool("access_check", TRUE);
      $query = $storage->getQuery()->accessCheck($accessCheck);

      // Apply bundle condition if specified.
      if (!empty($bundle)) {
        $bundleKey = $this->entityTypeManager->getDefinition($entityType)->getKey("bundle");
        if ($bundleKey) {
          $query->condition($bundleKey, $bundle);
        }
      }

      // Apply published condition for entities that support it.
      if ($publishedOnly) {
        $statusKey = $this->entityTypeManager->getDefinition($entityType)->getKey("status");
        if ($statusKey) {
          $query->condition($statusKey, 1);
        }
      }

      // Apply changed_after condition.
      if ($changedAfter > 0) {
        $query->condition("changed", $changedAfter, ">");
      }

      // Apply custom conditions.
      foreach ($conditions as $condition) {
        if (is_array($condition) && isset($condition["field"]) && isset($condition["value"])) {
          $rawOperator = $condition["operator"] ?? "=";
          $operator = strtoupper(is_string($rawOperator) ? $rawOperator : "");
          if (!in_array($operator, self::ALLOWED_OPERATORS, TRUE)) {
            $operatorLabel = is_scalar($rawOperator) ? (string) $rawOperator : get_debug_type($rawOperator);
            throw new InvalidNodeConfigurationException(
              "Invalid query operator: " . $operatorLabel . ". Allowed: " . implode(", ", self::ALLOWED_OPERATORS)
            );
          }
          // Validate that the field name is a valid Drupal
          // entity field name (alphanumeric and underscores
          // only) to catch configuration errors early.
          $field = $condition["field"];
          // \z (not $) anchors to the true end of the subject: $ also
          // matches just before a trailing "\n", which would let
          // "field\n" through as if it were the valid name "field"
          // (DYN-3).
          if (!is_string($field) || !preg_match('/^[a-z_][a-z0-9_]*\z/i', $field)) {
            $fieldLabel = is_scalar($field) ? (string) $field : get_debug_type($field);
            throw new InvalidNodeConfigurationException(
              "Invalid field name: " . $fieldLabel . ". Field names must contain only letters, digits, and underscores."
            );
          }
          $value = $condition["value"];
          if (is_float($value)) {
            // The entity query layer accepts floats at runtime; the DB layer
            // binds them as strings anyway.
            $value = (string) $value;
          }
          if (!is_array($value) && !is_bool($value) && !is_int($value) && !is_string($value)) {
            throw new InvalidNodeConfigurationException(
              "Invalid condition value for field " . $field . ": " . get_debug_type($value)
            );
          }
          $query->condition($field, $value, $operator);
        }
      }

      // Apply sorting.
      if (!empty($sortField)) {
        $query->sort($sortField, $sortDirection);
      }

      // Apply range.
      $query->range($offset, $limit);

      // Execute query.
      $ids = $query->execute();

      // Prepare results.
      $results = [];
      $entities = [];

      if (!empty($ids)) {
        if ($loadEntities) {
          // Load and serialize full entities.
          $loadedEntities = $storage->loadMultiple($ids);
          foreach ($loadedEntities as $entity) {
            $serialized = $this->entitySerializer->serialize($entity);
            $entities[] = $serialized;
            $results[] = [
              "id" => $entity->id(),
              "uuid" => $entity->uuid(),
              "label" => $entity->label() ?? "",
              "bundle" => $entity->bundle(),
              "entity" => $serialized,
            ];
          }
        }
        else {
          // Return just IDs and basic info.
          $loadedEntities = $storage->loadMultiple($ids);
          foreach ($loadedEntities as $entity) {
            $results[] = [
              "id" => $entity->id(),
              "uuid" => $entity->uuid(),
              "label" => $entity->label() ?? "",
              "bundle" => $entity->bundle(),
              "entity_type" => $entityType,
            ];
          }
        }
      }

      return [
        "success" => TRUE,
        "count" => count($results),
        "entity_type" => $entityType,
        "bundle" => $bundle,
        "results" => $results,
        "ids" => array_values(array_map("strval", $ids)),
        "entities" => $entities,
        "has_more" => count($ids) === $limit,
      ];
    }
    catch (\Exception $e) {
      return [
        "success" => FALSE,
        "count" => 0,
        "entity_type" => $entityType,
        "bundle" => $bundle,
        "results" => [],
        "ids" => [],
        "entities" => [],
        "has_more" => FALSE,
        "error_message" => $e->getMessage(),
      ];
    }
  }

  /**
   * {@inheritdoc}
   */
  public function getParameterSchema(): array {
    // Get available entity types.
    $entityTypeOptions = $this->getEntityTypeOptions();

    // Build oneOf options for entity type selection.
    $entityTypeOneOf = [];
    foreach ($entityTypeOptions as $id => $label) {
      $entityTypeOneOf[] = ["const" => $id, "title" => $label];
    }

    return [
      "type" => "object",
      "properties" => [
        "entity_type" => [
          "type" => "string",
          "title" => "Entity Type",
          "description" => "The entity type to query (node, taxonomy_term, user, etc.)",
          "oneOf" => $entityTypeOneOf,
          "default" => "node",
        ],
        "bundle" => [
          "type" => "string",
          "title" => "Bundle/Content Type",
          "description" => "Filter by bundle (e.g., article, page). Leave empty for all bundles.",
          "default" => "",
        ],
        "limit" => [
          "type" => "integer",
          "title" => "Limit",
          "description" => "Maximum number of entities to return",
          "default" => 100,
          "minimum" => 1,
          "maximum" => 1000,
        ],
        "offset" => [
          "type" => "integer",
          "title" => "Offset",
          "description" => "Number of entities to skip (for pagination)",
          "default" => 0,
          "minimum" => 0,
        ],
        "published_only" => [
          "type" => "boolean",
          "title" => "Published Only",
          "description" => "Only return published entities",
          "default" => TRUE,
        ],
        "changed_after" => [
          "type" => "integer",
          "title" => "Changed After (timestamp)",
          "description" => "Only return entities changed after this Unix timestamp. Use 0 to disable.",
          "default" => 0,
        ],
        "sort_field" => [
          "type" => "string",
          "title" => "Sort Field",
          "description" => "Field to sort by",
          "default" => "changed",
        ],
        "sort_direction" => [
          "type" => "string",
          "title" => "Sort Direction",
          "description" => "Sort direction",
          "enum" => ["ASC", "DESC"],
          "default" => "DESC",
        ],
        "load_entities" => [
          "type" => "boolean",
          "title" => "Load Full Entities",
          "description" => "Load and serialize full entity data (slower but more data)",
          "default" => FALSE,
        ],
        "conditions" => [
          "type" => "array",
          "title" => "Additional Conditions",
          "description" => "Custom query conditions (field, value, operator)",
          "items" => [
            "type" => "object",
            "properties" => [
              "field" => ["type" => "string"],
              "value" => ["type" => "string"],
              "operator" => [
                "type" => "string",
                "default" => "=",
                "enum" => self::ALLOWED_OPERATORS,
              ],
            ],
          ],
          "default" => [],
        ],
        "access_check" => [
          "type" => "boolean",
          "title" => "Access check",
          "description" => "When enabled, only entities the current user can access are returned. Disable with caution for system-level workflows.",
          "default" => TRUE,
        ],
      ],
      "required" => ["entity_type"],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getOutputSchema(): array {
    return [
      "type" => "object",
      "properties" => [
        "success" => [
          "type" => "boolean",
          "description" => "Whether the query was successful",
        ],
        "count" => [
          "type" => "integer",
          "description" => "Number of entities returned",
        ],
        "entity_type" => [
          "type" => "string",
          "description" => "The queried entity type",
        ],
        "bundle" => [
          "type" => "string",
          "description" => "The bundle filter applied",
        ],
        "results" => [
          "type" => "array",
          "description" => "Array of entity results (use with ForEach loop)",
          "items" => [
            "type" => "object",
            "properties" => [
              "id" => ["type" => "string"],
              "uuid" => ["type" => "string"],
              "label" => ["type" => "string"],
              "bundle" => ["type" => "string"],
              "entity_type" => ["type" => "string"],
              "entity" => ["type" => "object"],
            ],
          ],
        ],
        "ids" => [
          "type" => "array",
          "description" => "Array of entity IDs",
          "items" => ["type" => "string"],
        ],
        "entities" => [
          "type" => "array",
          "description" => "Array of serialized entities (when load_entities is true)",
        ],
        "has_more" => [
          "type" => "boolean",
          "description" => "Whether there are more results beyond the limit",
        ],
        "error_message" => [
          "type" => "string",
          "description" => "Error message if query failed",
        ],
      ],
    ];
  }

  /**
   * Gets available entity type options.
   *
   * @return array<string, string>
   *   Array of entity type IDs to labels.
   */
  protected function getEntityTypeOptions(): array {
    $options = [];

    try {
      $definitions = $this->entityTypeManager->getDefinitions();

      foreach ($definitions as $entityType => $definition) {
        // Only include content entities that can be queried.
        if ($definition->getGroup() === "content") {
          $options[(string) $entityType] = (string) $definition->getLabel();
        }
      }
    }
    catch (\Exception $e) {
      // Return minimal options on error.
      $options = [
        "node" => "Content",
        "taxonomy_term" => "Taxonomy term",
        "user" => "User",
      ];
    }

    return $options;
  }

}
