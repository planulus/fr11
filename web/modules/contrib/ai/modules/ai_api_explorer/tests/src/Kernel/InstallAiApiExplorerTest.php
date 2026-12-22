<?php

namespace Drupal\Tests\ai_api_explorer\Kernel;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests enabling ai_api_explorer and its dependencies.
 *
 * @group ai_api_explorer
 */
#[Group('ai_api_explorer')]
#[RunTestsInSeparateProcesses]
class InstallAiApiExplorerTest extends KernelTestBase {

  /**
   * Modules to enable before running the tests.
   *
   * @var array
   */
  protected static $modules = ['system', 'user', 'ai'];

  /**
   * Tests if the module installs successfully.
   */
  public function testModuleCanBeEnabled() {

    try {
      // Try to enable the module.
      \Drupal::service('module_installer')->install(['ai_api_explorer']);
      $this->assertTrue(\Drupal::service('module_handler')->moduleExists('ai_api_explorer'), 'The module is successfully installed.');
      // Runs and their files are only stored once a site turns that on.
      $this->assertFalse(\Drupal::config('ai_api_explorer.settings')->get('history.enabled'));
    }
    catch (\Exception $e) {
      $this->fail('The module could not be enabled: ' . $e->getMessage());
    }
  }

  /**
   * Tests that the update that adds the history keeps it off, like a new site.
   */
  public function testUpdateAddsHistoryTurnedOff(): void {
    \Drupal::service('module_installer')->install(['ai_api_explorer']);
    // An existing site has neither the entity type nor the settings yet.
    $definition_manager = \Drupal::entityDefinitionUpdateManager();
    $definition_manager->uninstallEntityType($definition_manager->getEntityType('ai_api_explorer_run'));
    \Drupal::configFactory()->getEditable('ai_api_explorer.settings')->delete();
    $this->assertNull($definition_manager->getEntityType('ai_api_explorer_run'));

    \Drupal::moduleHandler()->loadInclude('ai_api_explorer', 'install');
    $message = ai_api_explorer_update_16001();

    $this->assertNotNull($definition_manager->getEntityType('ai_api_explorer_run'));
    $settings = \Drupal::config('ai_api_explorer.settings');
    $this->assertFalse($settings->get('history.enabled'));
    $this->assertSame(50, $settings->get('history.max_runs'));
    $this->assertSame(30, $settings->get('history.max_age'));
    $this->assertStringContainsString('/admin/config/ai/explorers/settings', $message);
    // Running it again changes nothing.
    \Drupal::configFactory()->getEditable('ai_api_explorer.settings')->set('history.enabled', TRUE)->save();
    ai_api_explorer_update_16001();
    $this->assertTrue(\Drupal::config('ai_api_explorer.settings')->get('history.enabled'));
  }

}
