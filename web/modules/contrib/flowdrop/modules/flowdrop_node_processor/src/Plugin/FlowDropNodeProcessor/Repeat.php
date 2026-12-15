<?php

declare(strict_types=1);

namespace Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\flowdrop\Attribute\FlowDropNodeProcessor;
use Drupal\flowdrop\DTO\ParameterBagInterface;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\AbstractFlowDropNodeProcessor;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Repeats a value N times for use with ForEach loops.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
#[FlowDropNodeProcessor(
  id: "repeat",
  label: new TranslatableMarkup("Repeat"),
  description: "Repeat a value N times",
  version: "1.0.0"
)]
class Repeat extends AbstractFlowDropNodeProcessor {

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
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    return new static($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   */
  public function process(ParameterBagInterface $params): array {
    $value = $params->get('value', NULL);
    $count = $params->getInt('count', 0);

    $items = $count > 0 ? array_fill(0, $count, $value) : [];

    return [
      'items' => $items,
      'count' => count($items),
      'value' => $value,
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getParameterSchema(): array {
    return [
      'type' => 'object',
      'properties' => [
        'value' => [
          'x-data-type' => 'mixed',
          'title' => 'Value',
          'description' => 'The value to repeat',
        ],
        'count' => [
          'type' => 'integer',
          'title' => 'Count',
          'description' => 'Number of times to repeat the value',
          'minimum' => 0,
        ],
      ],
      'required' => ['count'],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getOutputSchema(): array {
    return [
      'type' => 'object',
      'properties' => [
        'items' => [
          'type' => 'array',
          'description' => 'Array of repeated values',
        ],
        'count' => [
          'type' => 'integer',
          'description' => 'Number of items in the array',
        ],
        'value' => [
          'x-data-type' => 'mixed',
          'description' => 'The value that was repeated',
        ],
      ],
    ];
  }

}
