<?php

declare(strict_types=1);

namespace Drupal\flowdrop_session\Room;

use Drupal\flowdrop_session\Constants\Display;
use Drupal\flowdrop_session\Constants\MessageRole;
use Drupal\flowdrop_session\Constants\MessageStatus;
use Drupal\flowdrop_session\Constants\Origin;

/**
 * A message about to be posted to a room (a session).
 *
 * The only input RoomWriterInterface::post() takes. Every row carries three
 * axes, each stated by the writer: `role` (who spoke, conversationally),
 * Origin (which component posted it) and Display (how a viewer should
 * render it). Linking (node, execution, reply-to) and the processing status
 * are part of the draft too, so a row is written whole in one save instead
 * of created and then patched.
 *
 * Immutable: every modifier returns a new draft.
 *
 * Policy that used to be welded to the role verbs lives here as defaults,
 * not in the writer:
 * - Status, when the writer states none: Pending for a user row (it is
 *   waiting to be processed), Completed for everything else.
 * - Origin, when the writer states none: Origin::defaultForRole().
 * The writer never derives either from metadata, and never stamps the
 * acting user's name: the door that knows the user does that, as metadata.
 *
 * @code
 * $writer->post($room, MessageDraft::assistant($reply)
 *   ->from(Origin::Workflow)
 *   ->node($nodeId)
 *   ->execution($pipelineId)
 *   ->replyTo($userMessageId));
 *
 * $writer->post($room, MessageDraft::system($question)
 *   ->from(Origin::Interrupt)
 *   ->status(MessageStatus::Pending)
 *   ->meta($presentation));
 * @endcode
 *
 * @internal Promoted to @api once a second consumer has used it unchanged
 *   for a minor.
 */
final class MessageDraft {

  /**
   * The origin the writer stated, or NULL for the role default.
   */
  private ?Origin $origin = NULL;

  /**
   * The display hint.
   */
  private Display $display = Display::Default;

  /**
   * The workflow node the row relates to.
   */
  private ?string $nodeId = NULL;

  /**
   * The pipeline (execution) the row belongs to.
   */
  private ?string $executionId = NULL;

  /**
   * The message this row answers.
   */
  private ?int $replyTo = NULL;

  /**
   * The status the writer stated, or NULL for the role default.
   */
  private ?MessageStatus $status = NULL;

  /**
   * Free-form metadata. Never policy.
   *
   * @var array<string, mixed>
   */
  private array $metadata = [];

  /**
   * Constructs a draft; use the named constructors.
   *
   * @param string $role
   *   A MessageRole value.
   * @param string $content
   *   The message content.
   */
  private function __construct(
    private readonly string $role,
    private readonly string $content,
  ) {}

  /**
   * A row a person wrote.
   *
   * @param string $content
   *   The message content.
   *
   * @return self
   *   The draft.
   */
  public static function user(string $content): self {
    return new self(MessageRole::USER, $content);
  }

  /**
   * A reply.
   *
   * @param string $content
   *   The message content.
   *
   * @return self
   *   The draft.
   */
  public static function assistant(string $content): self {
    return new self(MessageRole::ASSISTANT, $content);
  }

  /**
   * A system row: notices, failures, interrupt questions.
   *
   * @param string $content
   *   The message content.
   *
   * @return self
   *   The draft.
   */
  public static function system(string $content): self {
    return new self(MessageRole::SYSTEM, $content);
  }

  /**
   * A per-node execution log row.
   *
   * @param string $content
   *   The message content.
   *
   * @return self
   *   The draft.
   */
  public static function log(string $content): self {
    return new self(MessageRole::LOG, $content);
  }

  /**
   * A draft for a role given as a string.
   *
   * @param string $role
   *   One of MessageRole::ALL.
   * @param string $content
   *   The message content.
   *
   * @return self
   *   The draft.
   *
   * @throws \InvalidArgumentException
   *   When the role is not a known one.
   */
  public static function forRole(string $role, string $content): self {
    if (!MessageRole::isKnown($role)) {
      throw new \InvalidArgumentException(sprintf(
        'Unknown message role "%s"; expected one of: %s.',
        $role,
        implode(', ', MessageRole::ALL),
      ));
    }
    return new self($role, $content);
  }

