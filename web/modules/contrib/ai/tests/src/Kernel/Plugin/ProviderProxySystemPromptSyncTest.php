<?php

declare(strict_types=1);

namespace Drupal\Tests\ai\Kernel\Plugin;

use Drupal\KernelTests\KernelTestBase;
use Drupal\ai\Event\PreGenerateResponseEvent;
use Drupal\ai\OperationType\Chat\ChatInput;
use Drupal\ai\OperationType\Chat\ChatMessage;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Test;

/**
 * Tests that system prompt changes made in the pre event reach the provider.
 *
 * Providers still consume the deprecated provider-level chat system role,
 * which ProviderProxy::wrapperCall() seeds from the input before dispatching
 * PreGenerateResponseEvent. A subscriber that modifies the input's system
 * prompt (e.g. ai_context appending directed context) therefore needs the
 * proxy to re-sync the chat system role after the event, or the change never
 * reaches the LLM call.
 *
 * @coversDefaultClass \Drupal\ai\Plugin\ProviderProxy
 *
 * @group ai
 */
#[Group('ai')]
#[CoversMethod(\Drupal\ai\Plugin\ProviderProxy::class, 'wrapperCall')]
#[RunTestsInSeparateProcesses]
class ProviderProxySystemPromptSyncTest extends KernelTestBase {

  /**
   * Modules to enable.
   *
   * @var array
   */
  protected static $modules = [
    'ai',
    'ai_test',
    'key',
    'file',
    'user',
    'field',
    'system',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('file');
    $this->installSchema('file', ['file_usage']);
    $this->installConfig(['ai', 'ai_test']);
    $this->installEntitySchema('ai_mock_provider_result');
  }

  /**
   * A subscriber-modified system prompt is synced back to the provider.
   *
   * @covers ::wrapperCall
   */
  #[Test]
  public function testSubscriberModifiedSystemPromptReachesProvider(): void {
    $this->container->get('event_dispatcher')->addListener(
      PreGenerateResponseEvent::EVENT_NAME,
      function (PreGenerateResponseEvent $event): void {
        $input = $event->getInput();
        if ($input instanceof ChatInput) {
          $input->setSystemPrompt($input->getSystemPrompt() . ' INJECTED-BY-SUBSCRIBER');
        }
      },
    );

    $provider = $this->container->get('ai.provider')->createInstance('echoai');
    $input = new ChatInput([
      new ChatMessage('user', 'Hello there.'),
    ]);
    $input->setSystemPrompt('Original prompt.');
    $provider->chat($input, 'test');

    // The input carries the modification.
    $this->assertSame('Original prompt. INJECTED-BY-SUBSCRIBER', $input->getSystemPrompt());
    // The provider-level chat system role, which providers actually read
    // when building the request, must carry it too.
    $this->assertSame('Original prompt. INJECTED-BY-SUBSCRIBER', $provider->getChatSystemRole());
  }

  /**
   * The same sync applies on the streamed chat path.
   *
   * @covers ::wrapperCall
   */
  #[Test]
  public function testSubscriberModifiedSystemPromptReachesProviderStreamed(): void {
    $this->container->get('event_dispatcher')->addListener(
      PreGenerateResponseEvent::EVENT_NAME,
      function (PreGenerateResponseEvent $event): void {
        $input = $event->getInput();
        if ($input instanceof ChatInput) {
          $input->setSystemPrompt($input->getSystemPrompt() . ' INJECTED-BY-SUBSCRIBER');
        }
      },
    );

    $provider = $this->container->get('ai.provider')->createInstance('echoai');
    $input = new ChatInput([
      new ChatMessage('user', 'Hello there.'),
    ]);
    $input->setSystemPrompt('Original prompt.');
    $input->setStreamedOutput(TRUE);
    $provider->chat($input, 'test');

    $this->assertSame('Original prompt. INJECTED-BY-SUBSCRIBER', $provider->getChatSystemRole());
  }

  /**
   * Without a subscriber the original system prompt is left untouched.
   *
   * @covers ::wrapperCall
   */
  #[Test]
  public function testSystemPromptUnchangedWithoutSubscriber(): void {
    $provider = $this->container->get('ai.provider')->createInstance('echoai');
    $input = new ChatInput([
      new ChatMessage('user', 'Hello there.'),
    ]);
    $input->setSystemPrompt('Original prompt.');
    $provider->chat($input, 'test');

    $this->assertSame('Original prompt.', $input->getSystemPrompt());
    $this->assertSame('Original prompt.', $provider->getChatSystemRole());
  }

  /**
   * A reused provider keeps each call's own system prompt.
   *
   * The provider instance holds the deprecated chat system role in memory
   * between calls. When an agent and its subagent share one instance, the
   * prompt from the first call must not replace the prompt of the next.
   *
   * @covers ::wrapperCall
   */
  public function testReusedProviderKeepsEachCallsSystemPrompt(): void {
    $provider = $this->container->get('ai.provider')->createInstance('echoai');

    $first = new ChatInput([
      new ChatMessage('user', 'Hello there.'),
    ]);
    $first->setSystemPrompt('Subagent prompt.');
    $provider->chat($first, 'test');

    $second = new ChatInput([
      new ChatMessage('user', 'Hello again.'),
    ]);
    $second->setSystemPrompt('Parent prompt.');
    $provider->chat($second, 'test');

    $this->assertSame('Parent prompt.', $second->getSystemPrompt());
    $this->assertSame('Parent prompt.', $provider->getChatSystemRole());
  }

  /**
   * The deprecated provider-level system role still fills an empty input.
   *
   * @covers ::wrapperCall
   */
  public function testDeprecatedSystemRoleFillsInputWithoutPrompt(): void {
    $provider = $this->container->get('ai.provider')->createInstance('echoai');
    $provider->setChatSystemRole('Legacy prompt.');

    $input = new ChatInput([
      new ChatMessage('user', 'Hello there.'),
    ]);
    $provider->chat($input, 'test');

    $this->assertSame('Legacy prompt.', $input->getSystemPrompt());
  }

}
