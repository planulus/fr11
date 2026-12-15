<?php

namespace Drupal\Tests\eca_config\Kernel;

use Drupal\eca\Entity\Eca;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Kernel tests for the dependencies of the "eca_config_action" action plugin.
 */
#[Group('eca')]
#[Group('eca_config')]
#[RunTestsInSeparateProcesses]
class ConfigActionDependencyTest extends Base {

  /**
   * Tests that a config entity target is a dependency before it exists.
   *
   * This is the recipe install order: the model is saved before the config
   * entity it applies the config action to. Core links config entities to
   * their provider itself, so no extension dependency is added.
   */
  public function testConfigEntityTargetNotYetExisting(): void {
    $target = 'node.type.page';
    $this->assertNull(\Drupal::configFactory()->get($target)->get('type'), 'The target must not exist yet.');

    $dependencies = $this->saveModel('entity_method:node.type:setDescription', $target);
    $this->assertContains($target, $dependencies['config'] ?? []);
    $this->assertNotContains('node', $dependencies['module'] ?? []);
  }

  /**
   * Tests that a simple config target and its owner are dependencies.
   *
   * Core does not link simple config to its owning extension, so the model
   * depends on that extension itself, and uninstalling it reaches the model.
   *
   * @param string $target
   *   The simple config name.
   * @param string|null $type
   *   The expected extension dependency type, or NULL for none.
   * @param string $extension
   *   The name prefix of the simple config.
   */
  #[DataProvider('simpleConfigProvider')]
  public function testSimpleConfigTarget(string $target, ?string $type, string $extension): void {
    $dependencies = $this->saveModel('simpleConfigUpdate', $target);
    $this->assertContains($target, $dependencies['config'] ?? []);
    if ($type === NULL) {
      $this->assertNotContains($extension, $dependencies['module'] ?? []);
      $this->assertNotContains($extension, $dependencies['theme'] ?? []);
      return;
    }
    $this->assertContains($extension, $dependencies[$type] ?? []);

    /** @var \Drupal\Core\Config\ConfigManagerInterface $config_manager */
    $config_manager = \Drupal::service('config.manager');
    $dependents = $config_manager->findConfigEntityDependencies($type, [$extension]);
    $this->assertArrayHasKey('eca.eca.eca_config_action_dependency', $dependents);
  }

  /**
   * Provides simple config targets with their expected owner dependency.
   *
   * @return array
   *   The test cases, each with a config name, the expected dependency type
   *   and the name prefix.
   */
  public static function simpleConfigProvider(): array {
    return [
      'module' => ['node.settings', 'module', 'node'],
      'theme, not installed' => ['stark.settings', 'theme', 'stark'],
      'core' => ['core.extension', NULL, 'core'],
      'unknown extension' => ['unknown_extension.settings', NULL, 'unknown_extension'],
    ];
  }

  /**
   * Tests the configurations that must not depend on their target.
   *
   * @param string $action_id
   *   The configured config action ID.
   * @param string $config_name
   *   The configured config name.
   */
  #[DataProvider('noDependencyProvider')]
  public function testNoTargetDependency(string $action_id, string $config_name): void {
    $dependencies = $this->saveModel($action_id, $config_name);
    $this->assertSame([], $dependencies['config'] ?? []);
  }

  /**
   * Provides configurations that must not depend on their target.
   *
   * @return array
   *   The test cases, each with an action ID and a config name.
   */
  public static function noDependencyProvider(): array {
    return [
      'empty config name' => ['simpleConfigUpdate', ''],
      'whitespace config name' => ['simpleConfigUpdate', '  '],
      'token in config name' => ['simpleConfigUpdate', 'node.type.[bundle]'],
      'root-level token as config name' => ['simpleConfigUpdate', '[config_name]'],
      'empty action ID' => ['', 'node.settings'],
      'action ID from token' => ['_eca_token', 'node.settings'],
      'token as action ID' => ['[action_id]', 'node.settings'],
      'optional config name' => ['simpleConfigUpdate', '?node.settings'],
      'wildcard config name' => ['entity_method:node.type:setDescription', 'node.type.*'],
      'entity_create:create' => ['entity_create:create', 'node.type.page'],
      'entity_create:createIfNotExists' => ['entity_create:createIfNotExists', 'node.type.page'],
      'create shorthand' => ['create', 'node.type.page'],
      'createIfNotExists shorthand' => ['createIfNotExists', 'node.type.page'],
    ];
  }

  /**
   * Saves a model that applies the given config action.
   *
   * @param string $action_id
   *   The configured config action ID.
   * @param string $config_name
   *   The configured config name.
   *
   * @return array
   *   The dependencies of the saved model, as stored in its config.
   */
  protected function saveModel(string $action_id, string $config_name): array {
    Eca::create([
      'langcode' => 'en',
      'status' => TRUE,
      'id' => 'eca_config_action_dependency',
      'label' => 'ECA config action dependency',
      'modeller' => 'fallback',
      'version' => '1.0.0',
      'events' => [
        'config_save' => [
          'plugin' => 'config:save',
          'label' => 'Configuration save',
          'configuration' => [
            'config_name' => '',
            'sync_mode' => '',
            'write_mode' => '',
          ],
          'successors' => [
            ['id' => 'apply_config_action', 'condition' => ''],
          ],
        ],
      ],
      'conditions' => [],
      'gateways' => [],
      'actions' => [
        'apply_config_action' => [
          'plugin' => 'eca_config_action',
          'label' => 'Apply config action',
          'configuration' => [
            'action_id' => $action_id,
            'config_name' => $config_name,
            'data' => '',
          ],
          'successors' => [],
        ],
      ],
    ])->save();
    return \Drupal::config('eca.eca.eca_config_action_dependency')->get('dependencies') ?? [];
  }

}
