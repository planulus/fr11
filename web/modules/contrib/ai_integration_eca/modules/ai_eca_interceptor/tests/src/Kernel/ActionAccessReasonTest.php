<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_eca_interceptor\Kernel;

use Drupal\ai\Event\AiExceptionEvent;
use Drupal\ai\Event\PostGenerateResponseEvent;
use Drupal\ai\Exception\AiRateLimitException;
use Drupal\ai\OperationType\Embeddings\EmbeddingsInput;
use Drupal\ai\OperationType\Embeddings\EmbeddingsOutput;
use Drupal\Core\Access\AccessResultReasonInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * Every action denies access with a specific, diagnostic reason.
 *
 * ECA's \Drupal\eca\Entity\Objects\EcaAction::execute() logs the denial as
 * "Access denied to %actionlabel (%actionid) ...: %reason", filling %reason
 * from AccessResultReasonInterface::getReason() and only substituting the
 * literal string 'unknown' when the access result does NOT implement that
 * interface. An AccessResult::allowedIf() denial DOES implement it and returns
 * an empty string, so the 'unknown' fallback never fires and the log line ends
 * in a bare colon followed by nothing. For a governance interceptor — whose
 * whole value is being able to say why it did or did not act — that is close
 * to not logging at all.
 *
 * Every action therefore denies through AccessResult::forbidden() with an
 * explicit reason, and where an action has several distinct denial
 * preconditions (wrong event type, wrong operation type, wrong input class,
 * empty key after token replacement, …) each precondition gets its own
 * message, so the log identifies which one failed rather than merely that
 * something did.
 *
 * RerouteAction and FailoverToProviderAction are covered by
 * RerouteFailoverAccessTest, AttachGuardrailSetAction by
 * AttachGuardrailSetAccessTest and ChatReplaceMessageTextAction by
 * ChatReplaceMessageAccessTest; this class covers the rest, plus the blanket
 * guarantee that no action anywhere in the submodule denies without a reason.
 *
 * @see \Drupal\eca\Entity\Objects\EcaAction::execute()
 *
 * @group ai_eca_interceptor
 */
#[Group('ai_eca_interceptor')]
#[RunTestsInSeparateProcesses]
class ActionAccessReasonTest extends InterceptorKernelTestBase {

  /**
   * All action plugin ids provided by this submodule.
   *
   * Enumerated rather than discovered: ECA's decorating action plugin manager
   * filters ECA actions out of getDefinitions(), because
   * \Drupal\eca\Plugin\Action\ActionBase::externallyAvailable() returns FALSE
   * and \Drupal\eca\PluginManager\Action::filterEcaDefinitions() honors that.
   * ::testEveryActionIsListed() keeps this list honest.
   */
  private const ACTION_PLUGIN_IDS = [
    'ai_eca_interceptor_attach_guardrail_set',
    'ai_eca_interceptor_block_request',
    'ai_eca_interceptor_block_response',
    'ai_eca_interceptor_chat_append_message',
    'ai_eca_interceptor_chat_replace_message_text',
    'ai_eca_interceptor_chat_set_streamed',
    'ai_eca_interceptor_chat_set_system_prompt',
    'ai_eca_interceptor_count_tokens',
    'ai_eca_interceptor_failover_chat_output',
    'ai_eca_interceptor_failover_to_provider',
    'ai_eca_interceptor_force_chat_output',
    'ai_eca_interceptor_replace_chat_output',
    'ai_eca_interceptor_reroute',
    'ai_eca_interceptor_rewrite_exception_message',
    'ai_eca_interceptor_set_config',
    'ai_eca_interceptor_set_metadata',
    'ai_eca_interceptor_set_response_text',
    'ai_eca_interceptor_set_tag',
    'ai_eca_interceptor_unset_config',
  ];

