<?php

declare(strict_types=1);

namespace Drupal\flowdrop\DTO\Reason;

/**
 * The outcome of a {@see ToolPairing} repair pass.
 *
 * {@see ToolPairing::heal()} returns only the repaired conversation, which is
 * all a reasoning loop needs. A node that reports observability counters needs
 * the second half of the story too — how many entries the repair threw away —
 * and computing that by mirroring heal()'s decisions elsewhere is exactly the
 * drift this value object exists to prevent: the count comes from the same
 * pass that made the decisions.
 *
 * @api
 */
final class ToolPairingResult {

  /**
   * Constructs a ToolPairingResult.
   *
   * @param array<int, \Drupal\flowdrop\DTO\Reason\ReasonMessage> $messages
   *   The repaired conversation.
   * @param int $droppedCount
   *   How many entries the repair dropped: id-less tool calls, assistant turns
   *   left with neither prose nor a usable call, and orphan/duplicate tool
   *   results. Synthesized "interrupted" results are additions, not drops, and
   *   never count here.
   */
  public function __construct(
    private readonly array $messages,
    private readonly int $droppedCount,
  ) {}

  /**
   * The repaired conversation.
   *
   * @return array<int, \Drupal\flowdrop\DTO\Reason\ReasonMessage>
   *   The messages, tool pairing repaired.
   */
  public function getMessages(): array {
    return $this->messages;
  }

  /**
   * How many entries the repair dropped.
   *
   * @return int
   *   The drop count.
   */
  public function getDroppedCount(): int {
    return $this->droppedCount;
  }

}
