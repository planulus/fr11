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
use Drupal\webprofiler\DataCollector\StructuredDataCollectorInterface;
use Drupal\webprofiler_tool\Tool\ProfilerToolBase;
use Symfony\Component\HttpKernel\Profiler\Profile;

/**
 * Summarizes a profile.
 */
#[Tool(
  id: 'webprofiler_profile_summary',
  label: new TranslatableMarkup('Summarize a WebProfiler profile'),
  description: new TranslatableMarkup('Summarizes one WebProfiler profile: the request, the data collectors that were enabled, and the headline metrics of each collector, such as total time, peak memory, database query count and time, cache hits and misses, and the browser metrics (navigation timing and Core Web Vitals) reported when the page was loaded in a browser. Start here to find where a request spent its time, then read the details with webprofiler_collector_data or webprofiler_database_queries.'),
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
  ],
  output_definitions: [
    'token' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Token'),
      description: new TranslatableMarkup('The profile token.'),
    ),
    'url' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('URL'),
      description: new TranslatableMarkup('The requested URL.'),
    ),
    'method' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('HTTP method'),
      description: new TranslatableMarkup('The HTTP method of the request.'),
    ),
    'status_code' => new OutputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Status code'),
      description: new TranslatableMarkup('The HTTP status code of the response.'),
    ),
    'ip' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('IP address'),
      description: new TranslatableMarkup('The IP address of the client.'),
    ),
    'time' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Time'),
      description: new TranslatableMarkup('When the request was made, as an ISO 8601 date.'),
    ),
    'parent_token' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Parent token'),
      description: new TranslatableMarkup('The token of the main request, when this profile is a sub-request; null for a main request.'),
      nullable: TRUE,
    ),
    'sub_request_tokens' => new ListOutputDefinition(
      label: new TranslatableMarkup('Sub-request tokens'),
      description: new TranslatableMarkup('The tokens of the sub-requests this request ran, each with its own profile.'),
      item_definition: new OutputDefinition(
        data_type: 'string',
        label: new TranslatableMarkup('Token'),
        description: new TranslatableMarkup('A profile token.'),
      ),
    ),
    'collectors' => new ListOutputDefinition(
      label: new TranslatableMarkup('Collectors'),
      description: new TranslatableMarkup('The data collectors that recorded data for this request.'),
      item_definition: new OutputDefinition(
        data_type: 'string',
        label: new TranslatableMarkup('Collector'),
        description: new TranslatableMarkup('A collector name.'),
      ),
    ),
    'metrics' => new MapOutputDefinition(
      label: new TranslatableMarkup('Metrics'),
      description: new TranslatableMarkup('Headline metrics keyed by collector name. Durations are in milliseconds (keys ending in _ms) and sizes in bytes (keys ending in _bytes). A time collector without total_ms means the request was not traced.'),
    ),
  ],
)]
final class ProfileSummary extends ProfilerToolBase {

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

    $metrics = [];
    foreach ($profile->getCollectors() as $name => $collector) {
      if ($collector instanceof StructuredDataCollectorInterface) {
        $collector_metrics = $collector->getMetrics();
        if ($collector_metrics !== []) {
          $metrics[$name] = $collector_metrics;
        }
      }
    }

    return ExecutableResult::success(
      new TranslatableMarkup('Summarized profile @token.', ['@token' => $profile->getToken()]),
      [
        'token' => $profile->getToken(),
        'url' => (string) $profile->getUrl(),
        'method' => (string) $profile->getMethod(),
        'status_code' => (int) $profile->getStatusCode(),
        'ip' => (string) $profile->getIp(),
        'time' => \gmdate(\DATE_ATOM, $profile->getTime()),
        'parent_token' => $profile->getParentToken(),
        'sub_request_tokens' => \array_map(static fn(Profile $child): string => $child->getToken(), $profile->getChildren()),
        'collectors' => \array_keys($profile->getCollectors()),
        'metrics' => $metrics,
      ],
    );
  }

}
