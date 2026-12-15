<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_job\Kernel;

use Drupal\Tests\flowdrop\Kernel\DeadConfigKeyRemovalTestBase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that the job post-update hook strips the removed job-type defaults.
 *
 * @group flowdrop
 */
#[Group('flowdrop')]
class JobTypeDeadConfigKeyRemovalTest extends DeadConfigKeyRemovalTestBase {

  /**
   * The shipped job type the hook trims.
   */
  private const NAME = 'flowdrop_job.flowdrop_job_type.default';

  /**
   * The post-update hook under test.
   */
  private const HOOK = 'flowdrop_job_post_update_remove_unread_job_type_defaults';

  /**
   * Tests the three dead defaults go and the timeout/memory pair survives.
   */
  public function testUnreadJobTypeDefaultsAreRemoved(): void {
    $this->installModule('flowdrop_job');

    $this->seedLegacyKeys(self::NAME, [
      'default_priority' => 5,
      'default_max_retries' => 3,
      'node_executor_plugin' => 'legacy_executor',
    ]);

    $this->runPostUpdate('flowdrop_job', self::HOOK);

    $this->assertKeysRemoved(self::NAME, [
      'default_priority',
      'default_max_retries',
      'node_executor_plugin',
    ]);
    $this->assertKeysPreserved(self::NAME, [
      'id' => 'default',
      'execution_timeout' => 300,
      'memory_limit' => 128,
    ]);
    $this->assertConfigMatchesSchema(self::NAME);
  }

  /**
   * Tests the hook is a no-op once the keys are already gone.
   */
  public function testHookIsIdempotent(): void {
    $this->installModule('flowdrop_job');

    $this->runPostUpdate('flowdrop_job', self::HOOK);
    $before = $this->config(self::NAME)->get();

    $this->runPostUpdate('flowdrop_job', self::HOOK);

    $this->assertSame($before, $this->config(self::NAME)->get());
  }

}
