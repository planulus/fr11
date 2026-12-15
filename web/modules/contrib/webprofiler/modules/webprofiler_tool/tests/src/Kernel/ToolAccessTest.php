<?php

declare(strict_types=1);

namespace Drupal\Tests\webprofiler_tool\Kernel;

use Drupal\tool\FailureCategory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that every tool requires the 'access webprofiler' permission.
 *
 * @group webprofiler
 */
#[Group('webprofiler')]
#[RunTestsInSeparateProcesses]
final class ToolAccessTest extends WebprofilerToolKernelTestBase {

  /**
   * Tests that an account without the permission is denied.
   *
   * @param string $tool_id
   *   The ID of the tool to run.
   * @param array<string, mixed> $values
   *   The input values, keyed by name.
   */
  #[DataProvider('toolProvider')]
  public function testAccessIsDeniedWithoutPermission(string $tool_id, array $values): void {
    $this->saveProfile('ff0001', 'http://localhost/node/1', [$this->databaseCollector([['SELECT 1', [], 0.01]])]);

    $result = $this->runTool($tool_id, $values, $this->otherUser);

    self::assertFalse($result->isSuccess());
    self::assertSame(FailureCategory::Access, $result->getFailureCategory());
  }

  /**
   * Provides every tool with valid input values.
   *
   * @return array<string, array{string, array<string, mixed>}>
   *   The tool ID and its input values, keyed by case name.
   */
  public static function toolProvider(): array {
    return [
      'find profiles' => ['webprofiler_find_profiles', []],
      'profile summary' => ['webprofiler_profile_summary', ['token' => 'ff0001']],
      'collector data' => ['webprofiler_collector_data', ['token' => 'ff0001', 'collector' => 'database']],
      'database queries' => ['webprofiler_database_queries', ['token' => 'ff0001']],
      'explain query' => ['webprofiler_explain_query', ['token' => 'ff0001', 'query_id' => 0]],
      'list collectors' => ['webprofiler_list_collectors', []],
      'configure collectors' => ['webprofiler_configure_collectors', ['enable' => ['cache']]],
    ];
  }

}
