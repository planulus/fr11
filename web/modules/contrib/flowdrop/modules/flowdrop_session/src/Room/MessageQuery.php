<?php

declare(strict_types=1);

namespace Drupal\flowdrop_session\Room;

use Drupal\flowdrop_session\Constants\MessageRole;
use Drupal\flowdrop_session\Constants\Origin;

/**
 * A bounded read of a room's messages.
 *
 * The only input RoomReaderInterface takes. Every query has a window and a
 * hard cap: pick the window with a named constructor, then narrow it.
 *
 * - latest(N): the newest N rows.
 * - earliest(N): the oldest N rows.
 * - afterSequence(S, N): up to N rows with a sequence number above S, the
 *   oldest first (tailing; "since the last one I saw"). The same as
 *   earliest(N)->above(S).
 * - page(N, B): the newest N rows below sequence B, or the newest N when B
 *   is NULL (scrolling back through history).
 *
 * above(S) adds a lower sequence bound to any window, so latest(N)->above(S)
 * is "the newest N rows, but none at or below S".
 *
 * Rows come back ascending by sequence number unless ascending(FALSE) asks
 * for newest first; the window itself does not change with the order.
 *
 * @code
 * // The last ten rows a conversation buffer should see.
 * $reader->read($room, MessageQuery::latest(10)
 *   ->roles(MessageRole::USER, MessageRole::ASSISTANT)
 *   ->origins(Origin::User, Origin::Workflow));
 * @endcode
 *
 * Immutable: every modifier returns a new query.
 *
 * @internal Promoted to @api once a second consumer has used it unchanged
 *   for a minor.
 */
final class MessageQuery {

  /**
   * The largest number of rows one query may return.
   */
  public const int MAX_LIMIT = 500;

  /**
   * Window: the newest rows.
   */
  private const string WINDOW_LATEST = 'latest';

  /**
   * Window: the oldest rows.
   */
  private const string WINDOW_EARLIEST = 'earliest';

  /**
   * Window: the newest rows before a sequence number.
   */
  private const string WINDOW_BEFORE = 'before';

  /**
   * The roles to include; empty for all.
   *
   * @var list<string>
   */
  private array $roles = [];

  /**
   * The origins to include; empty for all.
   *
   * @var list<\Drupal\flowdrop_session\Constants\Origin>
   */
  private array $origins = [];

  /**
   * The pipeline id to restrict to, or NULL.
   */
  private ?string $executionId = NULL;

  /**
   * The exclusive lower sequence bound, or NULL.
   */
  private ?int $above = NULL;

  /**
   * Whether rows come back oldest first.
   */
  private bool $ascending = TRUE;

  /**
   * Constructs a query; use the named constructors.
   *
   * @param string $window
   *   One of the WINDOW_* constants.
   * @param int $limit
   *   The cap, 1 to MAX_LIMIT.
   * @param int|null $anchor
   *   The sequence number the window is anchored on, if any.
   */
  private function __construct(
    private readonly string $window,
    private readonly int $limit,
    private readonly ?int $anchor = NULL,
  ) {
    if ($limit < 1 || $limit > self::MAX_LIMIT) {
      throw new \InvalidArgumentException(sprintf(
        'A message query reads 1 to %d rows; %d asked.',
        self::MAX_LIMIT,
        $limit,
      ));
    }
  }

  /**
   * The newest $limit rows.
   *
   * @param int $limit
   *   The cap, 1 to MAX_LIMIT.
   *
   * @return self
   *   The query.
   */
  public static function latest(int $limit): self {
    return new self(self::WINDOW_LATEST, $limit);
  }

  /**
   * The oldest $limit rows.
   *
   * @param int $limit
   *   The cap, 1 to MAX_LIMIT.
   *
   * @return self
   *   The query.
   */
  public static function earliest(int $limit): self {
    return new self(self::WINDOW_EARLIEST, $limit);
  }

  /**
   * Up to $limit rows with a sequence number above $sequence, oldest first.
   *
   * @param int $sequence
   *   The exclusive lower bound.
   * @param int $limit
   *   The cap, 1 to MAX_LIMIT.
   *
   * @return self
   *   The query.
   */
  public static function afterSequence(int $sequence, int $limit): self {
    return self::earliest($limit)->above($sequence);
  }

