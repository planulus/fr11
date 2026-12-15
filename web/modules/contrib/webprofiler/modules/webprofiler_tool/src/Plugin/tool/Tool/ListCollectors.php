<?php

declare(strict_types=1);

namespace Drupal\webprofiler_tool\Plugin\tool\Tool;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\ExecutableResult;
use Drupal\tool\Tool\ToolBase;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\ListOutputDefinition;
use Drupal\tool\TypedData\MapOutputDefinition;
use Drupal\tool\TypedData\OutputDefinition;
use Drupal\webprofiler_tool\CollectorSettings;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Lists the data collectors and whether they are enabled.
 */
#[Tool(
  id: 'webprofiler_list_collectors',
  label: new TranslatableMarkup('List WebProfiler collectors'),
  description: new TranslatableMarkup('Lists the WebProfiler data collectors and whether each one is enabled. Only enabled collectors record data in new profiles. Enable or disable them with webprofiler_configure_collectors.'),
  operation: ToolOperation::Read,
  permission: 'access webprofiler',
  output_definitions: [
    'collectors' => new ListOutputDefinition(
      label: new TranslatableMarkup('Collectors'),
      description: new TranslatableMarkup('The data collectors, sorted by label.'),
      item_definition: new MapOutputDefinition(
        label: new TranslatableMarkup('Collector'),
        description: new TranslatableMarkup('A data collector.'),
        property_definitions: [
          'id' => new OutputDefinition(
            data_type: 'string',
            label: new TranslatableMarkup('ID'),
            description: new TranslatableMarkup('The collector name.'),
          ),
          'label' => new OutputDefinition(
            data_type: 'string',
            label: new TranslatableMarkup('Label'),
            description: new TranslatableMarkup('The human readable name.'),
          ),
          'enabled' => new OutputDefinition(
            data_type: 'boolean',
            label: new TranslatableMarkup('Enabled'),
            description: new TranslatableMarkup('Whether the collector records data.'),
          ),
          'structured_data' => new OutputDefinition(
            data_type: 'boolean',
            label: new TranslatableMarkup('Structured data'),
            description: new TranslatableMarkup('Whether webprofiler_collector_data can read the data of this collector.'),
          ),
        ],
      ),
    ),
  ],
)]
final class ListCollectors extends ToolBase {

  /**
   * The collector settings.
   */
  protected CollectorSettings $collectorSettings;

  /**
   * {@inheritdoc}
   *
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The container to pull out services used in the plugin.
   * @param array<mixed> $configuration
   *   A configuration array containing information about the plugin instance.
   * @param string $plugin_id
   *   The plugin ID for the plugin instance.
   * @param mixed $plugin_definition
   *   The plugin implementation definition.
   *
   * @return static
   *   Returns an instance of this plugin.
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->collectorSettings = $container->get('webprofiler_tool.collector_settings');

    return $instance;
  }

  /**
   * {@inheritdoc}
   *
   * @param array<mixed> $values
   *   The values to execute the tool with.
   *
   * @return \Drupal\tool\ExecutableResult
   *   The result of the tool execution.
   */
  protected function doExecute(array $values): ExecutableResult {
    return ExecutableResult::success(
      new TranslatableMarkup('Listed the data collectors.'),
      ['collectors' => $this->collectorSettings->getCollectors()],
    );
  }

}
