<?php

declare(strict_types=1);

namespace Drupal\Tests\ai\Kernel\OperationType\Decision;

use Drupal\Core\Http\ClientFactory;
use Drupal\ai\Enum\AiModelCapability as Capability;
use Drupal\ai\OperationType\Decision\Value\DecisionCapabilities;
use Drupal\ai_openai_based_decision_test\Plugin\AiProvider\OpenAiBasedDecisionTestProvider;
use Drupal\key\Entity\Key;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Http\Message\RequestInterface;

/**
 * Runs the shared Decision provider contract against the OpenAI-based base.
 *
 * The test provider adds nothing to the decision operation of
 * OpenAiBasedProviderClientBase. Its HTTP client is backed by a fake
 * transport that records Decisions API requests and returns queued
 * responses.
 *
 * @group ai
 * @group ai_decision_contract
 * @runTestsInSeparateProcesses
 */
#[Group('ai')]
#[Group('ai_decision_contract')]
#[RunTestsInSeparateProcesses]
class OpenAiBasedDecisionContractTest extends DecisionProviderContractTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'file',
    'key',
    'ai',
    'ai_openai_based_decision_test',
  ];

  /**
   * Queued wire responses for the Decisions API.
   *
   * @var array
   */
  protected array $decisionResponses = [];

  /**
   * Decisions API requests, decoded into the public input shape.
   *
   * @var array
   */
  protected array $decisionRequests = [];

  /**
   * {@inheritdoc}
   */
  protected function getProviderId(): string {
    return 'openai_based_decision_test';
  }

  /**
   * {@inheritdoc}
   */
  protected function getModelFixtures(): array {
    return [
      OpenAiBasedDecisionTestProvider::MODEL_ID => new DecisionCapabilities([
        Capability::DecisionNoul,
        Capability::DecisionChoice,
        Capability::DecisionChoiceDescriptions,
        Capability::DecisionScore,
        Capability::DecisionMultipleQuestions,
        Capability::DecisionRefusals,
      ], maxChoiceOptions: 255, maxScoreLevels: 10, maxQuestions: 400, minChoiceOptions: 2),
    ];
  }

  /**
   * {@inheritdoc}
   */
  protected function configureContractProvider(): void {
    $this->installConfig(['ai_openai_based_decision_test']);
    Key::create([
      'id' => 'openai_based_decision_contract',
      'label' => 'OpenAI-based decision contract test key',
      'key_type' => 'authentication',
      'key_provider' => 'config',
      'key_provider_settings' => ['key_value' => 'test-key'],
    ])->save();
    $this->config('ai_openai_based_decision_test.settings')
      ->set('api_key', 'openai_based_decision_contract')
      ->save();

    // Every provider instance builds its Guzzle client from this factory.
    $stack = HandlerStack::create(fn (RequestInterface $request) => Create::promiseFor($this->handleRequest($request)));
    $this->container->set('http_client_factory', new ClientFactory($stack));
  }

  /**
   * {@inheritdoc}
   */
  protected function queueDecisionResponse(array $response): void {
    $wire = ['model' => $response['model']];
    if (array_key_exists('usage', $response)) {
      $names = ['input' => 'input_tokens', 'output' => 'output_tokens', 'total' => 'total_tokens'];
      foreach ($response['usage'] as $name => $count) {
        $wire['usage'][$names[$name] ?? $name] = $count;
      }
    }
    $wire['answers'] = [];
    foreach ($response['answers'] as $question_id => $answer) {
      $wire_answer = ['name' => (string) $question_id] + $answer;
      $type = $answer['type'] ?? NULL;
      if ($type === 'noul') {
        $wire_answer['type'] = 'predicate';
        if (array_key_exists('noul', $answer)) {
          $wire_answer['probability'] = $answer['noul'];
          unset($wire_answer['noul']);
        }
      }
      if (isset($answer['probabilities']) && is_array($answer['probabilities'])) {
        $wire_answer['probabilities'] = [];
        foreach ($answer['probabilities'] as $value => $probability) {
          $entry = ['value' => $type === 'score' ? $value : (string) $value];
          // The API names each score level with its label.
          if ($type === 'score' && isset($answer['legend']) && is_array($answer['legend']) && array_key_exists($value, $answer['legend'])) {
            $entry['label'] = $answer['legend'][$value];
          }
          $wire_answer['probabilities'][] = $entry + ['probability' => $probability];
        }
        if ($type === 'score') {
          unset($wire_answer['legend']);
        }
      }
      $wire['answers'][] = $wire_answer;
    }
    $this->decisionResponses[] = $wire;
  }

  /**
   * {@inheritdoc}
   */
  protected function getCapturedDecisionRequests(): array {
    return $this->decisionRequests;
  }

  /**
   * Serves one request made through the provider's HTTP client.
   *
   * @param \Psr\Http\Message\RequestInterface $request
   *   The request.
   *
   * @return \GuzzleHttp\Psr7\Response
   *   The queued Decisions API response.
   */
  protected function handleRequest(RequestInterface $request): Response {
    $path = $request->getUri()->getPath();
    if ($request->getMethod() === 'POST' && $path === '/v1/decisions') {
      // Record before answering, so a failing call is still counted.
      $this->decisionRequests[] = $this->decodeDecisionRequest(json_decode((string) $request->getBody(), TRUE));
      $this->assertSame('Bearer test-key', $request->getHeaderLine('Authorization'));
      $response = array_shift($this->decisionResponses);
      if ($response === NULL) {
        throw new \LogicException('Unexpected inference without a queued contract response.');
      }
      return new Response(200, ['Content-Type' => 'application/json'], json_encode($response, JSON_THROW_ON_ERROR));
    }
    throw new \LogicException(sprintf('Unexpected %s request to %s.', $request->getMethod(), $path));
  }

  /**
   * Decodes a Decisions API request body into the public input shape.
   *
   * @param array $payload
   *   The request body.
   *
   * @return array
   *   The model and the input, in the DecisionInput::toArray() shape.
   */
  protected function decodeDecisionRequest(array $payload): array {
    $questions = [];
    foreach ($payload['questions'] as $wire_question) {
      $question = [
        'type' => $wire_question['type'] === 'predicate' ? 'noul' : $wire_question['type'],
        'instructions' => $wire_question['instructions'],
      ];
      if (isset($wire_question['levels'])) {
        $question['criteria'] = array_column($wire_question['levels'], 'label');
      }
      if (isset($wire_question['choices'])) {
        $question['criteria'] = [];
        foreach ($wire_question['choices'] as $choice) {
          $question['criteria'][$choice['value']] = $choice['description'] ?? NULL;
        }
      }
      $questions[$wire_question['name']] = $question;
    }
    return [
      'model' => $payload['model'],
      'input' => [
        'state' => $payload['input'],
        'questions' => $questions,
      ],
    ];
  }

}
