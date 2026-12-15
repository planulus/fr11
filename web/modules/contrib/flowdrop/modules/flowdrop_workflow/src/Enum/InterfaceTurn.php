<?php

declare(strict_types=1);

namespace Drupal\flowdrop_workflow\Enum;

use Drupal\flowdrop\Enum\PortDataType;

/**
 * What a workflow interface port is for in a chat turn (`turn`).
 *
 * Stored as the optional `turn` key of a port exposure entry
 * (`input_ports[]` / `output_ports[]`). A port without one plays no part in a
 * turn. The vocabulary is closed: the validator refuses any other value
 * (R15), and a later minor extends it here.
 *
 * Inputs carry at most one entry per value; `reply` is the only output value
 * and is unbounded, so a branching workflow can end each branch in its own
 * reply port.
 *
 * Since 2.7.0 the enum names what a chat turn fills (the vocabulary of
 * TurnPortFillerInterface and of the Playground chat binding); `turn` on
 * workflow interface entries, which used these values as annotations, is
 * deprecated in favour of the workflow's Playground settings.
 *
 * @api
 */
enum InterfaceTurn: string {

  case Message = 'message';
  case History = 'history';
  case SessionId = 'session_id';
  case MessageId = 'message_id';
  case Reply = 'reply';

  /**
   * The `meta` key a `history` entry bounds itself with.
   */
  public const META_LIMIT = 'limit';

  /**
   * How many past messages a `history` port receives when it states none.
   */
  public const DEFAULT_HISTORY_LIMIT = 10;

  /**
   * The exposure side this value belongs on: 'input' or 'output'.
   *
   * @return 'input'|'output'
   *   The side.
   */
  public function side(): string {
    return $this === self::Reply ? 'output' : 'input';
  }

  /**
   * Whether more than one entry may carry this value.
   *
   * @return bool
   *   TRUE for `reply` only.
   */
  public function isUnbounded(): bool {
    return $this === self::Reply;
  }

  /**
   * The one-line description an editor or agent shows for this value.
   *
   * Kept word for word in step with the config schema label and the client
   * library's own copy, so every surface says the same thing.
   *
   * @return string
   *   The description.
   */
  public function description(): string {
    return match ($this) {
      self::Message => "Receives the person's chat message",
      self::History => 'Receives recent user and assistant messages from the session',
      self::SessionId => "Receives the session's ID",
      self::MessageId => "Receives the ID of the person's message",
      self::Reply => "Text the session saves as the assistant's answer",
    };
  }

  /**
   * Whether a port of the given lane can carry this value.
   *
   * `mixed` accepts anything, and a lane outside the shipped vocabulary (a
   * site-defined one) is not judged: only shipped lanes that plainly cannot
   * hold the value are refused. `message` wants a string, `history` a list,
   * the two ids a string or a number; `reply` refuses only the control lanes,
   * which carry no value at all.
   *
   * @param string $lane
   *   The port's lane (data type id), as
   *   NodeMetadataResolver::resolvePortLane() answers it. An empty lane is
   *   not judged.
   *
   * @return bool
   *   TRUE when the lane can carry the value.
   */
  public function acceptsLane(string $lane): bool {
    $shipped = PortDataType::tryFrom($lane);
    if ($shipped === NULL || $shipped === PortDataType::Mixed) {
      return TRUE;
    }
    return match ($this) {
      self::Message => in_array($shipped, [PortDataType::StringType, PortDataType::Url, PortDataType::Email], TRUE),
      self::History => in_array($shipped, [PortDataType::ArrayType, PortDataType::Messages, PortDataType::JsonArray], TRUE),
      self::SessionId, self::MessageId => in_array($shipped, [PortDataType::StringType, PortDataType::Number], TRUE),
      self::Reply => $shipped->carriesValue(),
    };
  }

  /**
   * The values valid on one exposure side, in vocabulary order.
   *
   * @param string $side
   *   The exposure side, 'input' or 'output'.
   *
   * @return list<self>
   *   The values.
   */
  public static function forSide(string $side): array {
    return array_values(array_filter(
      self::cases(),
      static fn(self $turn): bool => $turn->side() === $side,
    ));
  }

}
