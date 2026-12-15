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
 * Lists stored profiles.
 */
#[Tool(
  id: 'webprofiler_find_profiles',
  label: new TranslatableMarkup('Find WebProfiler profiles'),
  description: new TranslatableMarkup('Lists stored WebProfiler profiles, most recent first. A profile records one request; its token identifies it for the other WebProfiler tools. The token of a page loaded in a browser is also in the X-Debug-Token response header.'),
  operation: ToolOperation::Read,
  permission: 'access webprofiler',
  input_definitions: [
    'url' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('URL'),
      description: new TranslatableMarkup('Only profiles whose URL contains this text.'),
      required: FALSE,
      examples: ['/node/1'],
    ),
    'method' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('HTTP method'),
      description: new TranslatableMarkup('Only profiles of requests with this HTTP method.'),
      required: FALSE,
      examples: ['GET', 'POST'],
    ),
    'status_code' => new InputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Status code'),
      description: new TranslatableMarkup('Only profiles of responses with this HTTP status code.'),
      required: FALSE,
      examples: [200, 500],
    ),
    'start' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Start'),
      description: new TranslatableMarkup('Only profiles recorded at or after this date and time, as an ISO 8601 date or a relative time.'),
      required: FALSE,
      examples: ['2026-11-06T10:00:00+00:00', '-10 minutes'],
    ),
    'end' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('End'),
      description: new TranslatableMarkup('Only profiles recorded at or before this date and time, as an ISO 8601 date or a relative time.'),
      required: FALSE,
      examples: ['2026-11-06T11:00:00+00:00', 'now'],
    ),
    'include_sub_requests' => new InputDefinition(
      data_type: 'boolean',
      label: new TranslatableMarkup('Include sub-requests'),
      description: new TranslatableMarkup('Whether to also list the profiles of sub-requests, which a page load can run for the same URL. By default only main requests are listed.'),
      required: FALSE,
      default_value: FALSE,
    ),
    'limit' => new InputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Limit'),
      description: new TranslatableMarkup('The maximum number of profiles to return.'),
      required: FALSE,
      default_value: 20,
      constraints: ['Range' => ['min' => 1, 'max' => 100]],
    ),
  ],
  output_definitions: [
    'profiles' => new ListOutputDefinition(
      label: new TranslatableMarkup('Profiles'),
      description: new TranslatableMarkup('The matching profiles, most recent first.'),
      item_definition: new MapOutputDefinition(
        label: new TranslatableMarkup('Profile'),
        description: new TranslatableMarkup('A stored profile.'),
        property_definitions: [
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
        ],
      ),
    ),
  ],
)]
final class FindProfiles extends ProfilerToolBase {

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
    $this->profiler->disable();

    $results = $this->profiler->find(
      NULL,
      $values['url'] ?? NULL,
      $values['limit'] ?? 20,
      $values['method'] ?? NULL,
      $values['start'] ?? NULL,
      $values['end'] ?? NULL,
      isset($values['status_code']) ? (string) $values['status_code'] : NULL,
      (bool) ($values['include_sub_requests'] ?? FALSE) ? NULL : static fn(array $result): bool => ($result['parent'] ?? '') === '',
    );

    $profiles = \array_map(static fn(array $result): array => [
      'token' => $result['token'],
      'url' => $result['url'],
      'method' => $result['method'],
      'status_code' => (int) $result['status_code'],
      'ip' => (string) $result['ip'],
      'time' => \gmdate(\DATE_ATOM, (int) $result['time']),
      'parent_token' => ($result['parent'] ?? '') !== '' ? $result['parent'] : NULL,
    ], $results);

    return ExecutableResult::success(
      new TranslatableMarkup('Found @count profiles.', ['@count' => \count($profiles)]),
      ['profiles' => $profiles],
    );
  }

}
