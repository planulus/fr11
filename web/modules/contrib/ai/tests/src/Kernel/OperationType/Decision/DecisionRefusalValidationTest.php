<?php

namespace Drupal\Tests\ai\Kernel\OperationType\Decision;

use Drupal\KernelTests\KernelTestBase;
use Drupal\ai\Enum\AiModelCapability;
use Drupal\ai\Event\PostGenerateResponseEvent;
use Drupal\ai\Exception\AiBrokenOutputException;
use Drupal\ai\OperationType\Decision\DecisionInput;
use Drupal\ai\OperationType\Decision\DecisionOutput;
use Drupal\ai\OperationType\Decision\DecisionResponse;
use Drupal\ai\OperationType\Decision\Value\DecisionCapabilities;
use Drupal\ai\OperationType\Decision\Value\NoulQuestion;
use Drupal\ai\OperationType\Decision\Value\RefusalAnswer;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Validates refusals against the model's declaration on every provider call.
 *
 * The test provider's default path does not validate answers itself, so the
 * Decision validation subscriber is the only check here.
 *
 * @group ai
 */
#[RunTestsInSeparateProcesses]
#[Group('ai')]
class DecisionRefusalValidationTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'file', 'key', 'ai', 'ai_decision_test'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['ai']);
    $this->container->get('state')->set('ai_decision_test.answers', [
      [
        'refused' => ['type' => 'refusal', 'name' => 'refused'],
        'answered' => ['type' => 'noul', 'noul' => 0.9],
      ],
    ]);
  }

  /**
   * Builds a request with one question to refuse and one to answer.
   */
  private function input(): DecisionInput {
    return new DecisionInput('State', [
      'refused' => new NoulQuestion('Is it damaged?'),
      'answered' => new NoulQuestion('Is it urgent?'),
    ]);
  }

  /**
   * A declaring model's refusal keeps the other answers.
   */
  public function testDeclaredRefusal(): void {
    // The test provider's default profile declares every Decision capability.
    $response = $this->container->get('ai.provider')->createInstance('decision_test')
      ->decision($this->input(), 'test-model')
      ->getNormalized();
    $this->assertSame(['refused'], $response->getRefusals());
    $this->assertSame(['type' => 'refusal', 'name' => 'refused'], $response->getAnswer('refused')->getRaw());
    $this->assertSame(0.9, $response->getNoul('answered')->getProbability());
  }

  /**
   * A refusal from a model that does not declare refusals is broken output.
   */
  public function testUndeclaredRefusal(): void {
    $provider = $this->container->get('ai.provider')->createInstance('decision_test');
    $provider->setConfiguration([
      'decision_capabilities' => new DecisionCapabilities([
        AiModelCapability::DecisionNoul,
        AiModelCapability::DecisionMultipleQuestions,
      ]),
    ]);
    $this->expectException(AiBrokenOutputException::class);
    $this->expectExceptionMessage('The model refused the question but does not declare Decision refusals.');
    $provider->decision($this->input(), 'test-model');
  }

  /**
   * A provider that cannot be resolved declares nothing.
   */
  public function testUnresolvableProviderRefusal(): void {
    $answers = ['refused' => new RefusalAnswer(), 'answered' => new RefusalAnswer()];
    $output = new DecisionOutput(new DecisionResponse($answers), [], []);
    $event = new PostGenerateResponseEvent('test', 'missing_provider', 'decision', [], $this->input(), 'test-model', $output);
    $this->expectException(AiBrokenOutputException::class);
    $this->container->get('event_dispatcher')->dispatch($event, PostGenerateResponseEvent::EVENT_NAME);
  }

}
