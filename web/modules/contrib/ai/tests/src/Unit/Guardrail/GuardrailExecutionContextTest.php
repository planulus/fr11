<?php

declare(strict_types=1);

namespace Drupal\Tests\ai\Unit\Guardrail;

use Drupal\Tests\UnitTestCase;
use Drupal\ai\Guardrail\GuardrailExecutionContext;
use Drupal\ai\Guardrail\Result\PassResult;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the shared recursion guard for AI-powered guardrails.
 *
 * @group ai
 */
#[Group('ai')]
class GuardrailExecutionContextTest extends UnitTestCase {

  /**
   * The context is active only while a check runs, including when it fails.
   */
  public function testExecutionFailureResetsDepth(): void {
    $context = new GuardrailExecutionContext();
    $this->assertFalse($context->isActive());
    try {
      $context->run(function () use ($context): PassResult {
        $this->assertTrue($context->isActive());
        throw new \RuntimeException('Check failed');
      });
      $this->fail('The check must throw.');
    }
    catch (\RuntimeException $e) {
      $this->assertSame('Check failed', $e->getMessage());
    }
    $this->assertFalse($context->isActive());
  }

  /**
   * A suspended fiber's check does not make other fibers active.
   */
  public function testFibersAreIsolated(): void {
    $context = new GuardrailExecutionContext();
    $fiber = new \Fiber(function () use ($context): void {
      $context->run(function (): PassResult {
        \Fiber::suspend();
        return $this->createStub(PassResult::class);
      });
    });
    $fiber->start();
    $this->assertFalse($context->isActive(), 'The main context is not inside the suspended check.');
    $fiber->resume();
    $this->assertTrue($fiber->isTerminated());
    $this->assertFalse($context->isActive());
  }

}
