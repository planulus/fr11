<?php

declare(strict_types=1);

namespace Drupal\flowdrop_session\Room;

use Drupal\Component\Serialization\Json;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\flowdrop_session\Constants\Display;
use Drupal\flowdrop_session\Constants\MessageAnnotation;
use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface;

/**
 * Entity-backed room writer: one draft, one row, one save.
 *
 * @internal This class is not part of the public API and may change without
 *   notice. Depend on RoomWriterInterface.
 */
final class RoomWriter implements RoomWriterInterface {

  /**
   * Constructs a RoomWriter.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\Core\Database\Connection $database
   *   The database connection.
   */
  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly Connection $database,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function post(FlowDropSessionInterface $room, MessageDraft $draft): FlowDropSessionMessageInterface {
    return $this->write($room, $draft, NULL);
  }

  /**
   * Posts a draft at a sequence number the caller chose.
   *
   * Only for the deprecated role verbs on SessionService, whose callers
   * could pin the number through `metadata.sequence_number`. Everything
   * else lets the writer number the row.
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionInterface $room
   *   The session.
   * @param \Drupal\flowdrop_session\Room\MessageDraft $draft
   *   The row.
   * @param int|null $sequenceNumber
   *   The sequence number, or NULL to adopt the entity id.
   *
   * @return \Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface
   *   The saved message.
   *
   * @throws \Drupal\Core\Entity\EntityStorageException
   *   If the row cannot be saved.
   *
   * @internal
   */
  public function postAtSequence(FlowDropSessionInterface $room, MessageDraft $draft, ?int $sequenceNumber): FlowDropSessionMessageInterface {
    return $this->write($room, $draft, $sequenceNumber);
  }

  /**
   * Persists a draft in one entity save.
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionInterface $room
   *   The session.
   * @param \Drupal\flowdrop_session\Room\MessageDraft $draft
   *   The row.
   * @param int|null $pinnedSequence
   *   A sequence number to use instead of the entity id (legacy callers).
   *
   * @return \Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface
   *   The saved message.
   *
   * @throws \Drupal\Core\Entity\EntityStorageException
   *   If the entity cannot be saved.
   */
  private function write(FlowDropSessionInterface $room, MessageDraft $draft, ?int $pinnedSequence): FlowDropSessionMessageInterface {
    $metadata = $draft->getMetadata();
    if ($draft->getDisplay() !== Display::Default) {
      $metadata[MessageAnnotation::METADATA_KEY_DISPLAY] = $draft->getDisplay()->value;
    }
    // Encode metadata as JSON string - the field is string_long type.
    $metadataJson = $metadata !== [] ? Json::encode($metadata) : '{}';

    $values = [
      'session_id' => $room->id(),
      'role' => $draft->getRole(),
      'content' => $draft->getContent(),
      'node_id' => $draft->getNodeId(),
      'metadata' => $metadataJson,
      'status' => $draft->getStatus()->value,
      'origin' => $draft->getOrigin()->value,
      'execution_id' => $draft->getExecutionId(),
    ];
    if ($draft->getReplyTo() !== NULL) {
      $values['parent_message_id'] = ['target_id' => $draft->getReplyTo()];
    }

    // The entity's auto-increment id is the monotonic per-session ordering
    // signal. Reusing it as sequence_number means concurrent writers (a
    // user typing while a sub-pipeline fires on the same session, async
    // cron, etc.) can never collide on a value — InnoDB's AUTO_INCREMENT is
    // already serialized at the storage layer. Saves one round-trip vs.
    // SELECT MAX FOR UPDATE + INSERT, and removes the lock contention that
    // approach would create on a busy session.
    //
    // The transaction wraps INSERT and the sequence-stamp UPDATE so a
    // concurrent reader never observes the brief gap where sequence_number
    // still has the field default of 0. A nested startTransaction() folds
    // into a savepoint when the caller already opened one.
    $transaction = $this->database->startTransaction();
    try {
      $message = $this->entityTypeManager->getStorage('flowdrop_session_message')->create($values);
      if (!$message instanceof FlowDropSessionMessageInterface) {
        throw new \LogicException('The flowdrop_session_message storage created something that is not a session message.');
      }
      $message->save();

      $sequenceNumber = $pinnedSequence ?? (int) $message->id();
      // Content entities with SQL storage always define a base table.
      $this->database->update((string) $message->getEntityType()->getBaseTable())
        ->fields(['sequence_number' => $sequenceNumber])
        ->condition('id', $message->id())
        ->execute();
      $message->setSequenceNumber($sequenceNumber);

      // Touch the room's changed timestamp.
      $room->save();

      return $message;
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      throw $e;
    }
  }

}
