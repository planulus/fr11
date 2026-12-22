<?php

declare(strict_types=1);

namespace Drupal\Tests\ai\Kernel\OperationType\Decision;

use Drupal\ai\Enum\AiModelCapability as Capability;
use Drupal\ai\Event\AiExceptionEvent;
use Drupal\ai\Event\PostGenerateResponseEvent;
use Drupal\ai\Event\PreGenerateResponseEvent;
use Drupal\ai\Exception\AiBadRequestException;
use Drupal\ai\Exception\AiBrokenOutputException;
use Drupal\ai\Exception\AiDecisionRefusedException;
use Drupal\ai\Exception\AiMissingFeatureException;
use Drupal\ai\Plugin\ProviderProxy;
use Drupal\ai\OperationType\Decision\DecisionInput;
use Drupal\ai\OperationType\Decision\DecisionInterface;
use Drupal\ai\OperationType\Decision\DecisionOutput;
use Drupal\ai\OperationType\Decision\Value\BoxQuestion;
use Drupal\ai\OperationType\Decision\Value\ChoiceQuestion;
use Drupal\ai\OperationType\Decision\Value\ScoreQuestion;
use Drupal\ai\OperationType\GenericType\GenericFile;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\ai\Contract\DecisionContractCases;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Offline Decision requirements inherited by provider-owned kernel tests.
 *
 * Subclasses add their module to $modules and implement the five fixture hooks.
 * Use real provider plugins with mocked transport, never mock their validation.
 *
 * @group ai_decision_contract
 * @runTestsInSeparateProcesses
 */
