<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_ui_components\Kernel;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Update 10010 ships the editor zoom tiers in `default_settings`.
 *
 * The tiers are added only where `editor.zoomTiers` is absent; a stored value
 * is a site's choice and stays, and a document that is not JSON is left alone.
 */
#[Group('flowdrop_ui_components')]
#[RunTestsInSeparateProcesses]
class ZoomTiersUpdateTest extends KernelTestBase {

  /**
   * The tiers the site ships.
   */
  private const SHIPPED = ['full' => 0.45, 'outline' => 0.25, 'map' => 0];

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
   * Reads the stored editor category.
   *
   * @return array<mixed, mixed>
   *   The decoded editor settings.
   */
  private function editor(): array {
    $editor = $this->stored()['editor'] ?? NULL;
    $this->assertIsArray($editor);
    return $editor;
  }

  /**
   * A fresh install ships the tiers.
   */
  public function testShippedDefault(): void {
    $this->assertEquals(self::SHIPPED, $this->editor()['zoomTiers']);
  }

  /**
   * Missing tiers are added, other keys survive.
   */
  public function testMissingTiersAreAdded(): void {
    $this->store([
      'editor' => ['gridSize' => 10],
      'ui' => ['consolePlacement' => 'below'],
    ]);
    $message = flowdrop_ui_components_update_10010();
    $this->assertEquals(self::SHIPPED, $this->editor()['zoomTiers']);
    $this->assertSame(10, $this->editor()['gridSize']);
    $this->assertSame(['consolePlacement' => 'below'], $this->stored()['ui']);
    $this->assertStringContainsString('zoomTiers', (string) $message);
  }

  /**
   * An empty document gets the tiers too.
   */
  public function testEmptyDocumentGetsTiers(): void {
    $this->config('flowdrop_ui_components.settings')->set('default_settings', '')->save();
    flowdrop_ui_components_update_10010();
    $this->assertEquals(['editor' => ['zoomTiers' => self::SHIPPED]], $this->stored());
  }

  /**
   * A site's own tiers are kept, even "no tiers".
   */
  public function testSiteChoiceIsKept(): void {
    $this->store(['editor' => ['zoomTiers' => ['full' => 0]]]);
    flowdrop_ui_components_update_10010();
    $this->assertEquals(['full' => 0], $this->editor()['zoomTiers']);
  }

  /**
   * A document that is not JSON is not replaced.
   */
  public function testInvalidJsonIsLeftAlone(): void {
    $this->config('flowdrop_ui_components.settings')->set('default_settings', '{not json')->save();
    flowdrop_ui_components_update_10010();
    $this->assertSame('{not json', $this->config('flowdrop_ui_components.settings')->get('default_settings'));
  }

  /**
   * Running the update twice changes nothing the second time.
   */
  public function testIdempotent(): void {
    $this->store(['ui' => ['consolePlacement' => 'below']]);
    flowdrop_ui_components_update_10010();
    $first = $this->stored();
    flowdrop_ui_components_update_10010();
    $this->assertSame($first, $this->stored());
  }

}
