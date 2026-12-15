<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop\Kernel\Retention;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\flowdrop\Retention\RetentionInfoInterface;
use Drupal\flowdrop\Retention\RetentionReportInterface;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the read-only retention report.
 *
 * @group flowdrop
 */
#[Group('flowdrop')]
final class RetentionReportTest extends RetentionKernelTestBase {

  /**
   * Tests the counts a dry run produces for pipelines.
   */
  public function testEligibilityCounts(): void {
    // Never eligible: a paused pipeline is live, whatever its age.
    $this->createPipeline('paused', 400);
    // Eligible as success-like: terminal and past the 30-day threshold.
    $this->createPipeline('completed', 40);
    // Not eligible: terminal but inside the 30-day threshold.
    $this->createPipeline('completed', 5);
    // Not eligible: failures are kept for 365 days, and 40 is not 365.
    $this->createPipeline('failed', 40);
    // Eligible as failure-like: past 365 days.
    $this->createPipeline('failed', 400);

    $row = $this->reportService()->report(TRUE)['flowdrop_pipeline'];

    $this->assertSame(5, $row->rows);
    $this->assertSame(1, $row->excludedRows, 'The paused pipeline must be excluded.');
    $this->assertSame(1, $row->eligibleSuccess);
    $this->assertSame(1, $row->eligibleFailure);
    $this->assertSame('off', $row->mode);
    $this->assertSame(RetentionInfoInterface::KIND_POLICY, $row->kind);
    $this->assertNull($row->error);

    $oldest = $row->oldest;
    $this->assertNotNull($oldest);
    $this->assertSame(400, intdiv($this->time()->getRequestTime() - $oldest, 86400));
  }

  /**
   * Tests that nothing the report touches removes or changes a row.
   */
  public function testReportNeverWrites(): void {
    $this->createPipeline('completed', 400);
    $this->createPipeline('failed', 400);

    $this->reportService()->report(TRUE);

    $statement = $this->connection()->select('flowdrop_pipeline', 'p')->countQuery()->execute();
    $this->assertNotNull($statement);
    $remaining = $statement->fetchField();
    $this->assertIsNumeric($remaining);
    $this->assertSame(2, (int) $remaining);
  }

  /**
   * Tests that the whole report is served from cache until refreshed.
   */
  public function testReportIsCachedUntilRefreshed(): void {
    $this->createPipeline('completed', 400);

    $service = $this->reportService();
    $first = $service->report(TRUE);
    $this->assertSame(1, $first['flowdrop_pipeline']->rows);

    $this->createPipeline('completed', 400);

    $cached = $service->report();
    $this->assertSame(1, $cached['flowdrop_pipeline']->rows, 'The second call must not re-scan.');

    $refreshed = $service->report(TRUE);
    $this->assertSame(2, $refreshed['flowdrop_pipeline']->rows);

    $cache = $this->container->get('cache.default');
    $item = $cache->get(RetentionReportInterface::CACHE_ID);
    $this->assertNotFalse($item);
  }

  /**
   * Tests the rows for stores another module already sweeps.
   */
  public function testExistingCleanupRowsReportTheirOwnPolicy(): void {
    $rows = $this->reportService()->report(TRUE);

    $interrupt = $rows['flowdrop_interrupt'];
    $this->assertSame(RetentionInfoInterface::KIND_EXISTING_CLEANUP, $interrupt->kind);
    $this->assertNotNull($interrupt->existingPolicy);
    $this->assertStringContainsString('7d', $interrupt->existingPolicy);

    $snapshot = $rows['flowdrop_workflow_snapshot'];
    $this->assertSame(RetentionInfoInterface::KIND_EXISTING_CLEANUP, $snapshot->kind);
    $this->assertNotNull($snapshot->existingPolicy);
    $this->assertStringContainsString('completed/failed', $snapshot->existingPolicy);

    $memory = $rows['flowdrop_memory_record'];
    $this->assertSame(RetentionInfoInterface::KIND_TTL, $memory->kind);
    $this->assertSame('TTL (expires)', $memory->existingPolicy);

    // No policy type claims an existing policy; FlowDrop governs those.
    $this->assertNull($rows['flowdrop_pipeline']->existingPolicy);
  }

  /**
   * Tests that a released-but-idle session is counted as held, not finished.
   *
   * Pre-2.x rows use `idle` to mean "released after a turn", and some of
   * them really are finished — but nothing stored separates those from a
   * session that has never run, so the report keeps them.
   */
  public function testIdleSessionIsCountedAsExcluded(): void {
    $this->createSession('idle', 400);
    $this->createSession('completed', 400);

    $row = $this->reportService()->report(TRUE)['flowdrop_session'];

    $this->assertSame(2, $row->rows);
    $this->assertSame(1, $row->excludedRows, 'The idle session must be held.');
    $this->assertSame(1, $row->eligibleSuccess);
  }

