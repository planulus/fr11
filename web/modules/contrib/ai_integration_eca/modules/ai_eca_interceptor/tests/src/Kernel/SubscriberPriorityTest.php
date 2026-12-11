<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_eca_interceptor\Kernel;

use Drupal\ai\Event\PreGenerateResponseEvent;
use Drupal\ai\EventSubscriber\GuardrailsEventSubscriber;
use Drupal\ai_eca_interceptor\EventSubscriber\GuardrailApplierSubscriber;
use Drupal\ai_eca_interceptor\EventSubscriber\ProviderRerouteSubscriber;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Asserts the documented subscriber priority contract.
 *
 * GuardrailApplierSubscriber and ProviderRerouteSubscriber both rely on
 * running relative to core's GuardrailsEventSubscriber, to ECA itself, and to
 * each other:
 * GuardrailsEventSubscriber (priority 0, core) -> ECA's DynamicSubscriber (0,
 * runs the interceptor's actions) -> GuardrailApplierSubscriber (-10, applies
 * any guardrail attached by an ECA action) -> ProviderRerouteSubscriber (-100,
 * executes ECA reroutes after all ECA actions and guardrails have run). This
 * ordering is documented in each subscriber's class docblock but was previously
 * only partly enforced — a change to any of the priorities (in this module or
 * upstream) would silently break the interceptor's guardrail/reroute behavior.
 *
 * @group ai_eca_interceptor
 */
#[Group('ai_eca_interceptor')]
#[RunTestsInSeparateProcesses]
class SubscriberPriorityTest extends InterceptorKernelTestBase {

  /**
   * Verifies the exact priorities and their relative ordering.
   */
  public function testSubscriberPriorityContract(): void {
    $dispatcher = \Drupal::service('event_dispatcher');
    $eventName = PreGenerateResponseEvent::EVENT_NAME;

    // The ai module registers this subscriber under its FQCN as the service id
    // (see ai.services.yml). Assert the id exists first so a rename surfaces as
    // a clear failure instead of a fatal from \Drupal::service().
    $container = \Drupal::getContainer();
    $guardrailsServiceId = GuardrailsEventSubscriber::class;
    $this->assertTrue(
      $container->has($guardrailsServiceId),
      "The ai module no longer provides the '$guardrailsServiceId' service; this test and GuardrailApplierSubscriber need updating.",
    );
    $guardrails = $container->get($guardrailsServiceId);
    $this->assertInstanceOf(GuardrailsEventSubscriber::class, $guardrails);
    $guardrailsPriority = $dispatcher->getListenerPriority($eventName, [$guardrails, 'applyPreGenerateGuardrails']);

    $applier = \Drupal::service('ai_eca_interceptor.guardrail_applier_subscriber');
    $this->assertInstanceOf(GuardrailApplierSubscriber::class, $applier);
    $applierPriority = $dispatcher->getListenerPriority($eventName, [$applier, 'applyDeferredGuardrails']);

    $reroute = \Drupal::service('ai_eca_interceptor.reroute_subscriber');
    $this->assertInstanceOf(ProviderRerouteSubscriber::class, $reroute);
    $reroutePriority = $dispatcher->getListenerPriority($eventName, [$reroute, 'onPreGenerate']);

    // All three listeners must actually be registered (not NULL) before
    // asserting on their values, otherwise a silent NULL vs NULL comparison
    // would trivially pass.
    $this->assertNotNull($guardrailsPriority, 'GuardrailsEventSubscriber::applyPreGenerateGuardrails is not registered on PreGenerateResponseEvent.');
    $this->assertNotNull($applierPriority, 'GuardrailApplierSubscriber::applyDeferredGuardrails is not registered on PreGenerateResponseEvent.');
    $this->assertNotNull($reroutePriority, 'ProviderRerouteSubscriber::onPreGenerate is not registered on PreGenerateResponseEvent.');

    // Exact documented values.
    $this->assertSame(0, $guardrailsPriority);
    $this->assertSame(-10, $applierPriority);
    $this->assertSame(-100, $reroutePriority);

    // Relative ordering (higher priority runs first).
    $this->assertGreaterThan($applierPriority, $guardrailsPriority, 'GuardrailsEventSubscriber must run before GuardrailApplierSubscriber.');
    $this->assertGreaterThan($reroutePriority, $applierPriority, 'GuardrailApplierSubscriber must run before ProviderRerouteSubscriber.');
  }

