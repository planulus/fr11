<?php

namespace Drupal\Tests\eca_content\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\eca\PluginManager\Action;
use Drupal\node\Entity\Node;
use Drupal\node\NodeInterface;
use Drupal\Tests\node\Traits\ContentTypeCreationTrait;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests field access for ECA's replacements of core field update actions.
 */
#[Group('eca')]
#[Group('eca_content')]
#[RunTestsInSeparateProcesses]
class CoreFieldUpdateAccessTest extends KernelTestBase {

  use ContentTypeCreationTrait;

  /**
   * The modules.
   *
   * @var string[]
   *   The modules.
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'filter',
    'text',
    'node',
    'eca',
    'eca_content',
    'eca_content_test_access',
    'modeler_api',
  ];

  /**
   * The permissions shared by both test accounts.
   *
   * @var string[]
   */
  protected const UPDATE_PERMISSIONS = [
    'access content',
    'access content overview',
    'edit any page content',
  ];

  /**
   * The core field update actions and their field changes.
   *
   * @var array<string, array{string, int, int}>
   */
  protected const CORE_ACTIONS = [
    'node_promote_action' => ['promote', NodeInterface::NOT_PROMOTED, NodeInterface::PROMOTED],
    'node_unpromote_action' => ['promote', NodeInterface::PROMOTED, NodeInterface::NOT_PROMOTED],
    'node_make_sticky_action' => ['sticky', NodeInterface::NOT_STICKY, NodeInterface::STICKY],
    'node_make_unsticky_action' => ['sticky', NodeInterface::STICKY, NodeInterface::NOT_STICKY],
  ];

  /**
   * The account without permission to administer nodes.
   */
  protected UserInterface $editor;

  /**
   * The account with permission to administer nodes.
   */
  protected UserInterface $nodeAdministrator;

  /**
   * {@inheritdoc}
   */
  public function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(static::$modules);
    User::create(['uid' => 1, 'name' => 'admin'])->save();

    $this->createContentType(['type' => 'page', 'name' => 'Page']);
    $this->editor = $this->createAccount('page_editor', static::UPDATE_PERMISSIONS);
    $this->nodeAdministrator = $this->createAccount('node_administrator', [
      ...static::UPDATE_PERMISSIONS,
      'administer nodes',
    ]);

    // Prevent action execution in this test from saving the entity.
    \Drupal::state()->set('_eca_internal_test_context', TRUE);
  }

  /**
   * Tests that core actions require edit access to their target fields.
   */
  public function testCoreActionsRequireFieldAccess(): void {
    $this->assertFalse($this->editor->hasPermission('administer nodes'));

    foreach (static::CORE_ACTIONS as $plugin_id => [$field, $initial]) {
      $node = $this->createPage($field, $initial);
      $this->assertTrue($node->access('update', $this->editor), 'The editor must have node update access.');
      $this->assertFalse($node->get($field)->access('edit', $this->editor), "The editor must not have edit access to $field.");

      $action = Action::get()->createInstance($plugin_id);
      $access = $action->access($node, $this->editor, TRUE);
      $this->assertFalse($access->isAllowed(), "The $plugin_id action must deny access to an editor who cannot edit $field.");

      // Model the action execution gate used by a bulk operation.
      if ($access->isAllowed()) {
        $action->execute($node);
      }
      $this->assertSame($initial, (int) $node->get($field)->value, "The $plugin_id action must not change $field when access is denied.");
    }
  }

  /**
   * Tests that core actions allow accounts that can edit their target fields.
   */
  public function testCoreActionsAllowFieldAccess(): void {
    $this->assertTrue($this->nodeAdministrator->hasPermission('administer nodes'));

    foreach (static::CORE_ACTIONS as $plugin_id => [$field, $initial]) {
      $node = $this->createPage($field, $initial);
      $this->assertTrue($node->access('update', $this->nodeAdministrator), 'The node administrator must have node update access.');

      $action = Action::get()->createInstance($plugin_id);
      $access = $action->access($node, $this->nodeAdministrator, TRUE);
      $this->assertTrue($access->isAllowed(), "The $plugin_id action must allow an account that can edit $field.");
    }
  }

  /**
   * Tests that field access hooks can deny core field update actions.
   */
  public function testFieldAccessHookCanDenyCoreActions(): void {
    \Drupal::state()->set('eca_content_test_access_forbid_promote', TRUE);
    $node = $this->createPage('promote', NodeInterface::NOT_PROMOTED);

    foreach (['node_promote_action', 'node_unpromote_action'] as $plugin_id) {
      $action = Action::get()->createInstance($plugin_id);
      $access = $action->access($node, $this->nodeAdministrator, TRUE);
      $this->assertTrue($access->isForbidden(), "The field access hook must deny $plugin_id.");
    }
  }

  /**
   * Tests that ECA's own field update action keeps its access semantics.
   */
  public function testEcaFieldUpdateActionAccessIsUnchanged(): void {
    $node = $this->createPage('promote', NodeInterface::NOT_PROMOTED);
    $action = Action::get()->createInstance('eca_set_field_value', [
      'method' => 'set:clear',
      'field_name' => 'promote',
      'field_value' => (string) NodeInterface::PROMOTED,
      'save_entity' => FALSE,
    ]);

    $access = $action->access($node, $this->editor, TRUE);
    $this->assertTrue($access->isAllowed(), 'The ECA field update action must retain its existing access semantics.');
  }

  /**
   * Creates a test account with a dedicated role.
   *
   * @param string $id
   *   The account and role ID.
   * @param string[] $permissions
   *   The permissions to grant.
   *
   * @return \Drupal\user\UserInterface
   *   The saved test account.
   */
  protected function createAccount(string $id, array $permissions): UserInterface {
    $role = Role::create([
      'id' => $id,
      'label' => $id,
      'permissions' => $permissions,
    ]);
    $role->save();

    $account = User::create([
      'name' => $id,
      'status' => 1,
      'roles' => [$role->id()],
    ]);
    $account->save();
    return $account;
  }

  /**
   * Creates a page with the requested field value.
   */
  protected function createPage(string $field, int $value): NodeInterface {
    $node = Node::create([
      'type' => 'page',
      'uid' => 1,
      'title' => $this->randomMachineName(),
      'status' => NodeInterface::PUBLISHED,
      $field => $value,
    ]);
    $node->save();
    return $node;
  }

}
