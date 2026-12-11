<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_eca_interceptor\Kernel;

use Drupal\ai\Event\AiExceptionEvent;
use Drupal\ai\Event\AiProviderRequestBaseEvent;
use Drupal\ai\Event\PostGenerateResponseEvent;
use Drupal\ai\Event\PreGenerateResponseEvent;
use Drupal\ai\Exception\AiRateLimitException;
use Drupal\ai\OperationType\Chat\ChatMessage;
use Drupal\ai\OperationType\Chat\ChatOutput;
use Drupal\ai\OperationType\Chat\Tools\ToolsFunctionInput;
use Drupal\ai\OperationType\Chat\Tools\ToolsInput;
use Drupal\ai_eca_interceptor\Plugin\Action\FailoverToProviderAction;
use Drupal\ai_eca_interceptor_test\Plugin\AiProvider\EcaSpoofProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Kernel tests for the native AiExceptionEvent + failover.
 *
 * @group ai_eca_interceptor
 */
#[Group('ai_eca_interceptor')]
#[RunTestsInSeparateProcesses]
class ChatFailedResponseTest extends InterceptorKernelTestBase {

  /**
   * AI core dispatches AiExceptionEvent when the provider throws.
   */
  public function testFailureEventIsDispatched(): void {
    $captured = NULL;
    \Drupal::service('event_dispatcher')->addListener(
      AiExceptionEvent::class,
      static function (AiExceptionEvent $event) use (&$captured): void {
        $captured = $event;
      },
    );

    $provider = $this->providerManager->createInstance('eca_spoof');
    try {
      $provider->chat($this->chatInput('THROW:rate_limit'), 'eca-gpt', []);
      $this->fail('Expected AiRateLimitException.');
    }
    catch (AiRateLimitException) {
      // Expected — must still propagate when nothing recovers.
    }

    $this->assertInstanceOf(AiExceptionEvent::class, $captured);
    // This module's wildcard event matching
    // (InterceptorEvent::appliesForWildcard()) and EventTokenBuilder both
    // rely on AiExceptionEvent extending
    // AiProviderRequestBaseEvent to populate provider/model/operation-type data
    // for failure events. Assert the inheritance directly so a future AI-module
    // refactor that breaks it is caught here instead of failing silently.
    $this->assertInstanceOf(AiProviderRequestBaseEvent::class, $captured);
    $this->assertSame('eca_spoof', $captured->getProviderId());
    $this->assertSame('eca-gpt', $captured->getModelId());
    $this->assertSame('chat', $captured->getOperationType());
    $this->assertInstanceOf(AiRateLimitException::class, $captured->getException());
    $this->assertNotEmpty($captured->getRequestThreadId());
  }

  /**
   * The catch-all failed condition returns TRUE on a failure event.
   */
  public function testFailedCatchAllCondition(): void {
    $condition = $this->buildCondition('ai_eca_interceptor_response_failed');
    $result = $this->evaluateOnThrow($condition, 'THROW:quota');
    $this->assertTrue($result);

    // Not on a post-response event.
    $condition = $this->buildCondition('ai_eca_interceptor_response_failed');
    $result = $this->evaluateOnSuccess($condition);
    $this->assertFalse($result);
  }

  /**
   * The is_* exception tokens flag only the matching exception type.
   *
   * These tokens replace the former per-exception condition plugins; an ECA
   * model branches on e.g. [event:is_rate_limit] == 1.
   */
  public function testExceptionTokens(): void {
    $cases = [
      'THROW:rate_limit' => 'is_rate_limit',
      'THROW:quota' => 'is_quota',
      'THROW:unsafe' => 'is_unsafe_prompt',
      'THROW:missing_feature' => 'is_missing_feature',
      'THROW:response_error' => 'is_response_error',
      'THROW:request_error' => 'is_request_error',
    ];
    $flags = array_values($cases);

    foreach ($cases as $prompt => $expectedFlag) {
      $tokens = $this->captureExceptionTokens($prompt);
      $this->assertSame(1, $tokens[$expectedFlag], "$prompt should set $expectedFlag.");
      // Every other flag must be 0.
      foreach (array_diff($flags, [$expectedFlag]) as $otherFlag) {
        $this->assertSame(0, $tokens[$otherFlag], "$prompt must not set $otherFlag.");
      }
    }
  }

  /**
   * A generic RuntimeException is not flagged as a bad request.
   */
  public function testGenericExceptionIsNotBadRequest(): void {
    // The AI module only wraps ClientExceptionInterface into
    // AiBadRequestException. Our spoof throws RuntimeException directly, which
    // ProviderProxy re-throws as-is, so is_bad_request must be 0.
    $tokens = $this->captureExceptionTokens('THROW:generic');
    $this->assertSame(0, $tokens['is_bad_request']);
  }