  /**
   * Which component posts the row.
   *
   * @param \Drupal\flowdrop_session\Constants\Origin $origin
   *   The origin.
   *
   * @return self
   *   A new draft.
   */
  public function from(Origin $origin): self {
    $clone = clone $this;
    $clone->origin = $origin;
    return $clone;
  }

  /**
   * How a viewer should render the row.
   *
   * @param \Drupal\flowdrop_session\Constants\Display $display
   *   The display hint; Display::Default writes none.
   *
   * @return self
   *   A new draft.
   */
  public function display(Display $display): self {
    $clone = clone $this;
    $clone->display = $display;
    return $clone;
  }

  /**
   * The workflow node the row relates to.
   *
   * @param string|null $nodeId
   *   The node instance id, or NULL.
   *
   * @return self
   *   A new draft.
   */
  public function node(?string $nodeId): self {
    $clone = clone $this;
    $clone->nodeId = $nodeId === '' ? NULL : $nodeId;
    return $clone;
  }

  /**
   * The pipeline (execution) the row belongs to.
   *
   * @param string|null $pipelineId
   *   The pipeline id, or NULL.
   *
   * @return self
   *   A new draft.
   */
  public function execution(?string $pipelineId): self {
    $clone = clone $this;
    $clone->executionId = $pipelineId === '' ? NULL : $pipelineId;
    return $clone;
  }

  /**
   * The message this row answers.
   *
   * @param int|null $messageId
   *   The parent message entity id, or NULL.
   *
   * @return self
   *   A new draft.
   */
  public function replyTo(?int $messageId): self {
    $clone = clone $this;
    $clone->replyTo = $messageId;
    return $clone;
  }

  /**
   * The row's initial processing status, overriding the role default.
   *
   * @param \Drupal\flowdrop_session\Constants\MessageStatus $status
   *   The status.
   *
   * @return self
   *   A new draft.
   */
  public function status(MessageStatus $status): self {
    $clone = clone $this;
    $clone->status = $status;
    return $clone;
  }

  /**
   * Free-form metadata; replaces whatever was set before.
   *
   * Metadata is data for readers, never policy: nothing in the writer reads
   * a key out of it to decide status or origin.
   *
   * @param array<string, mixed> $metadata
   *   The metadata.
   *
   * @return self
   *   A new draft.
   */
  public function meta(array $metadata): self {
    $clone = clone $this;
    $clone->metadata = $metadata;
    return $clone;
  }

  /**
   * The role.
   *
   * @return string
   *   One of MessageRole::ALL.
   */
  public function getRole(): string {
    return $this->role;
  }

  /**
   * The content.
   *
   * @return string
   *   The message content.
   */
  public function getContent(): string {
    return $this->content;
  }

  /**
   * The origin: as stated, or the role default.
   *
   * @return \Drupal\flowdrop_session\Constants\Origin
   *   The origin.
   */
  public function getOrigin(): Origin {
    return $this->origin ?? Origin::defaultForRole($this->role);
  }

  /**
   * The display hint.
   *
   * @return \Drupal\flowdrop_session\Constants\Display
   *   The display hint.
   */
  public function getDisplay(): Display {
    return $this->display;
  }

  /**
   * The node id.
   *
   * @return string|null
   *   The node instance id, or NULL.
   */
  public function getNodeId(): ?string {
    return $this->nodeId;
  }

  /**
   * The execution id.
   *
   * @return string|null
   *   The pipeline id, or NULL.
   */
  public function getExecutionId(): ?string {
    return $this->executionId;
  }

  /**
   * The id of the message this row answers.
   *
   * @return int|null
   *   The parent message id, or NULL.
   */
  public function getReplyTo(): ?int {
    return $this->replyTo;
  }

  /**
   * The status: as stated, or the role default.
   *
   * @return \Drupal\flowdrop_session\Constants\MessageStatus
   *   Pending for a user row, Completed otherwise, unless stated.
   */
  public function getStatus(): MessageStatus {
    return $this->status
      ?? ($this->role === MessageRole::USER ? MessageStatus::Pending : MessageStatus::Completed);
  }

  /**
   * The metadata.
   *
   * @return array<string, mixed>
   *   The free-form metadata.
   */
  public function getMetadata(): array {
    return $this->metadata;
  }

}
