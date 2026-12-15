<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_workflow_executor\Kernel;

use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The site default for sub-workflow session sharing, installed and upgraded.
 *
 * Covers spec-registry: MAN-25 (the default ships TRUE, and an upgraded site
 * is stamped TRUE without losing a value an administrator set).
 *
 * @group flowdrop_workflow_executor
 */
#[Group('flowdrop_workflow_executor')]
#[RunTestsInSeparateProcesses]
class ShareSessionSettingTest extends WorkflowExecutionTestBase {

  /**
   * A fresh install shares, validated against the config schema.
   */
  public function testInstallShipsSharing(): void {
    $this->installConfig(['flowdrop_workflow_executor']);
    $this->assertTrue($this->config('flowdrop_workflow_executor.settings')->get('sub_workflow_share_session'));
  }

  /**
   * An upgraded site gets TRUE; a value already set is kept.
   */
  public function testPostUpdateStampsTheDefaultAndKeepsStoredValue(): void {
    $this->container->get('module_handler')->loadInclude('flowdrop_workflow_executor', 'post_update.php');

    // A site from before the setting existed has no settings object at all.
    $this->assertNull($this->config('flowdrop_workflow_executor.settings')->get('sub_workflow_share_session'));
    flowdrop_workflow_executor_post_update_sub_workflow_share_session();
    $this->assertTrue($this->config('flowdrop_workflow_executor.settings')->get('sub_workflow_share_session'));

    $this->config('flowdrop_workflow_executor.settings')->set('sub_workflow_share_session', FALSE)->save();
    flowdrop_workflow_executor_post_update_sub_workflow_share_session();
    $this->assertFalse($this->config('flowdrop_workflow_executor.settings')->get('sub_workflow_share_session'));
  }

}