  /**
   * The newest $limit rows below $beforeSequence (or overall, when NULL).
   *
   * @param int $limit
   *   The cap, 1 to MAX_LIMIT.
   * @param int|null $beforeSequence
   *   The exclusive upper bound, or NULL for the newest rows.
   *
   * @return self
   *   The query.
   */
  public static function page(int $limit, ?int $beforeSequence = NULL): self {
    return $beforeSequence === NULL
      ? new self(self::WINDOW_LATEST, $limit)
      : new self(self::WINDOW_BEFORE, $limit, $beforeSequence);
  }

  /**
   * Restricts to rows with a sequence number above $sequence.
   *
   * A lower bound on any window: the window is still taken from its own
   * end, among the rows above the bound.
   *
   * @param int $sequence
   *   The exclusive lower bound.
   *
   * @return self
   *   A new query.
   */
  public function above(int $sequence): self {
    $clone = clone $this;
    $clone->above = $sequence;
    return $clone;
  }

  /**
   * Restricts to rows with one of these roles.
   *
   * @param string ...$roles
   *   MessageRole values; none means all.
   *
   * @return self
   *   A new query.
   *
   * @throws \InvalidArgumentException
   *   When a role is not a known one.
   */
  public function roles(string ...$roles): self {
    foreach ($roles as $role) {
      if (!MessageRole::isKnown($role)) {
        throw new \InvalidArgumentException(sprintf('Unknown message role "%s".', $role));
      }
    }
    $clone = clone $this;
    $clone->roles = array_values(array_unique($roles));
    return $clone;
  }

  /**
   * Restricts to rows posted by one of these origins.
   *
   * @param \Drupal\flowdrop_session\Constants\Origin ...$origins
   *   The origins; none means all.
   *
   * @return self
   *   A new query.
   */
  public function origins(Origin ...$origins): self {
    $clone = clone $this;
    $unique = [];
    foreach ($origins as $origin) {
      $unique[$origin->value] = $origin;
    }
    $clone->origins = array_values($unique);
    return $clone;
  }

  /**
   * Restricts to rows stamped with this pipeline (execution) id.
   *
   * @param string $pipelineId
   *   The pipeline id.
   *
   * @return self
   *   A new query.
   */
  public function execution(string $pipelineId): self {
    $clone = clone $this;
    $clone->executionId = $pipelineId;
    return $clone;
  }

  /**
   * Chooses the order rows come back in; the window does not change.
   *
   * @param bool $ascending
   *   TRUE for oldest first (the default), FALSE for newest first.
   *
   * @return self
   *   A new query.
   */
  public function ascending(bool $ascending = TRUE): self {
    $clone = clone $this;
    $clone->ascending = $ascending;
    return $clone;
  }

  /**
   * The cap.
   *
   * @return int
   *   1 to MAX_LIMIT.
   */
  public function getLimit(): int {
    return $this->limit;
  }

  /**
   * The exclusive lower sequence bound, if the query has one.
   *
   * @return int|null
   *   The bound, or NULL.
   */
  public function getAfterSequence(): ?int {
    return $this->above;
  }

  /**
   * The exclusive upper sequence bound, if the window has one.
   *
   * @return int|null
   *   The bound, or NULL.
   */
  public function getBeforeSequence(): ?int {
    return $this->window === self::WINDOW_BEFORE ? $this->anchor : NULL;
  }

  /**
   * Whether the window is taken from the newest end.
   *
   * @return bool
   *   TRUE for latest() and page(); FALSE for earliest() and
   *   afterSequence().
   */
  public function takesNewest(): bool {
    return $this->window !== self::WINDOW_EARLIEST;
  }

  /**
   * The roles to include.
   *
   * @return list<string>
   *   MessageRole values; empty for all.
   */
  public function getRoles(): array {
    return $this->roles;
  }

  /**
   * The origins to include.
   *
   * @return list<\Drupal\flowdrop_session\Constants\Origin>
   *   The origins; empty for all.
   */
  public function getOrigins(): array {
    return $this->origins;
  }

  /**
   * The pipeline id to restrict to.
   *
   * @return string|null
   *   The pipeline id, or NULL for every execution.
   */
  public function getExecutionId(): ?string {
    return $this->executionId;
  }

  /**
   * Whether rows come back oldest first.
   *
   * @return bool
   *   TRUE for ascending order.
   */
  public function isAscending(): bool {
    return $this->ascending;
  }

}
