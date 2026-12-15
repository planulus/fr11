<?php

declare(strict_types=1);

namespace Drupal\flowdrop_session\Turn;

use Drupal\flowdrop_session\Turn\Filler\HistoryFiller;
use Drupal\flowdrop_workflow\Enum\InterfaceTurn;
use Drupal\flowdrop_workflow\Utility\WorkflowTurnPorts;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;

/**
 * Where one workflow's chat turn puts the message and finds the replies.
 *
 * Resolved per session and workflow by TurnBindingResolverInterface: the
 * workflow's Playground settings when flowdrop_playground stores some, the
 * deprecated interface `turn` annotations otherwise, and nothing at all when
 * neither is there. Nothing is ever guessed from node types or ids: a
 * workflow nobody set up has no chat (`source: none`) and a turn on it is
 * form-only.
 *
 * Inputs are interface-entry shaped (`name`, `node_id`, `port`, `turn`,
 * `meta`) so each one goes to TurnPortFillerInterface::fill() unchanged;
 * a `history` entry carries its window as `meta.limit`. Replies name a node
 * port; `name` is the interface output entry on that port when there is one,
 * and `meta.display` says how a viewer renders the row.
 *
 * @internal
 */
final class TurnBinding {

  /**
   * Bound by the workflow's stored Playground settings.
   */
  public const string SOURCE_SETTINGS = 'settings';

  /**
   * Bound by the deprecated `turn` annotations on the workflow interface.
   */
  public const string SOURCE_INTERFACE_TURN = 'interface_turn';

  /**
   * Not bound: the workflow has no chat.
   */
  public const string SOURCE_NONE = 'none';

  /**
   * Constructs a binding.
   *
   * @param array<string, array{name: string, node_id: string, port: string, turn: string, meta?: array<string, mixed>}> $inputs
   *   The bound input entries, keyed by their `turn` value (`message`,
   *   `history`, `session_id`, `message_id`).
   * @param list<array{node_id: string, port: string, name?: string, meta?: array<string, mixed>}> $replies
   *   The node ports whose values become assistant rows, in order.
   * @param bool $subWorkflowReplies
   *   Whether children running in this workflow's session post their own
   *   replies (as their own binding names them).
   * @param self::SOURCE_* $source
   *   Where the binding came from.
   */
  public function __construct(
    public readonly array $inputs,
    public readonly array $replies,
    public readonly bool $subWorkflowReplies,
    public readonly string $source,
  ) {}

  /**
   * The binding of a workflow without chat.
   *
   * @return self
   *   An empty binding, `source: none`.
   */
  public static function none(): self {
    return new self([], [], FALSE, self::SOURCE_NONE);
  }

  /**
   * The binding the deprecated interface `turn` annotations declare.
   *
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow.
   *
   * @return self
   *   The declared binding, or none() when the interface declares no turn
   *   port.
   */
  public static function fromInterfaceTurn(WorkflowDefinitionInterface $workflow): self {
    if (!WorkflowTurnPorts::declaresAny($workflow)) {
      return self::none();
    }
    $inputs = [];
    foreach (WorkflowTurnPorts::inputs($workflow) as $turn => $entry) {
      $inputs[$turn] = ['turn' => $turn] + $entry;
    }
    $replies = [];
    foreach (WorkflowTurnPorts::replies($workflow) as $entry) {
      $reply = ['node_id' => $entry['node_id'], 'port' => $entry['port'], 'name' => $entry['name']];
      if (isset($entry['meta'])) {
        $reply['meta'] = $entry['meta'];
      }
      $replies[] = $reply;
    }
    return new self($inputs, $replies, FALSE, self::SOURCE_INTERFACE_TURN);
  }

  /**
   * The entry the person's message fills, or NULL.
   *
   * @return array{name: string, node_id: string, port: string, turn: string, meta?: array<string, mixed>}|null
   *   The `message` entry.
   */
  public function message(): ?array {
    return $this->inputs[InterfaceTurn::Message->value] ?? NULL;
  }

  /**
   * Whether a turn's message has somewhere to go.
   *
   * @return bool
   *   TRUE when a `message` input is bound.
   */
  public function hasMessage(): bool {
    return $this->message() !== NULL;
  }

  /**
   * Whether the workflow has no chat at all.
   *
   * @return bool
   *   TRUE for `source: none`.
   */
  public function isNone(): bool {
    return $this->source === self::SOURCE_NONE;
  }

  /**
   * Whether a message has somewhere to go but nothing prints.
   *
   * @return bool
   *   TRUE when a `message` input is bound and no reply is.
   */
  public function isHalfSet(): bool {
    return $this->hasMessage() && $this->replies === [];
  }

  /**
   * The binding as the client reads it.
   *
   * @return array{message: string|null, history: array{input: string, limit: int}|null, session_id: string|null, message_id: string|null, replies: list<array{node_id: string, port: string}>, sub_workflow_replies: bool, source: string}
   *   Inputs by interface entry name, replies by node port.
   */
  public function toArray(): array {
    $history = $this->inputs[InterfaceTurn::History->value] ?? NULL;
    return [
      'message' => $this->message()['name'] ?? NULL,
      'history' => $history === NULL ? NULL : [
        'input' => $history['name'],
        'limit' => HistoryFiller::limit($history),
      ],
      'session_id' => ($this->inputs[InterfaceTurn::SessionId->value] ?? NULL)['name'] ?? NULL,
      'message_id' => ($this->inputs[InterfaceTurn::MessageId->value] ?? NULL)['name'] ?? NULL,
      'replies' => array_map(
        static fn (array $reply): array => ['node_id' => $reply['node_id'], 'port' => $reply['port']],
        $this->replies,
      ),
      'sub_workflow_replies' => $this->subWorkflowReplies,
      'source' => $this->source,
    ];
  }

}
