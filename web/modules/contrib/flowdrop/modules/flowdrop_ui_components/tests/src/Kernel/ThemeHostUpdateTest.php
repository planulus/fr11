<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_ui_components\Kernel;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Update 10009 defaults the editor colour scheme to "Match Drupal" (`host`).
 *
 * Only a stored `auto` (the old shipped default) is migrated; an explicit
 * `light` or `dark`, or no stored preference, stays as it is.
 */
#[Group('flowdrop_ui_components')]
#[RunTestsInSeparateProcesses]
class ThemeHostUpdateTest extends KernelTestBase {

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
   * A fresh install ships `host`.
   */
  public function testShippedDefaultIsHost(): void {
    $this->assertSame(['preference' => 'host'], $this->stored()['theme']);
  }

  /**
   * A stored `auto` becomes `host`, other keys survive.
   */
  public function testAutoIsMigrated(): void {
    $this->store([
      'theme' => ['preference' => 'auto'],
      'ui' => ['consolePlacement' => 'below'],
    ]);
    $message = flowdrop_ui_components_update_10009();
    $this->assertSame(['preference' => 'host'], $this->stored()['theme']);
    $this->assertSame(['consolePlacement' => 'below'], $this->stored()['ui']);
    $this->assertStringContainsString('host', (string) $message);
  }

  /**
   * An explicit light or dark choice is left alone.
   */
  #[DataProvider('deliberateValues')]
  public function testDeliberateChoiceIsKept(string $value): void {
    $this->store(['theme' => ['preference' => $value]]);
    flowdrop_ui_components_update_10009();
    $this->assertSame(['preference' => $value], $this->stored()['theme']);
  }

  /**
   * Values other than the old default.
   *
   * @return array<string, array{string}>
   *   Cases.
   */
  public static function deliberateValues(): array {
    return ['light' => ['light'], 'dark' => ['dark'], 'host' => ['host']];
  }

  /**
   * A missing preference is not invented, and an empty document survives.
   */
  public function testMissingValueIsHandled(): void {
    $this->store(['ui' => ['consolePlacement' => 'below']]);
    flowdrop_ui_components_update_10009();
    $this->assertArrayNotHasKey('theme', $this->stored());

    $this->config('flowdrop_ui_components.settings')->set('default_settings', '')->save();
    flowdrop_ui_components_update_10009();
    $this->assertSame('', $this->config('flowdrop_ui_components.settings')->get('default_settings'));
  }

  /**
   * Running the update twice changes nothing the second time.
   */
  public function testIdempotent(): void {
    $this->store(['theme' => ['preference' => 'auto']]);
    flowdrop_ui_components_update_10009();
    $first = $this->stored();
    flowdrop_ui_components_update_10009();
    $this->assertSame($first, $this->stored());
  }

}
