<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop\Kernel\Retention;

use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the post-update that stamps retention defaults onto existing sites.
 *
 * @group flowdrop
 */
#[Group('flowdrop')]
final class RetentionPostUpdateTest extends RetentionKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    require_once $this->root . '/' . $this->container->get('extension.list.module')->getPath('flowdrop') . '/flowdrop.post_update.php';
  }

  /**
   * Tests that a site upgraded from before this release gains the defaults.
   */
  public function testMissingKeysAreStamped(): void {
    $this->config('flowdrop.settings')->clear('retention')->save();
    $this->assertNull($this->config('flowdrop.settings')->get('retention'));

    flowdrop_post_update_add_retention_settings();

    $config = $this->config('flowdrop.settings');
    foreach (['flowdrop_session', 'flowdrop_pipeline', 'flowdrop_job', 'flowdrop_session_message'] as $entityTypeId) {
      $this->assertSame('off', $config->get("retention.$entityTypeId.mode"), $entityTypeId);
      $this->assertSame(2592000, $config->get("retention.$entityTypeId.max_age"), $entityTypeId);
      $this->assertSame(31536000, $config->get("retention.$entityTypeId.failure_max_age"), $entityTypeId);
    }
    $this->assertSame('off', $config->get('retention.state_checkpoint.mode'));
    $this->assertSame(2592000, $config->get('retention.state_checkpoint.max_age'));
    $this->assertNull($config->get('retention.state_checkpoint.failure_max_age'), 'A checkpoint has no status, so it has no failure threshold.');
  }

  /**
   * Tests that a choice the site already made survives the update.
   */
  public function testCustomisedValuesAreKept(): void {
    $this->config('flowdrop.settings')
      ->clear('retention')
      ->set('retention.flowdrop_job.mode', 'delete')
      ->set('retention.flowdrop_job.max_age', 86400)
      ->save();

    flowdrop_post_update_add_retention_settings();

    $config = $this->config('flowdrop.settings');
    $this->assertSame('delete', $config->get('retention.flowdrop_job.mode'));
    $this->assertSame(86400, $config->get('retention.flowdrop_job.max_age'));
    $this->assertSame(31536000, $config->get('retention.flowdrop_job.failure_max_age'), 'The missing sibling key is still filled in.');
    $this->assertSame('off', $config->get('retention.flowdrop_pipeline.mode'));
  }

  /**
   * Tests that a stored `slim` mode is rewritten to `off`.
   *
   * `slim` validated in 2.6.0-alpha2 and did nothing. It is gone from the
   * schema, so a site that stored it would fail strict config validation; and
   * `off` is the honest translation, because `off` is what `slim` did.
   */
  public function testSlimModeIsRewrittenToOff(): void {
    $this->config('flowdrop.settings')
      ->set('retention.flowdrop_job.mode', 'slim')
      ->set('retention.state_checkpoint.mode', 'slim')
      ->set('retention.flowdrop_pipeline.mode', 'delete')
      ->save();

    flowdrop_post_update_drop_slim_retention_mode();

    $config = $this->config('flowdrop.settings');
    $this->assertSame('off', $config->get('retention.flowdrop_job.mode'));
    $this->assertSame('off', $config->get('retention.state_checkpoint.mode'), 'The age-only policy type is rewritten too.');
    $this->assertSame('delete', $config->get('retention.flowdrop_pipeline.mode'), 'A mode that survives is left alone.');
  }

  /**
   * Tests that the slim rewrite tolerates a site with no retention group.
   *
   * The two updates are independent: nothing orders this one after the one
   * that stamps the defaults, and a site upgrading from before either has no
   * `retention:` key at all.
   */
  public function testSlimRewriteToleratesMissingRetention(): void {
    $this->config('flowdrop.settings')->clear('retention')->save();

    flowdrop_post_update_drop_slim_retention_mode();

    $this->assertNull($this->config('flowdrop.settings')->get('retention'));
  }

  /**
   * Tests that running the update twice is a no-op the second time.
   */
  public function testRunningTwiceIsIdempotent(): void {
    $this->config('flowdrop.settings')->clear('retention')->save();

    flowdrop_post_update_add_retention_settings();
    $first = $this->config('flowdrop.settings')->get('retention');

    flowdrop_post_update_add_retention_settings();
    $second = $this->config('flowdrop.settings')->get('retention');

    $this->assertSame($first, $second);
  }

}
