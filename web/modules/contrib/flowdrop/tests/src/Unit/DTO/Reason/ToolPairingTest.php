<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop\Unit\DTO\Reason;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\flowdrop\DTO\Reason\ReasonMessage;
use Drupal\flowdrop\DTO\Reason\ToolPairing;
use Drupal\Tests\UnitTestCase;

/**
 * Tests the ToolPairing conversation repair.
 *
 * @group flowdrop
 */
#[Group('flowdrop')]
#[CoversClass(ToolPairing::class)]
final class ToolPairingTest extends UnitTestCase {

  /**
   * Renders a healed conversation back to plain arrays for assertions.
   *
   * @param array<int, \Drupal\flowdrop\DTO\Reason\ReasonMessage> $messages
   *   The healed messages.
   *
   * @return array<int, array<string, mixed>>
   *   The plain-array form.
   */
  private function toArrays(array $messages): array {
    return array_map(static fn (ReasonMessage $m): array => $m->toArray(), $messages);
  }

  /**
   * A well-formed conversation is returned unchanged.
   */
  public function testWellFormedIsUnchanged(): void {
    $messages = [
      new ReasonMessage('user', 'Do the thing'),
      new ReasonMessage('assistant', '', [['name' => 't', 'args' => [], 'tool_call_id' => 'c1']]),
      new ReasonMessage('tool', 'done', [], 'c1'),
    ];
    $healed = $this->toArrays(ToolPairing::heal($messages));

    $this->assertCount(3, $healed);
    $toolCalls = $healed[1]['tool_calls'];
    $this->assertIsArray($toolCalls);
    $firstCall = $toolCalls[0];
    $this->assertIsArray($firstCall);
    $this->assertSame('c1', $firstCall['tool_call_id']);
    $this->assertSame('c1', $healed[2]['tool_call_id']);
  }

  /**
   * A dangling tool_call gets a synthetic result inserted after its turn.
   *
   * A tool_call that is requested but never answered gets a synthetic result
   * inserted right after its turn, so the history is valid.
   */
  public function testDanglingCallGetsSyntheticResult(): void {
    $messages = [
      new ReasonMessage('user', 'Do the thing'),
      new ReasonMessage('assistant', '', [['name' => 'writer', 'args' => [], 'tool_call_id' => 'c1']]),
    ];
    $healed = $this->toArrays(ToolPairing::heal($messages));

    $this->assertCount(3, $healed);
    $this->assertSame('tool', $healed[2]['role']);
    $this->assertSame('c1', $healed[2]['tool_call_id']);
    $content = $healed[2]['content'];
    $this->assertIsString($content);
    $this->assertStringContainsString('interrupted', $content);
    $this->assertStringContainsString('writer', $content);
  }

  /**
   * An orphan tool result (no matching call) is dropped.
   */
  public function testOrphanToolResultIsDropped(): void {
    $messages = [
      new ReasonMessage('user', 'hi'),
      new ReasonMessage('tool', 'stray', [], 'ghost'),
    ];
    $healed = $this->toArrays(ToolPairing::heal($messages));

    $this->assertCount(1, $healed);
    $this->assertSame('user', $healed[0]['role']);
  }

  /**
   * A duplicate tool result (same id seen again) is dropped.
   */
  public function testDuplicateToolResultIsDropped(): void {
    $messages = [
      new ReasonMessage('assistant', '', [['name' => 't', 'args' => [], 'tool_call_id' => 'c1']]),
      new ReasonMessage('tool', 'first', [], 'c1'),
      new ReasonMessage('tool', 'second', [], 'c1'),
    ];
    $healed = $this->toArrays(ToolPairing::heal($messages));

    $this->assertCount(2, $healed);
    $this->assertSame('first', $healed[1]['content']);
  }

  /**
   * An id-less tool_call can't be paired and is dropped.
   *
   * A turn left with neither prose nor a usable call is dropped entirely.
   */
  public function testIdlessCallIsDropped(): void {
    $messages = [
      new ReasonMessage('user', 'hi'),
      new ReasonMessage('assistant', '', [['name' => 't', 'args' => []]]),
    ];
    $healed = $this->toArrays(ToolPairing::heal($messages));

    $this->assertCount(1, $healed);
    $this->assertSame('user', $healed[0]['role']);
  }

