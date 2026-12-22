<?php

namespace Drupal\ai_decision_test\Plugin\AiProvider;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\State\StateInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Drupal\ai\Attribute\AiProvider;
use Drupal\ai\Base\AiProviderClientBase;
use Drupal\ai\Dto\TokenUsageDto;
use Drupal\ai\OperationType\Moderation\ModerationInput;
use Drupal\ai\OperationType\Moderation\ModerationInterface;
use Drupal\ai\OperationType\Moderation\ModerationOutput;
use Drupal\ai\OperationType\Moderation\ModerationResponse;
use Drupal\ai\OperationType\Decision\DecisionInput;
use Drupal\ai\OperationType\Decision\DecisionInterface;
use Drupal\ai\OperationType\Decision\DecisionOutput;
use Drupal\ai\OperationType\Decision\DecisionResponse;
use Drupal\ai\OperationType\Decision\Value\AnswerFactory;
use Drupal\ai\OperationType\Decision\Value\NoulAnswer;
use Drupal\ai\Enum\AiModelCapability;
use Drupal\ai\OperationType\Decision\DecisionRequestValidator;
use Drupal\ai\OperationType\Decision\Value\DecisionCapabilities;
use Drupal\ai\OperationType\Decision\Value\AnswerValidation;
use Drupal\ai\Exception\AiBrokenOutputException;
use Drupal\ai\Exception\AiUnsafePromptException;

/**
 * Deterministic, credential-free provider for shared API integration tests.
 */
#[AiProvider(id: 'decision_test', label: new TranslatableMarkup('Decision test'))]
final class TestDecisionProvider extends AiProviderClientBase implements DecisionInterface, ModerationInterface {

  /**
   * State text that makes the fake provider block the whole request.
   */
  public const BLOCK_MARKER = 'provider-blocked';

  /**
   * State used to configure and inspect the fake provider.
   */
  protected StateInterface $state;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->state = $container->get('state');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function getSupportedOperationTypes(): array {
    return ['decision', 'moderation'];
  }

  /**
   * {@inheritdoc}
   */
  public function setAuthentication(mixed $authentication): void {}

  /**
   * {@inheritdoc}
   */
  public function getModelSettings(string $model_id, array $generalConfig = []): array {
    return $generalConfig;
  }

  /**
   * {@inheritdoc}
   */
  public function getApiDefinition(): array {
    return ['decision' => [], 'moderation' => []];
  }

  /**
   * {@inheritdoc}
   */
  public function isUsable(?string $operation_type = NULL, array $capabilities = []): bool {
    return !$this->state->get('ai_decision_test.unavailable', FALSE)
      && ($capabilities === [] || (($operation_type === NULL || $operation_type === 'decision') && $this->getConfiguredModels($operation_type, $capabilities) !== []))
      && ($operation_type === NULL || in_array($operation_type, ['decision', 'moderation'], TRUE));
  }

  /**
   * {@inheritdoc}
   */
  public function getConfiguredModels(?string $operation_type = NULL, array $capabilities = []): array {
    if (!$this->isUsable($operation_type) || ($capabilities !== [] && $operation_type !== NULL && $operation_type !== 'decision')) {
      return [];
    }
    $models = $this->state->get('ai_decision_test.models', ['test-model' => 'Test model']);
    return array_filter($models, fn (string $id): bool => $this->getDecisionCapabilities($id)->supports($capabilities), ARRAY_FILTER_USE_KEY);
  }

  /**
   * {@inheritdoc}
   */
  public function getDecisionCapabilities(string $model_id): DecisionCapabilities {
    $profiles = $this->state->get('ai_decision_test.capabilities', []);
    return $this->configuration['decision_capabilities'] ?? $profiles[$model_id] ?? new DecisionCapabilities(array_filter(AiModelCapability::cases(), static fn (AiModelCapability $capability): bool => $capability->getBaseOperationType() === 'decision'));
  }

  /**
   * {@inheritdoc}
   */
  public function validateDecisionInput(DecisionInput $input, string $model_id): void {
    DecisionRequestValidator::validate($input, $this->getDecisionCapabilities($model_id), $this->getPluginId(), $model_id);
  }

