<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_ui_components\Kernel;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Update 10007 moves the console from the sidebar to the bottom drawer.
 *
 * Only a stored `sidebar` (the old shipped default) is migrated; a deliberate
 * other choice, or no stored value, stays as it is.
 */
#[Group('flowdrop_ui_components')]
#[RunTestsInSeparateProcesses]
class ConsolePlacementUpdateTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'flowdrop_ui_components'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['flowdrop_ui_components']);
    require_once \dirname(__DIR__, 3) . '/flowdrop_ui_components.install';
  }

  /**
   * Stores the given default_settings document.
   *
   * @param array<string, mixed> $settings
   *   The decoded document.
   */
  private function store(array $settings): void {
    $this->config('flowdrop_ui_components.settings')
      ->set('default_settings', json_encode($settings))
      ->save();
  }

  /**
   * Reads the stored default_settings document.
   *
   * @return array<mixed, mixed>
   *   The decoded document.
   */
  private function stored(): array {
    $raw = $this->config('flowdrop_ui_components.settings')->get('default_settings');
    $this->assertIsString($raw);
    $decoded = json_decode($raw, TRUE);
    $this->assertIsArray($decoded);
    return $decoded;
  }

  /**
   * Reads one `ui` / `theme` value from the stored document.
   *
   * @param string $group
   *   The category.
   * @param string $key
   *   The key within it.
   */
  private function value(string $group, string $key): mixed {
    $category = $this->stored()[$group] ?? NULL;
    $this->assertIsArray($category);
    return $category[$key] ?? NULL;
  }

  /**
   * A fresh install ships the bottom drawer.
   */
  public function testShippedDefaultIsBelow(): void {
    $this->assertSame('below', $this->value('ui', 'consolePlacement'));
  }

  /**
   * A stored `sidebar` becomes `below`, other keys survive.
   */
  public function testSidebarIsMigrated(): void {
    $this->store([
      'theme' => ['preference' => 'light'],
      'ui' => ['configPlacement' => 'modal', 'consolePlacement' => 'sidebar'],
    ]);
    $message = flowdrop_ui_components_update_10007();
    $this->assertSame('below', $this->value('ui', 'consolePlacement'));
    $this->assertSame('modal', $this->value('ui', 'configPlacement'));
    $this->assertSame('light', $this->value('theme', 'preference'));
    $this->assertStringContainsString('bottom drawer', (string) $message);
  }

  /**
   * Any other stored choice is left alone.
   */
  #[DataProvider('otherValues')]
  public function testOtherValueIsKept(string $value): void {
    $this->store(['ui' => ['consolePlacement' => $value]]);
    flowdrop_ui_components_update_10007();
    $this->assertSame($value, $this->value('ui', 'consolePlacement'));
  }

  /**
   * Values other than the old default.
   *
   * @return array<string, array{string}>
   *   Cases.
   */
  public static function otherValues(): array {
    return ['modal' => ['modal'], 'below' => ['below']];
  }

  /**
   * A missing value is not invented, and an empty document survives.
   */
  public function testMissingValueIsHandled(): void {
    $this->store(['theme' => ['preference' => 'auto']]);
    flowdrop_ui_components_update_10007();
    $this->assertArrayNotHasKey('ui', $this->stored());

    $this->config('flowdrop_ui_components.settings')->set('default_settings', '')->save();
    flowdrop_ui_components_update_10007();
    $this->assertSame('', $this->config('flowdrop_ui_components.settings')->get('default_settings'));
  }

  /**
   * Running the update twice changes nothing the second time.
   */
  public function testIdempotent(): void {
    $this->store(['ui' => ['consolePlacement' => 'sidebar']]);
    flowdrop_ui_components_update_10007();
    $first = $this->stored();
    flowdrop_ui_components_update_10007();
    $this->assertSame($first, $this->stored());
  }

}
