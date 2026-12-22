<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_automators\Kernel;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

use Drupal\ai_automators\Entity\AiAutomator;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;

/**
 * Tests plugin provider dependencies on creation, upgrade and removal.
 *
 * @group ai
 * @group ai_automators
 */
#[RunTestsInSeparateProcesses]
#[Group('ai')]
#[Group('ai_automators')]
class AiAutomatorRuleDependencyTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'file', 'key', 'token', 'entity_test',
    'ai', 'ai_automators', 'ai_automators_rule_test',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installSchema('user', ['users_data']);
    $this->installEntitySchema('entity_test');
    $this->installConfig(['system', 'ai']);
    FieldStorageConfig::create([
      'field_name' => 'field_result',
      'entity_type' => 'entity_test',
      'type' => 'boolean',
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_result',
      'entity_type' => 'entity_test',
      'bundle' => 'entity_test',
    ])->save();
  }

  /**
   * Creates a configuration using either a built-in or an optional rule.
   */
  private function automator(string $rule): AiAutomator {
    $automator = AiAutomator::create([
      'id' => 'entity_test.entity_test.field_result.' . $rule,
      'label' => $rule,
      'rule' => $rule,
      'input_mode' => 'base',
      'weight' => 100,
      'worker_type' => 'direct',
      'entity_type' => 'entity_test',
      'bundle' => 'entity_test',
      'field_name' => 'field_result',
      'edit_mode' => FALSE,
      'base_field' => 'name',
      'prompt' => 'Check {{ context }}',
      'token' => '',
      'plugin_config' => [],
    ]);
    $automator->save();
    return $automator;
  }

  /**
   * Plugin dependencies export and optional-module removal cleans up config.
   */
  public function testDependenciesAndUninstall(): void {
    $optional = $this->automator('ai_automators_rule_test_boolean');
    $chat = $this->automator('llm_boolean');
    $this->assertContains('ai_automators_rule_test', $optional->getDependencies()['module']);
    // A config entity's own providing module is an implicit dependency.
    $this->assertArrayNotHasKey('module', $chat->getDependencies());
    $this->assertSame($optional, $optional->calculateDependencies());
    $this->container->get('module_installer')->uninstall(['ai_automators_rule_test']);
    $this->container = \Drupal::getContainer();
    $this->assertNull(AiAutomator::load($optional->id()));
    $this->assertNotNull(AiAutomator::load($chat->id()));
    $this->assertNotNull(FieldConfig::load('entity_test.entity_test.field_result'));
  }

  /**
   * The update preserves settings, handles missing rules and is idempotent.
   */
  public function testDependencyUpdate(): void {
    $before = [];
    foreach (['ai_automators_rule_test_boolean', 'llm_boolean', 'missing_rule'] as $rule) {
      $automator = $this->automator($rule);
      $name = $automator->getConfigDependencyName();
      $config = $this->config($name);
      $config->clear('dependencies.module')->save();
      $before[$rule] = $config->getRawData();
    }
    \Drupal::moduleHandler()->loadInclude('ai_automators', 'install');
    ai_automators_update_15002();
    foreach ($before as $rule => $data) {
      $name = 'ai_automators.ai_automator.' . $data['id'];
      $after = $this->config($name)->getRawData();
      $expected = $data;
      if ($rule === 'ai_automators_rule_test_boolean') {
        $expected['dependencies']['module'] = ['ai_automators_rule_test'];
      }
      $this->assertEquals($expected, $after);
      ai_automators_update_15002();
      $this->assertSame($after, $this->config($name)->getRawData());
    }
  }

}
