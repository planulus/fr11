<?php

declare(strict_types=1);

namespace Drupal\Tests\ai\Kernel\OperationType\Decision;

use Drupal\ai\Enum\AiModelCapability as Capability;
use Drupal\ai\Exception\AiBadRequestException;
use Drupal\ai\OperationType\Decision\DecisionInput;
use Drupal\ai\OperationType\Decision\Value\DecisionCapabilities;
use Drupal\ai\OperationType\Decision\Value\NoulQuestion;
use Drupal\Tests\ai\Contract\DecisionContractCases;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Exercises the shared suite against contrasting model profiles and faults.
 *
 * @group ai
 * @group ai_decision_contract
 * @runTestsInSeparateProcesses
 */
#[Group('ai')]
#[Group('ai_decision_contract')]
#[RunTestsInSeparateProcesses]
class TestDecisionProviderContractTest extends DecisionProviderContractTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'file', 'key', 'ai', 'ai_decision_test'];

  /**
   * {@inheritdoc}
   */
  protected function getProviderId(): string {
    return 'decision_test';
  }

  /**
   * {@inheritdoc}
   */
  protected function getModelFixtures(): array {
    $plain = [
      Capability::DecisionNoul,
      Capability::DecisionChoice,
      Capability::DecisionScore,
      Capability::DecisionMultipleQuestions,
      Capability::DecisionNoulCriteria,
      Capability::DecisionChoiceDescriptions,
    ];
    $full = [
      ...$plain,
      Capability::DecisionStructuredState,
      Capability::DecisionStructuredInstructions,
      Capability::DecisionStructuredNoulCriteria,
      Capability::DecisionStructuredChoiceDescriptions,
      Capability::DecisionStructuredScoreLevels,
    ];
    return [
      'basic' => new DecisionCapabilities([Capability::DecisionNoul], maxQuestions: 1),
      'plain' => new DecisionCapabilities($plain, 3, 3, 2),
      'bounded' => new DecisionCapabilities([...$full, Capability::DecisionImageFiles], 3, 3, 2, 2),
      'one-file' => new DecisionCapabilities([Capability::DecisionNoul, Capability::DecisionImageFiles], maxQuestions: 1, maxFiles: 1),
      'unknown' => new DecisionCapabilities([...$full, Capability::DecisionImageFiles, Capability::DecisionBox]),
      'box' => new DecisionCapabilities([
        Capability::DecisionNoul,
        Capability::DecisionImageFiles,
        Capability::DecisionBox,
      ], maxQuestions: 1),
      'alias' => new DecisionCapabilities($full, 3, 3, 2),
      'choice-only' => new DecisionCapabilities([Capability::DecisionChoice], maxChoiceOptions: 1, maxQuestions: 1),
      'score-only' => new DecisionCapabilities([Capability::DecisionScore], maxScoreLevels: 2, maxQuestions: 1),
      'refusals' => new DecisionCapabilities([...$plain, Capability::DecisionRefusals], 3, 3, 2),
      'refusing-score' => new DecisionCapabilities([Capability::DecisionScore, Capability::DecisionRefusals], maxScoreLevels: 2, maxQuestions: 1),
      'min-choices' => new DecisionCapabilities([
        Capability::DecisionChoice,
        Capability::DecisionChoiceDescriptions,
        Capability::DecisionStructuredChoiceDescriptions,
        Capability::DecisionScore,
        Capability::DecisionMultipleQuestions,
      ], maxChoiceOptions: 3, maxScoreLevels: 3, maxQuestions: 2, minChoiceOptions: 2),
      'exact-choices' => new DecisionCapabilities([Capability::DecisionChoice], maxChoiceOptions: 2, maxQuestions: 1, minChoiceOptions: 2),
      'min-only' => new DecisionCapabilities([Capability::DecisionChoice], maxQuestions: 1, minChoiceOptions: 3),
    ];
  }

  /**
   * {@inheritdoc}
   */
  protected function configureContractProvider(): void {
    $state = $this->container->get('state');
    $profiles = $this->getModelFixtures();
    $state->set('ai_decision_test.models', array_combine(array_keys($profiles), array_keys($profiles)));
    $state->set('ai_decision_test.capabilities', $profiles);
    $state->set('ai_decision_test.contract_mode', TRUE);
  }

  /**
   * {@inheritdoc}
   */
  protected function queueDecisionResponse(array $response): void {
    $state = $this->container->get('state');
    $queue = $state->get('ai_decision_test.contract_responses', []);
    $queue[] = $response;
    $state->set('ai_decision_test.contract_responses', $queue);
  }

  /**
   * {@inheritdoc}
   */
  protected function getCapturedDecisionRequests(): array {
    return $this->container->get('state')->get('ai_decision_test.contract_requests', []);
  }

  /**
   * A proxy cannot hide a direct provider's missing validation from this suite.
   */
  public function testContractDetectsMissingValidation(): void {
    $this->container->get('state')->set('ai_decision_test.contract_fault', 'skip_validation');
    $this->assertContractFailure('rejected input reached inference', function (): void {
      $this->assertDecisionRejected(new DecisionInput('Text'), 'basic', AiBadRequestException::class, 'direct', 'fault');
    });
  }

  /**
   * Input snapshots detect provider mutation rather than comparing empty JSON.
   */
  public function testContractDetectsInputMutation(): void {
    $this->container->get('state')->set('ai_decision_test.contract_fault', 'mutate_input');
    $this->assertContractFailure('execution changed input', function (): void {
      $this->assertDecisionAccepted(new DecisionInput('Text', ['q' => new NoulQuestion('Q')]), 'basic', 'direct', 'fault');
    });
  }

  /**
   * Structurally valid answers still have to correspond to their questions.
   */
  public function testContractDetectsMissingAnswerValidation(): void {
    $this->container->get('state')->set('ai_decision_test.contract_fault', 'skip_answer_validation');
    $input = new DecisionInput('Text', ['q' => new NoulQuestion('Q')]);
    $response = DecisionContractCases::response($input, 'basic');
    $response['answers']['q'] = [
      'type' => 'choice',
      'choice' => 'a',
      'probabilities' => ['a' => 1.0],
      'confidence' => 1.0,
    ];
    $this->assertContractFailure('malformed response must raise AiBrokenOutputException', function () use ($input, $response): void {
      $this->assertDecisionBrokenResponse($input, 'basic', $response, 'direct', 'fault');
    });
  }

  /**
   * Checks a deliberate failure without depending on PHPUnit's internal types.
   */
  private function assertContractFailure(string $message, callable $assertion): void {
    try {
      $assertion();
    }
    catch (\Throwable $failure) {
      $this->assertStringContainsString($message, $failure->getMessage());
      return;
    }
    $this->fail('The faulty provider unexpectedly passed the contract.');
  }

}