#[Group('ai_decision_contract')]
#[RunTestsInSeparateProcesses]
abstract class DecisionProviderContractTestBase extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'file', 'key', 'ai'];

  /**
   * Identifies the real provider plugin to instantiate through the manager.
   */
  abstract protected function getProviderId(): string;

  /**
   * Supplies the complete mocked model catalog, including advertised aliases.
   *
   * Declare expectations independently of getDecisionCapabilities(). The suite
   * exercises each model, each feature, and the declared numeric boundaries.
   * NULL limits do not generate boundary tests or imply unlimited capacity.
   *
   * @return array<string, \Drupal\ai\OperationType\Decision\Value\DecisionCapabilities>
   *   Expected profiles keyed by model ID.
   */
  abstract protected function getModelFixtures(): array;

  /**
   * Installs provider config, test credentials and discovery/transport doubles.
   *
   * Called after the kernel and AI config are installed, before any plugin is
   * created. Unexpected network calls must fail, including discovery calls.
   */
  abstract protected function configureContractProvider(): void;

  /**
   * Queues one wire response for the next inference call.
   *
   * @param array $response
   *   Array with model, optional usage (input/output/total), and keyed answers
   *   in Decision's normalized shape. Translate field names only: do not parse,
   *   validate, repair or fill missing answers. Invalid values are intentional.
   */
  abstract protected function queueDecisionResponse(array $response): void;

  /**
   * Returns inference requests in chronological order, excluding discovery.
   *
   * Decode transport into the public input shape without dropping or repairing
   * fields. Translate provider-specific names and alias IDs if necessary.
   * Files, when sent, are listed in order under "files", each with
   * "mime_type" and "base64" contents; "filename" is not compared.
   *
   * @return array<array{model: string, input: array}>
   *   Requested public model ID and input in DecisionInput::toArray() format.
   */
  abstract protected function getCapturedDecisionRequests(): array;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['ai']);
    $this->configureContractProvider();
    $this->assertNotEmpty($this->getModelFixtures(), 'A contract needs at least one independently declared model fixture.');
  }

  /**
   * Creates a fresh proxy, allowing direct tests to bypass event validation.
   */
  final protected function contractProvider(): ProviderProxy {
    $provider = $this->container->get('ai.provider')->createInstance($this->getProviderId());
    $this->assertInstanceOf(ProviderProxy::class, $provider);
    $this->assertInstanceOf(DecisionInterface::class, $provider->getPlugin());
    return $provider;
  }

  /**
   * Explicit declarations and strict filtering agree without inference.
   */
  public function testDecisionDeclarationsAndDiscovery(): void {
    $provider = $this->contractProvider()->getPlugin();
    $this->assertContains('decision', $provider->getSupportedOperationTypes());
    $this->assertArrayHasKey('decision', $provider->getApiDefinition());
    $profiles = $this->getModelFixtures();
    foreach ($profiles as $model => $expected) {
      $actual = $provider->getDecisionCapabilities($model);
      $this->assertEqualsCanonicalizing($expected->getCapabilities(), $actual->getCapabilities(), $model);
      foreach (['minChoiceOptions', 'maxChoiceOptions', 'maxScoreLevels', 'maxQuestions', 'maxFiles'] as $limit) {
        $this->assertSame($expected->$limit, $actual->$limit, "$model/$limit");
      }
    }
    $filters = [[], ['decision_noul'], ['unknown'], [Capability::ChatWithImageVision]];
    foreach (Capability::cases() as $capability) {
      if ($capability->getBaseOperationType() === 'decision') {
        $filters[] = [$capability];
        // A valid feature must never make an invalid second flag acceptable.
        $filters[] = [$capability, 'unknown'];
        $filters[] = [$capability, Capability::DecisionStructuredState];
      }
    }
    foreach ($filters as $filter) {
      $expected = array_keys(array_filter($profiles, static fn ($profile): bool => $profile->supports($filter)));
      foreach (['decision', NULL] as $operation) {
        $models = $provider->getConfiguredModels($operation, $filter);
        $this->assertEqualsCanonicalizing($expected, array_keys($models), 'Model filters must require every requested capability.');
        $this->assertSame($expected !== [], $provider->isUsable($operation, $filter));
      }
    }
    $this->assertSame([], $this->getCapturedDecisionRequests(), 'Declarations and discovery must not perform inference.');
  }

  /**
   * Every declared shape works; unsupported shapes fail before inference.
   */
  public function testDecisionFeatureMatrix(): void {
    foreach ($this->getModelFixtures() as $model => $profile) {
      foreach (['direct', 'proxy'] as $mode) {
        foreach (DecisionContractCases::requests($profile) as $case => [$input, $required]) {
          $context = "$model/$mode/$case";
          if ($profile->supports($required)) {
            $this->assertDecisionAccepted($input, $model, $mode, $context);
          }
          else {
            $this->assertDecisionRejected($input, $model, AiMissingFeatureException::class, $mode, $context);
          }
        }
      }
    }
  }

  /**
   * Known minima and maxima are accepted; shortfalls and overflows rejected.
   */
  public function testDecisionCountBoundaries(): void {
    foreach ($this->getModelFixtures() as $model => $profile) {
      foreach (['direct', 'proxy'] as $mode) {
        foreach (DecisionContractCases::boundaries($profile) as $case => [$input, $accepted]) {
          $context = "$model/$mode/$case";
          if ($accepted) {
            $this->assertDecisionAccepted($input, $model, $mode, $context);
          }
          else {
            $this->assertDecisionRejected($input, $model, AiBadRequestException::class, $mode, $context);
          }
        }
      }
    }
    // Models with exclusively unknown limits legitimately have no boundaries.
    $this->assertNotEmpty($this->getModelFixtures());
  }

  /**
   * Empty and mutated invalid requests fail on every execution entry point.
   */
  public function testDecisionInvalidInput(): void {
    foreach ($this->getModelFixtures() as $model => $profile) {
      foreach (['direct', 'proxy'] as $mode) {
        $this->assertDecisionRejected(new DecisionInput('Text'), $model, AiBadRequestException::class, $mode, "$model/$mode/empty");
        $document = new DecisionInput('Text', ['q' => DecisionContractCases::question($profile)], [new GenericFile('Plain text', 'text/plain', 'notes.txt')]);
        $this->assertDecisionRejected($document, $model, AiBadRequestException::class, $mode, "$model/$mode/non-image file");
        // A box question needs an image; models without box support reject
        // the question type first.
        $box = new DecisionInput('Text', ['q' => new BoxQuestion('Find the item described by the text.')]);
        $this->assertDecisionRejected($box, $model, $profile->has(Capability::DecisionBox) ? AiBadRequestException::class : AiMissingFeatureException::class, $mode, "$model/$mode/box without image");
        foreach ([(object) ['hidden' => 'text'], INF, "\xB1"] as $invalid) {
          $content = ['text' => 'Valid'];
          $input = new DecisionInput(['nested' => &$content], ['q' => DecisionContractCases::question($profile)]);
          $content = $invalid;
          $this->assertDecisionRejected($input, $model, AiBadRequestException::class, $mode, "$model/$mode/mutated input");
        }
      }
    }
  }

  /**
   * Providers normalize malformed responses into AI exceptions themselves.
   */
  public function testDecisionMalformedResponses(): void {
    foreach ($this->getModelFixtures() as $model => $profile) {
      foreach (['direct', 'proxy'] as $mode) {
        foreach (DecisionContractCases::malformed($profile, $model) as $case => [$input, $response]) {
          $this->assertDecisionBrokenResponse($input, $model, $response, $mode, "$model/$mode/$case");
        }
      }
    }
  }

  /**
   * Declared refusals keep the other answers and never read as an answer.
   *
   * Models that do not declare refusals reject them as malformed responses.
   */
  public function testDecisionRefusals(): void {
    foreach ($this->getModelFixtures() as $model => $profile) {
      foreach (['direct', 'proxy'] as $mode) {
        $case = DecisionContractCases::refusal($profile, $model);
        if ($case === NULL) {
          continue;
        }
        [$input, $response] = $case;
        $context = "$model/$mode/refusal";
        $normalized = $this->assertDecisionAccepted($input, $model, $mode, $context, $response)->getNormalized();
        $this->assertTrue($normalized->isRefused('refused'), $context);
        $this->assertFalse($normalized->isRefused('answered'), $context);
        $this->assertSame(['refused'], $normalized->getRefusals(), $context);
        $getter = match ($input->getQuestions()['refused']->getType()) {
          'noul' => 'getNoul',
          'choice' => 'getChoice',
          'score' => 'getScore',
        };
        try {
          $normalized->$getter('refused');
          $this->fail("$context: a typed getter returned a refused question.");
        }
        catch (AiDecisionRefusedException $e) {
          $this->assertInstanceOf(\UnexpectedValueException::class, $e, $context);
          $this->assertSame('refused', $e->questionId, $context);
        }
      }
    }
    // Models that never refuse are covered by the malformed responses.
    $this->assertNotEmpty($this->getModelFixtures());
  }

  /**
   * Numeric-looking keys remain distinct regardless of response ordering.
   */
  public function testDecisionNumericChoiceKeys(): void {
    foreach ($this->getModelFixtures() as $model => $profile) {
      if (!$profile->has(Capability::DecisionChoice) || ($profile->maxChoiceOptions !== NULL && $profile->maxChoiceOptions < 2) || DecisionContractCases::minimumOptions($profile) > 2) {
        continue;
      }
      foreach (['direct', 'proxy'] as $mode) {
        $input = new DecisionInput('Text', ['01' => ChoiceQuestion::fromOptions('Pick', ['01', '1'])]);
        $response = DecisionContractCases::response($input, $model);
        $response['answers']['01']['choice'] = '1';
        $response['answers']['01']['probabilities'] = ['1' => 0.9, '01' => 0.1];
        $this->assertDecisionAccepted($input, $model, $mode, "$model/$mode/numeric keys", $response);
      }
    }
    $this->assertNotEmpty($this->getModelFixtures());
  }

  /**
   * Values rounded for transport survive provider parsing without repair.
   *
   * Two-decimal rounding leaves a choice total of 0.99 and a score that
   * differs from the mean of the rounded probabilities (1.3) by 0.01. It can
   * also collapse a very thin box to equal edges.
   */
  public function testDecisionRoundingTolerance(): void {
    foreach ($this->getModelFixtures() as $model => $profile) {
      $cases = [];
      if ($profile->has(Capability::DecisionChoice) && ($profile->maxChoiceOptions === NULL || $profile->maxChoiceOptions >= 3) && DecisionContractCases::minimumOptions($profile) <= 3) {
        $cases['choice'] = [ChoiceQuestion::fromOptions('Pick', ['a', 'b', 'c']), [0.33, 0.33, 0.33], NULL];
      }
      if ($profile->has(Capability::DecisionScore) && ($profile->maxScoreLevels === NULL || $profile->maxScoreLevels >= 3)) {
        $cases['score'] = [new ScoreQuestion('Rate', ['Low', 'Medium', 'High']), [0.2, 0.3, 0.5], 1.31];
      }
      foreach (['direct', 'proxy'] as $mode) {
        if ($profile->has(Capability::DecisionBox)) {
          $input = new DecisionInput('Text', ['q' => new BoxQuestion('Find the item described by the text in the photo.')], DecisionContractCases::images(1));
          $response = DecisionContractCases::response($input, $model);
          $response['answers']['q']['box'] = ['top' => 0.5, 'bottom' => 0.5, 'left' => 0.25, 'right' => 0.25];
          $this->assertDecisionAccepted($input, $model, $mode, "$model/$mode/rounding/box", $response);
        }
        foreach ($cases as $case => [$question, $probabilities, $score]) {
          $input = new DecisionInput('Text', ['q' => $question]);
          $response = DecisionContractCases::response($input, $model);
          $answer = &$response['answers']['q'];
          $answer['probabilities'] = array_combine(array_keys($answer['probabilities']), $probabilities);
          if ($score !== NULL) {
            $answer['score'] = $score;
          }
          unset($answer);
          $this->assertDecisionAccepted($input, $model, $mode, "$model/$mode/rounding/$case", $response);
        }
      }
    }
    $this->assertNotEmpty($this->getModelFixtures());
  }

  /**
   * Usage is preserved when supplied and remains unknown when omitted.
   */
  public function testDecisionUnknownUsage(): void {
    foreach ($this->getModelFixtures() as $model => $profile) {
      foreach (['direct', 'proxy'] as $mode) {
        $input = new DecisionInput('Text', ['q' => DecisionContractCases::question($profile)]);
        $response = DecisionContractCases::response($input, $model);
        unset($response['usage']);
        $this->assertDecisionAccepted($input, $model, $mode, "$model/$mode/unknown usage", $response);
      }
    }
  }

  /**
   * Proxy events retain input, model, operation and caller tags.
   */
  public function testDecisionProxyEvents(): void {
    $events = [];
    $dispatcher = $this->container->get('event_dispatcher');
    foreach ([PreGenerateResponseEvent::EVENT_NAME, PostGenerateResponseEvent::EVENT_NAME, AiExceptionEvent::class] as $name) {
      $dispatcher->addListener($name, static function ($event) use (&$events): void {
        $events[] = $event;
      });
    }
    foreach ($this->getModelFixtures() as $model => $profile) {
      $input = new DecisionInput('Text', ['q' => DecisionContractCases::question($profile)]);
      $events = [];
      $this->assertDecisionAccepted($input, $model, 'proxy', $model);
      $this->assertCount(2, $events);
      $this->assertInstanceOf(PreGenerateResponseEvent::class, $events[0]);
      $this->assertInstanceOf(PostGenerateResponseEvent::class, $events[1]);
      foreach ($events as $event) {
        $this->assertSame($this->getProviderId(), $event->getProviderId());
        $this->assertSame('decision', $event->getOperationType());
        $this->assertSame($model, $event->getModelId());
        $this->assertSame($input, $event->getInput());
        $this->assertContains('contract-test', $event->getTags());
      }
      // Empty input is rejected before any pre-generation work.
      $events = [];
      $this->assertDecisionRejected(new DecisionInput('Text'), $model, AiBadRequestException::class, 'proxy', $model);
      $this->assertCount(1, $events);
      $this->assertInstanceOf(AiExceptionEvent::class, $events[0]);
      $this->assertInstanceOf(AiBadRequestException::class, $events[0]->getException());
      $this->assertSame($model, $events[0]->getModelId());
    }
  }

  /**
   * Asserts accepted execution, preservation and normalized response contents.
   *
   * @return \Drupal\ai\OperationType\Decision\DecisionOutput
   *   The output, for further assertions.
   */
  final protected function assertDecisionAccepted(DecisionInput $input, string $model, string $mode, string $context, ?array $response = NULL): DecisionOutput {
    $provider = $this->contractProvider();
    $before = $input->toString();
    $requests = count($this->getCapturedDecisionRequests());
    $provider->getPlugin()->validateDecisionInput($input, $model);
    $this->assertCount($requests, $this->getCapturedDecisionRequests(), "$context: validation performed inference.");
    $this->assertSame($before, $input->toString(), "$context: validation changed input.");
    $response ??= DecisionContractCases::response($input, $model);
    $this->queueDecisionResponse($response);
    $instance = $mode === 'direct' ? $provider->getPlugin() : $provider;
    $output = $instance->decision($input, $model, ['contract-test']);
    $this->assertInstanceOf(DecisionOutput::class, $output, $context);
    $this->assertSame($before, $input->toString(), "$context: execution changed input.");
    $captured = array_slice($this->getCapturedDecisionRequests(), $requests);
    $this->assertCount(1, $captured, "$context: expected one unsplit inference request.");
    $this->assertSame($model, $captured[0]['model'], $context);
    $this->assertSame($this->canonicalJson($this->withoutFilenames($input->toArray())), $this->canonicalJson($this->withoutFilenames($captured[0]['input'])), "$context: transport changed input.");
    $normalized = $output->getNormalized()->toArray();
    $this->assertSame($this->canonicalJson($response['answers']), $this->canonicalJson($normalized['answers']), "$context: answers changed.");
    $this->assertSame($response['model'], $normalized['model'], $context);
    $usage = $response['usage'] ?? ['input' => NULL, 'output' => NULL, 'total' => NULL];
    $this->assertSame($usage, $normalized['usage'], $context);
    $this->assertSame($output->getNormalized()->getUsage()->total, $output->getTokenUsage()->total, $context);
    return $output;
  }

  /**
   * Asserts both explicit validation and execution reject without inference.
   */
  final protected function assertDecisionRejected(DecisionInput $input, string $model, string $exception, string $mode, string $context): void {
    $provider = $this->contractProvider();
    $instance = $mode === 'direct' ? $provider->getPlugin() : $provider;
    foreach (['validateDecisionInput', 'decision'] as $method) {
      $before = $input->toString();
      $requests = count($this->getCapturedDecisionRequests());
      $caught = NULL;
      try {
        $instance->$method($input, $model);
      }
      catch (\Throwable $error) {
        $caught = $error;
      }
      $this->assertCount($requests, $this->getCapturedDecisionRequests(), "$context/$method: rejected input reached inference.");
      $this->assertSame($before, $input->toString(), "$context/$method: rejection changed input.");
      $this->assertInstanceOf($exception, $caught, "$context/$method: expected $exception.");
    }
  }

  /**
   * Asserts malformed wire output is rejected by the provider itself.
   */
  final protected function assertDecisionBrokenResponse(DecisionInput $input, string $model, array $response, string $mode, string $context): void {
    $provider = $this->contractProvider();
    $instance = $mode === 'direct' ? $provider->getPlugin() : $provider;
    $before = $input->toString();
    $requests = count($this->getCapturedDecisionRequests());
    $this->queueDecisionResponse($response);
    $caught = NULL;
    try {
      $instance->decision($input, $model);
    }
    catch (\Throwable $error) {
      $caught = $error;
    }
    $this->assertInstanceOf(AiBrokenOutputException::class, $caught, "$context: malformed response must raise AiBrokenOutputException.");
    $this->assertCount($requests + 1, $this->getCapturedDecisionRequests(), $context);
    $this->assertSame($before, $input->toString(), $context);
  }

  /**
   * Drops file names, which adapters may not transmit.
   */
  private function withoutFilenames(array $values): array {
    foreach ($values['files'] ?? [] as $index => $file) {
      if (is_array($file)) {
        unset($values['files'][$index]['filename']);
      }
    }
    return $values;
  }

  /**
   * Preserves scalar types and values while ignoring associative key order.
   */
  private function canonicalJson(array $values): string {
    $sort = static function (array $items) use (&$sort): array {
      foreach ($items as &$value) {
        if (is_array($value)) {
          $value = $sort($value);
        }
      }
      unset($value);
      if (!array_is_list($items)) {
        ksort($items, SORT_STRING);
      }
      return $items;
    };
    return json_encode($sort($values), JSON_THROW_ON_ERROR);
  }

}
