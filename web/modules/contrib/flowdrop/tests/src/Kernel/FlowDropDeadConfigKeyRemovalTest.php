<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop\Kernel;

use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that the flowdrop post-update hook strips the removed settings keys.
 *
 * @group flowdrop
 */
#[Group('flowdrop')]
class FlowDropDeadConfigKeyRemovalTest extends DeadConfigKeyRemovalTestBase {

  /**
   * The config object the hook trims.
   */
  private const NAME = 'flowdrop.settings';

  /**
   * Tests the removed keys go and the surviving settings stay.
   */
  public function testUnreadSettingsAreRemoved(): void {
    $this->installModule('flowdrop');

    $this->seedLegacyKeys(self::NAME, [
      'execution.max_execution_time' => 300,
      'realtime' => ['enabled' => TRUE, 'polling_interval' => 2000],
    ]);

    $this->runPostUpdate('flowdrop', 'flowdrop_post_update_remove_unread_settings');

    $this->assertKeysRemoved(self::NAME, [
      'execution.max_execution_time',
      'realtime',
      'realtime.enabled',
      'realtime.polling_interval',
    ]);
    $this->assertKeysPreserved(self::NAME, [
      'logging.verbosity' => 'standard',
      'logging.log_to_watchdog' => TRUE,
      'execution.default_orchestrator' => 'flowdrop_runtime:synchronous',
      'ui.icon_picker_enabled' => TRUE,
    ]);
    $this->assertConfigMatchesSchema(self::NAME);
  }

  /**
   * Tests the hook is a no-op the second time, and on untouched config.
   */
  public function testHookIsIdempotent(): void {
    $this->installModule('flowdrop');

    $this->runPostUpdate('flowdrop', 'flowdrop_post_update_remove_unread_settings');
    $before = $this->config(self::NAME)->get();

    $this->runPostUpdate('flowdrop', 'flowdrop_post_update_remove_unread_settings');

    $this->assertSame($before, $this->config(self::NAME)->get());
  }

}
