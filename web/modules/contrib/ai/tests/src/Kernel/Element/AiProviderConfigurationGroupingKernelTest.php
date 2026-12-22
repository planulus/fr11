<?php

declare(strict_types=1);

namespace Drupal\Tests\ai\Kernel\Element;

use Drupal\Core\Form\FormInterface;
use Drupal\Core\Form\FormState;
use Drupal\Core\Form\FormStateInterface;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the opt-in #group_by_provider property of ai_provider_configuration.
 *
 * @coversDefaultClass \Drupal\ai\Element\AiProviderConfiguration
 *
 * @group ai
 * @group 3586725
 */
#[RunTestsInSeparateProcesses]
#[Group('ai')]
#[Group('3586725')]
class AiProviderConfigurationGroupingKernelTest extends KernelTestBase implements FormInterface {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'ai',
    'ai_test',
    'ai_decision_test',
    'key',
    'file',
    'user',
    'field',
    'system',
  ];

  /**
   * The #group_by_provider value set on the element, NULL to leave it unset.
   */
  protected ?bool $groupByProvider = NULL;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['ai', 'ai_test']);
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'ai_provider_configuration_grouping_kernel_test_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    // Moderation is offered by both echoai and decision_test.
    $form['provider_config'] = [
      '#type' => 'ai_provider_configuration',
      '#title' => 'AI provider',
      '#operation_type' => 'moderation',
    ];
    if ($this->groupByProvider !== NULL) {
      $form['provider_config']['#group_by_provider'] = $this->groupByProvider;
    }
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
  }

  /**
   * Builds the form and returns the provider/model select's #options.
   *
   * @return array
   *   The select options.
   */
  protected function buildSelectOptions(): array {
    $form_state = new FormState();
    $form = \Drupal::formBuilder()->buildForm($this, $form_state);
    return $form['provider_config']['provider_model']['#options'];
  }

  /**
   * Without opting in, the options stay a flat list.
   */
  public function testOptionsStayFlatByDefault(): void {
    $options = $this->buildSelectOptions();
    $this->assertArrayHasKey('echoai__gpt-test', $options);
    $this->assertArrayHasKey('decision_test__test-model', $options);
    $this->assertArrayNotHasKey('EchoAI', $options);
  }

  /**
   * Opting in groups the options into one optgroup per provider.
   */
  public function testOptionsAreGroupedWhenOptedIn(): void {
    $this->groupByProvider = TRUE;
    $options = $this->buildSelectOptions();
    $this->assertArrayNotHasKey('echoai__gpt-test', $options);
    $this->assertArrayHasKey('echoai__gpt-test', $options['EchoAI']);
    $this->assertArrayHasKey('decision_test__test-model', $options['Decision test']);
  }

}
