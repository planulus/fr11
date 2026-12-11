<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_eca_interceptor\Kernel;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Kernel tests for the AI ECA Interceptor.
 *
 * @group ai_eca_interceptor
 */
#[Group('ai_eca_interceptor')]
#[RunTestsInSeparateProcesses]
class ChatBlockRequestTest extends InterceptorKernelTestBase {

  /**
   * ECA blocks a chat request before the provider is called.
   */
  public function testChatBlockRequest(): void {
    // Block mode = fallback: the provider is skipped and a forced chat output
    // is returned.
    $this->subscribePreRequestAction('ai_eca_interceptor_block_request', [
      'mode' => 'fallback',
      'message' => 'Blocked by ECA',
    ]);

    $provider = $this->providerManager->createInstance('eca_spoof');
    $output = $provider->chat($this->chatInput('anything'), 'eca-gpt', []);

    $this->assertSame('Blocked by ECA', $output->getNormalized()->getText());
    $raw = $output->getRawOutput();
    // The forced output carries the blocked flag and never reached eca_spoof.
    $this->assertIsArray($raw);
    $this->assertArrayHasKey('blocked', $raw);
    $this->assertTrue($raw['blocked']);
    $this->assertArrayNotHasKey('provider_id', $raw, 'eca_spoof provider was never called.');
  }

}
