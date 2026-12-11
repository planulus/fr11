<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_eca_interceptor\Unit;

use Drupal\ai_eca_interceptor\FailoverGuard;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Unit tests for the reference-counted failover guard.
 *
 * @group ai_eca_interceptor
 */
#[Group('ai_eca_interceptor')]
class FailoverGuardTest extends UnitTestCase {

  /**
   * A target is inactive until entered and inactive again once released.
   */
  public function testEnterAndRelease(): void {
    $guard = new FailoverGuard();
    $this->assertFalse($guard->isActive('p:m'));
    $guard->enter('p:m');
    $this->assertTrue($guard->isActive('p:m'));
    $guard->release('p:m');
    $this->assertFalse($guard->isActive('p:m'));
  }

  /**
   * Targets are tracked independently of one another.
   */
  public function testTargetsAreIndependent(): void {
    $guard = new FailoverGuard();
    $guard->enter('p:a');
    $this->assertTrue($guard->isActive('p:a'));
    $this->assertFalse($guard->isActive('p:b'), 'Entering one target must not activate another.');
    $guard->release('p:a');
    $this->assertFalse($guard->isActive('p:a'));
  }

  /**
   * Nesting the same target unwinds one frame at a time.
   *
   * This is the property that work item 2 was about. The reference count means
   * an inner release only closes the frame it opened; the outer frame stays
   * active until its own release. A guard implemented as a boolean flag, or one
   * that a nested run could reset wholesale (as the removed
   * CleanupInterface::cleanupAfterSuccessors() did), would report the target as
   * inactive here while the outer failover was still executing — and the outer
   * call's exception event would then trigger another identical failover.
   */
  public function testNestedEnterUnwindsSingleFrame(): void {
    $guard = new FailoverGuard();
    $guard->enter('p:m');
    $guard->enter('p:m');
    $this->assertTrue($guard->isActive('p:m'));

    // The nested frame closes.
    $guard->release('p:m');
    $this->assertTrue($guard->isActive('p:m'), 'The outer frame must survive the nested release.');

    // The outer frame closes.
    $guard->release('p:m');
    $this->assertFalse($guard->isActive('p:m'));
  }

  /**
   * Releasing more often than entering cannot drive the count negative.
   */
  public function testUnbalancedReleaseIsSafe(): void {
    $guard = new FailoverGuard();
    $guard->release('p:m');
    $this->assertFalse($guard->isActive('p:m'));

    $guard->enter('p:m');
    $guard->release('p:m');
    $guard->release('p:m');
    $this->assertFalse($guard->isActive('p:m'));

    // A subsequent enter must still activate the target — i.e. the count did
    // not go negative and leave the guard permanently unable to activate.
    $guard->enter('p:m');
    $this->assertTrue($guard->isActive('p:m'));
  }

  /**
   * Deep nesting is balanced at every level.
   */
  public function testDeepNestingIsBalanced(): void {
    $guard = new FailoverGuard();
    $depth = 5;
    for ($i = 0; $i < $depth; $i++) {
      $guard->enter('p:m');
      $this->assertTrue($guard->isActive('p:m'));
    }
    for ($i = 0; $i < $depth - 1; $i++) {
      $guard->release('p:m');
      $this->assertTrue($guard->isActive('p:m'), "Still active after release $i of $depth.");
    }
    $guard->release('p:m');
    $this->assertFalse($guard->isActive('p:m'));
  }

}
