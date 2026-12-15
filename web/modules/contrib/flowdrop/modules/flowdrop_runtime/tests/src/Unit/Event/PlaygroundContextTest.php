<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Unit\Event;

use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop_runtime\Event\JobCompletedEvent;
use Drupal\flowdrop_runtime\Event\PipelineCompletedEvent;
use Drupal\flowdrop_runtime\Event\PlaygroundContext;
use Drupal\flowdrop_job\FlowDropJobInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;

/**
 * Covers the deprecated PlaygroundContext name and accessors.
 *
 * Code written against 2.6 keeps working for one minor: the class still
 * resolves both execution-context keys, and getPlaygroundContext() on the
 * two events still answers, each with a deprecation notice.
 *
 * @group flowdrop_runtime
 * @group legacy
 */
#[Group('flowdrop_runtime')]
#[Group('legacy')]
#[IgnoreDeprecations]
#[CoversClass(PlaygroundContext::class)]
class PlaygroundContextTest extends UnitTestCase {

  /**
   * The old factory reads both keys, with a deprecation notice.
   */
  public function testFactoryReadsBothKeys(): void {
    $this->expectUserDeprecationMessage('PlaygroundContext is deprecated in flowdrop:2.7.0 and is removed from flowdrop:3.0.0. Use SessionContext::fromPipelineContext(). See https://www.drupal.org/project/flowdrop/issues/3592465');

    $legacy = PlaygroundContext::fromPipelineContext(['playground' => ['session_id' => 'old']]);
    $this->assertNotNull($legacy);
    $this->assertSame('old', $legacy->getSessionId());

    $new = PlaygroundContext::fromPipelineContext(['session' => ['session_id' => 'new']]);
    $this->assertNotNull($new);
    $this->assertSame('new', $new->getSessionId());

    $this->assertNull(PlaygroundContext::fromPipelineContext([]));
  }

  /**
   * The events' old accessor answers with the same facts as the new one.
   */
  public function testEventsStillAnswerTheOldAccessor(): void {
    $this->expectUserDeprecationMessage('Drupal\flowdrop_runtime\Event\PipelineCompletedEvent::getPlaygroundContext() is deprecated in flowdrop:2.7.0 and is removed from flowdrop:3.0.0. Use getSessionContext(). See https://www.drupal.org/project/flowdrop/issues/3592465');

    $context = ['session' => ['session_id' => '9', 'hierarchy' => [['id' => 'wf:a', 'label' => 'A']]]];
    $pipelineEvent = new PipelineCompletedEvent($context, '1', 'completed', 10);
    $old = $pipelineEvent->getPlaygroundContext();
    $this->assertNotNull($old);
    $this->assertSame('9', $old->getSessionId());
    $this->assertSame([['id' => 'wf:a', 'label' => 'A']], $old->getHierarchy());

    $jobEvent = new JobCompletedEvent($this->createMock(FlowDropJobInterface::class), ['playground' => ['session_id' => '8']], '1');
    $this->assertSame('8', $jobEvent->getSessionContext()?->getSessionId());
    $this->assertSame('8', $jobEvent->getPlaygroundContext()?->getSessionId());
    $this->assertNull((new PipelineCompletedEvent([], '1', 'completed', 10))->getPlaygroundContext());
  }

}
