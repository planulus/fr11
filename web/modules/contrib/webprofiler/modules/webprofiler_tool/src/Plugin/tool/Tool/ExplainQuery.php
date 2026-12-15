<?php

declare(strict_types=1);

namespace Drupal\webprofiler_tool\Plugin\tool\Tool;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\StatementInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\Exception\InputException;
use Drupal\tool\ExecutableResult;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinition;
use Drupal\tool\TypedData\ListOutputDefinition;
use Drupal\tool\TypedData\MapOutputDefinition;
use Drupal\tool\TypedData\OutputDefinition;
use Drupal\webprofiler_tool\Tool\ProfilerToolBase;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Returns the plan of a query of a profile.
 */
#[Tool(
  id: 'webprofiler_explain_query',
  label: new TranslatableMarkup('Explain a WebProfiler database query'),
  description: new TranslatableMarkup('Runs EXPLAIN for one SELECT query of a WebProfiler profile against the current database, to show how the database executes it, for example whether it uses an index. The query runs with the arguments it had when the page was profiled.'),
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
    'query_id' => new InputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Query ID'),
      description: new TranslatableMarkup('The ID of the query, as returned by webprofiler_database_queries.'),
      constraints: ['Range' => ['min' => 0]],
    ),
  ],
  output_definitions: [
    'query' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Query'),
      description: new TranslatableMarkup('The SQL statement that was explained.'),
    ),
    'plan' => new ListOutputDefinition(
      label: new TranslatableMarkup('Plan'),
      description: new TranslatableMarkup('The rows EXPLAIN returned. The columns depend on the database driver.'),
      item_definition: new MapOutputDefinition(
        label: new TranslatableMarkup('Row'),
        description: new TranslatableMarkup('One row of the plan, keyed by column name.'),
      ),
    ),
  ],
)]
final class ExplainQuery extends ProfilerToolBase {

  /**
   * The database connection.
   */
  protected Connection $database;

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
    $instance->database = $container->get('database');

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
    $profile = $this->loadProfile($values['token']);
    $queries = $this->getStructuredCollector($profile, 'database', 'token')->getStructuredData()['queries'];

    $matches = \array_filter($queries, static fn(array $query): bool => $query['id'] === $values['query_id']);
    $query = \reset($matches);
    if ($query === FALSE) {
      throw new InputException(
        new TranslatableMarkup('The profile @token has no query with ID @id. It ran @count queries.', [
          '@token' => $profile->getToken(),
          '@id' => $values['query_id'],
          '@count' => \count($queries),
        ]),
        inputNames: ['query_id'],
      );
    }

    $type = \strtoupper((string) \strtok(\ltrim($query['query']), " \n\t("));
    if ($type !== 'SELECT') {
      throw new InputException(
        new TranslatableMarkup('Only SELECT queries can be explained. Query @id starts with @type.', [
          '@id' => $values['query_id'],
          '@type' => $type,
        ]),
        inputNames: ['query_id'],
      );
    }

    $statement = $this->database->query('EXPLAIN ' . $query['query'], $query['args']);
    \assert($statement instanceof StatementInterface);
    $plan = \array_map(
      static fn(object $row): array => (array) $row,
      $statement->fetchAll(),
    );

    return ExecutableResult::success(
      new TranslatableMarkup('Explained query @id of profile @token.', [
        '@id' => $values['query_id'],
        '@token' => $profile->getToken(),
      ]),
      [
        'query' => $query['query'],
        'plan' => $plan,
      ],
    );
  }

}
