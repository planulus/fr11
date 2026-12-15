<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_ai_provider_metering\Unit\EventSubscriber;

use Drupal\ai\Event\PreGenerateResponseEvent;
use Drupal\flowdrop_ai_provider_metering\EventSubscriber\AimContextSubscriber;
use Drupal\flowdrop_ai_provider_metering\Uuid\UuidV5;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Tests the mapping of the FlowDrop run tag to AI Metering's aim_context.
 */
#[CoversClass(AimContextSubscriber::class)]
#[Group('flowdrop_ai_provider_metering')]
class AimContextSubscriberTest extends TestCase {

  /**
   * Builds a pre-generate event carrying the given tags.
   */
  protected function event(array $tags): PreGenerateResponseEvent {
    return new PreGenerateResponseEvent('thread', 'echoai', 'chat', [], NULL, 'model', $tags);
  }

  /**
   * Tests that the execution tag adds the context and the feature tags.
   */
  public function testAddsContextAndFeatureTags(): void {
    $tags = [
      'flowdrop',
      'flowdrop_workflow:wf1',
      'flowdrop_execution:exec_1_abc',
      'flowdrop_node:n1',
    ];
    $event = $this->event($tags);
    (new AimContextSubscriber())->onPreGenerate($event);

    $expected = [
      ...$tags,
      'aim_context:' . UuidV5::generate(AimContextSubscriber::NAMESPACE_UUID, 'exec_1_abc'),
      'aim_feature:flowdrop',
    ];
    $this->assertSame($expected, $event->getTags());
    $this->assertSame(
      [PreGenerateResponseEvent::EVENT_NAME => ['onPreGenerate', 100]],
      AimContextSubscriber::getSubscribedEvents(),
    );
  }

  /**
   * Tests that the same execution id always gives the same context tag.
   */
  public function testSameExecutionGivesSameContext(): void {
    $one = $this->event(['flowdrop_execution:run-1']);
    $two = $this->event(['flowdrop_node:other', 'flowdrop_execution:run-1']);
    $subscriber = new AimContextSubscriber();
    $subscriber->onPreGenerate($one);
    $subscriber->onPreGenerate($two);
    $this->assertSame(
      array_values(array_filter($one->getTags(), static fn ($t) => str_starts_with($t, 'aim_context:'))),
      array_values(array_filter($two->getTags(), static fn ($t) => str_starts_with($t, 'aim_context:'))),
    );
  }

  /**
   * Tests that calls without the execution tag are left unchanged.
   */
  public function testLeavesOtherCallsUnchanged(): void {
    $tags = ['flowdrop', 'other:tag'];
    $event = $this->event($tags);
    (new AimContextSubscriber())->onPreGenerate($event);
    $this->assertSame($tags, $event->getTags());

    $event = $this->event([]);
    (new AimContextSubscriber())->onPreGenerate($event);
    $this->assertSame([], $event->getTags());
  }

  /**
   * Tests that an existing aim_context tag is kept and not duplicated.
   */
  public function testKeepsExistingAimContext(): void {
    $tags = ['flowdrop_execution:run-1', 'aim_context:11111111-1111-4111-8111-111111111111'];
    $event = $this->event($tags);
    (new AimContextSubscriber())->onPreGenerate($event);
    $this->assertSame($tags, $event->getTags());
  }

  /**
   * Tests that an empty execution id is ignored.
   */
  public function testIgnoresEmptyExecutionId(): void {
    $event = $this->event(['flowdrop_execution:']);
    (new AimContextSubscriber())->onPreGenerate($event);
    $this->assertSame(['flowdrop_execution:'], $event->getTags());
  }

}
