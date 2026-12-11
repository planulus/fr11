<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_eca_interceptor\Kernel;

use Drupal\Core\Access\AccessResultReasonInterface;
use Drupal\Core\Action\ActionManager;
use Drupal\KernelTests\KernelTestBase;
use Drupal\ai\AiProviderPluginManager;
use Drupal\ai\Event\AiExceptionEvent;
use Drupal\ai\Event\PostGenerateResponseEvent;
use Drupal\ai\Event\PreGenerateResponseEvent;
use Drupal\ai\Exception\AiRateLimitException;
use Drupal\ai\OperationType\Chat\ChatInput;
use Drupal\ai\OperationType\Chat\ChatMessage;
use Drupal\ai\OperationType\Chat\ChatOutput;
use Drupal\ai\OperationType\Embeddings\EmbeddingsInput;
use Drupal\eca\Token\TokenInterface;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * Base class for AI ECA Interceptor kernel tests.
 */
abstract class InterceptorKernelTestBase extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'ai',
    'ai_integration_eca',
    'ai_eca_interceptor',
    'ai_eca_interceptor_test',
    'ai_test',
    'eca',
    'file',
    'key',
    'modeler_api',
    'system',
    'user',
  ];

  /**
   * The action manager.
   *
   * @var \Drupal\Core\Action\ActionManager
   */
  protected ActionManager $actionManager;

  /**
   * The ECA token service.
   *
   * @var \Drupal\eca\Token\TokenInterface
   */
  protected TokenInterface $tokenService;

  /**
   * The AI provider plugin manager.
   *
   * Its ProviderProxy dispatches the pre/post/exception events the interceptor
   * reacts to, including the native AiExceptionEvent used for failover.
   *
   * @var \Drupal\ai\AiProviderPluginManager
   */
  protected AiProviderPluginManager $providerManager;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('file');
    $this->installConfig(static::$modules);
    $this->installEntitySchema('ai_mock_provider_result');

    $this->actionManager = \Drupal::service('plugin.manager.action');
    $this->tokenService = \Drupal::service('eca.token_services');
    $this->providerManager = \Drupal::service('ai.provider');
  }

  /**
   * Build a simple chat input.
   */
  protected function chatInput(string $prompt): ChatInput {
    return new ChatInput([new ChatMessage('user', $prompt)]);
  }

  /**
   * Builds a pre-request event carrying a chat input for the given prompt.
   */
  protected function preEvent(string $prompt = 'hello'): PreGenerateResponseEvent {
    return new PreGenerateResponseEvent(
      'test-thread',
      'eca_spoof',
      'chat',
      [],
      $this->chatInput($prompt),
      'eca-gpt',
    );
  }

  /**
   * Builds a pre-request event for a non-chat operation.
   *
   * Its input is an EmbeddingsInput rather than a ChatInput, which is what the
   * chat-only actions must refuse — and its operation type is not "chat",
   * which is what the forced-output actions must refuse.
   */
  protected function nonChatPreEvent(): PreGenerateResponseEvent {
    return new PreGenerateResponseEvent(
      'test-thread',
      'eca_spoof',
      'embeddings',
      [],
      new EmbeddingsInput('hello'),
      'eca-embed',
    );
  }

  /**
   * Builds a post-response event.
   */
  protected function postEvent(): PostGenerateResponseEvent {
    return new PostGenerateResponseEvent(
      'test-thread',
      'eca_spoof',
      'chat',
      [],
      $this->chatInput('hello'),
      'eca-gpt',
      new ChatOutput(new ChatMessage('assistant', 'hi'), [], []),
    );
  }

  /**
   * Builds a failure event.
   */
  protected function failedEvent(): AiExceptionEvent {
    return new AiExceptionEvent(
      new AiRateLimitException('spoof rate limit'),
      'test-thread',
      'eca_spoof',
      'chat',
      [],
      $this->chatInput('hello'),
      'eca-gpt',
    );
  }

  /**
   * Asserts the action denies access and the reason contains the given text.
   *
   * The reason is the whole point: ECA's EcaAction::execute() logs
   * AccessResultReasonInterface::getReason() and only substitutes the literal
   * string 'unknown' when the result does not implement that interface. An
   * AccessResult::allowedIf() denial DOES implement it and returns '', so the
   * fallback never fires and the log line ends in a bare colon. Asserting the
   * reason is non-empty is therefore what distinguishes a diagnosable denial
   * from a silent one.
   *
   * @param object $action
   *   The action plugin under test.
   * @param string $needle
   *   A distinctive fragment of the expected reason.
   */
  protected function assertDeniedBecause(object $action, string $needle): void {
    $result = $action->access(NULL, NULL, TRUE);
    $this->assertFalse($result->isAllowed(), 'Access must be denied.');
    $this->assertInstanceOf(AccessResultReasonInterface::class, $result);
    $reason = (string) $result->getReason();
    $this->assertNotSame('', $reason, 'A denial must carry a reason so ECA can log it.');
    $this->assertStringContainsString($needle, $reason);
  }

  /**
   * Registers an ECA event plugin as a token data provider for the event.
   *
   * Mirrors what ECA does during a real model run in
   * EcaExecutionGeneralSubscriber::onBeforeInitialExecution(), so that
   * [event:*] tokens resolve inside access().
   *
   * @param string $plugin_id
   *   The derived ECA event plugin id.
   * @param object $event
   *   The system event to expose.
   */
  protected function provideEventTokens(string $plugin_id, object $event): void {
    $plugin = \Drupal::service('plugin.manager.eca.event')->createInstance($plugin_id, []);
    $plugin->setEvent($event);
    $this->tokenService->addTokenDataProvider($plugin);
  }

  /**
   * Attach an AI pre-request action via direct dispatcher subscription.
   *
   * @param string $action_id
   *   ECA action plugin id.
   * @param array $configuration
   *   Action configuration.
   * @param int $priority
   *   Listener priority (higher runs earlier). Defaults to 100 so the test
   *   listener fires before the reroute subscriber at priority -100.
   */
  protected function subscribePreRequestAction(string $action_id, array $configuration, int $priority = 100): void {
    $dispatcher = \Drupal::service('event_dispatcher');
    $mgr = $this->actionManager;
    $dispatcher->addListener(PreGenerateResponseEvent::EVENT_NAME, static function (Event $event) use ($mgr, $action_id, $configuration) {
      $action = $mgr->createInstance($action_id, $configuration);
      $action->setEvent($event);
      $action->execute();
    }, $priority);
  }

  /**
   * Attach a post-response action via direct dispatcher subscription.
   */
  protected function subscribePostResponseAction(string $action_id, array $configuration, int $priority = 100): void {
    $dispatcher = \Drupal::service('event_dispatcher');
    $mgr = $this->actionManager;
    $dispatcher->addListener(PostGenerateResponseEvent::EVENT_NAME, static function (Event $event) use ($mgr, $action_id, $configuration) {
      $action = $mgr->createInstance($action_id, $configuration);
      $action->setEvent($event);
      $action->execute();
    }, $priority);
  }

  /**
   * Attach a failover action to the native AiExceptionEvent.
   *
   * AI core dispatches AiExceptionEvent without an explicit name, so the
   * Symfony event name is its fully qualified class name.
   */
  protected function subscribeFailedAction(string $action_id, array $configuration, int $priority = 100): void {
    $dispatcher = \Drupal::service('event_dispatcher');
    $mgr = $this->actionManager;
    $dispatcher->addListener(AiExceptionEvent::class, static function (Event $event) use ($mgr, $action_id, $configuration) {
      $action = $mgr->createInstance($action_id, $configuration);
      $action->setEvent($event);
      $action->execute();
    }, $priority);
  }

}