  /**
   * Tests that sizes are measured only where the database can answer.
   */
  public function testSizesAreMeasuredOnlyWhereTheDatabaseCan(): void {
    $this->createPipeline('completed', 1);

    $row = $this->reportService()->report(TRUE)['flowdrop_pipeline'];

    if ($this->databaseReportsTableSizes()) {
      $this->assertNotNull($row->bytes, 'MySQL/MariaDB can answer information_schema.');
      $this->assertGreaterThan(0, $row->bytes);
    }
    else {
      $this->assertNull($row->bytes, 'A database without information_schema must report no size, not fail.');
      $this->assertSame(1, $row->rows, 'Counts still work without sizes.');
    }
  }

  /**
   * Tests that the stored report does not lapse on a timer.
   *
   * Cron rebuilds it once a day and the status report reads only the cache,
   * so an expiry shorter than that interval would leave the status report
   * saying "not yet computed" for most of every day. The item is permanent
   * and relies on the config tags and the next build to be replaced.
   */
  public function testStoredReportIsPermanent(): void {
    $this->reportService()->report(TRUE);

    $item = $this->container->get('cache.default')->get(RetentionReportInterface::CACHE_ID);
    $this->assertNotFalse($item, 'The report is stored.');
    $this->assertSame(CacheBackendInterface::CACHE_PERMANENT, $item->expire, 'The stored report has no expiry.');
    foreach (RetentionReportInterface::CACHE_TAGS as $tag) {
      $this->assertContains($tag, $item->tags, "The stored report carries the $tag tag.");
    }
  }

  /**
   * Tests that changing a setting drops the stored report.
   *
   * The report renders the modes and thresholds it reads, so leaving a stale
   * answer standing after a config change would show the operator the
   * opposite of what they just configured.
   */
  public function testConfigChangeInvalidatesTheStoredReport(): void {
    $service = $this->reportService();
    $this->assertSame('off', $service->report(TRUE)['flowdrop_job']->mode);

    $this->config('flowdrop.settings')->set('retention.flowdrop_job.mode', 'delete')->save();

    $this->assertNull($service->cached(), 'The stored report must be invalidated by the config save.');
    $this->assertSame('delete', $service->report()['flowdrop_job']->mode);
  }

  /**
   * Tests that cached() never computes a report.
   */
  public function testCachedDoesNotCompute(): void {
    $service = $this->reportService();

    $this->assertNull($service->cached(), 'Nothing has been computed yet.');

    $service->report(TRUE);

    $this->assertNotNull($service->cached());
  }

  /**
   * Tests that snapshot eligibility follows the sweeper, not terminality.
   *
   * The snapshot cron deletes only the statuses named in
   * `snapshot_cleanup.statuses` — completed and failed by default. A
   * cancelled snapshot is terminal and can be arbitrarily old and still
   * never be collected, so counting it as eligible would promise a reclaim
   * that never arrives.
   */
  public function testSnapshotEligibilityFollowsTheConfiguredCleanupStatuses(): void {
    $this->createSnapshot('completed', 400);
    $this->createSnapshot('cancelled', 400);

    $row = $this->reportService()->report(TRUE)['flowdrop_workflow_snapshot'];

    $this->assertSame(2, $row->rows);
    $this->assertSame(0, $row->excludedRows, 'Both rows are terminal.');
    $this->assertSame(1, $row->eligibleSuccess, 'Only the completed snapshot is swept.');
    $this->assertSame(0, $row->eligibleFailure);
  }

  /**
   * Tests that widening the cleanup statuses widens the dry run with it.
   */
  public function testSnapshotEligibilityWidensWithTheCleanupConfig(): void {
    $this->createSnapshot('completed', 400);
    $this->createSnapshot('cancelled', 400);

    $this->config('flowdrop_runtime.settings')
      ->set('snapshot_cleanup.statuses', ['completed', 'failed', 'cancelled'])
      ->save();

    $row = $this->reportService()->report(TRUE)['flowdrop_workflow_snapshot'];

    $this->assertSame(2, $row->eligibleSuccess, 'Cancelled is now swept too.');
  }

  /**
   * Tests that a configured mode is reported but still sweeps nothing.
   */
  public function testConfiguredModeIsReportedAndStillDoesNothing(): void {
    $this->createPipeline('completed', 400);
    $this->config('flowdrop.settings')->set('retention.flowdrop_pipeline.mode', 'delete')->save();

    $row = $this->reportService()->report(TRUE)['flowdrop_pipeline'];

    $this->assertSame('delete', $row->mode);
    $this->assertSame(1, $row->rows, 'Setting a mode must not delete anything.');
    $this->assertSame(1, $row->eligibleSuccess);
  }

}
