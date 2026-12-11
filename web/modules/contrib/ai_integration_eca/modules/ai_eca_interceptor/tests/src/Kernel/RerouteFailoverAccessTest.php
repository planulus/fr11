<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_eca_interceptor\Kernel;

use Drupal\ai\Event\AiExceptionEvent;
use Drupal\ai\Event\PreGenerateResponseEvent;
use Drupal\ai\Exception\AiRateLimitException;
use Drupal\ai\OperationType\Chat\ChatOutput;
use Drupal\Core\Access\AccessResultReasonInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Access checks for RerouteAction and FailoverToProviderAction.
 *
 * Both actions previously read the RAW configuration in access() while
 * execute() ran the value through token replacement. A configured value such as
 * "[event:provider_id]" is non-empty raw, so access was granted, execute()
 * resolved it to an empty string and returned silently — the work never
 * happened and ECA logged nothing. Both now replace tokens inside access() and
 * evaluate emptiness on the RESOLVED value.
 *
 * Every denial also carries a reason, because ECA reads
 * AccessResultReasonInterface::getReason() and logs it (see
 * \Drupal\eca\Entity\Objects\EcaAction::execute()). Without one, denials are
 * undiagnosable. The same expectation is asserted for every other action in
 * this submodule by ActionAccessReasonTest.
 *
 * @see \Drupal\Tests\ai_eca_interceptor\Kernel\ActionAccessReasonTest
 *
 * @group ai_eca_interceptor
 */
#[Group('ai_eca_interceptor')]
#[RunTestsInSeparateProcesses]
class RerouteFailoverAccessTest extends InterceptorKernelTestBase {

  /**
   * RerouteAction denies a non-pre-request event, with a reason.
   */
  public function testRerouteDeniesWrongEvent(): void {
    $action = $this->actionManager->createInstance('ai_eca_interceptor_reroute', [
      'provider_id' => 'eca_spoof',
      'model_id' => 'eca-safe',
    ]);
    $action->setEvent($this->postEvent());
    $this->assertDeniedBecause($action, 'AI request: before provider call');
  }

  /**
   * RerouteAction denies an empty provider id, with a reason.
   */
  public function testRerouteDeniesEmptyProvider(): void {
    $action = $this->actionManager->createInstance('ai_eca_interceptor_reroute', [
      'provider_id' => '',
      'model_id' => 'eca-safe',
    ]);
    $action->setEvent($this->preEvent());
    $this->assertDeniedBecause($action, 'target provider ID is empty');
  }

  /**
   * RerouteAction denies an empty model id, with a reason.
   */
  public function testRerouteDeniesEmptyModel(): void {
    $action = $this->actionManager->createInstance('ai_eca_interceptor_reroute', [
      'provider_id' => 'eca_spoof',
      'model_id' => '',
    ]);
    $action->setEvent($this->preEvent());
    $this->assertDeniedBecause($action, 'target model ID is empty');
  }

  /**
   * RerouteAction denies a provider token that resolves to nothing.
   *
   * This is the reviewer's case: "[event:provider_id]" is non-empty as raw
   * configuration, so the previous access() implementation allowed it and
   * execute() then bailed silently. Access must be evaluated on the resolved
   * value instead.
   */
  public function testRerouteDeniesProviderTokenResolvingToEmpty(): void {
    // An event whose provider id is empty, so [event:provider_id] resolves to
    // an empty string.
    $event = new PreGenerateResponseEvent(
      'test-thread',
      '',
      'chat',
      [],
      $this->chatInput('hello'),
      'eca-gpt',
    );
    $this->provideEventTokens('ai_eca_interceptor:ai_request', $event);

    $action = $this->actionManager->createInstance('ai_eca_interceptor_reroute', [
      'provider_id' => '[event:provider_id]',
      'model_id' => 'eca-safe',
    ]);
    $action->setEvent($event);

    // Guard the premise: the token really does resolve to an empty string, so
    // this test is exercising post-replacement emptiness and not an
    // unresolvable token that simply stays literal.
    //
    // This guard is why the action uses replaceClear() rather than replace():
    // the plain replace() leaves the token LITERAL when no replacement value
    // can be generated, which is what an empty provider id produces. That
    // literal is non-empty, so access() would have been granted and execute()
    // would have bailed silently — the very bug this test covers.
    $this->assertSame('[event:provider_id]', trim((string) $this->tokenService->replace('[event:provider_id]')));
    $this->assertSame('', trim((string) $this->tokenService->replaceClear('[event:provider_id]')));

    $this->assertDeniedBecause($action, 'target provider ID is empty');
  }

  /**
   * RerouteAction denies an unknown token, e.g. a typo in the token name.
   *
   * A token nothing can replace behaves like one resolving to empty: with
   * replaceClear() it is removed, leaving an empty id that is denied with a
   * logged reason. With the plain replace() it would have survived as the
   * literal string "[event:provider]" and been accepted here, only to fail
   * later inside the provider lookup with no ECA-level diagnosis.
   */
  public function testRerouteDeniesUnknownToken(): void {
    $event = $this->preEvent();
    $this->provideEventTokens('ai_eca_interceptor:ai_request', $event);

    $action = $this->actionManager->createInstance('ai_eca_interceptor_reroute', [
      // Note the missing "_id" suffix: the real token is [event:provider_id].
      'provider_id' => '[event:provider]',
      'model_id' => 'eca-safe',
    ]);
    $action->setEvent($event);

    $this->assertSame('', trim((string) $this->tokenService->replaceClear('[event:provider]')));
    $this->assertDeniedBecause($action, 'target provider ID is empty');
  }

