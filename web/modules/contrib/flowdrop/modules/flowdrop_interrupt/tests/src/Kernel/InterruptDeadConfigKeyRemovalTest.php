<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_interrupt\Kernel;

use Drupal\Tests\flowdrop\Kernel\DeadConfigKeyRemovalTestBase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that the interrupt post-update hook strips default_expiration.
 *
 * @group flowdrop
 */
#[Group('flowdrop')]
class InterruptDeadConfigKeyRemovalTest extends DeadConfigKeyRemovalTestBase {

  /**
   * The config object the hook trims.
   */
  private const NAME = 'flowdrop_interrupt.settings';

  /**
   * The post-update hook under test.
   */
  private const HOOK = 'flowdrop_interrupt_post_update_remove_unread_default_expiration';

  /**
   * Tests default_expiration goes and the cleanup/timer settings survive.
   */
  public function testUnreadSettingIsRemoved(): void {
    $this->installModule('flowdrop_interrupt');

    $this->seedLegacyKeys(self::NAME, ['default_expiration' => 120]);

    $this->runPostUpdate('flowdrop_interrupt', self::HOOK);

    $this->assertKeysRemoved(self::NAME, ['default_expiration']);
    $this->assertKeysPreserved(self::NAME, [
      'cleanup_enabled' => TRUE,
      'cleanup_max_age' => 604800,
      'timer_max_delay' => 31536000,
    ]);
    $this->assertConfigMatchesSchema(self::NAME);
  }

  /**
   * Tests the hook is a no-op once the key is already gone.
   */
  public function testHookIsIdempotent(): void {
    $this->installModule('flowdrop_interrupt');

    $this->runPostUpdate('flowdrop_interrupt', self::HOOK);
    $before = $this->config(self::NAME)->get();

    $this->runPostUpdate('flowdrop_interrupt', self::HOOK);

    $this->assertSame($before, $this->config(self::NAME)->get());
  }

}
