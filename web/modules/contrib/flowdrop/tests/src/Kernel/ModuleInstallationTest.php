<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop\Kernel;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\DataProvider;
use Drupal\KernelTests\KernelTestBase;

/**
 * Tests that every FlowDrop module can be enabled independently.
 *
 * Each test case simulates `drush en <module>` by invoking the Drupal module
 * installer, which resolves dependencies and runs install hooks exactly as a
 * real site would. This catches regressions where entity definitions reference
 * entity types from modules not declared as dependencies.
 *
 * @group flowdrop
 *
 * @see https://www.drupal.org/project/flowdrop/issues/3579822
 */
#[Group('flowdrop')]
#[RunTestsInSeparateProcesses]
class ModuleInstallationTest extends KernelTestBase {

  use FlowDropKernelTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system'];

  /**
   * Tests that a given FlowDrop module can be enabled.
   *
   * @dataProvider moduleProvider
   */
  #[DataProvider('moduleProvider')]
  public function testModuleCanBeEnabled(string $module): void {
    $result = $this->container->get('module_installer')->install([$module]);

    $this->assertTrue($result, "module_installer->install(['$module']) must return true.");
    $this->assertTrue(
      \Drupal::moduleHandler()->moduleExists($module),
      "'$module' must be enabled after installation."
    );
  }

  /**
   * Provides all FlowDrop modules to test.
   *
   * @return array<string, array{string}>
   *   A keyed array of module names.
   */
  public static function moduleProvider(): array {
    $modules = self::moduleNames();

    return array_combine($modules, array_map(fn($m) => [$m], $modules));
  }

  /**
   * Lists every FlowDrop module installable from this repository.
   *
   * `flowdrop_chat` is absent by design: it depends on `flowdrop_ai_provider`,
   * which ships separately and is not available here.
   *
   * @return list<string>
   *   The module machine names.
   */
  public static function moduleNames(): array {
    return [
      'flowdrop',
      'flowdrop_interrupt',
      'flowdrop_job',
      'flowdrop_memory',
      'flowdrop_node_category',
      'flowdrop_node_processor',
      'flowdrop_node_type',
      'flowdrop_orchestration',
      'flowdrop_orchestration_connector',
      'flowdrop_pipeline',
      'flowdrop_playground',
      'flowdrop_runtime',
      'flowdrop_session',
      'flowdrop_stategraph',
      'flowdrop_trigger',
      'flowdrop_ui_components',
      'flowdrop_workflow',
      'flowdrop_workflow_executor',
    ];
  }

}
