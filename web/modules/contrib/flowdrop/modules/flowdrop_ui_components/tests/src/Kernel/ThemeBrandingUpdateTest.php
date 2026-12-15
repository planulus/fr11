<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_ui_components\Kernel;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The default theme and branding settings: shipped defaults and update 10008.
 *
 * Saving config in a kernel test validates it against the schema, so a key the
 * schema does not know, or a theme outside its choice list, fails here.
 */
#[Group('flowdrop_ui_components')]
#[RunTestsInSeparateProcesses]
class ThemeBrandingUpdateTest extends KernelTestBase {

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
   * A fresh install ships no theme and no branding.
   */
  public function testShippedDefaultsAreEmpty(): void {
    $config = $this->config('flowdrop_ui_components.settings');
    $this->assertSame('', $config->get('theme'));
    $this->assertSame(['logo' => '', 'name' => '', 'link' => ''], $config->get('branding'));
  }

  /**
   * Every built-in theme and a filled branding validate against the schema.
   */
  public function testSchemaAcceptsThemesAndBranding(): void {
    foreach (['', 'default', 'minimal', 'drafter', 'graphite'] as $theme) {
      $this->config('flowdrop_ui_components.settings')
        ->set('theme', $theme)
        ->set('branding', ['logo' => '/logo.svg', 'name' => 'Acme', 'link' => 'https://acme.example/'])
        ->save();
      $this->assertSame($theme, $this->config('flowdrop_ui_components.settings')->get('theme'));
    }
  }

  /**
   * Update 10008 adds the empty keys to an older site and keeps the rest.
   */
  public function testUpdateAddsEmptyKeys(): void {
    $config = $this->config('flowdrop_ui_components.settings');
    $json = '{"ui":{"theme":"minimal"}}';
    $config->clear('theme')->clear('branding')->set('default_settings', $json)->save();
    $this->assertNull($this->config('flowdrop_ui_components.settings')->get('theme'));

    $message = flowdrop_ui_components_update_10008();

    $config = $this->config('flowdrop_ui_components.settings');
    $this->assertSame('', $config->get('theme'));
    $this->assertSame(['logo' => '', 'name' => '', 'link' => ''], $config->get('branding'));
    $this->assertSame($json, $config->get('default_settings'), 'A stored ui.theme keeps applying.');
    $this->assertStringContainsString('Added', (string) $message);
  }

  /**
   * Update 10008 keeps values a site already set, and is idempotent.
   */
  public function testUpdateKeepsExistingValues(): void {
    $this->config('flowdrop_ui_components.settings')
      ->set('theme', 'graphite')
      ->set('branding', ['logo' => '', 'name' => 'Acme', 'link' => ''])
      ->save();

    $message = flowdrop_ui_components_update_10008();
    flowdrop_ui_components_update_10008();

    $config = $this->config('flowdrop_ui_components.settings');
    $this->assertSame('graphite', $config->get('theme'));
    $this->assertSame('Acme', $config->get('branding.name'));
    $this->assertStringContainsString('left unchanged', (string) $message);
  }

}
