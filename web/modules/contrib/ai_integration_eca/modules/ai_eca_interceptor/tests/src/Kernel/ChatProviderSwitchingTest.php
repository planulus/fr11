<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_eca_interceptor\Kernel;

use Drupal\ai\OperationType\Chat\ChatOutput;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Kernel tests for the AI ECA Interceptor.
 *
 * @group ai_eca_interceptor
 */
#[Group('ai_eca_interceptor')]
#[RunTestsInSeparateProcesses]
class ChatProviderSwitchingTest extends InterceptorKernelTestBase {

  /**
   * ECA reroutes a chat request to a different provider.
   */
  public function testChatProviderSwitching(): void {
    // Reroute echoai → eca_spoof.
    $this->subscribePreRequestAction('ai_eca_interceptor_reroute', [
      'provider_id' => 'eca_spoof',
      'model_id' => 'eca-gpt',
    ]);

    $provider = $this->providerManager->createInstance('echoai');
    $output = $provider->chat($this->chatInput('hello from test'), 'gpt-test', []);

    $this->assertInstanceOf(ChatOutput::class, $output);
    $raw = $output->getRawOutput();
    $this->assertIsArray($raw);
    $this->assertSame('eca_spoof', $raw['provider_id']);
    $this->assertSame('eca-gpt', $raw['model_id']);
    $this->assertSame('ECA is the coolest product ever', $output->getNormalized()->getText());
    $this->assertStringNotContainsString('Hello world!', $output->getNormalized()->getText());
  }

}
