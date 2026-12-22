<?php

declare(strict_types=1);

namespace Drupal\ai_json_schema_test\Service;

use Drupal\ai\Service\JsonSchemaGenerator\JsonSchemaGenerator;

/**
 * Writes a fixed schema, without a model.
 */
final class FakeJsonSchemaGenerator extends JsonSchemaGenerator {

  /**
   * {@inheritdoc}
   */
  public function isAvailable(): bool {
    return TRUE;
  }

  /**
   * {@inheritdoc}
   */
  public function getModelLabel(): string {
    return 'Fake · schema-writer';
  }

  /**
   * {@inheritdoc}
   */
  protected function callModel(string $system, string $prompt): string {
    if (str_contains($prompt, 'break the writer')) {
      throw new \RuntimeException('The writer is down.');
    }
    $properties = ['name' => ['type' => 'string', 'description' => 'Product name']];
    if (str_contains($prompt, 'Add a SKU')) {
      $properties['sku'] = ['type' => 'string', 'description' => 'Stock keeping unit'];
    }
    if (str_contains($prompt, 'weight_kg')) {
      $properties['weight_kg'] = ['type' => 'number', 'description' => 'Weight in kilograms'];
    }
    if (str_contains($prompt, 'R&D')) {
      $properties['team'] = ['type' => 'string', 'enum' => ['R&D', 'Sales']];
      $properties['r&d_budget'] = ['type' => 'number'];
    }
    if (str_contains($prompt, 'empty price')) {
      $properties['price'] = ['type' => 'object', 'properties' => []];
    }
    return (string) json_encode([
      'name' => 'product',
      'strict' => TRUE,
      'schema' => [
        'type' => 'object',
        'properties' => $properties,
        'required' => ['name'],
      ],
    ]);
  }

}
