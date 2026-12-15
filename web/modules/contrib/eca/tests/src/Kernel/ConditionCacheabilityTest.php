<?php

namespace Drupal\Tests\eca\Kernel;

use Drupal\Core\Cache\Cache;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\Tests\node\Traits\ContentTypeCreationTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the cacheability that condition plugins report.
 */
#[Group('eca')]
#[Group('eca_core')]
#[RunTestsInSeparateProcesses]
class ConditionCacheabilityTest extends KernelTestBase {

  use ContentTypeCreationTrait;
  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'filter',
    'text',
    'node',
    'eca',
    'eca_base',
    'eca_content',
    'eca_endpoint',
    'eca_htmx',
    'eca_misc',
    'eca_render',
    'eca_test_array',
    'eca_user',
    'modeler_api',
  ];

  /**
   * The condition plugin manager.
   *
   * @var \Drupal\eca\PluginManager\Condition
   */
  protected $conditionManager;

  /**
   * {@inheritdoc}
   */
  public function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(static::$modules);
    $this->conditionManager = \Drupal::service('plugin.manager.eca.condition');

    // Take uid 1 so that the test accounts below don't bypass access checks.
    $this->createUser([], 'admin');
    Role::create(['id' => 'reader', 'label' => 'Reader'])
      ->grantPermission('access content')
      ->save();
    $this->createUser([], 'reader', FALSE, ['uid' => 2, 'roles' => ['reader']]);
  }

  /**
   * Tests that a condition overriding nothing keeps the defaults.
   */
  public function testConditionWithoutOverrides(): void {
    $condition = $this->conditionManager->createInstance('eca_test_array_has_key_and_value', []);
    $this->assertSame([], $condition->getCacheContexts());
    $this->assertSame([], $condition->getCacheTags());
    $this->assertSame(Cache::PERMANENT, $condition->getCacheMaxAge());
  }

  /**
   * Tests conditions that read the current user.
   */
  public function testCurrentUserConditions(): void {
    $expected = [
      'eca_current_user_id' => 'user',
      'eca_current_user_permission' => 'user.permissions',
      'eca_current_user_role' => 'user.roles',
    ];
    foreach ($expected as $plugin_id => $context) {
      $condition = $this->conditionManager->createInstance($plugin_id, []);
      $this->assertSame([$context], $condition->getCacheContexts(), $plugin_id);
      $this->assertSame([], $condition->getCacheTags(), $plugin_id);
    }

    // A fixed role only varies by whether the user has that role.
    $condition = $this->conditionManager->createInstance('eca_current_user_role', ['role' => 'reader']);
    $this->assertSame(['user.roles:reader'], $condition->getCacheContexts());
    $condition = $this->conditionManager->createInstance('eca_current_user_role', ['role' => '_eca_token']);
    $this->assertSame(['user.roles'], $condition->getCacheContexts());
  }

  /**
   * Tests conditions that read a configured account.
   */
  public function testUserAccountConditions(): void {
    /** @var \Drupal\eca\Plugin\ECA\Condition\ConditionBase $condition */
    $condition = $this->conditionManager->createInstance('eca_user_role', [
      'account' => '2',
      'role' => 'reader',
    ]);
    $this->assertSame(['user'], $condition->getCacheContexts(), 'The account is usually the current user.');
    $this->assertTrue($condition->evaluate());
    $this->assertContains('user:2', $condition->getCacheTags());

    $condition->reset();
    $this->assertSame([], $condition->getCacheTags(), 'Resetting drops cacheability added during evaluation.');

    // A second evaluation reports only what it read.
    $condition->setConfiguration(['account' => '1', 'role' => 'reader']);
    $this->assertFalse($condition->reset()->evaluate());
    $this->assertContains('user:1', $condition->getCacheTags());
    $this->assertNotContains('user:2', $condition->getCacheTags());

    $condition = $this->conditionManager->createInstance('eca_user_permission', [
      'account' => '2',
      'permission' => 'access content',
    ]);
    $this->assertTrue($condition->evaluate());
    $tags = $condition->getCacheTags();
    $this->assertContains('user:2', $tags);
    $this->assertContains('config:user.role.reader', $tags);
  }

  /**
   * Tests conditions that read the request.
   */
  public function testRequestConditions(): void {
    $this->assertSame(['route.name'], $this->conditionManager->createInstance('eca_route_match', [])->getCacheContexts());
    $this->assertSame(['url.query_args:_wrapper_format'], $this->conditionManager->createInstance('eca_is_ajax', [])->getCacheContexts());
    $this->assertSame(['headers:HX-Request'], $this->conditionManager->createInstance('eca_htmx_is_request', [])->getCacheContexts());

    $condition = $this->conditionManager->createInstance('eca_htmx_header', ['value' => 'trigger']);
    $this->assertEqualsCanonicalizing(['headers:HX-Trigger', 'headers:HX-Source'], $condition->getCacheContexts());

    // A value chosen by token varies by every header the condition can read.
    $condition = $this->conditionManager->createInstance('eca_htmx_header', ['value' => '_eca_token']);
    $this->assertCount(9, $condition->getCacheContexts());
  }

  /**
   * Tests that a condition reading ECA's key value store is not cacheable.
   */
  public function testEcaStateCondition(): void {
    $this->assertSame(0, $this->conditionManager->createInstance('eca_state', [])->getCacheMaxAge());
  }

  /**
   * Tests conditions that read an entity.
   */
  public function testContentConditions(): void {
    $this->createContentType(['type' => 'article']);
    $node = Node::create(['type' => 'article', 'title' => 'Test', 'uid' => 2, 'status' => 1]);
    $node->save();
    $this->setCurrentUser(\Drupal::entityTypeManager()->getStorage('user')->load(2));

    $entity_loader_defaults = [
      'from' => 'current',
      'entity_type' => '_none',
      'entity_id' => '',
      'revision_id' => '',
      'properties' => '',
      'langcode' => '_interface',
      'latest_revision' => FALSE,
      'unchanged' => FALSE,
    ];
    $configurations = [
      'eca_entity_is_accessible' => ['operation' => 'view'],
      'eca_entity_field_is_accessible' => ['operation' => 'view', 'field_name' => 'title'],
      'eca_entity_exists' => $entity_loader_defaults,
    ];
    foreach ($configurations as $plugin_id => $configuration) {
      $condition = $this->conditionManager->createInstance($plugin_id, $configuration);
      $condition->setContextValue('entity', $node);
      $this->assertTrue($condition->evaluate(), $plugin_id);
      $this->assertContains('node:1', $condition->getCacheTags(), $plugin_id);
      $this->assertContains('user.permissions', $condition->getCacheContexts(), $plugin_id . ' includes the access result.');
    }

    // Denied access still reports what the decision depended on.
    $this->setCurrentUser(User::getAnonymousUser());
    foreach (['eca_entity_is_accessible', 'eca_entity_field_is_accessible'] as $plugin_id) {
      $condition = $this->conditionManager->createInstance($plugin_id, $configurations[$plugin_id]);
      $condition->setContextValue('entity', $node);
      $this->assertFalse($condition->evaluate(), $plugin_id);
      $this->assertContains('user.permissions', $condition->getCacheContexts(), $plugin_id);
    }

    // A missing entity is invalidated when one of its type is created.
    $condition = $this->conditionManager->createInstance('eca_entity_exists', [
      'from' => 'id',
      'entity_type' => 'node',
      'entity_id' => '999',
    ] + $entity_loader_defaults);
    $this->assertFalse($condition->evaluate());
    $this->assertContains('node_list', $condition->getCacheTags());

    // The node's author reference is not empty while the author exists.
    $condition = $this->conditionManager->createInstance('eca_entity_field_value_empty', ['field_name' => 'uid']);
    $condition->setContextValue('entity', $node);
    $this->assertFalse($condition->evaluate());
    $this->assertContains('user:2', $condition->getCacheTags());

    // Entities along a reference path are dependencies too.
    $condition = $this->conditionManager->createInstance('eca_entity_field_value_empty', ['field_name' => 'uid.0.entity.name']);
    $condition->setContextValue('entity', $node);
    $this->assertFalse($condition->evaluate());
    $this->assertContains('user:2', $condition->getCacheTags());

    $condition = $this->conditionManager->createInstance('eca_entity_field_value', [
      'field_name' => 'uid.0.entity.name',
      'expected_value' => 'reader',
    ]);
    $condition->setContextValue('entity', $node);
    $this->assertTrue($condition->evaluate());
    $this->assertContains('user:2', $condition->getCacheTags());
  }

}
