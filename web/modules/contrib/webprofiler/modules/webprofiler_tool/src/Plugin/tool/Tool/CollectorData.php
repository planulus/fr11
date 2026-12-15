<?php

declare(strict_types=1);

namespace Drupal\webprofiler_tool\Plugin\tool\Tool;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\ExecutableResult;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinition;
use Drupal\tool\TypedData\MapOutputDefinition;
use Drupal\webprofiler_tool\Tool\ProfilerToolBase;

/**
 * Returns the data of one collector of a profile.
 */
#[Tool(
  id: 'webprofiler_collector_data',
  label: new TranslatableMarkup('Read WebProfiler collector data'),
  description: new TranslatableMarkup('Returns the data one collector recorded for a WebProfiler profile, such as the traced events of the time collector (slowest first), the cache entries of the cache collector (most misses first), or the called event listeners of the events collector. Long lists are paged with limit and offset; totals gives the full size of each list. Durations are in milliseconds and sizes in bytes.'),
  operation: ToolOperation::Read,
  permission: 'access webprofiler',
  input_definitions: [
    'token' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Token'),
      description: new TranslatableMarkup('The profile token, from the X-Debug-Token response header or the webprofiler_find_profiles tool.'),
      constraints: ['NotBlank' => []],
      examples: ['a1b2c3'],
    ),
    'collector' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Collector'),
      description: new TranslatableMarkup('The collector name, as listed by webprofiler_profile_summary.'),
      constraints: ['NotBlank' => []],
      examples: ['time', 'database', 'cache', 'events', 'blocks', 'views', 'memory', 'frontend'],
    ),
    'limit' => new InputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Limit'),
      description: new TranslatableMarkup('The maximum number of items to return from each list.'),
      required: FALSE,
      default_value: 50,
      constraints: ['Range' => ['min' => 1, 'max' => 500]],
    ),
    'offset' => new InputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Offset'),
      description: new TranslatableMarkup('The number of items to skip at the start of each list.'),
      required: FALSE,
      default_value: 0,
      constraints: ['Range' => ['min' => 0]],
    ),
  ],
  output_definitions: [
    'data' => new MapOutputDefinition(
      label: new TranslatableMarkup('Data'),
      description: new TranslatableMarkup('The data the collector recorded, with each list limited to the requested page.'),
    ),
    'totals' => new MapOutputDefinition(
      label: new TranslatableMarkup('Totals'),
      description: new TranslatableMarkup('The full number of items in each list of data, keyed by the name of the list.'),
    ),
  ],
)]
final class CollectorData extends ProfilerToolBase {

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
    $profile = $this->loadProfile($values['token']);
    $collector = $this->getStructuredCollector($profile, $values['collector'], 'collector');

    $data = $collector->getStructuredData();
    $totals = [];
    foreach ($data as $key => $value) {
      if (\is_array($value) && \array_is_list($value)) {
        $totals[$key] = \count($value);
        $data[$key] = \array_slice($value, $values['offset'] ?? 0, $values['limit'] ?? 50);
      }
    }

    return ExecutableResult::success(
      new TranslatableMarkup('Read the @collector data of profile @token.', [
        '@collector' => $values['collector'],
        '@token' => $profile->getToken(),
      ]),
      [
        'data' => $data,
        'totals' => $totals,
      ],
    );
  }

}