  /**
   * {@inheritdoc}
   */
  public function decision(DecisionInput $input, string $model_id, array $tags = []): DecisionOutput {
    if ($this->state->get('ai_decision_test.contract_mode', FALSE)) {
      return $this->contractDecision($input, $model_id);
    }
    $this->validateDecisionInput($input, $model_id);
    $state = $this->state;
    $requests = $state->get('ai_decision_test.requests', []);
    $requests[] = $input->toArray();
    $state->set('ai_decision_test.requests', $requests);
    // Simulate the provider's own safety filter blocking the whole request,
    // as a real adapter reports it: no answers and no refusals.
    $text = is_array($input->getState()) ? (string) json_encode($input->getState()) : $input->getState();
    if (str_contains($text, self::BLOCK_MARKER)) {
      throw new AiUnsafePromptException('Decision test blocked the request (safety): the input violates the provider policy.');
    }
    $queue = $state->get('ai_decision_test.answers', []);
    $definitions = array_shift($queue);
    $state->set('ai_decision_test.answers', $queue);
    $answers = [];
    foreach ($input->getQuestions() as $id => $question) {
      $answers[$id] = isset($definitions[$id]) ? AnswerFactory::fromArray($definitions[$id]) : new NoulAnswer(0.8);
    }
    return new DecisionOutput(new DecisionResponse($answers, $model_id, new TokenUsageDto(10, 2, 12)), [], []);
  }

  /**
   * Executes exact response fixtures without the legacy default noul answer.
   *
   * Faults are test-only controls for verifying that the inherited assertions
   * detect a provider regression. Existing guardrail fixtures keep their mode.
   */
  private function contractDecision(DecisionInput $input, string $model_id): DecisionOutput {
    $fault = $this->state->get('ai_decision_test.contract_fault');
    if ($fault !== 'skip_validation') {
      $this->validateDecisionInput($input, $model_id);
    }
    if ($fault === 'mutate_input') {
      $input->setState('Changed by provider');
    }
    $requests = $this->state->get('ai_decision_test.contract_requests', []);
    $requests[] = ['model' => $model_id, 'input' => $input->toArray()];
    $this->state->set('ai_decision_test.contract_requests', $requests);
    $queue = $this->state->get('ai_decision_test.contract_responses', []);
    $response = array_shift($queue);
    $this->state->set('ai_decision_test.contract_responses', $queue);
    if ($response === NULL) {
      throw new \LogicException('Unexpected inference without a queued contract response.');
    }
    $answers = [];
    $allow_refusal = $this->getDecisionCapabilities($model_id)->has(AiModelCapability::DecisionRefusals);
    try {
      foreach ($input->getQuestions() as $id => $question) {
        if (!isset($response['answers'][$id])) {
          throw new \InvalidArgumentException(sprintf('Missing answer for question "%s".', $id));
        }
        $answer = AnswerFactory::fromArray($response['answers'][$id]);
        if ($fault !== 'skip_answer_validation') {
          AnswerValidation::forQuestion($answer, $question, $allow_refusal);
        }
        $answers[$id] = $answer;
      }
    }
    catch (\InvalidArgumentException $e) {
      throw new AiBrokenOutputException($e->getMessage(), 0, $e);
    }
    $usage = $response['usage'] ?? [];
    return new DecisionOutput(new DecisionResponse($answers, $response['model'], new TokenUsageDto($usage['input'] ?? NULL, $usage['output'] ?? NULL, $usage['total'] ?? NULL)), $response, []);
  }

  /**
   * {@inheritdoc}
   */
  public function moderation(string|ModerationInput $input, ?string $model_id = NULL, array $tags = []): ModerationOutput {
    $text = $input instanceof ModerationInput ? $input->getPrompt() : $input;
    $this->state->set('ai_decision_test.moderated', $text);
    return new ModerationOutput(new ModerationResponse(str_contains($text, 'blocked'), [], NULL), [], []);
  }

}
