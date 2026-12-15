<?php

declare(strict_types=1);

namespace Drupal\flowdrop_session\Turn\Filler;

use Drupal\flowdrop_session\Constants\MessageRole;
use Drupal\flowdrop_session\Constants\Origin;
use Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface;
use Drupal\flowdrop_session\Room\MessageQuery;
use Drupal\flowdrop_session\Room\RoomReaderInterface;
use Drupal\flowdrop_session\Turn\TurnPortContext;
use Drupal\flowdrop_session\Turn\TurnPortFillerInterface;
use Drupal\flowdrop_workflow\Enum\InterfaceTurn;

/**
 * Fills the `history` port with the conversation so far.
 *
 * One bounded read of the room: the newest `meta.limit` rows (default
 * InterfaceTurn::DEFAULT_HISTORY_LIMIT) that are the conversation, counted
 * after the filter: user and assistant rows that a person or a workflow
 * wrote. Engine rows (a sub-workflow's trigger), console reports
 * (`origin: playground`) and interrupt questions are not the conversation.
 * The turn's own message is the newest row and is included, as it always
 * was. Each item is `{role, content, timestamp}`, oldest first.
 *
 * @internal
 */
final class HistoryFiller implements TurnPortFillerInterface {

  /**
   * Constructs the filler.
   *
   * @param \Drupal\flowdrop_session\Room\RoomReaderInterface $roomReader
   *   Reads the room.
   */
  public function __construct(
    private readonly RoomReaderInterface $roomReader,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function turn(): string {
    return InterfaceTurn::History->value;
  }

  /**
   * {@inheritdoc}
   */
  public function fill(array $entry, TurnPortContext $context): mixed {
    $rows = $this->roomReader->read(
      $context->room,
      MessageQuery::latest(self::limit($entry))
        ->roles(MessageRole::USER, MessageRole::ASSISTANT)
        ->origins(Origin::User, Origin::Workflow),
    );
    return array_map(static fn (FlowDropSessionMessageInterface $row): array => [
      'role' => $row->getRole(),
      'content' => $row->getContent(),
      'timestamp' => $row->getTimestamp(),
    ], $rows);
  }

  /**
   * The window size an entry asks for.
   *
   * @param array<string, mixed> $entry
   *   The interface entry.
   *
   * @return int
   *   `meta.limit` when it is a positive integer (or an integer string),
   *   capped at MessageQuery::MAX_LIMIT; the default otherwise.
   */
  public static function limit(array $entry): int {
    $meta = $entry['meta'] ?? NULL;
    $raw = is_array($meta) ? ($meta[InterfaceTurn::META_LIMIT] ?? NULL) : NULL;
    if (is_string($raw) && ctype_digit($raw)) {
      $raw = (int) $raw;
    }
    if (!is_int($raw) || $raw < 1) {
      return InterfaceTurn::DEFAULT_HISTORY_LIMIT;
    }
    return min($raw, MessageQuery::MAX_LIMIT);
  }

}
