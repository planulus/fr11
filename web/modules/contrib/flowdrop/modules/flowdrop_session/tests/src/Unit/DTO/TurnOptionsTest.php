<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_session\Unit\DTO;

use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop_session\DTO\TurnOptions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Covers TurnOptions' observer validation.
 *
 * $onJobCompleted is typed `mixed` only because PHP cannot type a promoted
 * property `callable`. The constructor is what actually holds the type, so
 * a bad value fails at construction instead of being silently ignored
 * mid-run, when nothing is left to tell the caller why its observer never
 * fired.
 *
 * @group flowdrop_session
 */
#[Group('flowdrop_session')]
#[CoversClass(TurnOptions::class)]
final class TurnOptionsTest extends UnitTestCase {

  /**
   * No observer is the default, and reads back as NULL.
   */
  public function testNoObserverIsAllowed(): void {
    $options = new TurnOptions(wait: TRUE);

    $this->assertNull($options->getOnJobCompleted());
  }

  /**
   * A callable observer is accepted and returned correctly typed.
   */
  public function testCallableObserverIsAccepted(): void {
    $observer = static function (): void {};
    $options = new TurnOptions(wait: TRUE, onJobCompleted: $observer);

    $this->assertSame($observer, $options->getOnJobCompleted());
  }

  /**
   * A non-callable observer is rejected at construction.
   *
   * Covers spec-registry: ORC-16 (a non-callable value is refused).
   */
  public function testNonCallableObserverIsRejected(): void {
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('must be callable or NULL');

    // @phpstan-ignore argument.type (the point of the test is the bad type)
    new TurnOptions(wait: TRUE, onJobCompleted: 'not_a_function_that_exists');
  }

}
