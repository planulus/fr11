<?php

declare(strict_types=1);

namespace Drupal\Tests\webprofiler_tool\Kernel;

use Drupal\tool\FailureCategory;
use Drupal\webprofiler\DataCollector\CacheDataCollector;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the tools that find and read profiles.
 *
 * @group webprofiler
 */
#[Group('webprofiler')]
#[RunTestsInSeparateProcesses]
final class ProfileToolsTest extends WebprofilerToolKernelTestBase {

  /**
   * Tests that profiles matching a URL are listed, most recent first.
   */
  public function testFindsProfilesByUrl(): void {
    $now = $this->saveThreeProfiles();

    $outputs = $this->runToolSuccessfully('webprofiler_find_profiles', ['url' => '/node/']);

    self::assertSame([
      [
        'token' => 'aa0003',
        'url' => 'http://localhost/node/2',
        'method' => 'GET',
        'status_code' => 200,
        'ip' => '172.18.0.1',
        'time' => \gmdate(\DATE_ATOM, $now),
        'parent_token' => NULL,
      ],
      [
        'token' => 'aa0001',
        'url' => 'http://localhost/node/1',
        'method' => 'GET',
        'status_code' => 200,
        'ip' => '172.18.0.1',
        'time' => \gmdate(\DATE_ATOM, $now - 60),
        'parent_token' => NULL,
      ],
    ], $outputs['profiles']);
  }

  /**
   * Tests that sub-requests are only listed when asked for.
   *
   * A page load can run sub-requests for the same URL. Their profiles are
   * stored after the profile of the page, so they would otherwise come first.
   */
  public function testListsSubRequestsOnlyWhenAsked(): void {
    $page = $this->saveProfile('aa0010', 'http://localhost/node');
    $this->saveProfile('aa0011', 'http://localhost/node', parent: $page);

    $default = $this->runToolSuccessfully('webprofiler_find_profiles', ['url' => '/node']);
    self::assertSame(['aa0010'], \array_column($default['profiles'], 'token'));

    $all = $this->runToolSuccessfully('webprofiler_find_profiles', ['url' => '/node', 'include_sub_requests' => TRUE]);
    self::assertSame(['aa0011', 'aa0010'], \array_column($all['profiles'], 'token'));
    self::assertSame(['aa0010', NULL], \array_column($all['profiles'], 'parent_token'));

    $summary = $this->runToolSuccessfully('webprofiler_profile_summary', ['token' => 'aa0010']);
    self::assertNull($summary['parent_token']);
    self::assertSame(['aa0011'], $summary['sub_request_tokens']);

    $summary = $this->runToolSuccessfully('webprofiler_profile_summary', ['token' => 'aa0011']);
    self::assertSame('aa0010', $summary['parent_token']);
    self::assertSame([], $summary['sub_request_tokens']);
  }

  /**
   * Tests the method, status code, time range and limit filters.
   */
  public function testFiltersProfiles(): void {
    $now = $this->saveThreeProfiles();

    $tokens = fn(array $values): array => \array_column(
      $this->runToolSuccessfully('webprofiler_find_profiles', $values)['profiles'],
      'token',
    );

    self::assertSame(['aa0002'], $tokens(['method' => 'POST', 'status_code' => 403]));
    self::assertSame(['aa0003'], $tokens(['start' => \gmdate(\DATE_ATOM, $now - 10)]));
    self::assertSame(['aa0002', 'aa0001'], $tokens(['end' => \gmdate(\DATE_ATOM, $now - 10)]));
    self::assertSame(['aa0003', 'aa0002'], $tokens(['limit' => 2]));
  }

