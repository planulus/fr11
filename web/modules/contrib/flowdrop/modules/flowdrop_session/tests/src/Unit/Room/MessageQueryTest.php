<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_session\Unit\Room;

use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop_session\Constants\MessageRole;
use Drupal\flowdrop_session\Constants\Origin;
use Drupal\flowdrop_session\Room\MessageQuery;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Covers the query's windows, its hard cap and its immutability.
 *
 * @group flowdrop_session
 */
#[Group('flowdrop_session')]
#[CoversClass(MessageQuery::class)]
final class MessageQueryTest extends UnitTestCase {

  /**
   * Each named constructor picks its window.
   */
  public function testWindows(): void {
    $latest = MessageQuery::latest(10);
    $this->assertSame(10, $latest->getLimit());
    $this->assertTrue($latest->takesNewest());
    $this->assertNull($latest->getAfterSequence());
    $this->assertNull($latest->getBeforeSequence());

    $after = MessageQuery::afterSequence(5, 20);
    $this->assertFalse($after->takesNewest());
    $this->assertSame(5, $after->getAfterSequence());
    $this->assertNull($after->getBeforeSequence());

    $page = MessageQuery::page(50, 100);
    $this->assertTrue($page->takesNewest());
    $this->assertSame(100, $page->getBeforeSequence());
    $this->assertNull($page->getAfterSequence());

    $first = MessageQuery::page(50);
    $this->assertTrue($first->takesNewest());
    $this->assertNull($first->getBeforeSequence());

    $earliest = MessageQuery::earliest(30);
    $this->assertFalse($earliest->takesNewest());
    $this->assertNull($earliest->getAfterSequence());
    $this->assertNull($earliest->getBeforeSequence());
  }

  /**
   * A lower bound composes with any window and leaves the original alone.
   */
  public function testAboveBoundsAnyWindow(): void {
    $latest = MessageQuery::latest(10);
    $bounded = $latest->above(7);
    $this->assertNull($latest->getAfterSequence());
    $this->assertSame(7, $bounded->getAfterSequence());
    $this->assertTrue($bounded->takesNewest(), 'The window is still taken from the newest end.');

    $page = MessageQuery::page(10, 50)->above(7);
    $this->assertSame(7, $page->getAfterSequence());
    $this->assertSame(50, $page->getBeforeSequence());

    $this->assertEquals(
      MessageQuery::afterSequence(7, 10),
      MessageQuery::earliest(10)->above(7),
      'afterSequence() is earliest() with a lower bound.',
    );
  }

  /**
   * Every query is capped.
   */
  #[DataProvider('outOfRangeLimits')]
  public function testLimitIsBounded(int $limit): void {
    $this->expectException(\InvalidArgumentException::class);
    MessageQuery::latest($limit);
  }

  /**
   * Limits outside 1..MAX_LIMIT.
   *
   * @return array<string, array{int}>
   *   The cases.
   */
  public static function outOfRangeLimits(): array {
    return [
      'zero' => [0],
      'negative' => [-1],
      'over the cap' => [MessageQuery::MAX_LIMIT + 1],
    ];
  }

  /**
   * Filters accumulate on a copy and dedupe.
   */
  public function testFiltersAreImmutableAndDeduped(): void {
    $base = MessageQuery::latest(10);
    $narrowed = $base
      ->roles(MessageRole::USER, MessageRole::ASSISTANT, MessageRole::USER)
      ->origins(Origin::User, Origin::Workflow, Origin::User)
      ->execution('42')
      ->ascending(FALSE);

    $this->assertSame([], $base->getRoles());
    $this->assertSame([], $base->getOrigins());
    $this->assertNull($base->getExecutionId());
    $this->assertTrue($base->isAscending());

    $this->assertSame([MessageRole::USER, MessageRole::ASSISTANT], $narrowed->getRoles());
    $this->assertSame([Origin::User, Origin::Workflow], $narrowed->getOrigins());
    $this->assertSame('42', $narrowed->getExecutionId());
    $this->assertFalse($narrowed->isAscending());
  }

  /**
   * An unknown role is refused rather than silently matching nothing.
   */
  public function testUnknownRoleIsRefused(): void {
    $this->expectException(\InvalidArgumentException::class);
    MessageQuery::latest(10)->roles('tool');
  }

}
