<?php

declare(strict_types=1);

namespace Drupal\Tests\webprofiler_tool\Kernel;

use Drupal\tool\FailureCategory;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the tools that read the database queries of a profile.
 *
 * @group webprofiler
 */
#[Group('webprofiler')]
#[RunTestsInSeparateProcesses]
final class DatabaseToolsTest extends WebprofilerToolKernelTestBase {

  /**
   * Tests that queries are listed slowest first, with repeated queries.
   */
  public function testListsSlowestAndRepeatedQueries(): void {
    $repeated = 'SELECT * FROM node WHERE nid = :nid';
    $this->saveProfile('ee0001', 'http://localhost/node/1', [
      $this->databaseCollector([
        [$repeated, [':nid' => 1], 0.05],
        [$repeated, [':nid' => 2], 0.04],
        ['SELECT 1', [], 0.2],
      ]),
    ]);

    $outputs = $this->runToolSuccessfully('webprofiler_database_queries', ['token' => 'ee0001', 'limit' => 2]);

    self::assertSame(3, $outputs['query_count']);
    self::assertEqualsWithDelta(290.0, $outputs['total_time_ms'], 10.0);
    self::assertSame([2, 0], \array_column($outputs['queries'], 'id'));
    self::assertSame('Drupal\node\NodeStorage::load', $outputs['queries'][0]['caller']);
    self::assertCount(1, $outputs['repeated']);
    self::assertSame($repeated, $outputs['repeated'][0]['query']);
    self::assertSame(2, $outputs['repeated'][0]['count']);
    self::assertEqualsWithDelta(90.0, $outputs['repeated'][0]['total_time_ms'], 10.0);
  }

  /**
   * Tests the plan of a SELECT query.
   */
  public function testExplainsASelectQuery(): void {
    $query =$this->serviceContainer()->get('database')
      ->prefixTables('SELECT name FROM {users_field_data} WHERE uid = :uid');
    $this->saveProfile('ee0002', 'http://localhost/user/1', [
      $this->databaseCollector([[$query, [':uid' => 1], 0.01]]),
    ]);

    $outputs = $this->runToolSuccessfully('webprofiler_explain_query', ['token' => 'ee0002', 'query_id' => 0]);

    self::assertSame($query, $outputs['query']);
    self::assertNotEmpty($outputs['plan']);
    self::assertIsArray($outputs['plan'][0]);
  }

  /**
   * Tests that only SELECT queries are explained.
   */
  public function testRefusesToExplainOtherStatements(): void {
    $this->saveProfile('ee0003', 'http://localhost/node/1', [
      $this->databaseCollector([['DELETE FROM cache_render', [], 0.01]]),
    ]);

    $result = $this->runTool('webprofiler_explain_query', ['token' => 'ee0003', 'query_id' => 0]);

    self::assertFalse($result->isSuccess());
    self::assertSame(FailureCategory::Input, $result->getFailureCategory());
    self::assertStringContainsString('SELECT', (string) $result->getMessage());
  }

  /**
   * Tests that an unknown query id is reported.
   */
  public function testUnknownQueryIdFails(): void {
    $this->saveProfile('ee0004', 'http://localhost/node/1', [
      $this->databaseCollector([['SELECT 1', [], 0.01]]),
    ]);

    $result = $this->runTool('webprofiler_explain_query', ['token' => 'ee0004', 'query_id' => 7]);

    self::assertFalse($result->isSuccess());
    self::assertSame(FailureCategory::Input, $result->getFailureCategory());
    self::assertStringContainsString('7', (string) $result->getMessage());
  }

}