  /**
   * Tests the summary of a profile.
   */
  public function testSummarizesAProfile(): void {
    $time = \time() - 5;
    $cache = new CacheDataCollector();
    $cache->registerCacheMiss('render', 'entity_view:node:1');
    $this->saveProfile('bb0001', 'http://localhost/node/1', time: $time, collectors: [
      $this->databaseCollector([['SELECT 1', [], 0.1]]),
      $cache,
      $this->serviceContainer()->get('webprofiler.frontend'),
      $this->serviceContainer()->get('webprofiler.state'),
    ]);

    $outputs = $this->runToolSuccessfully('webprofiler_profile_summary', ['token' => 'bb0001']);

    self::assertSame('bb0001', $outputs['token']);
    self::assertSame('http://localhost/node/1', $outputs['url']);
    self::assertSame('GET', $outputs['method']);
    self::assertSame(200, $outputs['status_code']);
    self::assertSame(\gmdate(\DATE_ATOM, $time), $outputs['time']);
    self::assertSame(['database', 'cache', 'frontend', 'state'], $outputs['collectors']);
    self::assertSame(['hits' => 0, 'misses' => 1], $outputs['metrics']['cache']);
    self::assertSame(1, $outputs['metrics']['database']['query_count']);
    // The browser never reported on this page, and the state collector has
    // no structured data, so neither has metrics.
    self::assertSame(['database', 'cache'], \array_keys($outputs['metrics']));
  }

  /**
   * Tests that an unknown token is reported as an input error.
   */
  public function testSummaryOfAnUnknownTokenFails(): void {
    $result = $this->runTool('webprofiler_profile_summary', ['token' => 'cc9999']);

    self::assertFalse($result->isSuccess());
    self::assertSame(FailureCategory::Input, $result->getFailureCategory());
    self::assertStringContainsString('cc9999', (string) $result->getMessage());
  }

  /**
   * Tests that the lists of a collector can be paged through.
   */
  public function testPagesThroughCollectorData(): void {
    $this->saveProfile('dd0001', 'http://localhost/node/1', [
      $this->databaseCollector([
        ['SELECT 1', [], 0.3],
        ['SELECT 2', [], 0.1],
        ['SELECT 3', [], 0.2],
      ]),
    ]);

    $outputs = $this->runToolSuccessfully('webprofiler_collector_data', [
      'token' => 'dd0001',
      'collector' => 'database',
      'limit' => 1,
      'offset' => 1,
    ]);

    self::assertSame(3, $outputs['data']['query_count']);
    self::assertSame(['SELECT 3'], \array_column($outputs['data']['queries'], 'query'));
    self::assertSame(['queries' => 3], $outputs['totals']);
  }

  /**
   * Tests that a collector missing from the profile is reported.
   */
  public function testCollectorMissingFromTheProfileFails(): void {
    $this->saveProfile('dd0002', 'http://localhost/node/1', [$this->databaseCollector([])]);

    $result = $this->runTool('webprofiler_collector_data', ['token' => 'dd0002', 'collector' => 'cache']);

    self::assertFalse($result->isSuccess());
    self::assertSame(FailureCategory::Input, $result->getFailureCategory());
    self::assertStringContainsString('database', (string) $result->getMessage());
  }

  /**
   * Tests that a collector without structured data is reported.
   */
  public function testCollectorWithoutStructuredDataFails(): void {
    $this->saveProfile('dd0003', 'http://localhost/node/1', [$this->serviceContainer()->get('webprofiler.state')]);

    $result = $this->runTool('webprofiler_collector_data', ['token' => 'dd0003', 'collector' => 'state']);

    self::assertFalse($result->isSuccess());
    self::assertSame(FailureCategory::Input, $result->getFailureCategory());
    self::assertStringContainsString('state', (string) $result->getMessage());
  }

  /**
   * Stores two profiles of node pages and one of the login page.
   *
   * @return int
   *   The time of the most recent profile, as a Unix timestamp.
   */
  private function saveThreeProfiles(): int {
    $now = \time();
    $this->saveProfile('aa0001', 'http://localhost/node/1', time: $now - 60);
    $this->saveProfile('aa0002', 'http://localhost/user/login', method: 'POST', status_code: 403, time: $now - 30);
    $this->saveProfile('aa0003', 'http://localhost/node/2', time: $now);

    return $now;
  }

}
