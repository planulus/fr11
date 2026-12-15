<?php

declare(strict_types=1);

namespace Drupal\Tests\webprofiler\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\webprofiler\DataCollector\AssetsDataCollector;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tests the assets panel with and without the libraries of the response.
 *
 * @group webprofiler
 * @see https://www.drupal.org/project/webprofiler/issues/3579682
 */
#[Group('webprofiler')]
#[RunTestsInSeparateProcesses]
class AssetsPanelTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'tracer',
    'webprofiler',
  ];

  /**
   * Tests that a response without libraries has an empty libraries tab.
   */
  public function testPanelWithoutLibraries(): void {
    $collector = $this->getCollector();
    $collector->collect(Request::create('/'), new JsonResponse([]));

    self::assertSame(0, $collector->getLibrariesCount());
    self::assertSame([], $this->getLibrariesTab($collector->getPanel()));
  }

  /**
   * Tests that the libraries tab lists the libraries of an HTML response.
   */
  public function testPanelWithLibraries(): void {
    $collector = $this->getCollector();
    $collector->setLibraries(['core/drupal']);
    $collector->collect(Request::create('/'), new Response());

    self::assertSame(1, $collector->getLibrariesCount());
    self::assertSame(['core/drupal'], \array_keys($this->getLibrariesTab($collector->getPanel())));
  }

  /**
   * Returns the assets data collector.
   *
   * @return \Drupal\webprofiler\DataCollector\AssetsDataCollector
   *   The assets data collector.
   */
  private function getCollector(): AssetsDataCollector {
    $collector = $this->container->get('webprofiler.assets');
    self::assertInstanceOf(AssetsDataCollector::class, $collector);

    return $collector;
  }

  /**
   * Returns the libraries listed in the libraries tab of the panel.
   *
   * @param array<string, mixed> $panel
   *   The render array of the panel.
   *
   * @return array<string, mixed>
   *   The libraries, keyed by name.
   */
  private function getLibrariesTab(array $panel): array {
    return $panel['#tabs'][3]['content']['#libraries'];
  }

}
