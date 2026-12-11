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
class ChatConfigSwitchingMaxTokensTest extends InterceptorKernelTestBase {

  /**
   * ECA mutates the provider configuration (max_tokens) before the call.
   */
  public function testChatConfigSwitchingMaxTokens(): void {
    // Pre-request sets max_tokens=4 on the eca_spoof provider.
    $this->subscribePreRequestAction('ai_eca_interceptor_set_config', [
      'key' => 'max_tokens',
      'value' => '4',
      'cast' => 'int',
    ]);

    $provider = $this->providerManager->createInstance('eca_spoof');
    $output = $provider->chat($this->chatInput('hi'), 'eca-gpt', []);

    $this->assertSame('ECA is the coolest', $output->getNormalized()->getText());
    $this->assertStringNotContainsString('product ever', $output->getNormalized()->getText());

    $raw = $output->getRawOutput();
    $this->assertArrayHasKey('configuration', $raw);
    $this->assertSame(4, $raw['configuration']['max_tokens']);
  }

}
