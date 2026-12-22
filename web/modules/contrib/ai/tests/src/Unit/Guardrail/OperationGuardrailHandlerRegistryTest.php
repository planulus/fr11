<?php

declare(strict_types=1);

namespace Drupal\Tests\ai\Unit\Guardrail;

use PHPUnit\Framework\Attributes\Group;

use Drupal\ai\Guardrail\OperationGuardrailHandlerInterface;
use Drupal\ai\Guardrail\OperationGuardrailHandlerRegistry;
use Drupal\Tests\UnitTestCase;

/**
 * Tests operation guardrail handler registration.
 *
 * @group ai
 */
#[Group('ai')]
class OperationGuardrailHandlerRegistryTest extends UnitTestCase {

  /**
   * An operation can have one handler and an unknown operation falls back.
   */
  public function testDuplicateHandler(): void {
    $registry = new OperationGuardrailHandlerRegistry();
    $handler = $this->createStub(OperationGuardrailHandlerInterface::class);
    $handler->method('getOperationType')->willReturn('test');
    $registry->addHandler($handler);
    $this->assertSame($handler, $registry->get('test'));
    $this->assertNull($registry->get('chat'));
    $this->expectException(\InvalidArgumentException::class);
    $registry->addHandler($handler);
  }

}
