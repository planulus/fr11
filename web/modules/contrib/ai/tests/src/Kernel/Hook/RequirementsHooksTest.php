<?php

declare(strict_types=1);

namespace Drupal\Tests\ai\Kernel\Hook;

use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the requirements hooks of AI, AI Assistant API and AI Automators.
 *
 * @group ai
 */
#[Group('ai')]
#[RunTestsInSeparateProcesses]
class RequirementsHooksTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'ai',
    'ai_assistant_api',
    'ai_automators',
    'field',
    'file',
    'key',
    'system',
    'text',
    'token',
    'user',
  ];

  /**
   * Tests that installing another module passes the requirements check.
   *
   * The modules page and the extension install command call
   * drupal_check_module() for each module before installing it. On Drupal 12
   * a procedural hook_requirements() in an .install file broke that check for
   * every module with "Class "ai_requirements" does not exist". Installing
   * through the module installer skips the check, so call it directly.
   */
  public function testInstallRequirementsCheck(): void {
    include_once $this->root . '/core/includes/install.inc';

    $this->assertTrue(drupal_check_module('syslog'));
    $this->assertEmpty($this->container->get('messenger')->messagesByType('error'));
  }

  /**
   * Tests the status report entries of the three modules.
   */
  public function testRuntimeRequirements(): void {
    $this->container->get('router.builder')->rebuild();
    $this->setSetting('ai_assistant_advanced_mode_enabled', TRUE);
    $this->setSetting('ai_assistant_custom_prompts', TRUE);

    $module_handler = $this->container->get('module_handler');
    $requirements = [];
    foreach (['ai', 'ai_assistant_api', 'ai_automators'] as $module) {
      $requirements += $module_handler->invoke($module, 'runtime_requirements');
    }

    // No provider is installed, so AI asks for one.
    $this->assertSame(RequirementSeverity::Warning, $requirements['ai_module']['severity']);
    $this->assertArrayHasKey('ai_built_assets', $requirements);
    $this->assertSame(RequirementSeverity::Warning, $requirements['ai_assistant_api_custom']['severity']);
    // No fallback user is configured, so automators run as anonymous.
    $this->assertSame(RequirementSeverity::Warning, $requirements['ai_automators_fallback_user']['severity']);
    $this->assertSame('Anonymous', (string) $requirements['ai_automators_fallback_user']['value']);
  }

}