  /**
   * The repair() count comes from the pass that made the decisions.
   *
   * One id-less call, the prose-less turn it leaves behind, one orphan result
   * and one duplicate result: four drops, all from the single rebuild pass, so
   * no caller has to mirror the rules to report a counter.
   */
  public function testRepairReportsItsOwnDropCount(): void {
    $messages = [
      new ReasonMessage('user', 'hi'),
      new ReasonMessage('assistant', '', [['name' => 't', 'args' => []]]),
      new ReasonMessage('tool', 'stray', [], 'ghost'),
      new ReasonMessage('assistant', '', [['name' => 't', 'args' => [], 'tool_call_id' => 'c1']]),
      new ReasonMessage('tool', 'first', [], 'c1'),
      new ReasonMessage('tool', 'second', [], 'c1'),
    ];

    $result = ToolPairing::repair($messages);

    $this->assertSame(4, $result->getDroppedCount());
    $this->assertCount(3, $result->getMessages());
  }

  /**
   * A conversation with nothing to repair reports zero drops.
   */
  public function testRepairReportsZeroDropsWhenNothingToRepair(): void {
    $result = ToolPairing::repair([
      new ReasonMessage('user', 'Do the thing'),
      new ReasonMessage('assistant', '', [['name' => 't', 'args' => [], 'tool_call_id' => 'c1']]),
      new ReasonMessage('tool', 'done', [], 'c1'),
    ]);

    $this->assertSame(0, $result->getDroppedCount());
    $this->assertCount(3, $result->getMessages());
  }

  /**
   * Healing an already-healed conversation changes nothing.
   *
   * Callers rely on this: ConversationNormalize heals, edits the list, then
   * heals again rather than reasoning about what its edit broke.
   */
  public function testHealIsIdempotent(): void {
    $once = ToolPairing::heal([
      new ReasonMessage('user', 'hi'),
      new ReasonMessage('assistant', '', [['name' => 'writer', 'args' => [], 'tool_call_id' => 'c1']]),
      new ReasonMessage('tool', 'stray', [], 'ghost'),
    ]);

    $twice = ToolPairing::repair($once);

    $this->assertSame($this->toArrays($once), $this->toArrays($twice->getMessages()));
    $this->assertSame(0, $twice->getDroppedCount());
  }

  /**
   * A re-declared tool_call id is dropped from the later turn.
   *
   * A double-persisted assistant turn declares the same id twice. The first
   * pass sees the id as answered as a whole, so without this drop the later
   * declaration would sit unanswered forever — a provider rejects it, and a
   * re-run changes nothing since per-id bookkeeping says all is answered.
   */
  public function testReDeclaredCallIdIsDroppedFromTheLaterTurn(): void {
    $call = ['name' => 'writer', 'args' => [], 'tool_call_id' => 'c9'];
    $result = ToolPairing::repair([
      new ReasonMessage('assistant', '', [$call]),
      new ReasonMessage('assistant', '', [$call]),
    ]);
    $healed = $this->toArrays($result->getMessages());

    $this->assertCount(2, $healed, 'The emptied duplicate turn is gone.');
    $this->assertSame('assistant', $healed[0]['role']);
    $this->assertSame('tool', $healed[1]['role']);
    $this->assertSame('c9', $healed[1]['tool_call_id']);
    // The duplicate call and the turn it emptied.
    $this->assertSame(2, $result->getDroppedCount());
  }

  /**
   * A re-declaration of an ALREADY-ANSWERED id is dropped, prose kept.
   */
  public function testReDeclaredAnsweredIdIsDroppedKeepingTheTurnsProse(): void {
    $call = ['name' => 'writer', 'args' => [], 'tool_call_id' => 'c9'];
    $result = ToolPairing::repair([
      new ReasonMessage('assistant', '', [$call]),
      new ReasonMessage('tool', 'done', [], 'c9'),
      new ReasonMessage('assistant', 'thinking aloud', [$call]),
    ]);
    $healed = $this->toArrays($result->getMessages());

    $this->assertCount(3, $healed);
    $this->assertSame('thinking aloud', $healed[2]['content']);
    $this->assertArrayNotHasKey('tool_calls', $healed[2]);
    $this->assertSame(1, $result->getDroppedCount());

    $again = ToolPairing::repair($result->getMessages());
    $this->assertSame($healed, $this->toArrays($again->getMessages()));
    $this->assertSame(0, $again->getDroppedCount());
  }

}