  /**
   * RerouteAction allows a provider token that resolves to a real id.
   */
  public function testRerouteAllowsResolvedProviderToken(): void {
    $event = $this->preEvent();
    $this->provideEventTokens('ai_eca_interceptor:ai_request', $event);

    $action = $this->actionManager->createInstance('ai_eca_interceptor_reroute', [
      'provider_id' => '[event:provider_id]',
      'model_id' => '[event:model_id]',
    ]);
    $action->setEvent($event);
    $this->assertTrue($action->access(NULL), 'A token resolving to a real id must be allowed.');
  }

  /**
   * RerouteAction denies while a reroute is already being executed.
   *
   * The re-entry guard used to short-circuit execute() silently, so ECA's
   * debugger recorded the action as executed successfully and kept walking the
   * successor chain. It now denies access, so the guard is visible in the ECA
   * process debugger and successors are skipped.
   */
  public function testRerouteDeniesWhileRerouting(): void {
    $denied = NULL;
    // Add a tag on the *outer* request so the reroute has something to carry,
    // then inspect the guard from inside the rerouted (nested) call.
    \Drupal::service('event_dispatcher')->addListener(
      PreGenerateResponseEvent::EVENT_NAME,
      function (PreGenerateResponseEvent $event) use (&$denied): void {
        $action = $this->actionManager->createInstance('ai_eca_interceptor_reroute', [
          'provider_id' => 'eca_spoof',
          'model_id' => 'eca-safe',
        ]);
        $action->setEvent($event);
        $result = $action->access(NULL, NULL, TRUE);
        if (!$result->isAllowed()) {
          $this->assertInstanceOf(AccessResultReasonInterface::class, $result);
          $denied = (string) $result->getReason();
        }
        else {
          // The outer call: request the reroute so a nested call happens.
          $action->execute();
        }
      },
      // Above the reroute subscriber's -100 so this runs on both the outer and
      // the nested dispatch.
      100,
    );

    $provider = $this->providerManager->createInstance('eca_spoof');
    $output = $provider->chat($this->chatInput('hello'), 'eca-gpt', []);
    $this->assertInstanceOf(ChatOutput::class, $output);

    $this->assertNotNull($denied, 'A fresh action instance inside the rerouted call must be denied.');
    $this->assertStringContainsString('reroute is already being executed', $denied);

    // The guard is released again once the reroute completed.
    $subscriber = \Drupal::service('ai_eca_interceptor.reroute_subscriber');
    $this->assertFalse($subscriber->isRerouting(), 'The reroute guard must be released after the call.');
  }

  /**
   * FailoverToProviderAction denies a non-failure event, with a reason.
   */
  public function testFailoverDeniesWrongEvent(): void {
    $action = $this->actionManager->createInstance('ai_eca_interceptor_failover_to_provider', [
      'provider_id' => 'eca_spoof',
      'model_id' => 'eca-safe',
    ]);
    $action->setEvent($this->preEvent());
    $this->assertDeniedBecause($action, 'AI response: failed');
  }

  /**
   * FailoverToProviderAction denies an empty backup provider id.
   */
  public function testFailoverDeniesEmptyProvider(): void {
    $action = $this->actionManager->createInstance('ai_eca_interceptor_failover_to_provider', [
      'provider_id' => '',
      'model_id' => 'eca-safe',
    ]);
    $action->setEvent($this->failedEvent());
    $this->assertDeniedBecause($action, 'backup provider ID is empty');
  }

  /**
   * FailoverToProviderAction denies an empty backup model id.
   */
  public function testFailoverDeniesEmptyModel(): void {
    $action = $this->actionManager->createInstance('ai_eca_interceptor_failover_to_provider', [
      'provider_id' => 'eca_spoof',
      'model_id' => '',
    ]);
    $action->setEvent($this->failedEvent());
    $this->assertDeniedBecause($action, 'backup model ID is empty');
  }

  /**
   * FailoverToProviderAction denies a model token that resolves to nothing.
   */
  public function testFailoverDeniesModelTokenResolvingToEmpty(): void {
    // An event whose model id is empty, so [event:model_id] resolves to an
    // empty string.
    $event = new AiExceptionEvent(
      new AiRateLimitException('spoof rate limit'),
      'test-thread',
      'eca_spoof',
      'chat',
      [],
      $this->chatInput('hello'),
      '',
    );
    $this->provideEventTokens('ai_eca_interceptor:ai_response_failed', $event);

    $action = $this->actionManager->createInstance('ai_eca_interceptor_failover_to_provider', [
      'provider_id' => 'eca_spoof',
      'model_id' => '[event:model_id]',
    ]);
    $action->setEvent($event);

    // Guard the premise, and pin the replace() vs replaceClear() difference the
    // action depends on. See testRerouteDeniesProviderTokenResolvingToEmpty().
    $this->assertSame('[event:model_id]', trim((string) $this->tokenService->replace('[event:model_id]')));
    $this->assertSame('', trim((string) $this->tokenService->replaceClear('[event:model_id]')));
    $this->assertDeniedBecause($action, 'backup model ID is empty');
  }

  /**
   * FailoverToProviderAction allows a fully configured backup target.
   */
  public function testFailoverAllowsConfiguredTarget(): void {
    $action = $this->actionManager->createInstance('ai_eca_interceptor_failover_to_provider', [
      'provider_id' => 'eca_spoof',
      'model_id' => 'eca-safe',
    ]);
    $action->setEvent($this->failedEvent());
    $this->assertTrue($action->access(NULL));
  }

}
