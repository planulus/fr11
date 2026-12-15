<?php

declare(strict_types=1);

namespace Drupal\Tests\webprofiler_tool\Kernel;

use Drupal\tool\FailureCategory;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the tools that list and configure data collectors.
 *
 * @group webprofiler
 */
#[Group('webprofiler')]
#[RunTestsInSeparateProcesses]
final class CollectorSettingsToolsTest extends WebprofilerToolKernelTestBase {

  /**
   * Tests that collectors are listed with their state.
   */
  public function testListsCollectors(): void {
    $outputs = $this->runToolSuccessfully('webprofiler_list_collectors');
    $collectors = \array_column($outputs['collectors'], NULL, 'id');

    self::assertArrayNotHasKey('drupal', $collectors, 'The drupal collector cannot be disabled, so it is not listed.');
    self::assertSame(
      ['id' => 'database', 'label' => 'Database', 'enabled' => TRUE, 'structured_data' => TRUE],
      $collectors['database'],
    );
    self::assertSame(
      ['id' => 'cache', 'label' => 'Cache', 'enabled' => FALSE, 'structured_data' => TRUE],
      $collectors['cache'],
    );
    self::assertFalse($collectors['state']['structured_data']);
  }

  /**
   * Tests that collectors are enabled and disabled for the next request.
   */
  public function testConfiguresCollectors(): void {
    $outputs = $this->runToolSuccessfully('webprofiler_configure_collectors', [
      'enable' => ['cache'],
      'disable' => ['database'],
    ]);

    $enabled = \array_column($outputs['collectors'], 'enabled', 'id');
    self::assertTrue($enabled['cache']);
    self::assertFalse($enabled['database']);

    // A profiler built after the change collects with the new settings,
    // without a container rebuild.
    $this->serviceContainer()->set('webprofiler.profiler', NULL);
    $profiler = $this->serviceContainer()->get('webprofiler.profiler');
    self::assertTrue($profiler->has('cache'));
    self::assertFalse($profiler->has('database'));
  }

  /**
   * Tests that an unknown collector is rejected without changing settings.
   */
  public function testUnknownCollectorIsRejected(): void {
    $before = $this->config('webprofiler.settings')->get('active_toolbar_items');

    $result = $this->runTool('webprofiler_configure_collectors', ['enable' => ['cache', 'nope']]);

    self::assertFalse($result->isSuccess());
    self::assertSame(FailureCategory::Input, $result->getFailureCategory());
    self::assertStringContainsString('nope', (string) $result->getMessage());
    self::assertSame($before, $this->config('webprofiler.settings')->get('active_toolbar_items'));
  }

}
