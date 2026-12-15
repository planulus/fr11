<?php

declare(strict_types=1);

namespace Drupal\Tests\webprofiler\Unit\DataCollector;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Event\StatementExecutionEndEvent;
use Drupal\Tests\UnitTestCase;
use Drupal\tracer\EventDispatcher\EventDispatcherTraceableInterface;
use Drupal\tracer\TracerFactory;
use Drupal\webprofiler\DataCollector\BlocksDataCollector;
use Drupal\webprofiler\DataCollector\CacheDataCollector;
use Drupal\webprofiler\DataCollector\DatabaseDataCollector;
use Drupal\webprofiler\DataCollector\EventsDataCollector;
use Drupal\webprofiler\DataCollector\FrontendDataCollector;
use Drupal\webprofiler\DataCollector\MemoryDataCollector;
use Drupal\webprofiler\DataCollector\StructuredDataCollectorInterface;
use Drupal\webprofiler\DataCollector\TimeDataCollector;
use Drupal\webprofiler\DataCollector\ViewsDataCollector;
use Drupal\webprofiler\Views\ViewExecutableFactoryWrapper;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Stopwatch\StopwatchEvent;

/**
 * Tests the structured data that collectors expose to non-HTML callers.
 *
 * @group webprofiler
 */
#[Group('webprofiler')]
final class StructuredDataCollectorTest extends UnitTestCase {

  /**
   * Tests that traced events are reported slowest first, relative to start.
   */
  public function testTimeCollectorReportsSlowestEventsFirst(): void {
    $collector = new TimeDataCollector($this->createStub(TracerFactory::class));
    $request = Request::create('/');
    $request->server->set('REQUEST_TIME_FLOAT', 1000.0);
    $collector->collect($request, new Response());
    $collector->setEvents([
      '__section__' => $this->stopwatchEvent('default', 1_000_010.0, 0.0, 150.0, 0),
      'fast' => $this->stopwatchEvent('php', 1_000_010.0, 10.0, 5.0, 1024),
      'slow' => $this->stopwatchEvent('database', 1_000_010.0, 20.0, 100.0, 2048),
    ]);

    self::assertInstanceOf(StructuredDataCollectorInterface::class, $collector);
    self::assertSame([
      'events' => 2,
      'total_ms' => 160.0,
      'initialization_ms' => 10.0,
    ], $collector->getMetrics());
    self::assertSame([
      'total_ms' => 160.0,
      'initialization_ms' => 10.0,
      'events' => [
        [
          'name' => 'slow',
          'category' => 'database',
          'start_ms' => 30.0,
          'duration_ms' => 100.0,
          'memory_bytes' => 2048,
        ],
        [
          'name' => 'fast',
          'category' => 'php',
          'start_ms' => 20.0,
          'duration_ms' => 5.0,
          'memory_bytes' => 1024,
        ],
      ],
    ], $collector->getStructuredData());
  }

  /**
   * Tests that an untraced request reports no timing instead of zero.
   */
  public function testTimeCollectorWithoutTracingReportsNoDuration(): void {
    $collector = new TimeDataCollector($this->createStub(TracerFactory::class));
    $collector->collect(Request::create('/'), new Response());
    $collector->setEvents([]);

    self::assertSame(['events' => 0], $collector->getMetrics());
    self::assertSame(['events' => []], $collector->getStructuredData());
  }

  /**
   * Tests the memory metrics.
   */
  public function testMemoryCollectorReportsPeakAndLimit(): void {
    $collector = new MemoryDataCollector();
    $collector->collect(Request::create('/'), new Response());

    $expected = [
      'peak_bytes' => $collector->getMemory(),
      'limit_bytes' => $collector->getMemoryLimit(),
    ];
    self::assertSame($expected, $collector->getMetrics());
    self::assertSame($expected, $collector->getStructuredData());
  }