  /**
   * Every action plugin in this submodule that denies, denies with a reason.
   *
   * This is the blanket guarantee: whatever else changes, no action may go
   * back to a reasonless denial. Each plugin is handed a bare Symfony event —
   * which is none of the AI events any of them accept — and an empty
   * configuration, so all of them deny, and every denial must be diagnosable.
   */
  public function testNoActionDeniesWithoutReason(): void {
    foreach (self::ACTION_PLUGIN_IDS as $plugin_id) {
      $action = $this->actionManager->createInstance($plugin_id, []);
      $action->setEvent(new Event());
      $result = $action->access(NULL, NULL, TRUE);
      $this->assertFalse(
        $result->isAllowed(),
        sprintf('%s must deny access for a non-AI event with no configuration.', $plugin_id),
      );
      $this->assertInstanceOf(AccessResultReasonInterface::class, $result);
      $this->assertNotSame(
        '',
        (string) $result->getReason(),
        sprintf('%s denied access without a reason, so ECA would log a bare colon.', $plugin_id),
      );
    }
  }

  /**
   * The enumerated plugin id list covers every action class on disk.
   *
   * Without this, adding a twentieth action and forgetting to list it above
   * would leave it silently unguarded — the loop would still pass, just over
   * one action fewer.
   */
  public function testEveryActionIsListed(): void {
    $classes = glob(__DIR__ . '/../../../src/Plugin/Action/*Action.php');
    $this->assertNotEmpty($classes, 'Guard the premise: the action directory must be readable.');
    $this->assertCount(
      count($classes),
      self::ACTION_PLUGIN_IDS,
      'Every action class must be listed in ACTION_PLUGIN_IDS. Found: ' . implode(', ', array_map('basename', $classes)),
    );
    foreach (self::ACTION_PLUGIN_IDS as $plugin_id) {
      $this->assertNotNull(
        $this->actionManager->getDefinition($plugin_id, FALSE),
        sprintf('The action plugin %s must exist.', $plugin_id),
      );
    }
  }

  /**
   * BlockRequestAction denies anything but the pre-request event.
   */
  public function testBlockRequestDeniesWrongEvent(): void {
    $action = $this->actionManager->createInstance('ai_eca_interceptor_block_request', []);
    $action->setEvent($this->postEvent());
    $this->assertDeniedBecause($action, 'AI request: before provider call');
  }

  /**
   * BlockResponseAction denies anything but a response event.
   */
  public function testBlockResponseDeniesWrongEvent(): void {
    $action = $this->actionManager->createInstance('ai_eca_interceptor_block_response', []);
    $action->setEvent($this->preEvent());
    $this->assertDeniedBecause($action, 'AI response');
  }

  /**
   * SetResponseTextAction denies anything but a response event.
   */
  public function testSetResponseTextDeniesWrongEvent(): void {
    $action = $this->actionManager->createInstance('ai_eca_interceptor_set_response_text', [
      'text' => 'replacement',
    ]);
    $action->setEvent($this->preEvent());
    $this->assertDeniedBecause($action, 'AI response');
  }

  /**
   * RewriteExceptionMessageAction denies anything but the failure event.
   */
  public function testRewriteExceptionMessageDeniesWrongEvent(): void {
    $action = $this->actionManager->createInstance('ai_eca_interceptor_rewrite_exception_message', [
      'message' => 'Something went wrong.',
    ]);
    $action->setEvent($this->preEvent());
    $this->assertDeniedBecause($action, 'AI response: failed');
  }

  /**
   * The chat-input actions deny a wrong event and a non-chat input distinctly.
   *
   * Both preconditions are real and they fail for different reasons, so the
   * log has to tell them apart: "you attached this to the wrong event" is a
   * modeling mistake, "this request is not a chat request" is a runtime fact
   * about the traffic flowing through the interceptor.
   *
   * @param string $plugin_id
   *   The action plugin id under test.
   *
   * @dataProvider chatInputActionProvider
   */
  #[DataProvider('chatInputActionProvider')]
  public function testChatInputActionsDenyDistinctly(string $plugin_id): void {
    $wrongEvent = $this->actionManager->createInstance($plugin_id, []);
    $wrongEvent->setEvent($this->postEvent());
    $this->assertDeniedBecause($wrongEvent, 'AI request: before provider call');

    $wrongInput = $this->actionManager->createInstance($plugin_id, []);
    $wrongInput->setEvent($this->nonChatPreEvent());
    $this->assertDeniedBecause($wrongInput, 'not a ChatInput');
  }

