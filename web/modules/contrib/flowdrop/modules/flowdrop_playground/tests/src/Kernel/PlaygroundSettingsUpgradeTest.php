<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_playground\Kernel;

use Drupal\Tests\flowdrop\Kernel\DeadConfigKeyRemovalTestBase;
use Drupal\user\Entity\Role;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the #3592465 post-updates of flowdrop_playground.
 *
 * Existing sites get the reporting keys seeded with the behaviour they had,
 * and roles shed the removed `execute playground workflow` permission.
 *
 * @group flowdrop_playground
 */
#[Group('flowdrop_playground')]
final class PlaygroundSettingsUpgradeTest extends DeadConfigKeyRemovalTestBase {

  /**
   * The config object.
   */
  private const string NAME = 'flowdrop_playground.settings';

  /**
   * The seeding hook.
   */
  private const string SEED = 'flowdrop_playground_post_update_seed_reporting_keys';

  /**
   * The revoking hook.
   */
  private const string REVOKE = 'flowdrop_playground_post_update_revoke_execute_playground_workflow';

  /**
   * A site from before the keys gets job logs on and every notice.
   */
  public function testMissingKeysAreSeededWithTodaysBehaviour(): void {
    $this->installModule('flowdrop_playground');
    $this->config(self::NAME)->clear('persist_job_logs')->clear('notice_level')->set('auto_run', TRUE)->save();

    $this->runPostUpdate('flowdrop_playground', self::SEED);

    $this->assertKeysPreserved(self::NAME, [
      'auto_run' => TRUE,
      'persist_job_logs' => TRUE,
      'notice_level' => 'full',
    ]);
    $this->assertConfigMatchesSchema(self::NAME);
  }

  /**
   * Values a site already holds stay.
   */
  public function testSetValuesAreKept(): void {
    $this->installModule('flowdrop_playground');
    $this->config(self::NAME)->set('persist_job_logs', FALSE)->set('notice_level', 'none')->save();

    $this->runPostUpdate('flowdrop_playground', self::SEED);

    $this->assertKeysPreserved(self::NAME, ['persist_job_logs' => FALSE, 'notice_level' => 'none']);
  }

  /**
   * A role granted the dead permission sheds it and keeps the rest.
   */
  public function testDeadPermissionIsRevoked(): void {
    $this->installModule('flowdrop_playground');
    // Written as raw config: Drupal refuses to save a role entity holding a
    // permission no module declares, which is what this hook repairs.
    $this->config('user.role.tester')->setData([
      'uuid' => '4f1d3c1e-6b4a-4d0e-9a4e-3592465d0001',
      'langcode' => 'en',
      'status' => TRUE,
      'dependencies' => [],
      'id' => 'tester',
      'label' => 'Tester',
      'weight' => 3,
      'is_admin' => FALSE,
      'permissions' => ['execute playground workflow', 'execute session workflow'],
    ])->save();

    $this->runPostUpdate('flowdrop_playground', self::REVOKE);

    $role = Role::load('tester');
    $this->assertInstanceOf(Role::class, $role);
    $this->assertSame(['execute session workflow'], $role->getPermissions());
    $this->assertArrayNotHasKey('execute playground workflow', $this->container->get('user.permissions')->getPermissions());
  }

}
