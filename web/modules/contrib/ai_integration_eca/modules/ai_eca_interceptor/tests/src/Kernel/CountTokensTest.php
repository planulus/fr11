<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_eca_interceptor\Kernel;

use Drupal\ai\Event\PreGenerateResponseEvent;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Kernel tests for the AI ECA Interceptor count tokens action.
 *
 * @group ai_eca_interceptor
 */
#[Group('ai_eca_interceptor')]
#[RunTestsInSeparateProcesses]
class CountTokensTest extends InterceptorKernelTestBase {

  /**
   * CountTokensAction writes an integer token count to the named token.
   *
   * This asserts the *shape* of the result (a positive integer matching a
   * direct call to the same tokenizer/model) rather than a hardcoded count.
   * Asserting an exact number here would tie the test to gpt-3.5-turbo's
   * specific TikToken encoding table, which can change independently of this
   * action and would then fail for reasons unrelated to our code.
   */
  public function testCountTokensWritesInteger(): void {
    $action = $this->actionManager->createInstance('ai_eca_interceptor_count_tokens', [
      'text' => 'Hello world',
      'model' => 'gpt-3.5-turbo',
      'token_name' => 'token_count',
    ]);
    $action->execute();

    $value = $this->tokenService->replace('[token_count]');
    $this->assertMatchesRegularExpression('/^\d+$/', (string) $value, 'Token count token must be a plain non-negative integer string.');
    $count = (int) $value;
    $this->assertGreaterThan(0, $count, 'Non-empty text must produce a positive token count.');

    // Cross-check against the tokenizer service directly for the same
    // text/model, instead of hardcoding the count.
    /** @var \Drupal\ai\Utility\TokenizerInterface $tokenizer */
    $tokenizer = \Drupal::service('ai.tokenizer');
    $tokenizer->setModel('gpt-3.5-turbo');
    $this->assertSame($tokenizer->countTokens('Hello world'), $count);
  }

  /**
   * The action falls back to the model id on the AI event when none is set.
   */
  public function testCountTokensFallsBackToEventModel(): void {
    // Register a test subscriber that runs our action on pre-request without
    // configuring a model explicitly, to verify it picks the event's model.
    $mgr = $this->actionManager;
    \Drupal::service('event_dispatcher')->addListener(
      PreGenerateResponseEvent::EVENT_NAME,
      static function ($event) use ($mgr) {
        $action = $mgr->createInstance('ai_eca_interceptor_count_tokens', [
          'text' => 'Hello world',
          'model' => '',
          'token_name' => 'event_token_count',
        ]);
        $action->setEvent($event);
        $action->execute();
      },
      100,
    );

    $provider = $this->providerManager->createInstance('eca_spoof');
    $provider->chat($this->chatInput('hi'), 'eca-gpt', []);

    $value = $this->tokenService->replace('[event_token_count]');
    $this->assertMatchesRegularExpression('/^\d+$/', (string) $value, 'Token count token must be a plain non-negative integer string.');
    $count = (int) $value;
    $this->assertGreaterThan(0, $count, 'Non-empty text must produce a positive token count.');

    // Cross-check against the tokenizer service directly for the event's
    // model id ('eca-gpt'), instead of hardcoding the count. Tokenizer::
    // setModel() falls back to the cl100k_base encoding for models it does
    // not recognize, so this is safe to call with a spoof model id.
    /** @var \Drupal\ai\Utility\TokenizerInterface $tokenizer */
    $tokenizer = \Drupal::service('ai.tokenizer');
    $tokenizer->setModel('eca-gpt');
    $this->assertSame($tokenizer->countTokens('Hello world'), $count);
  }

}
