<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_eca_interceptor\Kernel;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Kernel tests for AttachGuardrailSetAction access validation.
 *
 * The action moves its runtime validation into access() so invalid
 * configuration — an empty guardrail set id or an unknown guardrail set — is
 * reported as access denied (and logged by ECA) instead of being silently
 * skipped in execute().
 *
 * Each denial carries its own distinct reason, so a site builder reading the
 * ECA log can tell an empty ID from an ID that names no guardrail set.
 *
 * @group ai_eca_interceptor
 */
#[Group('ai_eca_interceptor')]
#[RunTestsInSeparateProcesses]
class AttachGuardrailSetAccessTest extends InterceptorKernelTestBase {

  /**
   * Access is denied when the configured guardrail set id is empty.
   */
  public function testAccessDeniedWhenIdEmpty(): void {
    $action = $this->actionManager->createInstance('ai_eca_interceptor_attach_guardrail_set', [
      'guardrail_set_id' => '',
    ]);
    $action->setEvent($this->preEvent('anything'));
    $this->assertDeniedBecause($action, 'guardrail set ID is empty');
  }

  /**
   * Access is denied when the guardrail set does not exist.
   */
  public function testAccessDeniedWhenSetMissing(): void {
    $action = $this->actionManager->createInstance('ai_eca_interceptor_attach_guardrail_set', [
      'guardrail_set_id' => 'nonexistent_set',
    ]);
    $action->setEvent($this->preEvent('anything'));
    $this->assertDeniedBecause($action, 'no guardrail set with the ID "nonexistent_set"');
  }

  /**
   * Access is denied on a non-pre-request event, with its own reason.
   */
  public function testAccessDeniedOnWrongEvent(): void {
    $action = $this->actionManager->createInstance('ai_eca_interceptor_attach_guardrail_set', [
      'guardrail_set_id' => 'anything',
    ]);
    $action->setEvent($this->postEvent());
    $this->assertDeniedBecause($action, 'AI request: before provider call');
  }

  /**
   * Access is denied when the set ID token resolves to nothing.
   *
   * The replace() vs replaceClear() case: with the plain replace() the
   * unresolvable token survives as the literal string "[event:missing]", which
   * is non-empty, so the emptiness gate passes and the failure only surfaces
   * later as an entity load that returns NULL.
   */
  public function testAccessDeniedWhenIdTokenResolvesToEmpty(): void {
    $event = $this->preEvent();
    $this->provideEventTokens('ai_eca_interceptor:ai_request', $event);

    $action = $this->actionManager->createInstance('ai_eca_interceptor_attach_guardrail_set', [
      'guardrail_set_id' => '[event:missing]',
    ]);
    $action->setEvent($event);

    // Guard the premise the action depends on.
    $this->assertSame('[event:missing]', trim((string) $this->tokenService->replace('[event:missing]')));
    $this->assertSame('', trim((string) $this->tokenService->replaceClear('[event:missing]')));

    $this->assertDeniedBecause($action, 'guardrail set ID is empty');
  }

}