  /**
   * Tests that queries keep their id and are reported slowest first.
   */
  public function testDatabaseCollectorReportsSlowestQueriesFirst(): void {
    $collector = new DatabaseDataCollector(
      $this->createStub(Connection::class),
      $this->createStub(ConfigFactoryInterface::class),
    );
    $collector->addStatement($this->statement('SELECT 1', [], 0.01));
    $collector->addStatement($this->statement('SELECT 2 FROM node WHERE nid = :nid', [':nid' => 5], 0.2));

    $data = $collector->getStructuredData();

    self::assertSame(2, $data['query_count']);
    self::assertEqualsWithDelta(210.0, $data['total_time_ms'], 5.0);
    self::assertSame([1, 0], \array_column($data['queries'], 'id'));
    $slowest = $data['queries'][0];
    self::assertSame('SELECT 2 FROM node WHERE nid = :nid', $slowest['query']);
    self::assertSame([':nid' => 5], $slowest['args']);
    self::assertSame('default', $slowest['database']);
    self::assertSame('replica', $slowest['target']);
    self::assertSame('Drupal\node\NodeStorage::load', $slowest['caller']);
    self::assertEqualsWithDelta(200.0, $slowest['time_ms'], 5.0);

    $metrics = $collector->getMetrics();
    self::assertSame(2, $metrics['query_count']);
    self::assertEqualsWithDelta(210.0, $metrics['query_time_ms'], 5.0);
  }

  /**
   * Tests that cache entries with misses are reported first.
   */
  public function testCacheCollectorReportsMissesFirst(): void {
    $collector = new CacheDataCollector();
    $collector->registerCacheHit('render', (object) ['cid' => 'a', 'tags' => ['node:1']]);
    $collector->registerCacheMiss('render', 'b');
    $collector->registerCacheMiss('data', 'c');
    $collector->registerCacheMiss('data', 'c');

    self::assertSame(['hits' => 1, 'misses' => 3], $collector->getMetrics());
    self::assertSame([
      'hits' => 1,
      'misses' => 3,
      'bins' => [
        'render' => ['hits' => 1, 'misses' => 1],
        'data' => ['hits' => 0, 'misses' => 2],
      ],
      'entries' => [
        ['bin' => 'data', 'cid' => 'c', 'hits' => 0, 'misses' => 2, 'tags' => []],
        ['bin' => 'render', 'cid' => 'b', 'hits' => 0, 'misses' => 1, 'tags' => []],
        ['bin' => 'render', 'cid' => 'a', 'hits' => 1, 'misses' => 0, 'tags' => ['node:1']],
      ],
    ], $collector->getStructuredData());
  }

  /**
   * Tests that listeners are flattened to one row per listener.
   */
  public function testEventsCollectorFlattensListeners(): void {
    $dispatcher = $this->createStub(EventDispatcherTraceableInterface::class);
    $dispatcher->method('getCalledListeners')->willReturn([
      'kernel.request' => [
        100 => [['class' => CacheDataCollector::class, 'method' => 'getName']],
      ],
    ]);
    $dispatcher->method('getNotCalledListeners')->willReturn([
      'kernel.exception' => [
        -50 => [['callable' => [MemoryDataCollector::class, 'getName']]],
      ],
    ]);
    $collector = new EventsDataCollector($dispatcher);
    $collector->collect(Request::create('/'), new Response());
    $collector->lateCollect();

    self::assertSame(['called_listeners' => 1, 'not_called_listeners' => 1], $collector->getMetrics());
    self::assertSame([
      'called_listeners' => [
        [
          'event' => 'kernel.request',
          'priority' => 100,
          'listener' => CacheDataCollector::class . '::getName',
        ],
      ],
      'not_called_listeners' => [
        [
          'event' => 'kernel.exception',
          'priority' => -50,
          'listener' => MemoryDataCollector::class . '::getName',
        ],
      ],
    ], $collector->getStructuredData());
  }

  /**
   * Tests the loaded and rendered blocks lists.
   */
  public function testBlocksCollectorListsLoadedAndRenderedBlocks(): void {
    $collector = new BlocksDataCollector($this->createStub(EntityTypeManagerInterface::class));
    $block = [
      'id' => 'olivero_branding',
      'region' => 'header',
      'status' => TRUE,
      'theme' => 'olivero',
      'plugin' => 'system_branding_block',
      'settings' => ['label' => 'Site branding', 'provider' => 'system'],
      'route' => '/admin/structure/block/manage/olivero_branding',
    ];
    $this->setCollectedData($collector, ['blocks' => ['loaded' => ['olivero_branding' => $block], 'rendered' => []]]);

    self::assertSame(['loaded' => 1, 'rendered' => 0], $collector->getMetrics());
    self::assertSame([
      'loaded' => [
        [
          'id' => 'olivero_branding',
          'label' => 'Site branding',
          'region' => 'header',
          'theme' => 'olivero',
          'plugin' => 'system_branding_block',
          'provider' => 'system',
          'status' => TRUE,
        ],
      ],
      'rendered' => [],
    ], $collector->getStructuredData());
  }

