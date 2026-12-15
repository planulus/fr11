<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_playground\Kernel;

use Drupal\Tests\flowdrop\Kernel\DeadConfigKeyRemovalTestBase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that the playground post-update hook strips the removed settings.
 *
 * @group flowdrop
 */
#[Group('flowdrop')]
class PlaygroundDeadConfigKeyRemovalTest extends DeadConfigKeyRemovalTestBase {

  /**
   * The config object the hook trims.
   */
  private const NAME = 'flowdrop_playground.settings';

  /**
   * The post-update hook under test.
   */
  private const HOOK = 'flowdrop_playground_post_update_remove_unread_settings';

  /**
   * Tests the removed keys go and auto_run survives.
   */
  public function testUnreadSettingsAreRemoved(): void {
    $this->installModule('flowdrop_playground');

    $this->seedLegacyKeys(self::NAME, [
      'default_session_timeout' => 3600,
      'max_sessions_per_workflow' => 10,
      'message_retention_days' => 30,
    ]);

    $this->runPostUpdate('flowdrop_playground', self::HOOK);

    $this->assertKeysRemoved(self::NAME, [
      'default_session_timeout',
      'max_sessions_per_workflow',
      'message_retention_days',
    ]);
    $this->assertKeysPreserved(self::NAME, ['auto_run' => FALSE]);
    $this->assertConfigMatchesSchema(self::NAME);
  }

  /**
   * Tests the hook is a no-op once the keys are already gone.
   */
  public function testHookIsIdempotent(): void {
    $this->installModule('flowdrop_playground');

    $this->runPostUpdate('flowdrop_playground', self::HOOK);
    $before = $this->config(self::NAME)->get();

    $this->runPostUpdate('flowdrop_playground', self::HOOK);

    $this->assertSame($before, $this->config(self::NAME)->get());
  }

}
