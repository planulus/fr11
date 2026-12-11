<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_eca_interceptor\Kernel;

use Drupal\ai_eca_interceptor\Exception\ResponseBlockedException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Kernel tests for the AI ECA Interceptor.
 *
 * @group ai_eca_interceptor
 */
#[Group('ai_eca_interceptor')]
#[RunTestsInSeparateProcesses]
class ChatBlockResponseTest extends InterceptorKernelTestBase {

  /**
   * ECA blocks the response by throwing a typed exception.
   */
  public function testChatBlockResponseException(): void {
    $this->subscribePostResponseAction('ai_eca_interceptor_block_response', [
      'mode' => 'exception',
      'message' => 'Response not allowed',
    ]);

    $provider = $this->providerManager->createInstance('eca_spoof');

    $this->expectException(ResponseBlockedException::class);
    $this->expectExceptionMessage('Response not allowed');
    $provider->chat($this->chatInput('hello'), 'eca-gpt', []);
  }

  /**
   * ECA blocks the response by replacing it with a fallback chat output.
   */
  public function testChatBlockResponseFallback(): void {
    $this->subscribePostResponseAction('ai_eca_interceptor_block_response', [
      'mode' => 'fallback',
      'message' => 'Response suppressed',
    ]);

    $provider = $this->providerManager->createInstance('eca_spoof');
    $output = $provider->chat($this->chatInput('hello'), 'eca-gpt', []);

    $this->assertSame('Response suppressed', $output->getNormalized()->getText());
    // The original eca_spoof sentence must not have leaked through.
    $this->assertStringNotContainsString('coolest product ever', $output->getNormalized()->getText());
  }

}
