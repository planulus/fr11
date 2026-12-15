<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_session\Unit\Constants;

use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop_session\Constants\SessionStatus;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests SessionStatus::terminalStatuses().
 *
 * @group flowdrop
 * @group flowdrop_session
 */
#[Group('flowdrop')]
#[Group('flowdrop_session')]
#[CoversClass(SessionStatus::class)]
final class SessionStatusTerminalTest extends UnitTestCase {

  /**
   * Tests the declared terminal statuses.
   */
  public function testTerminalStatuses(): void {
    $this->assertSame(['completed', 'failed'], SessionStatus::terminalStatuses());
  }

  /**
   * Tests that idle stays non-terminal.
   *
   * Pre-2.x rows use `idle` to mean "released after a turn", so some idle
   * rows really are finished — but nothing stored tells those apart from a
   * session that has simply never run. Retention takes the conservative
   * reading and reports idle as held, never as eligible.
   */
  public function testIdleIsNotTerminal(): void {
    $this->assertNotContains(SessionStatus::Idle->value, SessionStatus::terminalStatuses());
  }

  /**
   * Tests that terminal and non-terminal partition the whole enum.
   */
  public function testPartitionsTheVocabulary(): void {
    $terminal = SessionStatus::terminalStatuses();
    $all = array_map(static fn (SessionStatus $case): string => $case->value, SessionStatus::cases());
    $nonTerminal = array_values(array_diff($all, $terminal));

    $this->assertSame(['idle', 'running', 'awaiting_input'], $nonTerminal);
    $this->assertSame([], array_intersect($terminal, $nonTerminal));
    $union = array_merge($terminal, $nonTerminal);
    sort($union);
    sort($all);
    $this->assertSame($all, $union);
  }

}
