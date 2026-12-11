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
class ChatModelSwitchingTest extends InterceptorKernelTestBase {

  /**
   * ECA reroutes a chat request to a different model on the same provider.
   */
  public function testChatModelSwitching(): void {
    // Reroute stays on eca_spoof but switches model.
    $this->subscribePreRequestAction('ai_eca_interceptor_reroute', [
      'provider_id' => 'eca_spoof',
      'model_id' => 'eca-gpt-pro',
    ]);

    $provider = $this->providerManager->createInstance('eca_spoof');
    $output = $provider->chat($this->chatInput('hi'), 'eca-gpt', []);

    $this->assertInstanceOf(ChatOutput::class, $output);
    $raw = $output->getRawOutput();
    $this->assertSame('eca_spoof', $raw['provider_id']);
    $this->assertSame('eca-gpt-pro', $raw['model_id'], 'Reroute switched the model id.');
  }

}
