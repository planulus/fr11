<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_eca_interceptor\Kernel;

use Drupal\ai\Event\AiExceptionEvent;
use Drupal\ai\Event\PreGenerateResponseEvent;
use Drupal\ai\Exception\AiRateLimitException;
use Drupal\ai\OperationType\Chat\ChatOutput;
use Drupal\ai_eca_interceptor\EventSubscriber\ProviderRerouteSubscriber;
use Drupal\ai_eca_interceptor\FailoverGuard;
use Drupal\ai_eca_interceptor\Plugin\Action\FailoverToProviderAction;
use Drupal\ai_eca_interceptor_test\Plugin\AiProvider\EcaSpoofProvider;
use Drupal\eca\Plugin\CleanupInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Where the interceptor's recursion guards live, and who may reset them.
 *
 * Both guards used to be `private static` properties reset through
 * CleanupInterface::cleanupAfterSuccessors(). That combination was unsafe:
 *
 * - ECA calls cleanupAfterSuccessors() from an UNCONDITIONAL finally in
 *   \Drupal\eca\Processor::executeSuccessors(), which is recursive.
 * - ECA creates a FRESH plugin instance per successor resolution
 *   (\Drupal\eca\Entity\Eca::createInstance()), so a nested model run got a
 *   different instance sharing the same static property.
 * - The nested cleanup therefore cleared the outer, in-flight guard.
 *
 * The guards are now instance state on the singleton reroute subscriber service
 * and, for the failover action (which gets a fresh plugin instance per
 * invocation), in the shared ai_eca_interceptor.failover_guard service. Each
 * is balanced solely by try/finally, which unwinds one frame at a time.
 *
 * @group ai_eca_interceptor
 */
#[Group('ai_eca_interceptor')]
#[RunTestsInSeparateProcesses]
class RecursionGuardStateTest extends InterceptorKernelTestBase {

  /**
   * Neither action may implement CleanupInterface.
   *
   * A CleanupInterface implementation on these plugins would reintroduce the
   * bug described in the class docblock, because ECA invokes it from a nested
   * finally on an instance that is not the one holding the open frame.
   */
  public function testActionsDoNotImplementCleanupInterface(): void {
    foreach ([
      'ai_eca_interceptor_reroute',
      'ai_eca_interceptor_failover_to_provider',
    ] as $action_id) {
      $action = $this->actionManager->createInstance($action_id, []);
      $this->assertNotInstanceOf(
        CleanupInterface::class,
        $action,
        "$action_id must not implement CleanupInterface: ECA would call cleanupAfterSuccessors() from a nested run and clear a guard the outer run still depends on.",
      );
    }
  }

  /**
   * The reroute guard is instance state on the subscriber service.
   */
  public function testRerouteGuardIsNotStatic(): void {
    $reflection = new \ReflectionClass(ProviderRerouteSubscriber::class);
    foreach ($reflection->getProperties() as $property) {
      $this->assertFalse(
        $property->isStatic(),
        'ProviderRerouteSubscriber::$' . $property->getName() . ' must not be static.',
      );
    }
    $this->assertFalse(
      $reflection->hasMethod('resetGuard'),
      'resetGuard() must be gone: the try/finally in onPreGenerate() is the sole balancing mechanism.',
    );
  }

  /**
   * The failover guard is instance state on its service.
   */
  public function testFailoverGuardIsNotStatic(): void {
    $reflection = new \ReflectionClass(FailoverGuard::class);
    foreach ($reflection->getProperties() as $property) {
      $this->assertFalse(
        $property->isStatic(),
        'FailoverGuard::$' . $property->getName() . ' must not be static.',
      );
    }
    $this->assertInstanceOf(FailoverGuard::class, \Drupal::service('ai_eca_interceptor.failover_guard'));
  }

  /**
   * A fresh action instance created mid-reroute observes the in-flight guard.
   *
   * This is the property a nested ECA run depends on: ECA builds a new plugin
   * instance for the nested successor, and that instance must see the guard the
   * OUTER run opened. Because the flag now lives on the injected singleton
   * subscriber service, it does — and because nothing resets it wholesale, the
   * nested run cannot clear it either.
   *
   * What this covers: guard visibility and release across separate plugin
   * instances during a genuinely nested AI dispatch (the rerouted provider call
   * dispatches its own PreGenerateResponseEvent).
   *
   * What it does not cover: a real nested ECA *model* run, which would need
   * saved ECA config entities and the full processor. The removal of
   * CleanupInterface is asserted structurally in
   * ::testActionsDoNotImplementCleanupInterface() instead.
   */
  public function testNestedInstanceSeesRerouteGuard(): void {
    $subscriber = \Drupal::service('ai_eca_interceptor.reroute_subscriber');
    $this->assertFalse($subscriber->isRerouting());

    $observedInsideReroute = NULL;
    $requested = FALSE;
    \Drupal::service('event_dispatcher')->addListener(
      PreGenerateResponseEvent::EVENT_NAME,
      function (PreGenerateResponseEvent $event) use (&$observedInsideReroute, &$requested, $subscriber): void {
        if (!$requested) {
          $requested = TRUE;
          // Outer dispatch: ask for the reroute.
          $action = $this->actionManager->createInstance('ai_eca_interceptor_reroute', [
            'provider_id' => 'eca_spoof',
            'model_id' => 'eca-safe',
          ]);
          $action->setEvent($event);
          $action->execute();
          return;
        }
        // Nested dispatch, triggered by the rerouted provider call. A brand new
        // plugin instance must see the guard opened by the outer run.
        $observedInsideReroute = $subscriber->isRerouting();
      },
      100,
    );

    $provider = $this->providerManager->createInstance('eca_spoof');
    $output = $provider->chat($this->chatInput('hello'), 'eca-gpt', []);
    $this->assertInstanceOf(ChatOutput::class, $output);

    $this->assertTrue($observedInsideReroute, 'The nested dispatch must observe the in-flight reroute guard.');
    $this->assertFalse($subscriber->isRerouting(), 'The guard must be released by the try/finally.');
  }

