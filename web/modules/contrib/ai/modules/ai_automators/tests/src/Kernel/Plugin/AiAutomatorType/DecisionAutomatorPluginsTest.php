<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_automators\Kernel\Plugin\AiAutomatorType;

use PHPUnit\Framework\Attributes\Group;
use Drupal\KernelTests\KernelTestBase;
use Drupal\entity_test\Entity\EntityTest;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Drupal\ai_automators\PluginBaseClasses\DecisionBoolean;
use Drupal\ai_automators\PluginBaseClasses\DecisionChoice;
use Drupal\ai_automators\PluginBaseClasses\DecisionScore;

/**
 * Tests Decision automator plugin discovery and provider gating.
 *
 * @group ai_automators
 */
#[RunTestsInSeparateProcesses]
#[Group('ai_automators')]
class DecisionAutomatorPluginsTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'file',
    'key',
    'token',
    'entity_test',
    'ai',
    'ai_automators',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['ai']);
  }

  /**
   * All six plugins exist with the expected field rules and base classes.
   */
  public function testPluginDefinitions(): void {
    /** @var \Drupal\Component\Plugin\PluginManagerInterface $manager */
    $manager = \Drupal::service('plugin.manager.ai_automator');
    $definitions = $manager->getDefinitions();

    $expected = [
      'decision_boolean' => ['boolean', DecisionBoolean::class],
      'decision_list_string' => ['list_string', DecisionChoice::class],
      'decision_list_integer' => ['list_integer', DecisionChoice::class],
      'decision_integer' => ['integer', DecisionScore::class],
      'decision_decimal' => ['decimal', DecisionScore::class],
      'decision_float' => ['float', DecisionScore::class],
    ];
    foreach ($expected as $id => [$field_rule, $base_class]) {
      $this->assertArrayHasKey($id, $definitions, $id);
      $this->assertSame($field_rule, $definitions[$id]['field_rule'], $id);
      $this->assertSame('ai_automators', $definitions[$id]['provider'], $id);
      $plugin = $manager->createInstance($id);
      $this->assertInstanceOf($base_class, $plugin, $id);
      $this->assertTrue($plugin->needsPrompt(), $id);
      $this->assertNotEmpty($plugin->helpText(), $id);
      $this->assertNotEmpty($plugin->placeholderText(), $id);
    }
  }

  /**
   * Decision rules are offered only once a Decision provider is installed.
   */
  public function testRulesRequireDecisionProvider(): void {
    $this->installEntitySchema('entity_test');
    FieldStorageConfig::create([
      'field_name' => 'field_flag',
      'entity_type' => 'entity_test',
      'type' => 'boolean',
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_flag',
      'entity_type' => 'entity_test',
      'bundle' => 'entity_test',
    ])->save();
    $candidates = fn (): array => array_keys(\Drupal::service('ai_automator.field_rules')->findRuleCandidates(
      EntityTest::create(),
      FieldConfig::loadByName('entity_test', 'entity_test', 'field_flag'),
    ));

    $this->assertContains('llm_boolean', $candidates());
    $this->assertNotContains('decision_boolean', $candidates());

    // An installed provider is enough; it does not need to be set up.
    $this->container->get('module_installer')->install(['ai_decision_test']);
    $this->container->get('state')->set('ai_decision_test.unavailable', TRUE);
    $this->assertContains('decision_boolean', $candidates());
  }

}
