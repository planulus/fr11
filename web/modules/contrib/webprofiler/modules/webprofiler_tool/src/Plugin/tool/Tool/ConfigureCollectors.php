<?php

declare(strict_types=1);

namespace Drupal\webprofiler_tool\Plugin\tool\Tool;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\Exception\InputException;
use Drupal\tool\ExecutableResult;
use Drupal\tool\Tool\ToolBase;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinition;
use Drupal\tool\TypedData\ListInputDefinition;
use Drupal\tool\TypedData\ListOutputDefinition;
use Drupal\tool\TypedData\MapOutputDefinition;
use Drupal\tool\TypedData\OutputDefinition;
use Drupal\webprofiler_tool\CollectorSettings;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Enables and disables data collectors.
 */
#[Tool(
  id: 'webprofiler_configure_collectors',
  label: new TranslatableMarkup('Configure WebProfiler collectors'),
  description: new TranslatableMarkup('Enables or disables WebProfiler data collectors. Only enabled collectors record data, so enable the collectors you need before loading the page to profile. The change applies from the next request; stored profiles keep the data they have. List the collectors with webprofiler_list_collectors.'),
  operation: ToolOperation::Write,
  destructive: FALSE,
  permission: 'access webprofiler',
  input_definitions: [
    'enable' => new ListInputDefinition(
      label: new TranslatableMarkup('Enable'),
      description: new TranslatableMarkup('The names of the collectors to enable.'),
      required: FALSE,
      item_definition: new InputDefinition(
        data_type: 'string',
        label: new TranslatableMarkup('Collector'),
        description: new TranslatableMarkup('A collector name.'),
        examples: ['cache', 'events'],
      ),
    ),
    'disable' => new ListInputDefinition(
      label: new TranslatableMarkup('Disable'),
      description: new TranslatableMarkup('The names of the collectors to disable.'),
      required: FALSE,
      item_definition: new InputDefinition(
        data_type: 'string',
        label: new TranslatableMarkup('Collector'),
        description: new TranslatableMarkup('A collector name.'),
        examples: ['services'],
      ),
    ),
  ],
  output_definitions: [
    'collectors' => new ListOutputDefinition(
      label: new TranslatableMarkup('Collectors'),
      description: new TranslatableMarkup('The data collectors after the change, sorted by label.'),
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
final class ConfigureCollectors extends ToolBase {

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
    try {
      $this->collectorSettings->update($values['enable'] ?? [], $values['disable'] ?? []);
    }
    catch (\InvalidArgumentException $e) {
      throw new InputException($e->getMessage(), inputNames: ['enable', 'disable'], previous: $e);
    }

    return ExecutableResult::success(
      new TranslatableMarkup('Updated the data collectors. The change applies from the next request.'),
      ['collectors' => $this->collectorSettings->getCollectors()],
    );
  }

}
