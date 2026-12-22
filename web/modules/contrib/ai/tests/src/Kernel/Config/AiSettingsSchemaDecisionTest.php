<?php

declare(strict_types=1);

namespace Drupal\Tests\ai\Kernel\Config;

use PHPUnit\Framework\Attributes\Group;
use Drupal\Core\Form\FormState;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Drupal\Tests\SchemaCheckTestTrait;
use Drupal\ai\Form\AiSettingsForm;

/**
 * Tests the ai.settings default provider for the Decision operation type.
 *
 * Mirrors AiSettingsSchemaExtensionTest for a core operation type.
 *
 * @group ai
 */
#[RunTestsInSeparateProcesses]
#[Group('ai')]
class AiSettingsSchemaDecisionTest extends KernelTestBase {

  use SchemaCheckTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'file',
    'key',
    'ai',
    'ai_decision_test',
  ];

  /**
   * The AI settings form.
   */
  protected AiSettingsForm $settingsForm;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['ai']);
    $this->settingsForm = AiSettingsForm::create(\Drupal::getContainer());
  }

  /**
   * The decision default provider can be shown and saved with valid schema.
   */
  public function testDecisionDefaultProviderSchema(): void {
    $ids = array_column($this->settingsForm->getOperationTypes(), 'id');
    $this->assertContains('decision', $ids);

    $definition = \Drupal::service('config.typed')->getDefinition('ai.settings');
    $this->assertSame(
      'ai.default_operation_provider',
      $definition['mapping']['default_providers']['mapping']['decision']['type'] ?? NULL
    );

    $form_state = new FormState();
    $form = $this->settingsForm->buildForm([], $form_state);
    $this->assertArrayHasKey('decision', $form['installed_capabilities']['table']);
    $this->assertArrayHasKey(
      'decision_test',
      $form['installed_capabilities']['table']['decision']['provider']['operation__decision']['#options']
    );

    $submit_state = new FormState();
    $submit_state->setValues([
      'allowed_hosts' => '',
      'vdb_table' => [
        'vdb' => [
          'provider' => [
            'default_vdb_provider' => '',
          ],
        ],
      ],
      'operation__decision' => 'decision_test',
      'model__decision' => 'test-model',
    ]);
    $submit_form = [];
    $this->settingsForm->submitForm($submit_form, $submit_state);

    $this->assertConfigSchemaByName('ai.settings');
    $this->assertSame([
      'decision' => [
        'provider_id' => 'decision_test',
        'model_id' => 'test-model',
      ],
    ], $this->config('ai.settings')->get('default_providers'));

    /** @var \Drupal\ai\AiProviderPluginManager $manager */
    $manager = \Drupal::service('ai.provider');
    $this->assertSame(['provider_id' => 'decision_test', 'model_id' => 'test-model'], $manager->getDefaultProviderForOperationType('decision'));
  }

}
