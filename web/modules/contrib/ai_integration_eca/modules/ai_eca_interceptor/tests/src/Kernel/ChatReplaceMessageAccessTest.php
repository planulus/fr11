<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_eca_interceptor\Kernel;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Kernel tests for ChatReplaceMessageTextAction access validation.
 *
 * The action validates the configured message index in access() so an
 * out-of-bounds index is reported as access denied (and logged by ECA)
 * instead of being silently skipped in execute().
 *
 * Each denial carries its own distinct reason, so a site builder reading the
 * ECA log can tell a wrong event from a non-chat input from a bad index.
 *
 * @group ai_eca_interceptor
 */
#[Group('ai_eca_interceptor')]
#[RunTestsInSeparateProcesses]
class ChatReplaceMessageAccessTest extends InterceptorKernelTestBase {

  /**
   * Access is denied when the configured index is out of bounds.
   */
  public function testAccessDeniedWhenIndexOutOfBounds(): void {
    // The input carries exactly one message, so index 0 is the only valid one.
    $action = $this->actionManager->createInstance('ai_eca_interceptor_chat_replace_message_text', [
      'index' => '5',
      'text' => 'replacement',
    ]);
    $action->setEvent($this->preEvent('hello'));
    $this->assertDeniedBecause($action, 'no message at index 5');
  }

  /**
   * Access is denied on a non-pre-request event, with its own reason.
   */
  public function testAccessDeniedOnWrongEvent(): void {
    $action = $this->actionManager->createInstance('ai_eca_interceptor_chat_replace_message_text', [
      'index' => '0',
      'text' => 'replacement',
    ]);
    $action->setEvent($this->postEvent());
    $this->assertDeniedBecause($action, 'AI request: before provider call');
  }

  /**
   * Access is denied when the request input is not a chat input.
   */
  public function testAccessDeniedOnNonChatInput(): void {
    $action = $this->actionManager->createInstance('ai_eca_interceptor_chat_replace_message_text', [
      'index' => '0',
      'text' => 'replacement',
    ]);
    $action->setEvent($this->nonChatPreEvent());
    $this->assertDeniedBecause($action, 'not a ChatInput');
  }

  /**
   * Access is granted for a valid in-bounds index.
   */
  public function testAccessAllowedForValidIndex(): void {
    $action = $this->actionManager->createInstance('ai_eca_interceptor_chat_replace_message_text', [
      'index' => '0',
      'text' => 'replacement',
    ]);
    $action->setEvent($this->preEvent('hello'));
    $this->assertTrue($action->access(NULL));
  }

}