  /**
   * Tests that views are reported slowest first, in milliseconds.
   */
  public function testViewsCollectorReportsSlowestViewsFirst(): void {
    $collector = new ViewsDataCollector(
      $this->createStub(ViewExecutableFactoryWrapper::class),
      $this->createStub(EntityTypeManagerInterface::class),
    );
    $this->setCollectedData($collector, [
      'views' => [
        ['id' => 'content', 'current_display' => 'page_1', 'build_time' => 0.001, 'execute_time' => 0.002, 'render_time' => 0.003, 'route' => '/a'],
        ['id' => 'frontpage', 'current_display' => 'page_1', 'build_time' => 0.01, 'execute_time' => 0.05, 'render_time' => 0.04, 'route' => '/b'],
      ],
    ]);

    self::assertSame(['views' => 2, 'time_ms' => 106.0], $collector->getMetrics());
    self::assertSame([
      'views' => [
        ['id' => 'frontpage', 'display' => 'page_1', 'build_ms' => 10.0, 'execute_ms' => 50.0, 'render_ms' => 40.0, 'total_ms' => 100.0],
        ['id' => 'content', 'display' => 'page_1', 'build_ms' => 1.0, 'execute_ms' => 2.0, 'render_ms' => 3.0, 'total_ms' => 6.0],
      ],
    ], $collector->getStructuredData());
  }

  /**
   * Tests the browser metrics reported for the page.
   */
  public function testFrontendCollectorReportsBrowserMetrics(): void {
    $collector = new FrontendDataCollector();
    $collector->setNavigationData([
      'navigation' => [
        'name' => 'https://example.com/node/1',
        'responseStart' => 120.5,
        'domContentLoadedEventEnd' => 480.25,
        'loadEventEnd' => 900.0,
        'transferSize' => 2048,
      ],
      'timeOrigin' => 1730000000000.5,
    ]);
    $collector->setCwvData([
      ['name' => 'LCP', 'value' => 1500.4, 'rating' => 'good', 'delta' => 1500.4],
      ['name' => 'CLS', 'value' => 0.12, 'rating' => 'needs-improvement', 'delta' => 0.12],
    ]);

    self::assertSame([
      'ttfb_ms' => 120.5,
      'dom_content_loaded_ms' => 480.25,
      'load_ms' => 900.0,
      'lcp_ms' => 1500.4,
      'lcp_rating' => 'good',
      'cls' => 0.12,
      'cls_rating' => 'needs-improvement',
    ], $collector->getMetrics());
    self::assertSame([
      'navigation' => [
        'ttfb_ms' => 120.5,
        'dom_content_loaded_ms' => 480.25,
        'load_ms' => 900.0,
        'transfer_bytes' => 2048,
      ],
      'web_vitals' => [
        ['name' => 'LCP', 'value' => 1500.4, 'rating' => 'good'],
        ['name' => 'CLS', 'value' => 0.12, 'rating' => 'needs-improvement'],
      ],
    ], $collector->getStructuredData());
  }

  /**
   * Tests that a page the browser never reported on has no browser metrics.
   */
  public function testFrontendCollectorWithoutBrowserDataReportsNothing(): void {
    $collector = new FrontendDataCollector();

    self::assertSame([], $collector->getMetrics());
    self::assertSame(['navigation' => [], 'web_vitals' => []], $collector->getStructuredData());
  }

  /**
   * Builds a stopwatch event with fixed timings.
   */
  private function stopwatchEvent(string $category, float $origin, float $start, float $duration, int $memory): StopwatchEvent {
    $event = $this->createStub(StopwatchEvent::class);
    $event->method('getCategory')->willReturn($category);
    $event->method('getOrigin')->willReturn($origin);
    $event->method('getStartTime')->willReturn($start);
    $event->method('getDuration')->willReturn($duration);
    $event->method('getMemory')->willReturn($memory);

    return $event;
  }

  /**
   * Builds a statement event that took the given number of seconds.
   */
  private function statement(string $query, array $args, float $seconds): StatementExecutionEndEvent {
    return new StatementExecutionEndEvent(
      1,
      'default',
      'replica',
      $query,
      $args,
      ['class' => 'Drupal\node\NodeStorage', 'function' => 'load'],
      \microtime(TRUE) - $seconds,
    );
  }

  /**
   * Sets the collected data of a collector whose collect() needs a request.
   */
  private function setCollectedData(object $collector, array $data): void {
    (new \ReflectionProperty($collector, 'data'))->setValue($collector, $data);
  }

}
