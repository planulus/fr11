<?php

declare(strict_types=1);

namespace Drupal\webprofiler_tool\Plugin\tool\Tool;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\ExecutableResult;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinition;
use Drupal\tool\TypedData\ListOutputDefinition;
use Drupal\tool\TypedData\MapOutputDefinition;
use Drupal\tool\TypedData\OutputDefinition;
use Drupal\webprofiler_tool\Tool\ProfilerToolBase;

/**
 * Lists the database queries of a profile.
 */
#[Tool(
  id: 'webprofiler_database_queries',
  label: new TranslatableMarkup('List WebProfiler database queries'),
  description: new TranslatableMarkup('Lists the database queries of a WebProfiler profile, slowest first, with the code that ran each one, and the queries that ran more than once, which often point to a missing cache or an N+1 query pattern. Get the plan of a slow SELECT query with webprofiler_explain_query.'),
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
    'limit' => new InputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Limit'),
      description: new TranslatableMarkup('The maximum number of queries, and of repeated queries, to return.'),
      required: FALSE,
      default_value: 20,
      constraints: ['Range' => ['min' => 1, 'max' => 500]],
    ),
    'offset' => new InputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Offset'),
      description: new TranslatableMarkup('The number of queries to skip, slowest first.'),
      required: FALSE,
      default_value: 0,
      constraints: ['Range' => ['min' => 0]],
    ),
  ],
  output_definitions: [
    'query_count' => new OutputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Query count'),
      description: new TranslatableMarkup('The number of queries the request ran.'),
    ),
    'total_time_ms' => new OutputDefinition(
      data_type: 'float',
      label: new TranslatableMarkup('Total time'),
      description: new TranslatableMarkup('The time spent running all the queries, in milliseconds.'),
    ),
    'queries' => new ListOutputDefinition(
      label: new TranslatableMarkup('Queries'),
      description: new TranslatableMarkup('The requested page of queries, slowest first.'),
      item_definition: new MapOutputDefinition(
        label: new TranslatableMarkup('Query'),
        description: new TranslatableMarkup('A query the request ran.'),
        property_definitions: [
          'id' => new OutputDefinition(
            data_type: 'integer',
            label: new TranslatableMarkup('ID'),
            description: new TranslatableMarkup('The position of the query in execution order, starting at 0.'),
          ),
          'query' => new OutputDefinition(
            data_type: 'string',
            label: new TranslatableMarkup('Query'),
            description: new TranslatableMarkup('The SQL statement, with placeholders.'),
          ),
          'args' => new MapOutputDefinition(
            label: new TranslatableMarkup('Arguments'),
            description: new TranslatableMarkup('The values of the placeholders.'),
          ),
          'database' => new OutputDefinition(
            data_type: 'string',
            label: new TranslatableMarkup('Database'),
            description: new TranslatableMarkup('The database connection key.'),
          ),
          'target' => new OutputDefinition(
            data_type: 'string',
            label: new TranslatableMarkup('Target'),
            description: new TranslatableMarkup('The database connection target.'),
          ),
          'caller' => new OutputDefinition(
            data_type: 'string',
            label: new TranslatableMarkup('Caller'),
            description: new TranslatableMarkup('The method that ran the query.'),
          ),
          'time_ms' => new OutputDefinition(
            data_type: 'float',
            label: new TranslatableMarkup('Time'),
            description: new TranslatableMarkup('The time spent running the query, in milliseconds.'),
          ),
        ],
      ),
    ),
    'repeated' => new ListOutputDefinition(
      label: new TranslatableMarkup('Repeated queries'),
      description: new TranslatableMarkup('The SQL statements that ran more than once, most runs first.'),
      item_definition: new MapOutputDefinition(
        label: new TranslatableMarkup('Repeated query'),
        description: new TranslatableMarkup('A SQL statement that ran more than once.'),
        property_definitions: [
          'query' => new OutputDefinition(
            data_type: 'string',
            label: new TranslatableMarkup('Query'),
            description: new TranslatableMarkup('The SQL statement, with placeholders.'),
          ),
          'count' => new OutputDefinition(
            data_type: 'integer',
            label: new TranslatableMarkup('Count'),
            description: new TranslatableMarkup('How many times the statement ran.'),
          ),
          'total_time_ms' => new OutputDefinition(
            data_type: 'float',
            label: new TranslatableMarkup('Total time'),
            description: new TranslatableMarkup('The time spent running the statement, in milliseconds.'),
          ),
        ],
      ),
    ),
  ],
)]
final class DatabaseQueries extends ProfilerToolBase {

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
    $data = $this->getStructuredCollector($profile, 'database', 'token')->getStructuredData();
    $limit = $values['limit'] ?? 20;

    $repeated = [];
    foreach ($data['queries'] as $query) {
      $repeated[$query['query']] ??= ['query' => $query['query'], 'count' => 0, 'total_time_ms' => 0.0];
      $repeated[$query['query']]['count']++;
      $repeated[$query['query']]['total_time_ms'] += $query['time_ms'];
    }
    $repeated = \array_filter($repeated, static fn(array $query): bool => $query['count'] > 1);
    \usort($repeated, static fn(array $a, array $b): int => [$b['count'], $b['total_time_ms']] <=> [$a['count'], $a['total_time_ms']]);
    $repeated = \array_map(static fn(array $query): array => ['total_time_ms' => \round($query['total_time_ms'], 2)] + $query, $repeated);

    return ExecutableResult::success(
      new TranslatableMarkup('Listed the queries of profile @token.', ['@token' => $profile->getToken()]),
      [
        'query_count' => $data['query_count'],
        'total_time_ms' => $data['total_time_ms'],
        'queries' => \array_slice($data['queries'], $values['offset'] ?? 0, $limit),
        'repeated' => \array_slice($repeated, 0, $limit),
      ],
    );
  }

}
