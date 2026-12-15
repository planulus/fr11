<?php

declare(strict_types=1);

namespace Drupal\flowdrop\Enum;

/**
 * The port lane vocabulary: what a port handle is, and what it may connect to.
 *
 * This is NOT the JSON Schema `type` vocabulary, and confusing the two is the
 * defect this enum exists to prevent. A property schema declares two separate
 * things:
 *
 * - `type` — a JSON Schema keyword. Closed at seven values by the standard
 *   (`string`, `number`, `integer`, `boolean`, `null`, `object`, `array`), and
 *   pinned by the `SchemaTypeName` alias on
 *   {@see \Drupal\flowdrop_node_type\Service\NodeMetadataResolver}. It
 *   describes the SHAPE OF THE VALUE.
 * - the lane, this enum — ours, ~25 members, growing per feature. It decides
 *   the handle's colour and WHAT THE PORT MAY CONNECT TO.
 *
 * The two vocabularies overlap on `string`, `number`, `boolean` and `array`,
 * which is exactly why a lane name written into `type` looked correct and
 * shipped five wrong ports: `type: 'json'` and `type: 'any'` are lane names
 * with no JSON Schema meaning, and the schema→lane map answered the miss with
 * `string`. See the issue for the full trace.
 *
 * A lane is normally DERIVED from the schema, never hand-written — see
 * `NodeMetadataResolver::mapSchemaTypeToDataType()`. Declare one explicitly
 * with `x-data-type` only when the schema cannot express it: `Messages` is the
 * standing example, a conversation list whose JSON Schema type is merely
 * `array`.
 *
 * ## This is the SHIPPED set, not a ceiling
 *
 * The served payload — not this enum — is the vocabulary (SCH-41). It composes
 * these lanes with every declared port SHAPE (a named JSON Schema, added by a
 * module's `config/install` or by a site builder) and with the site's
 * `flowdrop_node_type.port_config` overlay (SCH-10.a). A lane absent from this
 * enum is therefore not necessarily invalid — it is merely not one FlowDrop
 * ships. Never reject a lane on the grounds that `tryFrom()` returned NULL:
 * ask the port-configuration service whether the payload declares it. An
 * unknown lane in the editor is compatible with nothing, which is the failure
 * this whole coupling exists to avoid.
 *
 * @see \Drupal\flowdrop_node_type\Service\PortConfigurationInterface::hasLane()
 * @see \Drupal\flowdrop_node_type\Service\NodeMetadataResolver::mapSchemaTypeToDataType()
 * @see \Drupal\flowdrop_node_type\Service\PortShapeRegistry
 *
 * @api
 */
enum PortDataType: string {

  // Basic.
  case Mixed = 'mixed';
  case StringType = 'string';
  case Number = 'number';
  case Boolean = 'boolean';

  // Collections.
  case ArrayType = 'array';
  case StringArray = 'string[]';
  case NumberArray = 'number[]';
  case BooleanArray = 'boolean[]';
  case JsonArray = 'json[]';
  case FileArray = 'file[]';
  case ImageArray = 'image[]';

  // Complex.
  case Json = 'json';
  case Messages = 'messages';

  // Media and files.
  case File = 'file';
  case Image = 'image';
  case Audio = 'audio';
  case Video = 'video';

  // Special.
  case Url = 'url';
  case Email = 'email';

  // Temporal.
  case Date = 'date';
  case DateTime = 'datetime';
  case Time = 'time';

  // Control — not data. The edge itself is the message.
  case Trigger = 'trigger';
  case Tool = 'tool';

  /**
   * The lane a port lands in when its schema declares no shape.
   *
   * There used to be TWO spellings of "this port constrains nothing" —
   * `any`, worn by the loopback ports, and `mixed`, worn by every ordinary
   * unconstrained data port — and they did not behave alike: the served
   * payload built a rule into `any` from every other lane and built nothing
   * at all for `mixed`, so a `mixed` port refused a `string` wire while an
   * `any` port accepted one. `any` is gone; `Mixed` is the single spelling,
   * and {@see self::CONTROL_SINK} is its control-side twin, wired to it by
   * an alias in the served payload so the two are genuinely one idea.
   *
   * It is `Mixed` rather than `Trigger` because an undeclared port still
   * CARRIES A VALUE — `carriesValue()` must stay TRUE or the editor stops
   * offering it as an author-pickable port type.
   */
  public const SINK = self::Mixed;

  /**
   * The control-side sink: what a signal-only port accepts.
   *
   * Loopback and trigger inputs are the same thing — a control sink with no
   * shape — and the loopback port carried a lane of its own only because
   * nobody had said out loud that they were the same. Everything may flow
   * into this lane except {@see self::Tool}: a capability wire into a
   * control port says nothing.
   */
  public const CONTROL_SINK = self::Trigger;

  /**
   * Every shipped lane id.
   *
   * @return list<string>
   *   The backing value of every case, in declaration order.
   */
  public static function values(): array {
    return array_map(
      static fn(self $case): string => $case->value,
      self::cases(),
    );
  }

  /**
   * Whether an id names a lane FlowDrop ships.
   *
   * Answers "is this one of ours", not "is this valid" — a site's own lane is
   * valid and returns FALSE. Read the class docblock before using this to
   * reject anything.
   *
   * @param string $id
   *   The lane id to test.
   *
   * @return bool
   *   TRUE when the id names a shipped lane.
   */
  public static function isShipped(string $id): bool {
    return self::tryFrom($id) !== NULL;
  }

  /**
   * The lane a JSON Schema `type` alone lands a port in.
   *
   * This is the DERIVED half of lane resolution, and only that half: it maps
   * the seven JSON Schema words onto lanes and knows nothing about an
   * explicit `x-data-type` declaration, which may name a lane this enum has
   * never heard of and can only be judged against the served payload
   * (SCH-41). Callers that have a declaration to honour resolve it first and
   * fall back here; {@see \Drupal\flowdrop_node_type\Service\NodeMetadataResolver::mapSchemaTypeToDataType()}
   * is that composition, and this method exists so the mapping itself is
   * written once rather than restated by every reader of a stored fragment.
   *
   * An absent `type` is not a string port (SCH-35) and a `null`-only port
   * constrains nothing worth colouring: both land in {@see self::SINK}, as
   * does any word outside the seven — which is what a pre-SCH-34 snapshot
   * may still hold.
   *
   * @param string|null $schemaType
   *   A single normalised JSON Schema type word, or NULL when the fragment
   *   declares none.
   *
   * @return string
   *   The lane id.
   */
  public static function fromSchemaType(?string $schemaType): string {
    return match ($schemaType) {
      'string' => self::StringType->value,
      'number', 'integer' => self::Number->value,
      'boolean' => self::Boolean->value,
      'array' => self::ArrayType->value,
      'object' => self::Json->value,
      default => self::SINK->value,
    };
  }

  /**
   * Whether this lane carries a value at all.
   *
   * Trigger and tool ports wire a signal and a capability respectively; the
   * edge is the message and there is no payload. They are served with
   * `enabled` FALSE so the editor builds compatibility for them but never
   * offers them as an author-pickable port type.
   *
   * @return bool
   *   FALSE for the control lanes, TRUE for every data lane.
   */
  public function carriesValue(): bool {
    return match ($this) {
      self::Trigger, self::Tool => FALSE,
      default => TRUE,
    };
  }

}
