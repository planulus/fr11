<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop\Kernel\Retention;

use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\Render\RendererInterface;
use Drupal\flowdrop\Hook\RequirementsHooks;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the informational retention line on the status report.
 *
 * @group flowdrop
 */
#[Group('flowdrop')]
final class RetentionRequirementsTest extends RetentionKernelTestBase {

  /**
   * Tests that a cold cache says so instead of scanning every table.
   *
   * The status report renders on a page request, and every page request
   * after a cache rebuild starts cold. Measuring there would put a full set
   * of table scans on whoever happened to load the page.
   */
  public function testColdCacheReportsNotYetComputed(): void {
    $this->createPipeline('completed', 400);

    $requirement = $this->requirement();

    $this->assertSame(RequirementSeverity::Info, $requirement['severity']);
    $this->assertSame('Not yet computed', $this->renderValue($requirement['value']));
    $description = $this->renderValue($requirement['description']);
    $this->assertStringContainsString('Cron builds it within a day', $description);
    $this->assertStringContainsString('flowdrop:retention:report --refresh', $description);
    $this->assertNull($this->reportService()->cached(), 'Rendering the status report must not compute one.');
  }

  /**
   * Tests that retention being off reads as a plain fact, not a warning.
   */
  public function testOffIsReportedAsInformation(): void {
    $this->createPipeline('paused', 400);
    $this->createPipeline('completed', 400);
    $this->reportService()->report(TRUE);

    $requirement = $this->requirement();

    $this->assertSame(RequirementSeverity::Info, $requirement['severity']);
    $this->assertSame('FlowDrop data retention', $this->renderValue($requirement['title']));
    $this->assertStringContainsString('Off for all 5 governed entity types', $this->renderValue($requirement['value']));

    $items = $this->items($requirement);
    $joined = implode(' | ', $items);
    $this->assertStringContainsString('5 governed entity types hold', $joined);
    $this->assertStringContainsString('A further 3 types are already governed elsewhere', $joined);
    $this->assertStringContainsString('paused, running, awaiting input or idle', $joined);
    $this->assertStringContainsString('interrupt cron cleanup', $joined);
    $this->assertStringContainsString('flowdrop:retention:report', $joined);
  }

  /**
   * Tests that the description is markup, not an escaped string.
   *
   * Casting a TranslatableMarkup to a string and concatenating it hands
   * Twig a plain string, which it then autoescapes — so `<code>` would be
   * printed literally on the status report instead of rendering.
   */
  public function testDescriptionIsRenderArray(): void {
    $this->reportService()->report(TRUE);

    $description = $this->requirement()['description'];

    $this->assertIsArray($description);
    $this->assertSame('item_list', $description['#theme']);
    $rendered = $this->renderValue($description);
    $this->assertStringContainsString('<code>drush flowdrop:retention:report</code>', $rendered);
    $this->assertStringNotContainsString('&lt;code&gt;', $rendered);
  }

  /**
   * Tests that a configured mode says plainly that nothing is swept.
   */
  public function testConfiguredModeSaysNothingIsSwept(): void {
    $this->config('flowdrop.settings')->set('retention.flowdrop_job.mode', 'delete')->save();
    $this->reportService()->report(TRUE);

    $requirement = $this->requirement();

    $this->assertSame(RequirementSeverity::Info, $requirement['severity'], 'A configured mode is still not a warning.');
    $value = $this->renderValue($requirement['value']);
    $this->assertStringContainsString('flowdrop_job', $value);
    $this->assertStringContainsString('nothing is swept in this release', $value);
    $this->assertStringContainsString('behaves exactly as', implode(' | ', $this->items($requirement)));
  }

  /**
   * Tests that the dispatched hook is the configured service.
   *
   * HookCollectorPass registers an autowired service at a hook class's FQCN
   * unless a definition already holds that id — and an alias is not a
   * definition. Registering under the class name is what stops the
   * dispatcher building a second, separately-wired instance whose
   * dependencies nobody here controls.
   */
  public function testDispatchedHookIsTheConfiguredService(): void {
    $this->assertSame(
      $this->container->get(RequirementsHooks::class),
      $this->container->get('flowdrop.retention_requirements_hooks'),
    );

    $moduleHandler = $this->container->get('module_handler');
    $this->assertInstanceOf(ModuleHandlerInterface::class, $moduleHandler);
    $this->assertTrue($moduleHandler->hasImplementations('runtime_requirements', 'flowdrop'));

    $this->reportService()->report(TRUE);

    // Core's own runtime_requirements implementation reaches into install.inc,
    // which a kernel test does not load for itself.
    require_once $this->root . '/core/includes/install.inc';

    $dispatched = [];
    $moduleHandler->invokeAllWith(
      'runtime_requirements',
      static function (callable $hook) use (&$dispatched): void {
        $result = $hook();
        if (is_array($result)) {
          $dispatched += $result;
        }
      },
    );
    $this->assertArrayHasKey('flowdrop_retention', $dispatched);
  }

  /**
   * The retention requirement.
   *
   * @return array<string, mixed>
   *   The requirement array.
   */
  private function requirement(): array {
    $service = $this->container->get('flowdrop.retention_requirements_hooks');
    $this->assertInstanceOf(RequirementsHooks::class, $service);
    $requirements = $service->runtimeRequirements();
    $this->assertArrayHasKey('flowdrop_retention', $requirements);

    return $requirements['flowdrop_retention'];
  }

  /**
   * The rendered description items.
   *
   * @param array<string, mixed> $requirement
   *   The requirement array.
   *
   * @return array<int, string>
   *   One rendered string per list item.
   */
  private function items(array $requirement): array {
    $description = $requirement['description'];
    $this->assertIsArray($description);
    $this->assertIsArray($description['#items']);

    return array_values(array_map(fn (mixed $item): string => $this->renderValue($item), $description['#items']));
  }

  /**
   * Renders a requirement value.
   *
   * Deliberately not named render(): KernelTestBase already declares a
   * protected render() with a different signature.
   *
   * @param mixed $value
   *   A render array, a TranslatableMarkup, or a string.
   *
   * @return string
   *   The rendered text.
   */
  private function renderValue(mixed $value): string {
    if (is_array($value)) {
      $renderer = $this->container->get('renderer');
      $this->assertInstanceOf(RendererInterface::class, $renderer);

      return (string) $renderer->renderInIsolation($value);
    }

    $this->assertTrue(is_string($value) || $value instanceof \Stringable, 'Value is not renderable.');

    return (string) $value;
  }

}
