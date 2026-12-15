<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_interrupt\Unit\Enum;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop_interrupt\Enum\InterruptStatus;
use Drupal\Tests\flowdrop\Unit\Traits\EnumContractTestTrait;

/**
 * Tests the InterruptStatus enum.
 *
 * @group flowdrop_interrupt
 */
#[Group('flowdrop_interrupt')]
#[CoversClass(InterruptStatus::class)]
class InterruptStatusTest extends UnitTestCase {

  use EnumContractTestTrait;

  /**
   * Tests the covered class.
   */
  public function testCasesAndValues(): void {
    $this->assertBackedEnumValues(InterruptStatus::class, [
      'Pending' => 'pending',
      'Resolved' => 'resolved',
      'Expired' => 'expired',
      'Cancelled' => 'cancelled',
      'Acknowledged' => 'acknowledged',
    ]);
  }

  /**
   * Tests label().
   */
  public function testLabels(): void {
    $this->assertEquals('Pending', InterruptStatus::Pending->label());
    $this->assertEquals('Resolved', InterruptStatus::Resolved->label());
    $this->assertEquals('Expired', InterruptStatus::Expired->label());
    $this->assertEquals('Cancelled', InterruptStatus::Cancelled->label());
    $this->assertEquals('Acknowledged', InterruptStatus::Acknowledged->label());
  }

  /**
   * Tests isTerminal().
   */
  public function testIsTerminal(): void {
    $this->assertFalse(InterruptStatus::Pending->isTerminal());
    $this->assertTrue(InterruptStatus::Resolved->isTerminal());
    $this->assertTrue(InterruptStatus::Expired->isTerminal());
    $this->assertTrue(InterruptStatus::Cancelled->isTerminal());
    $this->assertTrue(InterruptStatus::Acknowledged->isTerminal());
  }

  /**
   * Tests terminalStatuses().
   *
   * The static list is derived from isTerminal(), so this pins that the two
   * cannot drift: retention classifies stored status strings through the
   * static list without hydrating an enum case.
   */
  public function testTerminalStatuses(): void {
    $terminal = InterruptStatus::terminalStatuses();
    $this->assertSame(['resolved', 'expired', 'cancelled', 'acknowledged'], $terminal);

    $nonTerminal = [];
    foreach (InterruptStatus::cases() as $case) {
      $this->assertSame(in_array($case->value, $terminal, TRUE), $case->isTerminal());
      if (!$case->isTerminal()) {
        $nonTerminal[] = $case->value;
      }
    }

    $this->assertSame([], array_intersect($terminal, $nonTerminal));
    $all = array_map(static fn (InterruptStatus $case): string => $case->value, InterruptStatus::cases());
    $union = array_merge($terminal, $nonTerminal);
    sort($all);
    sort($union);
    $this->assertSame($all, $union);
  }

  /**
   * Tests canResolve().
   */
  public function testCanResolve(): void {
    $this->assertTrue(InterruptStatus::Pending->canResolve());
    $this->assertFalse(InterruptStatus::Resolved->canResolve());
    $this->assertFalse(InterruptStatus::Expired->canResolve());
    $this->assertFalse(InterruptStatus::Cancelled->canResolve());
    $this->assertFalse(InterruptStatus::Acknowledged->canResolve());
  }

}
