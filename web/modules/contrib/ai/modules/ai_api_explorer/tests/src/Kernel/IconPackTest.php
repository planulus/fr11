<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_api_explorer\Kernel;

use Drupal\Core\Asset\AttachedAssets;
use Drupal\KernelTests\KernelTestBase;
use Drupal\ai_api_explorer\ExplorerUi;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the ai_api_explorer icon pack.
 *
 * @group ai_api_explorer
 */
#[Group('ai_api_explorer')]
#[RunTestsInSeparateProcesses]
final class IconPackTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'file', 'key', 'ai', 'ai_api_explorer'];

  /**
   * Tests that ExplorerUi::icon() renders the pack's SVG.
   */
  public function testIcon(): void {
    $this->assertSame(
      '<svg class="aie-icon" width="14" height="14" viewBox="0 0 24 24" aria-hidden="true"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>',
      (string) ExplorerUi::icon('close', 14),
    );
    $this->assertSame((string) ExplorerUi::icon('info'), (string) ExplorerUi::icon('no-such-icon'));
    $this->assertContains('close', ExplorerUi::iconNames());
  }

  /**
   * Tests that pages with explorer_ui get the icons the scripts use.
   */
  public function testScriptIcons(): void {
    $assets = AttachedAssets::createFromRenderArray(['#attached' => ['library' => ['ai_api_explorer/explorer_ui']]]);
    [$header, $footer] = $this->container->get('asset.resolver')->getJsAssets($assets, FALSE);
    $settings = ($header['drupalSettings'] ?? $footer['drupalSettings'])['data'];
    foreach (ExplorerUi::SCRIPT_ICONS as $name) {
      $this->assertSame((string) ExplorerUi::icon($name), $settings['aiApiExplorer']['icons'][$name] ?? NULL, "The $name icon is sent to the scripts.");
    }
  }

}
