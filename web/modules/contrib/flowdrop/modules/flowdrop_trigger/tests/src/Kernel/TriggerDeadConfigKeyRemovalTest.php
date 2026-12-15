<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_trigger\Kernel;

use Drupal\Tests\flowdrop\Kernel\DeadConfigKeyRemovalTestBase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that the trigger post-update hook strips the removed config keys.
 *
 * @group flowdrop
 */
#[Group('flowdrop')]
class TriggerDeadConfigKeyRemovalTest extends DeadConfigKeyRemovalTestBase {

  /**
   * The post-update hook under test.
   */
  private const HOOK = 'flowdrop_trigger_post_update_remove_unread_settings';

  /**
   * Tests the seven category toggles go and the surviving settings stay.
   */
  public function testUnreadCategorySettingsAreRemoved(): void {
    $this->installModule('flowdrop_trigger');

    $this->seedLegacyKeys('flowdrop_trigger.settings.entity', [
      'log_entity_changes' => TRUE,
    ]);
    $this->seedLegacyKeys('flowdrop_trigger.settings.form', [
      'include_form_values' => TRUE,
      'include_form_state' => TRUE,
    ]);
    $this->seedLegacyKeys('flowdrop_trigger.settings.user', [
      'track_login_history' => TRUE,
      'include_ip_address' => TRUE,
    ]);
    $this->seedLegacyKeys('flowdrop_trigger.settings.cron', [
      'log_cron_triggers' => TRUE,
      'min_interval' => 60,
    ]);

    $this->runPostUpdate('flowdrop_trigger', self::HOOK);

    $this->assertKeysRemoved('flowdrop_trigger.settings.entity', ['log_entity_changes']);
    $this->assertKeysRemoved('flowdrop_trigger.settings.form', [
      'include_form_values',
      'include_form_state',
    ]);
    $this->assertKeysRemoved('flowdrop_trigger.settings.user', [
      'track_login_history',
      'include_ip_address',
    ]);
    $this->assertKeysRemoved('flowdrop_trigger.settings.cron', [
      'log_cron_triggers',
      'min_interval',
    ]);

    $this->assertKeysPreserved('flowdrop_trigger.settings.entity', [
      'enabled' => FALSE,
      'allowed_entity_types' => [],
    ]);
    $this->assertKeysPreserved('flowdrop_trigger.settings.cron', [
      'max_workflows_per_run' => 0,
    ]);

    foreach (['entity', 'form', 'user', 'cron'] as $category) {
      $this->assertConfigMatchesSchema('flowdrop_trigger.settings.' . $category);
    }
  }

  /**
   * Tests the two dead orchestrator options go from every trigger entity.
   */
  public function testUnreadOrchestratorOptionsAreRemoved(): void {
    $this->installModule('flowdrop_trigger');

    $name = 'flowdrop_trigger.trigger_config.demo__trigger_node';
    $this->seedLegacyKeys($name, [
      'id' => 'demo__trigger_node',
      'label' => 'Demo trigger',
      'workflow_id' => 'demo',
      'node_id' => 'trigger_node',
      'event_type' => 'entity_insert',
      'status' => TRUE,
      'weight' => 0,
      'orchestrator_settings' => [
        'type' => 'flowdrop_runtime:synchronous',
        'priority' => 'normal',
        'timeout' => 300,
        'enable_realtime_updates' => TRUE,
        'log_level' => 'verbose',
      ],
    ]);

    $this->runPostUpdate('flowdrop_trigger', self::HOOK);

    $this->assertKeysRemoved($name, [
      'orchestrator_settings.enable_realtime_updates',
      'orchestrator_settings.log_level',
    ]);
    $this->assertKeysPreserved($name, [
      'orchestrator_settings.type' => 'flowdrop_runtime:synchronous',
      'orchestrator_settings.priority' => 'normal',
      'orchestrator_settings.timeout' => 300,
      'event_type' => 'entity_insert',
    ]);
    $this->assertConfigMatchesSchema($name);
  }

  /**
   * Tests the hook is a no-op once the keys are already gone.
   */
  public function testHookIsIdempotent(): void {
    $this->installModule('flowdrop_trigger');

    $this->runPostUpdate('flowdrop_trigger', self::HOOK);
    $before = $this->config('flowdrop_trigger.settings.cron')->get();

    $this->runPostUpdate('flowdrop_trigger', self::HOOK);

    $this->assertSame($before, $this->config('flowdrop_trigger.settings.cron')->get());
  }

}
