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
class ChatReplaceOutputTextTest extends InterceptorKernelTestBase {

  /**
   * ECA replaces the response text after the provider has returned.
   */
  public function testChatReplaceOutputText(): void {
    $this->subscribePostResponseAction('ai_eca_interceptor_set_response_text', [
      'text' => 'ECA overrode this response',
    ]);

    $provider = $this->providerManager->createInstance('eca_spoof');
    $output = $provider->chat($this->chatInput('hello'), 'eca-gpt', []);

    $this->assertSame('ECA overrode this response', $output->getNormalized()->getText());
  }

}
