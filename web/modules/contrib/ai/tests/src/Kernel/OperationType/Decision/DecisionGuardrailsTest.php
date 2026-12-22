<?php

namespace Drupal\Tests\ai\Kernel\OperationType\Decision;

use PHPUnit\Framework\Attributes\Group;
use Drupal\KernelTests\KernelTestBase;
use Drupal\ai\Entity\AiGuardrail;
use Drupal\ai\Entity\AiGuardrailModeEnum;
use Drupal\ai\Entity\AiGuardrailSet;
use Drupal\ai\Event\PreGenerateResponseEvent;
use Drupal\ai\Event\AiExceptionEvent;
use Drupal\ai\Enum\AiModelCapability;
use Drupal\ai\Exception\AiBadRequestException;
use Drupal\ai\Exception\AiMissingFeatureException;
use Drupal\ai\Event\PostGenerateResponseEvent;
use Drupal\ai\Exception\AiBrokenOutputException;
use Drupal\ai\OperationType\Decision\DecisionOutput;
use Drupal\ai\OperationType\Decision\DecisionResponse;
use Drupal\ai\Exception\AiSetupFailureException;
use Drupal\ai\OperationType\Chat\ChatInput;
use Drupal\ai\OperationType\Chat\ChatMessage;
use Drupal\ai\OperationType\Chat\ChatOutput;
use Drupal\ai\Exception\AiDecisionBlockedException;
use Drupal\ai\OperationType\Decision\DecisionInput;
use Drupal\ai\OperationType\Decision\Value\ChoiceQuestion;
use Drupal\ai\OperationType\Decision\Value\DecisionCapabilities;
use Drupal\ai\OperationType\Decision\Value\NoulQuestion;
use Drupal\ai\OperationType\GenericType\ImageFile;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Log\AbstractLogger;

/**
 * Exercises the actual event dispatcher and guardrail config entities.
 *
 * @group ai
 */
