<?php

declare(strict_types=1);

namespace Drupal\Tests\ai\Kernel\OperationType\Decision;

use Drupal\Core\Form\FormState;
use Drupal\KernelTests\KernelTestBase;
use Drupal\ai\Enum\AiModelCapability as Capability;
use Drupal\ai\Exception\AiMissingFeatureException;
use Drupal\ai\OperationType\Decision\DecisionInput;
use Drupal\ai\OperationType\Decision\DecisionProviderFormHelper;
use Drupal\ai\OperationType\Decision\Value\ChoiceQuestion;
use Drupal\ai\OperationType\Decision\Value\DecisionCapabilities;
use Drupal\ai\OperationType\Decision\Value\NoulQuestion;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the helper that annotates the automators' legacy provider controls.
 *
 * @group ai
 */
#[RunTestsInSeparateProcesses]
#[Group('ai')]
class DecisionProviderFormHelperTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'file', 'key', 'ai', 'ai_decision_test'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['ai']);
    $state = $this->container->get('state');
    $state->set('ai_decision_test.models', ['basic' => 'Basic', 'criteria' => 'Criteria']);
    $state->set('ai_decision_test.capabilities', [
      'basic' => new DecisionCapabilities([Capability::DecisionNoul]),
      'criteria' => new DecisionCapabilities([Capability::DecisionNoul, Capability::DecisionNoulCriteria]),
      'manual' => new DecisionCapabilities([Capability::DecisionNoul]),
    ]);
    $this->config('ai.settings')->set('models', ['decision_test' => ['decision' => ['manual' => ['label' => 'Manual']]]])->save();
  }

  /**
   * Lists only declaring models, keeps and marks an incompatible selection.
   */
  public function testAlterFiltersAndAnnotates(): void {
    $provider = ['#type' => 'select', '#options' => ['decision_test' => 'Decision test']];
    $container = ['model' => ['#type' => 'select', '#options' => []]];
    $form_state = (new FormState())->setValues(['provider' => 'decision_test', 'model' => 'basic']);
    $input = new DecisionInput('Text', ['q' => new NoulQuestion('Q', ['true' => 'Yes', 'false' => 'No'])]);
    (new DecisionProviderFormHelper($this->container->get('ai.provider')))->alter($provider, $container, 'provider', 'model', $form_state, $input);
    $this->assertSame(['decision_test'], array_keys($provider['#options']));
    // The manual model lacks the criteria capability, so it is not listed.
    $this->assertSame(['criteria', 'basic'], array_keys($container['model']['#options']));
    $this->assertStringContainsString('incompatible', (string) $container['model']['#options']['basic']);
    $this->assertStringContainsString('decision_noul_criteria', $container['decision_capabilities']['error']['#plain_text']);
    $limits = (string) $container['decision_capabilities']['limits']['#markup'];
    $this->assertStringContainsString('Choice options: not supported. Score levels: not supported.', $limits);
    $this->assertStringContainsString('Files per request: not supported', $limits);
  }

  /**
   * A declared choice minimum is shown and checked before any request.
   */
  public function testAlterShowsAndChecksChoiceMinimum(): void {
    $state = $this->container->get('state');
    $state->set('ai_decision_test.models', ['choices' => 'Choices']);
    $state->set('ai_decision_test.capabilities', [
      'choices' => new DecisionCapabilities([Capability::DecisionChoice], maxChoiceOptions: 3, minChoiceOptions: 2),
    ]);
    $provider = ['#type' => 'select', '#options' => ['decision_test' => 'Decision test']];
    $container = ['model' => ['#type' => 'select', '#options' => []]];
    $form_state = (new FormState())->setValues(['provider' => 'decision_test', 'model' => 'choices']);
    $helper = new DecisionProviderFormHelper($this->container->get('ai.provider'));
    $input = new DecisionInput('Text', ['q' => ChoiceQuestion::fromOptions('Pick', ['a'])]);
    $helper->alter($provider, $container, 'provider', 'model', $form_state, $input);
    $this->assertSame(['choices'], array_keys($container['model']['#options']));
    $this->assertStringContainsString('Choice options: minimum 2, maximum 3.', (string) $container['decision_capabilities']['limits']['#markup']);
    $this->assertStringContainsString('supplied 1 choice options; the minimum is 2', $container['decision_capabilities']['error']['#plain_text']);
    $container = ['model' => ['#type' => 'select', '#options' => []]];
    $input = new DecisionInput('Text', ['q' => ChoiceQuestion::fromOptions('Pick', ['a', 'b'])]);
    $helper->alter($provider, $container, 'provider', 'model', $form_state, $input);
    $this->assertArrayNotHasKey('error', $container['decision_capabilities']);
    $this->assertSame([], $state->get('ai_decision_test.requests', []));
  }

  /**
   * A saved default is resolved again when the site default changes.
   */
  public function testValidateResolvesDefaultEachTime(): void {
    $default = ['provider_id' => 'decision_test', 'model_id' => 'criteria'];
    $this->config('ai.settings')->set('default_providers.decision', $default)->save();
    $input = new DecisionInput('Text', ['q' => new NoulQuestion('Q', ['true' => 'Yes', 'false' => 'No'])]);
    $helper = new DecisionProviderFormHelper($this->container->get('ai.provider'));
    $helper->validate('default', '', $input);
    $this->config('ai.settings')->set('default_providers.decision.model_id', 'basic')->save();
    $this->expectException(AiMissingFeatureException::class);
    $helper->validate('default', '', $input);
  }

}