  /**
   * Data provider for ::testChatInputActionsDenyDistinctly().
   *
   * @return array<string, array{string}>
   *   Action plugin ids keyed by description.
   */
  public static function chatInputActionProvider(): array {
    return [
      'append message' => ['ai_eca_interceptor_chat_append_message'],
      'set streamed' => ['ai_eca_interceptor_chat_set_streamed'],
      'set system prompt' => ['ai_eca_interceptor_chat_set_system_prompt'],
    ];
  }

  /**
   * ForceChatOutputAction names the offending operation type in its reason.
   */
  public function testForceChatOutputDeniesNonChatOperation(): void {
    $wrongEvent = $this->actionManager->createInstance('ai_eca_interceptor_force_chat_output', [
      'text' => 'canned',
    ]);
    $wrongEvent->setEvent($this->postEvent());
    $this->assertDeniedBecause($wrongEvent, 'AI request: before provider call');

    $wrongOperation = $this->actionManager->createInstance('ai_eca_interceptor_force_chat_output', [
      'text' => 'canned',
    ]);
    $wrongOperation->setEvent($this->nonChatPreEvent());
    $this->assertDeniedBecause($wrongOperation, 'operation type "embeddings"');
  }

  /**
   * ReplaceChatOutputAction names the offending operation type in its reason.
   */
  public function testReplaceChatOutputDeniesNonChatOperation(): void {
    $wrongEvent = $this->actionManager->createInstance('ai_eca_interceptor_replace_chat_output', [
      'text' => 'canned',
    ]);
    $wrongEvent->setEvent($this->preEvent());
    $this->assertDeniedBecause($wrongEvent, 'AI response');

    $wrongOperation = $this->actionManager->createInstance('ai_eca_interceptor_replace_chat_output', [
      'text' => 'canned',
    ]);
    $wrongOperation->setEvent($this->nonChatPostEvent());
    $this->assertDeniedBecause($wrongOperation, 'operation type "embeddings"');
  }

  /**
   * FailoverChatOutputAction names the offending operation type in its reason.
   */
  public function testFailoverChatOutputDeniesNonChatOperation(): void {
    $wrongEvent = $this->actionManager->createInstance('ai_eca_interceptor_failover_chat_output', [
      'text' => 'canned',
    ]);
    $wrongEvent->setEvent($this->preEvent());
    $this->assertDeniedBecause($wrongEvent, 'AI response: failed');

    $wrongOperation = $this->actionManager->createInstance('ai_eca_interceptor_failover_chat_output', [
      'text' => 'canned',
    ]);
    $wrongOperation->setEvent($this->nonChatFailedEvent());
    $this->assertDeniedBecause($wrongOperation, 'operation type "embeddings"');
  }

  /**
   * CountTokensAction denies when no result token name is configured.
   */
  public function testCountTokensDeniesWithoutResultToken(): void {
    $action = $this->actionManager->createInstance('ai_eca_interceptor_count_tokens', [
      'text' => 'some text',
      'token_name' => '   ',
    ]);
    $this->assertDeniedBecause($action, 'No result token name is configured');
  }

  /**
   * CountTokensAction is allowed as soon as a result token name is present.
   *
   * It is the one action here that is not bound to an AI event, so a bare
   * configuration is enough — which is also why its gate reads the RAW
   * configuration: the value names the token it writes to, it is not a value
   * carrying tokens to resolve.
   */
  public function testCountTokensAllowedWithResultToken(): void {
    $action = $this->actionManager->createInstance('ai_eca_interceptor_count_tokens', [
      'text' => 'some text',
      'token_name' => 'token_count',
    ]);
    $this->assertTrue($action->access(NULL));
  }