  /**
   * A fresh action instance created mid-failover observes the in-flight guard.
   *
   * FailoverToProviderAction cannot hold the guard on the instance at all: ECA
   * creates a new plugin instance per invocation, so a nested run would find
   * an empty guard and fail over again. This proves the shared service carries
   * the state across instances and releases it afterwards.
   */
  public function testNestedInstanceSeesFailoverGuard(): void {
    /** @var \Drupal\ai_eca_interceptor\FailoverGuard $guard */
    $guard = \Drupal::service('ai_eca_interceptor.failover_guard');
    $targetKey = 'eca_spoof:eca-safe';
    $this->assertFalse($guard->isActive($targetKey));

    $this->subscribeFailedAction('ai_eca_interceptor_failover_to_provider', [
      'provider_id' => 'eca_spoof',
      'model_id' => 'eca-safe',
    ]);

    $observedDuringBackup = NULL;
    \Drupal::service('event_dispatcher')->addListener(
      PreGenerateResponseEvent::EVENT_NAME,
      static function (PreGenerateResponseEvent $event) use (&$observedDuringBackup, $guard, $targetKey): void {
        if ($event->getModelId() === 'eca-safe') {
          $observedDuringBackup = $guard->isActive($targetKey);
        }
      },
      100,
    );

    $provider = $this->providerManager->createInstance('eca_spoof');
    $output = $provider->chat($this->chatInput('THROW:rate_limit'), 'eca-gpt', []);
    $this->assertInstanceOf(ChatOutput::class, $output);
    $this->assertSame(EcaSpoofProvider::FIXED_OUTPUT, $output->getNormalized()->getText());

    $this->assertTrue($observedDuringBackup, 'The backup dispatch must see its own target marked active.');
    $this->assertFalse($guard->isActive($targetKey), 'The reference count must be released by the try/finally.');
  }

  /**
   * A failed failover records the failure in event metadata.
   *
   * The action deliberately swallows the backup call's \Throwable, so ECA would
   * otherwise report the action as successful and the original exception would
   * surface with no machine-readable trace of the attempt. Recording it under
   * FailoverToProviderAction::META_FAILED lets a downstream ECA condition
   * branch on it, mirroring the reroute subscriber's
   * ai_eca_interceptor.reroute.executed key.
   */
  public function testFailedFailoverRecordsMetadata(): void {
    // Backup target that also throws on this input.
    $this->subscribeFailedAction('ai_eca_interceptor_failover_to_provider', [
      'provider_id' => 'eca_spoof',
      'model_id' => 'eca-gpt',
    ]);

    $metadata = NULL;
    \Drupal::service('event_dispatcher')->addListener(
      AiExceptionEvent::class,
      static function (AiExceptionEvent $event) use (&$metadata): void {
        // Recorded after the failover action ran (priority 100 above). The
        // backup's own nested failure event carries no metadata, so keep the
        // first non-empty value found.
        $found = $event->getMetadata(FailoverToProviderAction::META_FAILED);
        if ($found !== NULL) {
          $metadata = $found;
        }
      },
      -200,
    );

    $provider = $this->providerManager->createInstance('eca_spoof');
    try {
      $provider->chat($this->chatInput('THROW:rate_limit'), 'eca-gpt-pro', []);
      $this->fail('Expected AiRateLimitException to propagate.');
    }
    catch (AiRateLimitException) {
      // The backup failed too, so nothing recovered the call.
    }

    $this->assertIsArray($metadata, 'The failed failover must be recorded in event metadata.');
    $this->assertSame('eca_spoof', $metadata['provider_id']);
    $this->assertSame('eca-gpt', $metadata['model_id']);
    $this->assertNotEmpty($metadata['message']);
  }

  /**
   * A successful failover records the recovery in event metadata.
   */
  public function testSuccessfulFailoverRecordsMetadata(): void {
    $this->subscribeFailedAction('ai_eca_interceptor_failover_to_provider', [
      'provider_id' => 'eca_spoof',
      'model_id' => 'eca-safe',
    ]);

    $metadata = NULL;
    \Drupal::service('event_dispatcher')->addListener(
      AiExceptionEvent::class,
      static function (AiExceptionEvent $event) use (&$metadata): void {
        $metadata = $event->getMetadata(FailoverToProviderAction::META_EXECUTED);
      },
      -200,
    );

    $provider = $this->providerManager->createInstance('eca_spoof');
    $output = $provider->chat($this->chatInput('THROW:rate_limit'), 'eca-gpt', []);
    $this->assertInstanceOf(ChatOutput::class, $output);

    $this->assertIsArray($metadata);
    $this->assertSame('eca_spoof', $metadata['provider_id']);
    $this->assertSame('eca-safe', $metadata['model_id']);
  }

}
