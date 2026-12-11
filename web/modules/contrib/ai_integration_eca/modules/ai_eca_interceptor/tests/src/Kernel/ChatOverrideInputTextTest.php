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
class ChatOverrideInputTextTest extends InterceptorKernelTestBase {

  /**
   * ECA rewrites a chat message text before the provider sees it.
   */
  public function testChatOverrideInputText(): void {
    $this->subscribePreRequestAction('ai_eca_interceptor_chat_replace_message_text', [
      'index' => '0',
      'text' => 'mutated prompt',
    ]);

    $provider = $this->providerManager->createInstance('eca_spoof');
    $output = $provider->chat($this->chatInput('original prompt'), 'eca-gpt', []);

    $raw = $output->getRawOutput();
    $this->assertSame('mutated prompt', $raw['prompt'], 'Provider saw the mutated prompt.');
  }

}