  /**
   * Chat request tokens expose tools, schema and streaming.
   *
   * These tokens replace the former chat_has_tools / chat_has_schema /
   * chat_streamed condition plugins.
   */
  public function testChatInputTokens(): void {
    /** @var \Drupal\ai_eca_interceptor\Service\EventTokenBuilder $builder */
    $builder = \Drupal::service('ai_eca_interceptor.token_builder');

    // Plain chat input: everything off.
    $plain = $builder->chatInputTokens($this->chatInput('hi'));
    $this->assertSame(0, $plain['chat_has_tools']);
    $this->assertSame(0, $plain['chat_has_schema']);
    $this->assertSame(0, $plain['chat_streamed']);
    $this->assertSame(0, $plain['chat_tool_count']);

    // Rich chat input: tools + schema + streaming.
    $input = $this->chatInput('hi');
    $input->setStreamedOutput(TRUE);
    $input->setChatStructuredJsonSchema(['schema' => ['type' => 'object']]);
    $input->setChatTools(new ToolsInput([new ToolsFunctionInput('get_weather')]));

    $rich = $builder->chatInputTokens($input);
    $this->assertSame(1, $rich['chat_has_tools']);
    $this->assertSame(1, $rich['chat_tool_count']);
    $this->assertSame(['get_weather'], $rich['chat_tool_names']);
    $this->assertSame(1, $rich['chat_has_schema']);
    $this->assertSame(1, $rich['chat_streamed']);
  }

  /**
   * FailoverChatOutputAction returns a canned output instead of throwing.
   */
  public function testFailoverChatOutput(): void {
    $this->subscribeFailedAction('ai_eca_interceptor_failover_chat_output', [
      'text' => 'Sorry, the assistant is temporarily unavailable.',
      'role' => 'assistant',
    ]);

    $provider = $this->providerManager->createInstance('eca_spoof');
    $output = $provider->chat($this->chatInput('THROW:rate_limit'), 'eca-gpt', []);

    $this->assertInstanceOf(ChatOutput::class, $output);
    $normalized = $output->getNormalized();
    $this->assertInstanceOf(ChatMessage::class, $normalized);
    $this->assertSame('Sorry, the assistant is temporarily unavailable.', $normalized->getText());
  }

  /**
   * RewriteExceptionMessageAction rewrites the message, preserving the class.
   */
  public function testRewriteExceptionMessage(): void {
    $this->subscribeFailedAction('ai_eca_interceptor_rewrite_exception_message', [
      'message' => 'Rate limited, please retry shortly.',
    ]);

    $provider = $this->providerManager->createInstance('eca_spoof');
    try {
      $provider->chat($this->chatInput('THROW:rate_limit'), 'eca-gpt', []);
      $this->fail('Expected AiRateLimitException.');
    }
    catch (AiRateLimitException $e) {
      // Class preserved, message swapped.
      $this->assertSame('Rate limited, please retry shortly.', $e->getMessage());
    }
  }

  /**
   * FailoverToProviderAction retries the same input against a backup model.
   */
  public function testFailoverToProvider(): void {
    $this->subscribeFailedAction('ai_eca_interceptor_failover_to_provider', [
      'provider_id' => 'eca_spoof',
      'model_id' => 'eca-safe',
    ]);

    $provider = $this->providerManager->createInstance('eca_spoof');
    $output = $provider->chat($this->chatInput('THROW:rate_limit'), 'eca-gpt', []);

    // The 'eca-safe' model ignores THROW: prompts and returns the fixed output.
    $this->assertInstanceOf(ChatOutput::class, $output);
    $this->assertSame(EcaSpoofProvider::FIXED_OUTPUT, $output->getNormalized()->getText());
  }

  /**
   * A successful backup answer survives a canned output ordered after it.
   *
   * Both output-producing recovery actions yield to an output another action
   * already supplied, so "fail over to provider/model" followed by "return chat
   * output" expresses "try the backup, fall back to the canned answer". Before
   * the canned action gained that guard there was no ordering that worked:
   * canned-after-failover discarded the backup answer that had just been paid
   * for, and canned-before-failover made the failover skip itself.
   */
  public function testFailoverThenCannedKeepsBackupAnswer(): void {
    // Higher priority runs earlier, so the failover attempt comes first.
    $this->subscribeFailedAction('ai_eca_interceptor_failover_to_provider', [
      'provider_id' => 'eca_spoof',
      'model_id' => 'eca-safe',
    ], 100);
    $this->subscribeFailedAction('ai_eca_interceptor_failover_chat_output', [
      'text' => 'Sorry, the assistant is temporarily unavailable.',
      'role' => 'assistant',
    ], 50);

    $provider = $this->providerManager->createInstance('eca_spoof');
    $output = $provider->chat($this->chatInput('THROW:rate_limit'), 'eca-gpt', []);

    $this->assertInstanceOf(ChatOutput::class, $output);
    $this->assertSame(EcaSpoofProvider::FIXED_OUTPUT, $output->getNormalized()->getText());
  }

