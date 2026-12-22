<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_api_explorer\Kernel;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the theme hooks of the explorer components.
 *
 * @group ai_api_explorer
 */
#[Group('ai_api_explorer')]
#[RunTestsInSeparateProcesses]
final class ThemeHooksTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'file',
    'key',
    'ai',
    'ai_api_explorer',
  ];

  /**
   * Tests that every preprocess function is named, not found by its name.
   *
   * Drupal 11.3 deprecates discovering template_preprocess_HOOK() by name, so
   * each hook that has one names it as its "initial preprocess".
   */
  public function testInitialPreprocess(): void {
    $hooks = $this->container->get('module_handler')
      ->invoke('ai_api_explorer', 'theme', [[], 'module', 'ai_api_explorer', '']);
    $this->assertNotEmpty($hooks);
    $named = [];
    foreach ($hooks as $hook => $info) {
      $function = 'template_preprocess_' . $hook;
      if (function_exists($function)) {
        $this->assertSame($function, $info['initial preprocess'] ?? NULL, "$hook names $function().");
        $named[] = $hook;
      }
      elseif (isset($info['initial preprocess'])) {
        $this->assertTrue(function_exists($info['initial preprocess']), "The initial preprocess of $hook exists.");
      }
    }
    $this->assertSame([
      'ai_api_explorer_form',
      'ai_api_explorer_panel',
      'ai_api_explorer_setup',
      'ai_api_explorer_chat',
      'ai_api_explorer_run',
      'ai_api_explorer_code',
      'ai_api_explorer_empty',
      'ai_api_explorer_notice',
      'ai_api_explorer_bars',
      'ai_api_explorer_audio',
      'ai_api_explorer_video',
      'ai_api_explorer_image',
      'ai_api_explorer_compare',
      'ai_api_explorer_boxes',
    ], $named);

    // The built registry keeps them, so no hook falls back to discovery.
    $registry = $this->container->get('theme.registry')->get();
    foreach ($named as $hook) {
      $this->assertSame('template_preprocess_' . $hook, $registry[$hook]['initial preprocess'] ?? NULL);
    }
  }

}
