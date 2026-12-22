<?php

declare(strict_types=1);

namespace Drupal\Tests\ai\Kernel\Element;

use Drupal\Core\Ajax\AjaxResponse;
use Drupal\Core\Form\FormInterface;
use Drupal\Core\Form\FormState;
use Drupal\Core\Form\FormStateInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\ai\Element\AiProviderConfiguration;
use Drupal\ai\Enum\AiModelCapability as Capability;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the ai_provider_configuration element's capability properties.
 *
 * @group ai
 */
#[RunTestsInSeparateProcesses]
#[Group('ai')]
class AiProviderConfigurationCapabilitiesKernelTest extends KernelTestBase implements FormInterface {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['ai', 'ai_test', 'key', 'file', 'user', 'field', 'system'];

  /**
   * Extra properties for the element under test.
   */
  protected array $properties = [];

  /**
   * The context the details callback last received.
   */
  protected static ?array $context = NULL;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['ai', 'ai_test']);
    // Echo lists its own models for every capability; manual models only
    // declare what their stored settings enable.
    $this->config('ai.settings')->set('models', [
      'echoai' => [
        'chat' => [
          'vision-manual' => ['label' => 'Vision manual', 'chat_with_image_vision' => TRUE],
          'tools-vision' => ['label' => 'Tools and vision', 'chat_with_image_vision' => TRUE, 'chat_tools' => TRUE],
          'plain-manual' => ['label' => 'Plain manual'],
        ],
      ],
    ])->save();
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'ai_provider_configuration_capabilities_test_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form['provider_config'] = $this->properties + [
      '#type' => 'ai_provider_configuration',
      '#title' => 'AI provider',
      '#operation_type' => 'chat',
    ];
    $form['submit'] = ['#type' => 'submit', '#value' => 'Save'];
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
   * Records the context and returns a marker, as a details callback.
   */
  public static function details(array $element, FormStateInterface $form_state, array $context): array {
    static::$context = $context;
    return ['marker' => ['#markup' => 'Operation details']];
  }

  /**
   * Builds the form and returns it.
   */
  protected function build(array $user_input = []): array {
    $form_state = new FormState();
    $form_state->setUserInput($user_input);
    return \Drupal::formBuilder()->buildForm($this, $form_state);
  }

  /**
   * Submits a selection and returns the error messages.
   */
  protected function submit(string $selection): string {
    $form_state = (new FormState())->setValues(['provider_config' => ['provider_model' => $selection]]);
    \Drupal::formBuilder()->submitForm($this, $form_state);
    return implode(' ', array_map('strval', $form_state->getErrors()));
  }

  /**
   * Without the new properties the element behaves as before.
   */
  public function testUnchangedWithoutCapabilityProperties(): void {
    $this->properties = ['#operation_type' => 'chat_with_image_vision'];
    $element = $this->build()['provider_config'];
    $this->assertArrayNotHasKey('capabilities', $element);
    $this->assertSame([AiProviderConfiguration::class, 'ajaxCallback'], $element['provider_model']['#ajax']['callback']);
    $this->assertNotContains([AiProviderConfiguration::class, 'validateCapabilities'], $element['#element_validate'] ?? []);
    // Pseudo type filters still go through the proxy, manual models included.
    $expected = \Drupal::service('ai.provider')->getSimpleProviderModelOptions('chat', FALSE, TRUE, [Capability::ChatWithImageVision]);
    $this->assertSame(array_keys($expected), array_values(array_diff(array_keys($element['provider_model']['#options']), [''])));
    $this->assertArrayHasKey('echoai__plain-manual', $element['provider_model']['#options']);
    $this->assertSame('', $this->submit('echoai__plain-manual'));
  }

  /**
   * Required capabilities filter options; a stale selection stays, marked.
   */
  public function testFilteringAndMarkedSelections(): void {
    $this->properties = [
      '#capabilities' => [Capability::ChatWithImageVision],
      '#default_value' => ['use_default' => FALSE, 'provider' => 'echoai', 'model' => 'plain-manual', 'config' => []],
    ];
    $options = $this->build()['provider_config']['provider_model']['#options'];
    $this->assertArrayHasKey('echoai__gpt-test', $options);
    $this->assertArrayHasKey('echoai__vision-manual', $options);
    $this->assertStringContainsString('(incompatible)', (string) $options['echoai__plain-manual']);

    $this->properties['#default_value']['model'] = 'missing';
    $options = $this->build()['provider_config']['provider_model']['#options'];
    $this->assertStringContainsString('(unavailable)', (string) $options['echoai__missing']);
    $this->assertArrayNotHasKey('echoai__plain-manual', $options);

    // A pseudo type filter and #capabilities are both required.
    $this->properties = ['#operation_type' => 'chat_with_image_vision', '#capabilities' => ['chat_tools']];
    $options = $this->build()['provider_config']['provider_model']['#options'];
    $this->assertArrayHasKey('echoai__tools-vision', $options);
    $this->assertArrayNotHasKey('echoai__vision-manual', $options);
  }

  /**
   * Validation rejects incompatible and unavailable selections and defaults.
   */
  public function testValidation(): void {
    $this->properties = ['#capabilities' => [Capability::ChatWithImageVision]];
    $title = Capability::ChatWithImageVision->getTitle();
    $this->assertSame('', $this->submit('echoai__vision-manual'));
    $this->assertStringContainsString('does not support: ' . $title, $this->submit('echoai__plain-manual'));
    $this->assertStringContainsString('is not available', $this->submit('echoai__missing'));

    $this->assertStringContainsString('No default model is configured for chat', $this->submit('__default__'));
    $default = ['provider_id' => 'echoai', 'model_id' => 'vision-manual'];
    $this->config('ai.settings')->set('default_providers.chat', $default)->save();
    $this->assertSame('', $this->submit('__default__'));
    // The default is resolved again when it changes.
    $this->config('ai.settings')->set('default_providers.chat.model_id', 'plain-manual')->save();
    $this->assertStringContainsString('The default chat model (EchoAI - plain-manual) does not support: ' . $title, $this->submit('__default__'));
    $this->assertStringContainsString('(incompatible)', (string) $this->build()['provider_config']['provider_model']['#options']['__default__']);
  }

  /**
   * The summary lists declared and missing capabilities and the details.
   */
  public function testSummaryAndDetailsCallback(): void {
    $this->properties = [
      '#capabilities' => [Capability::ChatWithImageVision],
      '#show_capabilities' => TRUE,
      '#capability_details_callback' => [static::class, 'details'],
    ];
    $element = $this->build(['provider_config' => ['provider_model' => 'echoai__plain-manual']])['provider_config'];
    $summary = $element['capabilities'];
    $this->assertSame('edit-provider_config-capabilities', $summary['#attributes']['id']);
    $this->assertStringContainsString(Capability::ChatWithImageVision->getTitle(), (string) $summary['missing']['#markup']);
    $this->assertSame([AiProviderConfiguration::class, 'ajaxRefreshCallback'], $element['provider_model']['#ajax']['callback']);
    $this->assertSame('Operation details', $summary['details']['marker']['#markup']);
    $this->assertSame('plain-manual', static::$context['model_id']);
    $this->assertSame(['chat_with_image_vision'], array_keys(static::$context['missing']));
    $this->assertTrue(static::$context['available']);
    $this->assertSame('echoai', static::$context['provider']->getPlugin()->getPluginId());

    $summary = $this->build(['provider_config' => ['provider_model' => 'echoai__gpt-test']])['provider_config']['capabilities'];
    $this->assertArrayNotHasKey('missing', $summary);
    $this->assertContains(Capability::ChatWithImageVision->getTitle(), $summary['supported']['#items']);
  }

  /**
   * The refresh callback replaces the configuration and summary wrappers.
   */
  public function testAjaxRefreshCallback(): void {
    $this->properties = ['#show_capabilities' => TRUE];
    $form_state = new FormState();
    $form_state->setUserInput(['provider_config' => ['provider_model' => 'echoai__gpt-test']]);
    $form = \Drupal::formBuilder()->buildForm($this, $form_state);
    $form_state->setTriggeringElement($form['provider_config']['provider_model']);
    $response = AiProviderConfiguration::ajaxRefreshCallback($form, $form_state);
    $this->assertInstanceOf(AjaxResponse::class, $response);
    $selectors = array_column($response->getCommands(), 'selector');
    $this->assertSame(['#edit-provider_config-config', '#edit-provider_config-capabilities'], $selectors);
  }

}