  /**
   * The canned output fills in when the failover produced nothing.
   *
   * The backup provider id does not resolve, so the failover records
   * META_FAILED without forcing an output; the canned action, ordered after it,
   * then supplies the last-resort answer instead of the exception propagating.
   */
  public function testCannedFillsInWhenFailoverProducesNothing(): void {
    $this->subscribeFailedAction('ai_eca_interceptor_failover_to_provider', [
      'provider_id' => 'eca_no_such_provider',
      'model_id' => 'eca-safe',
    ], 100);
    $this->subscribeFailedAction('ai_eca_interceptor_failover_chat_output', [
      'text' => 'Sorry, the assistant is temporarily unavailable.',
      'role' => 'assistant',
    ], 50);

    $captured = NULL;
    \Drupal::service('event_dispatcher')->addListener(
      AiExceptionEvent::class,
      static function (AiExceptionEvent $event) use (&$captured): void {
        $captured = $event;
      },
      -200,
    );

    $provider = $this->providerManager->createInstance('eca_spoof');
    $output = $provider->chat($this->chatInput('THROW:rate_limit'), 'eca-gpt', []);

    $this->assertInstanceOf(ChatOutput::class, $output);
    $this->assertSame('Sorry, the assistant is temporarily unavailable.', $output->getNormalized()->getText());
    // The failover really did run and really did fail, so the canned answer is
    // filling a gap rather than winning a race the failover never entered.
    $this->assertInstanceOf(AiExceptionEvent::class, $captured);
    $this->assertNotNull($captured->getMetadata(FailoverToProviderAction::META_FAILED));
    $this->assertNull($captured->getMetadata(FailoverToProviderAction::META_EXECUTED));
  }

  /**
   * The failover recursion guard stops a failing backup from looping forever.
   */
  public function testFailoverToProviderRecursionGuard(): void {
    // The backup model also throws on this input (it is not 'eca-safe'), so the
    // backup call dispatches its own AiExceptionEvent. The guard must stop that
    // event from triggering another failover attempt.
    $this->subscribeFailedAction('ai_eca_interceptor_failover_to_provider', [
      'provider_id' => 'eca_spoof',
      'model_id' => 'eca-gpt',
    ]);

    // Count every exception event dispatched. With the guard there are exactly
    // two: the original call and the single backup attempt. Without it the
    // backup's failure would recurse until the process crashed.
    $dispatched = 0;
    \Drupal::service('event_dispatcher')->addListener(
      AiExceptionEvent::class,
      static function () use (&$dispatched): void {
        $dispatched++;
      },
      -200,
    );

    $provider = $this->providerManager->createInstance('eca_spoof');
    try {
      $provider->chat($this->chatInput('THROW:rate_limit'), 'eca-gpt-pro', []);
      $this->fail('Expected AiRateLimitException to propagate.');
    }
    catch (AiRateLimitException) {
      // The backup also failed, so no forced output was set and the original
      // exception propagates.
    }

    $this->assertSame(2, $dispatched, 'Original failure plus exactly one backup attempt.');
  }

  /**
   * A nested failure on a different target fails over during the backup call.
   *
   * Mirrors the real interaction that motivated the target-aware guard: an
   * LLM-based guardrail evaluated on the *backup* request classifies the prompt
   * with its own chat call against a different (failing) provider. The earlier
   * global recursion guard suppressed any nested failure while a failover ran,
   * so the guardrail's call aborted the whole backup and the original exception
   * surfaced. The target-aware guard lets the unrelated nested call recover on
   * its own target while still preventing the backup from failing over to
   * itself.
   */
  public function testNestedDifferentTargetFailsOverDuringBackup(): void {
    // Any failure fails over to the always-safe backup model.
    $this->subscribeFailedAction('ai_eca_interceptor_failover_to_provider', [
      'provider_id' => 'eca_spoof',
      'model_id' => 'eca-safe',
    ]);

    // Simulate a guardrail running on every request: it classifies the prompt
    // with a nested chat to a *different*, currently-failing model. The
    // re-entry flag mirrors core's guardrail depth counter, which stops the
    // guardrail from re-running during its own (nested) classification call.
    $insideGuardrail = FALSE;
    $nestedAttempts = 0;
    \Drupal::service('event_dispatcher')->addListener(
      PreGenerateResponseEvent::EVENT_NAME,
      function () use (&$insideGuardrail, &$nestedAttempts): void {
        if ($insideGuardrail) {
          return;
        }
        $insideGuardrail = TRUE;
        $nestedAttempts++;
        try {
          $this->providerManager->createInstance('eca_spoof')
            ->chat($this->chatInput('THROW:generic'), 'eca-gpt', []);
        }
        finally {
          $insideGuardrail = FALSE;
        }
      },
      50,
    );

    $provider = $this->providerManager->createInstance('eca_spoof');
    $output = $provider->chat($this->chatInput('THROW:rate_limit'), 'eca-gpt-pro', []);

    // The backup completed: the guardrail's nested failure was failed over on
    // its own target instead of aborting the backup request.
    $this->assertInstanceOf(ChatOutput::class, $output);
    $this->assertSame(EcaSpoofProvider::FIXED_OUTPUT, $output->getNormalized()->getText());
    // The guardrail's nested classification actually ran (and recovered).
    $this->assertGreaterThan(0, $nestedAttempts);
  }

