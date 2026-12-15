<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_pipeline\Kernel;

use Drupal\Tests\flowdrop\Kernel\DeadConfigKeyRemovalTestBase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that the pipeline post-update hook strips the removed type defaults.
 *
 * @group flowdrop
 */
#[Group('flowdrop')]
class PipelineTypeDeadConfigKeyRemovalTest extends DeadConfigKeyRemovalTestBase {

  /**
   * The shipped pipeline type the hook trims.
   */
  private const NAME = 'flowdrop_pipeline.flowdrop_pipeline_type.default';

  /**
   * The post-update hook under test.
   */
  private const HOOK = 'flowdrop_pipeline_post_update_remove_unread_pipeline_type_defaults';

  /**
   * Tests the four dead defaults go and the timeout/memory pair survives.
   */
  public function testUnreadPipelineTypeDefaultsAreRemoved(): void {
    $this->installModule('flowdrop_pipeline');

    $this->seedLegacyKeys(self::NAME, [
      'default_max_concurrent_jobs' => 5,
      'default_job_priority_strategy' => 'dependency_order',
      'default_retry_strategy' => 'individual',
      'allowed_workflow_types' => ['agent'],
    ]);

    $this->runPostUpdate('flowdrop_pipeline', self::HOOK);

    $this->assertKeysRemoved(self::NAME, [
      'default_max_concurrent_jobs',
      'default_job_priority_strategy',
      'default_retry_strategy',
      'allowed_workflow_types',
    ]);
    $this->assertKeysPreserved(self::NAME, [
      'id' => 'default',
      'execution_timeout' => 3600,
      'memory_limit' => 512,
    ]);
    $this->assertConfigMatchesSchema(self::NAME);
  }

  /**
   * Tests the hook is a no-op once the keys are already gone.
   */
  public function testHookIsIdempotent(): void {
    $this->installModule('flowdrop_pipeline');

    $this->runPostUpdate('flowdrop_pipeline', self::HOOK);
    $before = $this->config(self::NAME)->get();

    $this->runPostUpdate('flowdrop_pipeline', self::HOOK);

    $this->assertSame($before, $this->config(self::NAME)->get());
  }

}
