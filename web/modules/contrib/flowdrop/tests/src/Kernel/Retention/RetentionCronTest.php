<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop\Kernel\Retention;

use Drupal\flowdrop\Hook\CronHooks;
use Drupal\flowdrop\Retention\RetentionReportInterface;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the daily cron warm of the retention report.
 *
 * @group flowdrop
 */
#[Group('flowdrop')]
final class RetentionCronTest extends RetentionKernelTestBase {

  /**
   * Tests that cron builds the report when there is none.
   */
  public function testCronBuildsTheReport(): void {
    $this->createPipeline('completed', 400);

    $this->assertNull($this->reportService()->cached(), 'Nothing is warm before cron.');
    $this->assertNull($this->container->get('state')->get(CronHooks::LAST_WARMED_STATE));

    $this->cronHooks()->cron();

    $cached = $this->reportService()->cached();
    $this->assertNotNull($cached, 'Cron must leave a report behind.');
    $this->assertSame(1, $cached['flowdrop_pipeline']->rows);
    $this->assertSame(
      $this->time()->getRequestTime(),
      $this->container->get('state')->get(CronHooks::LAST_WARMED_STATE),
    );
  }

  /**
   * Tests that a second cron run inside the day does not recount.
   *
   * A site running cron every minute would otherwise spend the day counting
   * tables nobody is looking at.
   */
  public function testCronDoesNotRecountWithinTheInterval(): void {
    $this->createPipeline('completed', 400);
    $this->cronHooks()->cron();

    $first = $this->reportService()->cached();
    $this->assertNotNull($first);

    // A change cron must not pick up, because it must not re-measure.
    $this->createPipeline('completed', 400);
    $this->cronHooks()->cron();

    $second = $this->reportService()->cached();
    $this->assertNotNull($second);
    $this->assertSame(
      $first['flowdrop_pipeline']->generated,
      $second['flowdrop_pipeline']->generated,
      'The report was rebuilt inside the 24-hour interval.',
    );
    $this->assertSame(1, $second['flowdrop_pipeline']->rows, 'The stale count is the proof it did not re-measure.');
  }

  /**
   * Tests that cron refills an emptied cache without waiting out the interval.
   */
  public function testCronRebuildsWithinTheIntervalWhenTheCacheIsEmpty(): void {
    $this->createPipeline('completed', 400);
    $this->cronHooks()->cron();
    $cache = $this->container->get('cache.default');
    $this->assertNotFalse($cache->get(RetentionReportInterface::CACHE_ID));

    // A cache rebuild (or a tag invalidation from a settings save) takes the
    // stored report away while the state stamp still says "warmed today".
    // The status report reads only the cache, so the next cron run must
    // rebuild rather than wait out the rest of the day.
    $cache->delete(RetentionReportInterface::CACHE_ID);
    $this->assertFalse($cache->get(RetentionReportInterface::CACHE_ID), 'The cache is empty and the stamp is fresh.');

    $this->createPipeline('completed', 400);
    $this->cronHooks()->cron();

    $cached = $this->reportService()->cached();
    $this->assertNotNull($cached, 'Cron must refill an emptied cache inside the interval.');
    $this->assertSame(2, $cached['flowdrop_pipeline']->rows, 'The refill is a fresh measurement.');
  }

  /**
   * Tests that cron rebuilds once the interval has elapsed.
   */
  public function testCronRebuildsAfterTheInterval(): void {
    $this->createPipeline('completed', 400);
    $this->cronHooks()->cron();

    $this->createPipeline('completed', 400);
    $this->container->get('state')->set(
      CronHooks::LAST_WARMED_STATE,
      $this->time()->getRequestTime() - CronHooks::WARM_INTERVAL - 1,
    );
    $this->cronHooks()->cron();

    $cached = $this->reportService()->cached();
    $this->assertNotNull($cached);
    $this->assertSame(2, $cached['flowdrop_pipeline']->rows);
  }

  /**
   * Tests that cron deletes nothing.
   */
  public function testCronDeletesNothing(): void {
    $this->createPipeline('completed', 400);
    $this->createPipeline('failed', 400);

    $this->cronHooks()->cron();

    $statement = $this->connection()->select('flowdrop_pipeline', 'p')->countQuery()->execute();
    $this->assertNotNull($statement);
    $remaining = $statement->fetchField();
    $this->assertIsNumeric($remaining);
    $this->assertSame(2, (int) $remaining);
  }

  /**
   * Tests that the dispatched cron hook is the configured service.
   */
  public function testDispatchedHookIsTheConfiguredService(): void {
    $this->assertSame(
      $this->container->get(CronHooks::class),
      $this->container->get('flowdrop.retention_cron_hooks'),
    );

    $this->createPipeline('completed', 400);
    $this->container->get('cron')->run();

    $this->assertNotNull($this->reportService()->cached(), 'A real cron run must warm the report.');
  }

  /**
   * The registered cron hook service.
   *
   * @return \Drupal\flowdrop\Hook\CronHooks
   *   The hook class.
   */
  private function cronHooks(): CronHooks {
    $service = $this->container->get('flowdrop.retention_cron_hooks');
    $this->assertInstanceOf(CronHooks::class, $service);

    return $service;
  }

}