  /**
   * Pins the priority at which ECA dispatches actions for interceptor events.
   *
   * This is the missing half of the contract. The interceptor's own subscribers
   * are positioned relative to ECA, but nothing pinned ECA's own priority. The
   * chain is: InterceptorEventDeriver::definitions() declares
   * 'subscriber_priority' -> EventBase::subscriberPriority() returns it as is
   * (final) -> EcaStorage records it in the eca.subscribed state ->
   * DynamicSubscriber::getSubscribedEvents() registers ::onEvent() at that
   * value with no transformation.
   *
   * The assertion is on subscriberPriority() (the plugin definition), not
   * on a registered listener, because ECA only registers ::onEvent() for events
   * that a saved, enabled ECA model actually uses, and this kernel test has no
   * model.
   */
  public function testEcaSubscriberPriorityContract(): void {
    $dispatcher = \Drupal::service('event_dispatcher');
    $eventName = PreGenerateResponseEvent::EVENT_NAME;

    $guardrails = \Drupal::getContainer()->get(GuardrailsEventSubscriber::class);
    $applier = \Drupal::service('ai_eca_interceptor.guardrail_applier_subscriber');
    $reroute = \Drupal::service('ai_eca_interceptor.reroute_subscriber');
    $guardrailsPriority = $dispatcher->getListenerPriority($eventName, [$guardrails, 'applyPreGenerateGuardrails']);
    $applierPriority = $dispatcher->getListenerPriority($eventName, [$applier, 'applyDeferredGuardrails']);
    $reroutePriority = $dispatcher->getListenerPriority($eventName, [$reroute, 'onPreGenerate']);

    // subscriberPriority() is final and reads only the plugin definition, so
    // configuration is irrelevant — but pass an explicit empty configuration.
    $ecaPriority = \Drupal::service('plugin.manager.eca.event')
      ->createInstance('ai_eca_interceptor:ai_request', [])
      ->subscriberPriority();

    $this->assertSame(0, $ecaPriority, 'The pre-request event must declare subscriber_priority 0.');
    $this->assertGreaterThan($applierPriority, $ecaPriority, 'ECA must run before GuardrailApplierSubscriber, which applies guardrail sets ECA actions attached.');
    $this->assertGreaterThan($reroutePriority, $ecaPriority, 'ECA must run before ProviderRerouteSubscriber, which executes the reroute ECA actions requested.');
    $this->assertSame($guardrailsPriority, $ecaPriority, 'ECA ties with core\'s guardrails subscriber at 0; GuardrailApplierSubscriber exists because of that tie.');
  }

  /**
   * All interceptor event derivatives declare their subscriber priority.
   */
  public function testAllDerivativesDeclareSubscriberPriority(): void {
    $manager = \Drupal::service('plugin.manager.eca.event');
    $derivatives = [
      'ai_eca_interceptor:ai_request',
      'ai_eca_interceptor:ai_response',
      'ai_eca_interceptor:ai_stream_finished',
      'ai_eca_interceptor:ai_response_failed',
    ];
    foreach ($derivatives as $id) {
      $definition = $manager->getDefinition($id);
      $this->assertArrayHasKey('subscriber_priority', $definition, "$id must declare subscriber_priority.");
      $this->assertSame(0, $definition['subscriber_priority'], "$id must declare subscriber_priority 0.");
      $this->assertSame(0, $manager->createInstance($id, [])->subscriberPriority(), "$id must report subscriber_priority 0.");
    }
  }

  /**
   * Asserts the actual registration ORDER, not just the priority values.
   *
   * Numeric comparisons cannot detect a tie flip: if core's
   * GuardrailsEventSubscriber moved to -10 or -100 the assertGreaterThan()
   * above would still hold in some combinations, and Symfony resolves equal
   * priorities by insertion order, which no priority comparison can see at all.
   * This walks the dispatcher's resolved listener list instead.
   *
   * Limitation, stated rather than faked: ECA's DynamicSubscriber::onEvent() is
   * NOT in this list. It is only registered for events referenced by a saved,
   * enabled ECA model (the eca.subscribed state is rebuilt on ECA config
   * save/delete), and this kernel test saves none. The tie between ECA and
   * core's guardrails subscriber at priority 0 is therefore resolved by module
   * registration order in the compiled container and is not observable here —
   * GuardrailApplierSubscriber exists precisely because core wins that tie in
   * production. Its own docblock documents that dependency.
   */
  public function testListenerRegistrationOrder(): void {
    $dispatcher = \Drupal::service('event_dispatcher');
    $eventName = PreGenerateResponseEvent::EVENT_NAME;

    $guardrails = \Drupal::getContainer()->get(GuardrailsEventSubscriber::class);
    $applier = \Drupal::service('ai_eca_interceptor.guardrail_applier_subscriber');
    $reroute = \Drupal::service('ai_eca_interceptor.reroute_subscriber');

    $listeners = $dispatcher->getListeners($eventName);
    $guardrailsPosition = $this->listenerPosition($listeners, $guardrails, 'applyPreGenerateGuardrails');
    $applierPosition = $this->listenerPosition($listeners, $applier, 'applyDeferredGuardrails');
    $reroutePosition = $this->listenerPosition($listeners, $reroute, 'onPreGenerate');

    $this->assertNotNull($guardrailsPosition, 'Core guardrails listener not found in the resolved listener list.');
    $this->assertNotNull($applierPosition, 'Guardrail applier listener not found in the resolved listener list.');
    $this->assertNotNull($reroutePosition, 'Reroute listener not found in the resolved listener list.');

    $this->assertLessThan($applierPosition, $guardrailsPosition, 'Core guardrails must be called before the deferred guardrail applier.');
    $this->assertLessThan($reroutePosition, $applierPosition, 'The deferred guardrail applier must be called before the reroute subscriber.');
  }

  /**
   * Finds the position of a listener within a resolved listener list.
   *
   * @param array $listeners
   *   The list returned by EventDispatcherInterface::getListeners(), already
   *   ordered by descending priority and then by insertion order.
   * @param object $service
   *   The subscriber service instance.
   * @param string $method
   *   The listener method name.
   *
   * @return int|null
   *   The zero-based call position, or NULL when not registered.
   */
  protected function listenerPosition(array $listeners, object $service, string $method): ?int {
    foreach (array_values($listeners) as $position => $listener) {
      if (is_array($listener) && ($listener[0] ?? NULL) === $service && ($listener[1] ?? NULL) === $method) {
        return $position;
      }
    }
    return NULL;
  }

}
