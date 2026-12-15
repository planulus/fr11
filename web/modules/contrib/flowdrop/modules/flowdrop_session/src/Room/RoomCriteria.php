<?php

declare(strict_types=1);

namespace Drupal\flowdrop_session\Room;

/**
 * Which rooms (sessions) RoomRepositoryInterface::find() returns.
 *
 * Every find is a page: newest first by creation time, at most MAX_LIMIT
 * rooms. Narrow it by workflow, owner, status or explicit ids.
 *
 * @code
 * $rooms = $repository->find(RoomCriteria::forWorkflow('chat')
 *   ->ownedBy($uid)
 *   ->range(20, 0));
 * @endcode
 *
 * Immutable: every modifier returns a new criteria object.
 *
 * @internal Promoted to @api once a second consumer has used it unchanged
 *   for a minor.
 */
final class RoomCriteria {

  /**
   * The largest page one find may return.
   */
  public const int MAX_LIMIT = 500;

  /**
   * The workflow id to restrict to, or NULL for all.
   */
  private ?string $workflowId = NULL;

  /**
   * The owner's user id to restrict to, or NULL for all.
   */
  private ?int $ownerId = NULL;

  /**
   * The session status to restrict to, or NULL for all.
   */
  private ?string $status = NULL;

  /**
   * Room ids to restrict to, or NULL for all.
   *
   * @var list<int>|null
   */
  private ?array $ids = NULL;

  /**
   * The page size.
   */
  private int $limit = 20;

  /**
   * The page offset.
   */
  private int $offset = 0;

  /**
   * Constructs criteria; use the named constructors.
   */
  private function __construct() {}

  /**
   * Every room, newest first.
   *
   * @return self
   *   The criteria.
   */
  public static function all(): self {
    return new self();
  }

  /**
   * The rooms whose turns run this workflow.
   *
   * @param string $workflowId
   *   The workflow id.
   *
   * @return self
   *   The criteria.
   */
  public static function forWorkflow(string $workflowId): self {
    $criteria = new self();
    $criteria->workflowId = $workflowId;
    return $criteria;
  }

  /**
   * Restricts to rooms owned by this user.
   *
   * @param int|null $uid
   *   The user id, or NULL for every owner.
   *
   * @return self
   *   A new criteria object.
   */
  public function ownedBy(?int $uid): self {
    $clone = clone $this;
    $clone->ownerId = $uid;
    return $clone;
  }

  /**
   * Restricts to rooms in this status.
   *
   * @param string|null $status
   *   A SessionStatus value, or NULL for every status.
   *
   * @return self
   *   A new criteria object.
   */
  public function withStatus(?string $status): self {
    $clone = clone $this;
    $clone->status = $status;
    return $clone;
  }

  /**
   * Restricts to these room ids.
   *
   * An empty list matches no room (it never means "all").
   *
   * @param list<int> $ids
   *   The room (entity) ids.
   *
   * @return self
   *   A new criteria object.
   */
  public function withIds(array $ids): self {
    $clone = clone $this;
    $clone->ids = array_values(array_unique($ids));
    return $clone;
  }

  /**
   * Sets the page.
   *
   * @param int $limit
   *   The page size, 1 to MAX_LIMIT.
   * @param int $offset
   *   The number of rooms to skip, 0 or more.
   *
   * @return self
   *   A new criteria object.
   *
   * @throws \InvalidArgumentException
   *   When the limit or offset is out of range.
   */
  public function range(int $limit, int $offset = 0): self {
    if ($limit < 1 || $limit > self::MAX_LIMIT) {
      throw new \InvalidArgumentException(sprintf('A room page holds 1 to %d rooms; %d asked.', self::MAX_LIMIT, $limit));
    }
    if ($offset < 0) {
      throw new \InvalidArgumentException(sprintf('A room page offset cannot be negative; %d given.', $offset));
    }
    $clone = clone $this;
    $clone->limit = $limit;
    $clone->offset = $offset;
    return $clone;
  }

  /**
   * The workflow id, or NULL for all.
   */
  public function getWorkflowId(): ?string {
    return $this->workflowId;
  }

  /**
   * The owner's user id, or NULL for all.
   */
  public function getOwnerId(): ?int {
    return $this->ownerId;
  }

  /**
   * The status, or NULL for all.
   */
  public function getStatus(): ?string {
    return $this->status;
  }

  /**
   * The room ids, or NULL for all.
   *
   * @return list<int>|null
   *   The ids; an empty list matches none.
   */
  public function getIds(): ?array {
    return $this->ids;
  }

  /**
   * The page size.
   */
  public function getLimit(): int {
    return $this->limit;
  }

  /**
   * The page offset.
   */
  public function getOffset(): int {
    return $this->offset;
  }

}