#[RunTestsInSeparateProcesses]
#[Group('ai')]
class DecisionGuardrailsTest extends KernelTestBase {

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
  }

  /**
   * Creates a real configured set and attaches it globally unless requested.
   */
  protected function guardrailSet(string $plugin, array $config = [], string $phase = 'pre', float $threshold = 1, bool $global = TRUE): AiGuardrailSet {
    $id = 'check_' . count(AiGuardrail::loadMultiple());
    AiGuardrail::create([
      'id' => $id,
      'label' => $id,
      'description' => '',
      'guardrail' => $plugin,
      'guardrail_settings' => $config,
    ])->save();
    $set = AiGuardrailSet::create([
      'id' => $id,
      'label' => $id,
      'description' => '',
      'stop_threshold' => $threshold,
      'pre_generate_guardrails' => ['plugin_id' => $phase === 'pre' ? [$id] : []],
      'post_generate_guardrails' => ['plugin_id' => $phase === 'post' ? [$id] : []],
    ]);
    $set->save();
    if ($global) {
      $config = $this->config('ai.settings');
      $config->set('global_guardrails', array_merge($config->get('global_guardrails') ?? [], [$id]))->save();
    }
    return $set;
  }

  /**
   * Sends a request through the AI proxy and returns its typed output.
   */
  protected function decision(?DecisionInput $input = NULL): object {
    return $this->container->get('ai.provider')->createInstance('decision_test')->decision(
      $input ?? new DecisionInput('Safe state', ['answer' => new NoulQuestion('Does it apply?')]),
      'test-model',
    );
  }

  /**
   * Global regex checks see real newlines, and block before provider execution.
   */
  public function testGlobalPreBlock(): void {
    $this->guardrailSet('regexp_guardrail', ['regexp_pattern' => '/sensitive\nvalue/']);
    try {
      $this->decision(new DecisionInput("sensitive\nvalue", ['answer' => new NoulQuestion('Check')]));
      $this->fail('A blocked Decision must throw.');
    }
    catch (AiDecisionBlockedException $e) {
      $this->assertSame(AiGuardrailModeEnum::PreGenerate, $e->phase);
      $this->assertCount(1, $e->results);
      $this->assertSame([], $this->container->get('state')->get('ai_decision_test.requests', []));
    }
  }

  /**
   * Scores below threshold do not block or accumulate across distinct sets.
   */
  public function testPerSetThresholdAndSingleExecution(): void {
    $this->guardrailSet('regexp_guardrail', ['regexp_pattern' => '/Safe/'], 'pre', 2);
    $attached = $this->guardrailSet('regexp_guardrail', ['regexp_pattern' => '/Safe/'], 'pre', 2, FALSE);
    $input = new DecisionInput('Safe state', ['answer' => new NoulQuestion('Check')]);
    $input->setGuardrailSets([$attached->id() => $attached]);
    $this->assertSame(0.8, $this->decision($input)->getNormalized()->getNoul('answer')->getProbability());
    $this->assertCount(2, $input->getAllGuardrailResults()['pre']);
    $this->assertCount(1, $this->container->get('state')->get('ai_decision_test.requests'));
  }

  /**
   * Built-in checks read the state and questions, never file contents.
   */
  public function testFilesAreNotScannedAsText(): void {
    $binary = str_repeat('BLOCKED', 500);
    // Matches the base64 encoding of the file only.
    $this->guardrailSet('regexp_guardrail', ['regexp_pattern' => '/QkxPQ0tFR/']);
    $this->guardrailSet('input_length_limit', ['max_length' => 1000]);
    $input = new DecisionInput('Listing', ['answer' => new NoulQuestion('Does the photo match?')], [new ImageFile($binary, 'image/png', 'photo.png')]);
    $this->assertSame(0.8, $this->decision($input)->getNormalized()->getNoul('answer')->getProbability());
    $requests = $this->container->get('state')->get('ai_decision_test.requests');
    $this->assertCount(1, $requests);
    $this->assertSame(base64_encode($binary), $requests[0]['files'][0]['base64']);
  }

  /**
   * Unsupported post checks are rejected before making the provider request.
   */
  public function testUnsupportedPostCheck(): void {
    $set = $this->guardrailSet('input_length_limit', ['max_length' => 100], 'post', 1, FALSE);
    $input = new DecisionInput('Safe state', ['answer' => new NoulQuestion('Does it apply?')]);
    $input->setGuardrailSets([$set->id() => $set]);
    try {
      $this->decision($input);
      $this->fail('An unsupported phase must fail.');
    }
    catch (AiSetupFailureException $e) {
      $this->assertStringContainsString('unsupported', $e->getMessage());
      $this->assertSame([], $this->container->get('state')->get('ai_decision_test.requests', []));
    }
  }

  /**
   * Length checks include questions, and token configurations fail explicitly.
   */
  public function testLengthScopeAndUnsupportedTokens(): void {
    $this->guardrailSet('input_length_limit', ['max_length' => 20]);
    try {
      $this->decision(new DecisionInput('x', ['answer' => new NoulQuestion(str_repeat('Q', 30))]));
      $this->fail('The full input must be measured.');
    }
    catch (AiDecisionBlockedException $e) {
      $this->assertStringContainsString('characters', $e->getMessage());
    }
    $this->config('ai.settings')->set('global_guardrails', [])->save();
    $set = $this->guardrailSet('input_length_limit', ['max_length' => 100, 'use_tokens' => TRUE], 'pre', 1, FALSE);
    $input = new DecisionInput('Safe state', ['answer' => new NoulQuestion('Does it apply?')]);
    $input->setGuardrailSets([$set->id() => $set]);
    $this->expectException(AiSetupFailureException::class);
    $this->decision($input);
  }

  /**
   * Unsupported checks in global sets are skipped with a warning.
   *
   * Global sets apply to every operation, so failing on them would break every
   * Decision call.
   */
  public function testGlobalSetsSkipUnsupportedChecks(): void {
    $logger = new class() extends AbstractLogger {

      /**
       * Logged warnings.
       *
       * @var string[]
       */
      public array $warnings = [];

      /**
       * {@inheritdoc}
       */
      public function log($level, string|\Stringable $message, array $context = []): void {
        if ($level === 'warning' || $level === 4) {
          $this->warnings[] = strtr((string) $message, array_map('strval', array_filter($context, 'is_scalar')));
        }
      }

    };
    $this->container->get('logger.factory')->addLogger($logger);
    $this->guardrailSet('input_length_limit', ['max_length' => 100], 'post');
    $this->guardrailSet('input_length_limit', ['max_length' => 100, 'use_tokens' => TRUE]);
    $this->guardrailSet('regexp_guardrail', ['regexp_pattern' => '']);
    $this->assertSame(0.8, $this->decision()->getNormalized()->getNoul('answer')->getProbability());
    $this->assertCount(1, $this->container->get('state')->get('ai_decision_test.requests'));
    $skipped = array_filter($logger->warnings, static fn (string $warning): bool => str_contains($warning, 'global guardrail set'));
    $this->assertCount(3, $skipped);
  }

  /**
   * Moderation covers the state and the questions, and refuses images.
   */
  public function testModerationScopeAndBlock(): void {
    $this->guardrailSet('moderation', ['moderation_model' => 'decision_test__test-model']);
    $state = $this->container->get('state');
    $this->decision();
    $this->assertStringContainsString('Safe state', $state->get('ai_decision_test.moderated'));
    $this->assertStringContainsString('Does it apply?', $state->get('ai_decision_test.moderated'));
    $cases = [
      'state' => new DecisionInput('blocked content', ['answer' => new NoulQuestion('Check')]),
      'instructions' => new DecisionInput('Safe state', ['answer' => new NoulQuestion('Is this blocked?')]),
      'criteria' => new DecisionInput('Safe state', ['answer' => ChoiceQuestion::fromOptions('Pick', ['fine', 'blocked'])]),
      'image' => new DecisionInput('Safe state', ['answer' => new NoulQuestion('Does the photo match?')], [new ImageFile('binary', 'image/png', 'photo.png')]),
    ];
    foreach ($cases as $case => $input) {
      try {
        $this->decision($input);
        $this->fail("Moderation must block the $case.");
      }
      catch (AiDecisionBlockedException) {
      }
    }
    $this->assertCount(1, $state->get('ai_decision_test.requests'));
  }

  /**
   * Regex checks scan content, not structure keys or numeric answers.
   */
  public function testRegexScansContentNotStructure(): void {
    $this->guardrailSet('regexp_guardrail', ['regexp_pattern' => '/instructions|noul|\d{6,}/']);
    $this->guardrailSet('regexp_guardrail', ['regexp_pattern' => '/instructions|noul|\d{6,}/'], 'post');
    $this->container->get('state')->set('ai_decision_test.answers', [
      ['answer' => ['type' => 'noul', 'noul' => 0.93123456]],
    ]);
    $this->assertSame(0.93123456, $this->decision()->getNormalized()->getNoul('answer')->getProbability());
    // Numbers in the state are content and still match.
    $this->expectException(AiDecisionBlockedException::class);
    $this->decision(new DecisionInput(['account' => 12345678], ['answer' => new NoulQuestion('Check')]));
  }

  /**
   * Post checks inspect normalized answers and return a typed blocking error.
   */
  public function testPostBlock(): void {
    $this->guardrailSet('regexp_guardrail', ['regexp_pattern' => '/blocked/'], 'post');
    $this->container->get('state')->set('ai_decision_test.answers', [
      ['answer' => ['type' => 'choice', 'choice' => 'blocked', 'probabilities' => ['blocked' => 1], 'confidence' => 1]],
    ]);
    try {
      $this->decision(new DecisionInput('Safe', ['answer' => ChoiceQuestion::fromOptions('Pick', ['blocked'])]));
      $this->fail('The output must be blocked.');
    }
    catch (AiDecisionBlockedException $e) {
      $this->assertSame(AiGuardrailModeEnum::PostGenerate, $e->phase);
      $this->assertCount(1, $this->container->get('state')->get('ai_decision_test.requests'));
    }
  }

  /**
   * Nested native checks cannot recursively invoke themselves; depth resets.
   */
  public function testNativeGuardrailRecursionAndRewrite(): void {
    $this->guardrailSet('decision_test_guardrail');
    $state = $this->container->get('state');
    $state->set('ai_decision_test.nested', TRUE);
    $this->decision();
    $this->assertSame(1, $state->get('ai_decision_test.checks'));
    $this->assertCount(2, $state->get('ai_decision_test.requests'));
    $state->set('ai_decision_test.nested', FALSE);
    $this->decision();
    $this->assertSame(2, $state->get('ai_decision_test.checks'));
    $state->set('ai_decision_test.rewrite', TRUE);
    $this->expectException(AiSetupFailureException::class);
    $this->expectExceptionMessage('rewriting is unsupported');
    $this->decision();
  }

  /**
   * Invalid regex configurations are errors, never successful checks.
   */
  public function testInvalidRegex(): void {
    $set = $this->guardrailSet('regexp_guardrail', ['regexp_pattern' => '/[/'], 'pre', 1, FALSE);
    $input = new DecisionInput('Safe state', ['answer' => new NoulQuestion('Does it apply?')]);
    $input->setGuardrailSets([$set->id() => $set]);
    $this->expectException(AiSetupFailureException::class);
    $this->decision($input);
  }

  /**
   * The default subscriber retains the upstream chat refusal behavior.
   */
  public function testChatDelegation(): void {
    $this->guardrailSet('regexp_guardrail', ['regexp_pattern' => '/blocked/']);
    $input = new ChatInput([new ChatMessage('user', 'blocked')]);
    $event = new PreGenerateResponseEvent('thread', 'test', 'chat', [], $input, 'test-model');
    $this->container->get('event_dispatcher')->dispatch($event, PreGenerateResponseEvent::EVENT_NAME);
    $this->assertInstanceOf(ChatOutput::class, $event->getForcedOutputObject());
  }

  /**
   * A set blocks only once the sum of its violations reaches its threshold.
   */
  public function testAggregatedStop(): void {
    $first = $this->guardrailSet('regexp_guardrail', ['regexp_pattern' => '/Safe/'], 'pre', 1.5);
    $second = $this->guardrailSet('regexp_guardrail', ['regexp_pattern' => '/Safe/'], 'pre', 1.5, FALSE);
    $first->set('pre_generate_guardrails', ['plugin_id' => [$first->id(), $second->id()]])->save();
    try {
      $this->decision();
      $this->fail('The combined score must block.');
    }
    catch (AiDecisionBlockedException $e) {
      $this->assertCount(2, $e->results);
      $this->assertSame([], $this->container->get('state')->get('ai_decision_test.requests', []));
    }
  }

  /**
   * Suspended AI guardrails do not disable checks in another fiber.
   */
  public function testFiberIsolation(): void {
    $this->guardrailSet('decision_test_guardrail');
    $state = $this->container->get('state');
    $state->set('ai_decision_test.suspend', TRUE);
    $first = new \Fiber(fn () => $this->decision());
    $second = new \Fiber(fn () => $this->decision());
    $first->start();
    $second->start();
    $this->assertTrue($first->isSuspended());
    $this->assertTrue($second->isSuspended());
    $this->assertSame(2, $state->get('ai_decision_test.checks'));
    $first->resume();
    $second->resume();
    $this->assertCount(2, $state->get('ai_decision_test.requests'));
  }

  /**
   * Chat and Decision share recursion protection in both directions.
   */
  public function testCrossOperationRecursion(): void {
    $this->guardrailSet('decision_test_guardrail');
    $state = $this->container->get('state');
    $state->set('ai_decision_test.nested_chat', TRUE);
    $this->decision();
    $this->assertSame(1, $state->get('ai_decision_test.checks'));
    $this->assertSame(0, $state->get('ai_decision_test.chat_checks', 0));
    $state->set('ai_decision_test.nested_chat', FALSE);
    $state->set('ai_decision_test.chat_nested_decision', TRUE);
    $input = new ChatInput([new ChatMessage('user', 'Outer chat')]);
    $event = new PreGenerateResponseEvent('outer', 'test', 'chat', [], $input, 'test-model');
    $this->container->get('event_dispatcher')->dispatch($event, PreGenerateResponseEvent::EVENT_NAME);
    $this->assertSame(1, $state->get('ai_decision_test.chat_checks'));
    $this->assertSame(1, $state->get('ai_decision_test.checks'));
    $this->assertCount(2, $state->get('ai_decision_test.requests'));
  }

  /**
   * Malformed output fails before ordinary response listeners without checks.
   */
  public function testValidationWithoutGuardrails(): void {
    $input = new DecisionInput('State', ['answer' => new NoulQuestion('Check')]);
    $event = new PostGenerateResponseEvent('test', 'test', 'decision', [], $input, 'test-model', new DecisionOutput(new DecisionResponse([]), [], []));
    $observed = FALSE;
    $dispatcher = $this->container->get('event_dispatcher');
    $dispatcher->addListener(PostGenerateResponseEvent::EVENT_NAME, static function () use (&$observed): void {
      $observed = TRUE;
    });
    try {
      $dispatcher->dispatch($event, PostGenerateResponseEvent::EVENT_NAME);
      $this->fail('Missing answers must fail validation.');
    }
    catch (AiBrokenOutputException $e) {
      $this->assertStringContainsString('Missing answer', $e->getMessage());
      $this->assertFalse($observed);
    }
  }

  /**
   * Invalid requests never run moderation, including with global guardrails.
   */
  public function testValidationBeforePaidGuardrails(): void {
    $this->guardrailSet('moderation', ['moderation_model' => 'decision_test__test-model']);
    $provider = $this->container->get('ai.provider')->createInstance('decision_test');
    $provider->setConfiguration([
      'decision_capabilities' => new DecisionCapabilities([
        AiModelCapability::DecisionNoul,
        AiModelCapability::DecisionChoice,
      ], maxChoiceOptions: 2),
    ]);
    $events = [];
    $dispatcher = $this->container->get('event_dispatcher');
    foreach ([PreGenerateResponseEvent::EVENT_NAME, PostGenerateResponseEvent::EVENT_NAME, AiExceptionEvent::class] as $name) {
      $dispatcher->addListener($name, static function ($event) use (&$events): void {
        $events[] = $event;
      }, 300);
    }
    $inputs = [
      'wrong type' => 'not a DecisionInput',
      'empty' => new DecisionInput('Text'),
      'unsupported shape' => new DecisionInput(['structured' => 'state'], ['q' => new NoulQuestion('Question')]),
      'runtime limit' => new DecisionInput('Text', ['q' => ChoiceQuestion::fromOptions('Pick', ['a', 'b', 'c'])]),
    ];
    foreach ($inputs as $name => $input) {
      $events = [];
      try {
        $provider->decision($input, 'test-model', ['early-validation-test']);
        $this->fail("$name was accepted.");
      }
      catch (AiBadRequestException | AiMissingFeatureException $e) {
        $this->assertCount(1, $events, $name);
        $this->assertInstanceOf(AiExceptionEvent::class, $events[0]);
        $this->assertSame($input, $events[0]->getInput());
        $this->assertSame('test-model', $events[0]->getModelId());
        $this->assertContains('early-validation-test', $events[0]->getTags());
      }
      $this->assertNull($this->container->get('state')->get('ai_decision_test.moderated'));
      $this->assertSame([], $this->container->get('state')->get('ai_decision_test.requests', []));
    }
    // A valid request still reaches the guardrail and provider.
    $provider->decision(new DecisionInput('Safe', ['q' => new NoulQuestion('Question')]), 'test-model');
    $this->assertSame("Safe\n\nQuestion", $this->container->get('state')->get('ai_decision_test.moderated'));
    $this->assertCount(1, $this->container->get('state')->get('ai_decision_test.requests'));
  }

  /**
   * Early validation retains exception metadata and subscriber recovery.
   */
  public function testEarlyValidationRecovery(): void {
    $input = new DecisionInput('Empty questions');
    $input->setRequestMetadataValue('caller', 'test');
    $output = new DecisionOutput(new DecisionResponse([]), [], []);
    $events = [];
    $dispatcher = $this->container->get('event_dispatcher');
    foreach ([PreGenerateResponseEvent::EVENT_NAME, PostGenerateResponseEvent::EVENT_NAME] as $name) {
      $dispatcher->addListener($name, static function ($event) use (&$events): void {
        $events[] = $event;
      });
    }
    $dispatcher->addListener(AiExceptionEvent::class, function (AiExceptionEvent $event) use ($output, $input, &$events): void {
      $events[] = $event;
      $this->assertSame($input, $event->getInput());
      $this->assertSame('test', $event->getMetadata('caller'));
      $this->assertNotEmpty($event->getRequestThreadId());
      $event->setForcedOutputObject($output);
    });
    $this->assertSame($output, $this->decision($input));
    $this->assertCount(1, $events);
    $this->assertSame([], $this->container->get('state')->get('ai_decision_test.requests', []));
  }

  /**
   * Providers still validate the final input after subscribers change it.
   */
  public function testFinalInputValidation(): void {
    $dispatcher = $this->container->get('event_dispatcher');
    $dispatcher->addListener(PreGenerateResponseEvent::EVENT_NAME, static function (PreGenerateResponseEvent $event): void {
      $event->setInput(new DecisionInput('Empty questions'));
    }, -100);
    try {
      $this->decision();
      $this->fail('The changed request should be rejected.');
    }
    catch (AiBadRequestException) {
      $this->assertSame([], $this->container->get('state')->get('ai_decision_test.requests', []));
    }
  }

}