  /**
   * The key/tag actions deny a wrong event with their own reason.
   *
   * @param string $plugin_id
   *   The action plugin id under test.
   * @param string $key
   *   The configuration key holding the token-replaced value it gates on.
   * @param string $scope
   *   Either 'pre' when the action requires the pre-request event, or 'any'
   *   when it accepts any AI event.
   * @param string $eventNeedle
   *   Expected fragment of the wrong-event denial reason.
   * @param string $emptyNeedle
   *   Expected fragment of the empty-value denial reason.
   *
   * @dataProvider gatedValueActionProvider
   */
  #[DataProvider('gatedValueActionProvider')]
  public function testGatedValueActionsDenyWrongEvent(string $plugin_id, string $key, string $scope, string $eventNeedle, string $emptyNeedle): void {
    // For a pre-request-only action a response event is already wrong; for an
    // any-AI-event action only a non-AI event is.
    $action = $this->actionManager->createInstance($plugin_id, [$key => 'temperature']);
    $action->setEvent($scope === 'pre' ? $this->postEvent() : new Event());
    $this->assertDeniedBecause($action, $eventNeedle);
  }

  /**
   * The key/tag actions deny an empty gated value with their own reason.
   *
   * @param string $plugin_id
   *   The action plugin id under test.
   * @param string $key
   *   The configuration key holding the token-replaced value it gates on.
   * @param string $scope
   *   Unused here; the provider is shared.
   * @param string $eventNeedle
   *   Unused here; the provider is shared.
   * @param string $emptyNeedle
   *   Expected fragment of the empty-value denial reason.
   *
   * @dataProvider gatedValueActionProvider
   */
  #[DataProvider('gatedValueActionProvider')]
  public function testGatedValueActionsDenyEmptyValue(string $plugin_id, string $key, string $scope, string $eventNeedle, string $emptyNeedle): void {
    $action = $this->actionManager->createInstance($plugin_id, [$key => '   ']);
    $action->setEvent($this->preEvent());
    $this->assertDeniedBecause($action, $emptyNeedle);
  }

  /**
   * The key/tag actions gate on the RESOLVED value, using replaceClear().
   *
   * This is the bug class the hardening eliminates: the plain replace() leaves
   * an unresolvable token as a LITERAL string, so the emptiness check can
   * never fail and the gate silently passes — the action then writes a
   * provider configuration key, an event metadata key or a request tag
   * literally named "[event:missing]". replaceClear() removes the token, which
   * is what makes the check mean anything, and access() and execute() must use
   * the same method or the gate protects nothing.
   *
   * @param string $plugin_id
   *   The action plugin id under test.
   * @param string $key
   *   The configuration key holding the token-replaced value it gates on.
   * @param string $scope
   *   Unused here; the provider is shared.
   * @param string $eventNeedle
   *   Unused here; the provider is shared.
   * @param string $emptyNeedle
   *   Expected fragment of the empty-value denial reason.
   *
   * @dataProvider gatedValueActionProvider
   */
  #[DataProvider('gatedValueActionProvider')]
  public function testGatedValueActionsUseReplaceClear(string $plugin_id, string $key, string $scope, string $eventNeedle, string $emptyNeedle): void {
    $event = $this->preEvent();
    $this->provideEventTokens('ai_eca_interceptor:ai_request', $event);

    // Guard the premise, and pin the replace() vs replaceClear() difference
    // the actions depend on: the plain replace() leaves the token literal.
    $this->assertSame('[event:missing]', trim((string) $this->tokenService->replace('[event:missing]')));
    $this->assertSame('', trim((string) $this->tokenService->replaceClear('[event:missing]')));

    $action = $this->actionManager->createInstance($plugin_id, [$key => '[event:missing]']);
    $action->setEvent($event);
    $this->assertDeniedBecause($action, $emptyNeedle);
  }

