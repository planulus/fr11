<?php

declare(strict_types=1);

namespace Drupal\ai_api_explorer_test\Plugin\AiProvider;

use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\State\StateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ai\Attribute\AiProvider;
use Drupal\ai\Base\AiProviderClientBase;
use Drupal\ai\Dto\TokenUsageDto;
use Drupal\ai\Enum\AiModelCapability;
use Drupal\ai\OperationType\Decision\DecisionInput;
use Drupal\ai\OperationType\Decision\DecisionInterface;
use Drupal\ai\OperationType\Decision\DecisionOutput;
use Drupal\ai\OperationType\Decision\DecisionRequestValidator;
use Drupal\ai\OperationType\Decision\DecisionResponse;
use Drupal\ai\OperationType\Decision\Value\ChoiceAnswer;
use Drupal\ai\OperationType\Decision\Value\DecisionCapabilities;
use Drupal\ai\OperationType\Decision\Value\NoulAnswer;
use Drupal\ai\OperationType\Decision\Value\QuestionInterface;
use Drupal\ai\OperationType\Decision\Value\ScoreAnswer;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Answers decision questions with fixed probabilities.
 *
 * The model "judge" declares every decision feature and reads up to two
 * images; "basic" answers one yes / no question at a time and reads no
 * images. Yes / no questions get 0.78, or exactly 0.5 when the instructions
 * say "tie". Choice questions put 0.7 on the second option and 0.2 on the
 * first, so a correct explorer has to sort them. Score questions put 0.71 on
 * level 1. A state that says "fail" throws, and one that says "quiet"
 * reports no token usage. Every request is kept in the state
 * "ai_api_explorer_test.decision_requests".
 */
#[AiProvider(
  id: 'ai_api_explorer_test_decision',
  label: new TranslatableMarkup('Test judge'),
)]
final class TestDecisionProvider extends AiProviderClientBase implements DecisionInterface {

  /**
   * The models.
   */
  private const MODELS = ['judge' => 'Judge', 'basic' => 'Basic'];

  /**
   * The state, where requests are kept for tests.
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
  public function getConfig(): ImmutableConfig {
    return $this->configFactory->get('system.site');
  }

  /**
   * {@inheritdoc}
   */
  public function getApiDefinition(): array {
    return [];
  }

  /**
   * {@inheritdoc}
   */
  public function getModelSettings(string $model_id, array $generalConfig = []): array {
    return $generalConfig;
  }

  /**
   * {@inheritdoc}
   */
  public function getConfiguredModels(?string $operation_type = NULL, array $capabilities = []): array {
    if ($operation_type !== NULL && $operation_type !== 'decision') {
      return [];
    }
    return array_filter(self::MODELS, fn (string $model_id): bool => $this->getDecisionCapabilities($model_id)->supports($capabilities), ARRAY_FILTER_USE_KEY);
  }

  /**
   * {@inheritdoc}
   */
  public function isUsable(?string $operation_type = NULL, array $capabilities = []): bool {
    if ($operation_type !== NULL && $operation_type !== 'decision') {
      return FALSE;
    }
    return $capabilities === [] || $this->getConfiguredModels('decision', $capabilities) !== [];
  }

  /**
   * {@inheritdoc}
   */
  public function getSupportedOperationTypes(): array {
    return ['decision'];
  }

  /**
   * {@inheritdoc}
   */
  public function setAuthentication(mixed $authentication): void {
  }

  /**
   * {@inheritdoc}
   */
  public function getDecisionCapabilities(string $model_id): DecisionCapabilities {
    if ($model_id === 'judge') {
      $all = array_filter(AiModelCapability::cases(), static fn (AiModelCapability $capability): bool => $capability->getBaseOperationType() === 'decision');
      return new DecisionCapabilities($all, maxChoiceOptions: 255, maxScoreLevels: 10, maxFiles: 2);
    }
    return new DecisionCapabilities([AiModelCapability::DecisionNoul], maxQuestions: 1);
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
    $this->validateDecisionInput($input, $model_id);
    $requests = $this->state->get('ai_api_explorer_test.decision_requests', []);
    $request = $input->toArray();
    foreach ($request['files'] ?? [] as $index => $file) {
      // Keep the state small: the name and type say enough.
      unset($request['files'][$index]['base64']);
    }
    $requests[] = ['model' => $model_id, 'tags' => $tags] + $request;
    $this->state->set('ai_api_explorer_test.decision_requests', $requests);

    $state = is_string($input->getState()) ? $input->getState() : (string) json_encode($input->getState());
    if (str_contains($state, 'fail')) {
      throw new \RuntimeException('The test judge failed.');
    }
    $answers = [];
    foreach ($input->getQuestions() as $id => $question) {
      $answers[$id] = match ($question->getType()) {
        QuestionInterface::TYPE_CHOICE => $this->choice(array_keys($question->getCriteria())),
        QuestionInterface::TYPE_SCORE => $this->score($question->getCriteria()),
        default => new NoulAnswer(is_string($question->getInstructions()) && str_contains($question->getInstructions(), 'tie') ? 0.5 : 0.78),
      };
    }
    $usage = str_contains($state, 'quiet') ? NULL : new TokenUsageDto(120, 9, 129);
    return new DecisionOutput(new DecisionResponse($answers, $model_id, $usage), [], []);
  }

  /**
   * Answers a choice question: the second option is the most likely.
   *
   * @param array $keys
   *   The option keys.
   *
   * @return \Drupal\ai\OperationType\Decision\Value\ChoiceAnswer
   *   The answer.
   */
  private function choice(array $keys): ChoiceAnswer {
    $keys = array_map('strval', $keys);
    $count = count($keys);
    if ($count === 1) {
      return new ChoiceAnswer($keys[0], [$keys[0] => 1.0], 1.0);
    }
    $probabilities = array_fill_keys($keys, $count > 2 ? 0.1 / ($count - 2) : 0.0);
    $probabilities[$keys[0]] = $count > 2 ? 0.2 : 0.3;
    $probabilities[$keys[1]] = 0.7;
    return new ChoiceAnswer($keys[1], $probabilities, 0.88);
  }

  /**
   * Answers a score question: level 1 is the most likely.
   *
   * @param array $legend
   *   The level descriptions, lowest first.
   *
   * @return \Drupal\ai\OperationType\Decision\Value\ScoreAnswer
   *   The answer.
   */
  private function score(array $legend): ScoreAnswer {
    $legend = array_values($legend);
    $count = count($legend);
    $probabilities = $count === 2 ? [0.29, 0.71] : array_merge([0.06, 0.71], array_fill(0, $count - 2, 0.23 / ($count - 2)));
    $expected = 0.0;
    foreach ($probabilities as $level => $probability) {
      $expected += $level * $probability;
    }
    return new ScoreAnswer($expected, $legend, $probabilities, 0.64);
  }

}
