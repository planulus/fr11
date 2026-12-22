<?php

declare(strict_types=1);

namespace Drupal\Tests\ai\Kernel\Plugin\ConfigAction;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Drupal\ai\Plugin\ConfigAction\SetupAiProvider;

/**
 * Tests the setupAiProvider config action.
 */
#[CoversClass(SetupAiProvider::class)]
#[Group('ai')]
#[RunTestsInSeparateProcesses]
final class SetupAiProviderTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'file',
    'key',
    'ai',
    'ai_setup_data_test',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['ai', 'ai_setup_data_test']);
  }

  /**
   * Tests that the provider's setup data is read after its key is saved.
   */
  public function testSetupDataUsesTheSavedKey(): void {
    $this->container->get('plugin.manager.config_action')->applyAction('setupAiProvider', 'ai_setup_data_test.settings', [
      'provider' => 'setup_data_test',
      'key_value' => 'secret',
      'key_name' => 'setup_data_test_key',
      'key_label' => 'Setup Data Test key',
    ]);

    $this->assertSame('setup_data_test_key', $this->config('ai_setup_data_test.settings')->get('api_key'));
    $default = $this->config('ai.settings')->get('default_providers.chat');
    $this->assertSame('setup_data_test', $default['provider_id']);
    $this->assertSame('model-for-key', $default['model_id']);
  }

}
