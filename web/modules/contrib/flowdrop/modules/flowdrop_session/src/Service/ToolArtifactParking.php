<?php

declare(strict_types=1);

namespace Drupal\flowdrop_session\Service;

use Drupal\flowdrop_session\Constants\MessageAnnotation;
use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface;
use Drupal\flowdrop_session\Room\MessageQuery;
use Drupal\flowdrop_session\Room\RoomReaderInterface;
use Drupal\flowdrop_session\Serializer\ToolArtifacts;
use Psr\Log\LoggerInterface;

/**
 * Parks tool artifacts in the carrier's metadata.
 *
 * Parked artifacts live under MessageAnnotation's pending-artifacts key on the
 * carrier; attached ones under the tool-artifacts key of a reply.
 *
 * @internal This class is not part of the public API and may change without
 *   notice. Depend on ToolArtifactParkingInterface.
 */
final class ToolArtifactParking implements ToolArtifactParkingInterface {

  /**
   * Ceiling, in encoded bytes, on one carrier's parked list.
   *
   * The collector bounds one run (512 KB per artifact payload, 50 per run),
   * but stash() accumulates across a PAUSE CHAIN and every resume starts a
   * fresh per-run allowance. 2 MB holds several maximum-size artifacts while
   * keeping the whole serialized metadata row comfortably inside the
   * smallest common MySQL max_allowed_packet.
   */
  public const int MAX_BYTES = 2097152;

  /**
   * Constructs a ToolArtifactParking.
   *
   * @param \Drupal\flowdrop_session\Room\RoomReaderInterface $reader
   *   The room reader, to find a carrier.
   * @param \Psr\Log\LoggerInterface $logger
   *   The flowdrop_session logger channel.
   */
  public function __construct(
    private readonly RoomReaderInterface $reader,
    private readonly LoggerInterface $logger,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function carrier(FlowDropSessionInterface $room, string $executionId): ?FlowDropSessionMessageInterface {
    if ($executionId === '') {
      return NULL;
    }
    $rows = $this->reader->read($room, MessageQuery::earliest(1)->execution($executionId));
    return $rows[0] ?? NULL;
  }

  /**
   * {@inheritdoc}
   *
   * The parked list is bounded by MAX_BYTES: the collector's caps bound one
   * RUN, but every resume gets a fresh per-run allowance, so a chain of
   * pauses would otherwise grow one message's serialized metadata column
   * without limit until the carrier save itself fails against the database's
   * packet ceiling — a turn lost to bookkeeping. Beyond the ceiling the
   * NEWEST entries are dropped with a warning; what is already parked stays.
   */
  public function stash(FlowDropSessionMessageInterface $carrier, array $artifacts): void {
    if ($artifacts === []) {
      return;
    }
    $metadata = $carrier->getMessageMetadata();
    $parked = $metadata[MessageAnnotation::METADATA_KEY_PENDING_TOOL_ARTIFACTS] ?? [];
    $parked = is_array($parked) ? array_values($parked) : [];

    $bytes = 0;
    foreach ($parked as $entry) {
      $encoded = json_encode($entry);
      $bytes += $encoded === FALSE ? 0 : strlen($encoded);
    }
    $dropped = 0;
    foreach (array_values($artifacts) as $entry) {
      $encoded = json_encode($entry);
      if ($encoded === FALSE || $bytes + strlen($encoded) > self::MAX_BYTES) {
        $dropped++;
        continue;
      }
      $bytes += strlen($encoded);
      $parked[] = $entry;
    }
    if ($dropped > 0) {
      $this->logger->warning('Dropped @count pending tool artifact(s) on message @message: the parked list is at its @max byte ceiling.', [
        '@count' => $dropped,
        '@message' => (string) $carrier->id(),
        '@max' => self::MAX_BYTES,
      ]);
    }
    if ($parked === []) {
      return;
    }

    $metadata[MessageAnnotation::METADATA_KEY_PENDING_TOOL_ARTIFACTS] = $parked;
    $carrier->setMessageMetadata($metadata);
    $carrier->save();
  }

  /**
   * {@inheritdoc}
   */
  public function take(FlowDropSessionMessageInterface $carrier): array {
    $metadata = $carrier->getMessageMetadata();
    $parked = $metadata[MessageAnnotation::METADATA_KEY_PENDING_TOOL_ARTIFACTS] ?? NULL;
    if (!is_array($parked) || $parked === []) {
      return [];
    }
    unset($metadata[MessageAnnotation::METADATA_KEY_PENDING_TOOL_ARTIFACTS]);
    $carrier->setMessageMetadata($metadata);
    $carrier->save();

    // Re-use the read-path validator so a hand-edited metadata blob cannot
    // put a malformed entry back into circulation.
    return ToolArtifacts::clean($parked) ?? [];
  }

  /**
   * {@inheritdoc}
   */
  public function forMessage(FlowDropSessionMessageInterface $message): array {
    return ToolArtifacts::clean($message->getMessageMetadata()[MessageAnnotation::METADATA_KEY_TOOL_ARTIFACTS] ?? NULL) ?? [];
  }

}
