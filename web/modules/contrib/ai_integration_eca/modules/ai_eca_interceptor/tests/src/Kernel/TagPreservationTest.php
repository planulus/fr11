<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_eca_interceptor\Kernel;

use Drupal\ai\Event\PreGenerateResponseEvent;
use Drupal\ai\OperationType\Chat\ChatOutput;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The reroute and failover paths must carry the request's tags across.
 *
 * The AI module seeds the event's tags as a plain LIST, but
 * AiProviderRequestBaseEvent::setTag() — used by SetTagAction — stores the tag
 * name as an array KEY. Once both shapes are present the previous
 * implementation, `array_is_list($tags) ? $tags : array_keys($tags)`, kept only
 * the keys and silently dropped every list tag, so the rerouted or failed-over
 * provider call lost the original tags. That degrades provider-side routing,
 * logging and cost attribution with no error anywhere.
 *
 * @group ai_eca_interceptor
 */
#[Group('ai_eca_interceptor')]
#[RunTestsInSeparateProcesses]
class TagPreservationTest extends InterceptorKernelTestBase {

  /**
   * A reroute passes the mixed-shape tags on to the target provider.
   */
  public function testRerouteKeepsMixedShapeTags(): void {
    // Tag and reroute the OUTER request only. The rerouted provider call
    // dispatches its own PreGenerateResponseEvent, and touching that nested
    // event would muddy what the assertions below are about.
    $handled = FALSE;
    \Drupal::service('event_dispatcher')->addListener(
      PreGenerateResponseEvent::EVENT_NAME,
      function (PreGenerateResponseEvent $event) use (&$handled): void {
        if ($handled) {
          return;
        }
        $handled = TRUE;
        // SetTagAction stores the tag name as an array KEY, turning the event's
        // plain tag list into a mixed-shape array.
        $tagAction = $this->actionManager->createInstance('ai_eca_interceptor_set_tag', ['tag' => 'my_tag']);
        $tagAction->setEvent($event);
        $tagAction->execute();

        $rerouteAction = $this->actionManager->createInstance('ai_eca_interceptor_reroute', [
          'provider_id' => 'eca_spoof',
          'model_id' => 'eca-safe',
        ]);
        $rerouteAction->setEvent($event);
        $rerouteAction->execute();
      },
      100,
    );

    $captured = NULL;
    \Drupal::service('event_dispatcher')->addListener(
      PreGenerateResponseEvent::EVENT_NAME,
      static function (PreGenerateResponseEvent $event) use (&$captured): void {
        $captured ??= $event->getTags();
      },
      // Just above the reroute subscriber, so this is the shape it will read.
      -99,
    );

    $provider = $this->providerManager->createInstance('eca_spoof');
    $output = $provider->chat($this->chatInput('hello'), 'eca-gpt', ['alpha', 'beta']);
    $this->assertInstanceOf(ChatOutput::class, $output);

    // The event really did carry both shapes at once — otherwise this test
    // would pass with the old, broken normalization too.
    $this->assertIsArray($captured);
    $this->assertContains('alpha', $captured, 'The list-form tags must be on the event.');
    $this->assertArrayHasKey('my_tag', $captured, 'SetTagAction must have added a keyed tag.');
    $this->assertFalse(array_is_list($captured), 'The tag array must be of mixed shape for this test to be meaningful.');

    $this->assertTagsReached(['alpha', 'beta', 'my_tag'], $output);
  }

  /**
   * A failover passes the mixed-shape tags on to the backup provider.
   */
  public function testFailoverKeepsMixedShapeTags(): void {
    // Adds the keyed tag to the failure event before the failover runs.
    $this->subscribeFailedAction('ai_eca_interceptor_set_tag', ['tag' => 'my_tag'], 110);
    $this->subscribeFailedAction('ai_eca_interceptor_failover_to_provider', [
      'provider_id' => 'eca_spoof',
      'model_id' => 'eca-safe',
    ], 100);

    $provider = $this->providerManager->createInstance('eca_spoof');
    $output = $provider->chat($this->chatInput('THROW:rate_limit'), 'eca-gpt', ['alpha', 'beta']);
    $this->assertInstanceOf(ChatOutput::class, $output);

    $this->assertTagsReached(['alpha', 'beta', 'my_tag'], $output);
  }

  /**
   * Asserts the spoof provider received the expected tags, in order.
   *
   * @param array $expected
   *   Tag names that must have reached the provider, in relative order.
   * @param \Drupal\ai\OperationType\Chat\ChatOutput $output
   *   The output whose raw trace records the tags the provider was called with.
   */
  protected function assertTagsReached(array $expected, ChatOutput $output): void {
    $raw = $output->getRawOutput();
    $this->assertIsArray($raw);
    $this->assertArrayHasKey('tags', $raw);
    $tags = $raw['tags'];
    $this->assertIsArray($tags);

    foreach ($tags as $tag) {
      $this->assertIsString($tag, 'Every tag handed to the provider must be a string.');
    }
    $this->assertTrue(array_is_list($tags), 'The provider must receive a re-indexed list.');
    $this->assertSame(array_values(array_unique($tags)), $tags, 'The tag list must be de-duplicated.');

    $positions = [];
    foreach ($expected as $tag) {
      $position = array_search($tag, $tags, TRUE);
      $this->assertNotFalse($position, "Tag '$tag' must have reached the provider.");
      $positions[] = $position;
    }
    $sorted = $positions;
    sort($sorted);
    $this->assertSame($sorted, $positions, 'Tag order must be preserved: list tags before tags added later.');
  }

}