  /**
   * Data provider for the gated-value action tests.
   *
   * @return array<string, array{string, string, string, string, string}>
   *   Test cases keyed by description.
   */
  public static function gatedValueActionProvider(): array {
    return [
      'set config value' => [
        'ai_eca_interceptor_set_config',
        'key',
        'pre',
        'AI request: before provider call',
        'configuration key is empty',
      ],
      'unset config value' => [
        'ai_eca_interceptor_unset_config',
        'key',
        'pre',
        'AI request: before provider call',
        'configuration key is empty',
      ],
      'set metadata value' => [
        'ai_eca_interceptor_set_metadata',
        'key',
        'any',
        'AI request, response or failure event',
        'metadata key is empty',
      ],
      'set tag' => [
        'ai_eca_interceptor_set_tag',
        'tag',
        'any',
        'AI request, response or failure event',
        'tag is empty',
      ],
    ];
  }

  /**
   * Execute() tolerates an absent configuration key, exactly like access().
   *
   * Direct callers — tests, and code invoking execute() without access() — are
   * the path the defensive re-check inside execute() exists to protect. Under
   * declare(strict_types=1), reading an absent key yields NULL and handing
   * that to replaceClear() is a TypeError, so the null coalescing has to be on
   * both sides or the re-check defeats its own purpose.
   *
   * The configuration is emptied by reflection rather than through
   * setConfiguration(), because ECA's ConfigurableActionTrait::setConfiguration
   * merges defaultConfiguration() back in and so can never produce an absent
   * key. Reflection reproduces the state a direct caller can still reach.
   *
   * @param string $plugin_id
   *   The action plugin id under test.
   * @param string $event
   *   Which event the action needs: 'pre' or 'failed'.
   *
   * @dataProvider nullSafeExecuteProvider
   */
  #[DataProvider('nullSafeExecuteProvider')]
  public function testExecuteToleratesAbsentConfiguration(string $plugin_id, string $event): void {
    $action = $this->actionManager->createInstance($plugin_id, []);
    $property = new \ReflectionProperty($action, 'configuration');
    $property->setValue($action, []);
    $this->assertSame([], $action->getConfiguration(), 'Guard the premise: the keys really are absent.');

    $action->setEvent($event === 'failed' ? $this->failedEvent() : $this->preEvent());
    $action->execute();
    // Returning without a TypeError is the assertion.
    $this->addToAssertionCount(1);
  }

  /**
   * Data provider for ::testExecuteToleratesAbsentConfiguration().
   *
   * @return array<string, array{string, string}>
   *   Action plugin ids and the event they need, keyed by description.
   */
  public static function nullSafeExecuteProvider(): array {
    return [
      'reroute' => ['ai_eca_interceptor_reroute', 'pre'],
      'failover to provider' => ['ai_eca_interceptor_failover_to_provider', 'failed'],
      'set config value' => ['ai_eca_interceptor_set_config', 'pre'],
      'unset config value' => ['ai_eca_interceptor_unset_config', 'pre'],
      'set metadata value' => ['ai_eca_interceptor_set_metadata', 'pre'],
      'set tag' => ['ai_eca_interceptor_set_tag', 'pre'],
      'attach guardrail set' => ['ai_eca_interceptor_attach_guardrail_set', 'pre'],
    ];
  }

  /**
   * Builds a post-response event for a non-chat operation.
   */
  protected function nonChatPostEvent(): PostGenerateResponseEvent {
    return new PostGenerateResponseEvent(
      'test-thread',
      'eca_spoof',
      'embeddings',
      [],
      new EmbeddingsInput('hello'),
      'eca-embed',
      new EmbeddingsOutput([0.1, 0.2], [], []),
    );
  }

  /**
   * Builds a failure event for a non-chat operation.
   */
  protected function nonChatFailedEvent(): AiExceptionEvent {
    return new AiExceptionEvent(
      new AiRateLimitException('spoof rate limit'),
      'test-thread',
      'eca_spoof',
      'embeddings',
      [],
      new EmbeddingsInput('hello'),
      'eca-embed',
    );
  }

}