  /**
   * The guardrail's nested call recovers even when it reuses the failed target.
   *
   * This is the realistic case: a global LLM guardrail classifies the prompt
   * with the default chat provider, which is the very provider/model whose
   * failure triggered the failover. The nested call must still fail over rather
   * than be mistaken for the backup looping on itself.
   */
  public function testNestedCallReusingPrimaryTargetFailsOver(): void {
    $this->subscribeFailedAction('ai_eca_interceptor_failover_to_provider', [
      'provider_id' => 'eca_spoof',
      'model_id' => 'eca-safe',
    ]);

    $insideGuardrail = FALSE;
    \Drupal::service('event_dispatcher')->addListener(
      PreGenerateResponseEvent::EVENT_NAME,
      function () use (&$insideGuardrail): void {
        if ($insideGuardrail) {
          return;
        }
        $insideGuardrail = TRUE;
        try {
          // Same provider + model as the primary call that just failed.
          $this->providerManager->createInstance('eca_spoof')
            ->chat($this->chatInput('THROW:generic'), 'eca-gpt', []);
        }
        finally {
          $insideGuardrail = FALSE;
        }
      },
      50,
    );

    $provider = $this->providerManager->createInstance('eca_spoof');
    $output = $provider->chat($this->chatInput('THROW:rate_limit'), 'eca-gpt', []);

    $this->assertInstanceOf(ChatOutput::class, $output);
    $this->assertSame(EcaSpoofProvider::FIXED_OUTPUT, $output->getNormalized()->getText());
  }

  /**
   * Helper: throw in the provider and return the built event tokens.
   */
  protected function captureExceptionTokens(string $prompt): array {
    $captured = NULL;
    \Drupal::service('event_dispatcher')->addListener(
      AiExceptionEvent::class,
      static function (AiExceptionEvent $event) use (&$captured): void {
        $captured = $event;
      },
    );
    $provider = $this->providerManager->createInstance('eca_spoof');
    try {
      $provider->chat($this->chatInput($prompt), 'eca-gpt', []);
    }
    catch (\Throwable) {
      // Expected.
    }
    $this->assertInstanceOf(AiExceptionEvent::class, $captured);
    return \Drupal::service('ai_eca_interceptor.token_builder')->build($captured);
  }

  /**
   * Helper: build a condition plugin by id.
   */
  protected function buildCondition(string $id): object {
    $manager = \Drupal::service('plugin.manager.eca.condition');
    return $manager->createInstance($id, []);
  }

  /**
   * Helper: throw in the provider, return whether the condition matched.
   */
  protected function evaluateOnThrow(object $condition, string $prompt): bool {
    $captured = NULL;
    \Drupal::service('event_dispatcher')->addListener(
      AiExceptionEvent::class,
      static function (AiExceptionEvent $event) use (&$captured): void {
        $captured = $event;
      },
    );
    $provider = $this->providerManager->createInstance('eca_spoof');
    try {
      $provider->chat($this->chatInput($prompt), 'eca-gpt', []);
    }
    catch (\Throwable) {
      // Expected.
    }
    $this->assertInstanceOf(AiExceptionEvent::class, $captured);
    $condition->setEvent($captured);
    return (bool) $condition->evaluate();
  }

  /**
   * Helper: evaluate the condition against a successful post-response event.
   */
  protected function evaluateOnSuccess(object $condition): bool {
    $captured = NULL;
    \Drupal::service('event_dispatcher')->addListener(
      PostGenerateResponseEvent::EVENT_NAME,
      static function ($event) use (&$captured): void {
        $captured = $event;
      },
    );
    $provider = $this->providerManager->createInstance('eca_spoof');
    $provider->chat($this->chatInput('ok'), 'eca-gpt', []);
    $this->assertNotNull($captured);
    $condition->setEvent($captured);
    return (bool) $condition->evaluate();
  }

}
