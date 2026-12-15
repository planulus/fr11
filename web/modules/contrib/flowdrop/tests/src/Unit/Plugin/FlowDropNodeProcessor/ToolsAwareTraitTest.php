<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop\Unit\Plugin\FlowDropNodeProcessor;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop\DTO\Tool\ToolBinding;
use Drupal\flowdrop\DTO\Tool\ToolCollection;
use Drupal\flowdrop\Service\Tool\ToolInvokerInterface;

/**
 * Tests the ToolsAwareTrait.
 *
 * @group flowdrop
 */
#[Group('flowdrop')]
#[CoversClass(\Drupal\flowdrop\Plugin\FlowDropNodeProcessor\ToolsAwareTrait::class)]
class ToolsAwareTraitTest extends UnitTestCase {

  /**
   * A processor-like object exposing the trait's protected accessors.
   *
   * @return \Drupal\Tests\flowdrop\Unit\Plugin\FlowDropNodeProcessor\ToolsAwareTraitConsumer
   *   A fresh consumer with no tools injected.
   */
  private function subject(): ToolsAwareTraitConsumer {
    return new ToolsAwareTraitConsumer();
  }

  /**
   * Without injection the trait yields an empty collection, not an error.
   */
  public function testDefaultsToEmpty(): void {
    $subject = $this->subject();
    $this->assertCount(0, $subject->tools());
    $this->assertSame([], $subject->connected());
  }

  /**
   * Injected tools are exposed via the accessors.
   */
  public function testSetToolsIsExposed(): void {
    $invoker = $this->prophesize(ToolInvokerInterface::class)->reveal();
    $binding = new ToolBinding("alpha", "node_a", "d", [], "alpha (node_a)", $invoker);
    $collection = new ToolCollection([$binding]);

    $subject = $this->subject();
    $subject->setTools($collection);

    $this->assertCount(1, $subject->tools());
    $this->assertSame([$binding], $subject->connected());
  }

}
