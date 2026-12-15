<?php

declare(strict_types=1);

namespace Drupal\flowdrop_node_type\Service;

use Drupal\Core\Config\ConfigFactoryInterface;

/**
 * Builds the served port configuration, and answers what the vocabulary is.
 *
 * This payload is the SINGLE SOURCE OF TRUTH for the lane vocabulary (SCH-41).
 * Three things compose into it, in precedence order:
 *
 * 1. the shipped lanes — `PortDataType`, spelled out here with the colour,
 *    category and description the editor renders;
 * 2. the declared shapes — {@see PortShapeRegistry}, which may add a lane
 *    (`error`) or refine a shipped one (`messages` gains a schema and keeps
 *    its entry);
 * 3. the site's stored `flowdrop_node_type.port_config` overlay, folded over
 *    the result per SCH-10.a.
 *
 * It moved out of NodesController for one reason: the RESOLVER needs it too.
 * `NodeMetadataResolver` has to know whether a declared `x-data-type` names a
 * served lane before it honours it, and asking the enum instead was what made
 * SCH-10.a's promise — a site may add a lane — false in practice: a site could
 * paint a lane no port could ever wear. Two readers of one payload is the
 * whole point; do not grow a second answer to "is this lane served".
 *
 * @internal
 *   This class is not part of the public API and may change without notice.
 */
class PortConfiguration implements PortConfigurationInterface {

  /**
   * The site's port-configuration overlay.
   */
  public const CONFIG_NAME = 'flowdrop_node_type.port_config';

  /**
   * The data type that constrains nothing — the sink.
   *
   * Compatible in BOTH directions: every lane flows into it, and it flows into
   * every lane, because it is worn by outputs as well as inputs. It absorbed
   * the former `any` lane, which was the same idea with a second spelling and
   * a different behaviour — see {@see self::DATA_TYPE_ANY}.
   *
   * {@see \Drupal\flowdrop\Enum\PortDataType::SINK}
   */
  private const DATA_TYPE_MIXED = 'mixed';

  /**
   * The retired sink spelling, served for one release so stale ports connect.
   *
   * DEPRECATED. `any` and `mixed` were one idea with two spellings, and no
   * port FlowDrop ships declares `any` any more — its wearers were the
   * loopback ports, which are control sinks and now say
   * {@see self::DATA_TYPE_TRIGGER}.
   *
   * It stays in the payload, `enabled` FALSE, because the editor builds its
   * compatibility map from this payload ALONE: a lane the payload never
   * declares is compatible with nothing, not even with another port of its
   * own lane. A third-party plugin, a site `port_config` overlay or an fdnpm
   * consumer still saying `any` would therefore have every edge into and out
   * of that port reported incompatible — a silent break, on a lane whose
   * whole job was to accept anything. Serving it disabled keeps those edges
   * drawable while offering nobody a new `any` port.
   *
   * An alias on `mixed` will not do it: the checker's aliases copy the
   * OUTGOING set only (`connections.ts::buildCompatibilityMap`), so a stale
   * `any` INPUT would still refuse a `string` wire. It needs both rule
   * directions, exactly like the lane it aliases.
   *
   * Remove in 3.0.0.
   */
  private const DATA_TYPE_ANY = 'any';

  /**
   * The data type of the reserved trigger ports.
   *
   * NodeMetadataResolver injects a trigger input on every non-start node and a
   * trigger output on every non-terminal node, and the editor gives a gateway's
   * synthesized branch ports this type too. It is a control signal, not a
   * value, so it is served with `enabled` FALSE: the editor's checker builds
   * its compatibility map from every declared type but offers only the enabled
   * ones as author-pickable port types.
   *
   * It is also the CONTROL SINK: every other lane may flow into it. That
   * includes ordinary trigger inputs, not just the loopback ports, and the
   * widening is deliberate — "run B once A has produced X" is a reasonable
   * thing to draw, and the runtime discards the value on a trigger input
   * rather than delivering it. A decision, per SCH-39, not an inference from
   * the rule.
   */
  private const DATA_TYPE_TRIGGER = 'trigger';

  /**
   * The data type of tool ports.
   *
   * Carried by the reserved tool output NodeMetadataResolver injects on
   * tool-exposed node types, and by the tool ports Reason, ToolBox, ToolCaller
   * and ToolInvoke declare themselves. Served disabled, like
   * {@see self::DATA_TYPE_TRIGGER}.
   */
  private const DATA_TYPE_TOOL = 'tool';

  /**
   * The built payload, or NULL before the first build.
   *
   * Per-request memoization: the resolver asks the vocabulary once per port,
   * and rebuilding a 25-lane list with ~70 generated rules per question is
   * waste with no upside.
   *
   * @var array<string, mixed>|null
   */
  private ?array $payload = NULL;

  public function __construct(
    protected readonly ConfigFactoryInterface $configFactory,
    protected readonly PortShapeRegistry $shapes,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function build(): array {
    if ($this->payload !== NULL) {
      return $this->payload;
    }

    $config = $this->configFactory->get(self::CONFIG_NAME);

    $defaultConfig = [
      "version" => "1.0.0",
      // A port with no lane constrains nothing, so the fallback is the sink
      // (SCH-35). Every other reader of an absent type already answered the
      // sink; this one answered `string`.
      "defaultDataType" => self::DATA_TYPE_MIXED,
      "dataTypes" => [
        [
          "id" => self::DATA_TYPE_MIXED,
          "name" => "Mixed",
          "description" => "A value of any type. What a port declares when its schema declares no shape — wire anything in, wire it anywhere.",
          // Slate, not a lane hue: a port that constrains nothing has nothing
          // to claim, and slate is what an unrecognised lane already falls back
          // to in the editor. On teal the sink sat in the media family beside
          // `video`. Paired with the same move in fdnpm's shipped defaults.
          "color" => "var(--fd-node-slate)",
          "category" => "basic",
          "enabled" => TRUE,
        ],
        [
          // DEPRECATED, served disabled for one release so a stale `any`
          // port stays wireable. See self::DATA_TYPE_ANY; remove in 3.0.0.
          "id" => self::DATA_TYPE_ANY,
          "name" => "Any (deprecated)",
          "description" => "Deprecated spelling of Mixed, kept so ports declared before 2.4.0 still connect. Declare `mixed` instead; this lane is removed in 3.0.0.",
          // Follows `mixed`: same idea, older spelling, same colour.
          "color" => "var(--fd-node-slate)",
          "category" => "basic",
          "enabled" => FALSE,
        ],
        [
          "id" => "string",
          "name" => "String",
          "description" => "Text data",
          "color" => "var(--fd-node-emerald)",
          "category" => "basic",
          "enabled" => TRUE,
        ],
        [
          "id" => "number",
          "name" => "Number",
          "description" => "Numeric data",
          "color" => "var(--fd-node-blue)",
          "category" => "numeric",
          "enabled" => TRUE,
        ],
        [
          "id" => "boolean",
          "name" => "Boolean",
          "description" => "True/false values",
          "color" => "var(--fd-node-purple)",
          "category" => "logical",
          "enabled" => TRUE,
        ],
        [
          "id" => "array",
          "name" => "Array",
          "description" => "Ordered list of items",
          // Violet. A TYPED array inherits its element's hue — `string[]` is
          // emerald, `file[]` is teal — so the untyped array is the one array
          // with no element shape to borrow from and needs a hue of its own.
          // It had amber until `tool` took that to match `--fd-edge-tool`;
          // amber is now that lane's alone.
          "color" => "var(--fd-node-violet)",
          "category" => "collection",
          "enabled" => TRUE,
        ],
        [
          "id" => "string[]",
          "name" => "String Array",
          "description" => "Array of strings",
          "color" => "var(--fd-node-emerald)",
          "category" => "collection",
          "enabled" => TRUE,
        ],
        [
          "id" => "number[]",
          "name" => "Number Array",
          "description" => "Array of numbers",
          "color" => "var(--fd-node-blue)",
          "category" => "collection",
          "enabled" => TRUE,
        ],
        [
          "id" => "boolean[]",
          "name" => "Boolean Array",
          "description" => "Array of true/false values",
          "color" => "var(--fd-node-purple)",
          "category" => "collection",
          "enabled" => TRUE,
        ],
        [
          "id" => "json[]",
          "name" => "JSON Array",
          "description" => "Array of JSON objects",
          "color" => "var(--fd-node-orange)",
          "category" => "collection",
          "enabled" => TRUE,
        ],
        [
          "id" => "file[]",
          "name" => "File Array",
          "description" => "Array of files",
          "color" => "var(--fd-node-teal)",
          "category" => "collection",
          "enabled" => TRUE,
        ],
        [
          "id" => "image[]",
          "name" => "Image Array",
          "description" => "Array of images",
          "color" => "var(--fd-node-pink)",
          "category" => "collection",
          "enabled" => TRUE,
        ],
        [
          "id" => "json",
          "name" => "JSON",
          "description" => "JSON structured data",
          "color" => "var(--fd-node-orange)",
          "category" => "complex",
          "enabled" => TRUE,
        ],
        [
          "id" => "messages",
          "name" => "Messages",
          "description" => "A list of provider-shaped chat messages.",
          // Orange, with `json` and `json[]`: a complex lane wears the hue of
          // the SHAPE IT IS MADE OF, and a message list is an array of
          // objects. It sat alone on fuchsia (and on teal before that, inside
          // the media family), neither of which said anything about what it
          // carries. Apply the same rule to any complex lane added later, and
          // fall back to the sink's slate when the shape is genuinely unclear.
          "color" => "var(--fd-node-orange)",
          "category" => "complex",
          "enabled" => TRUE,
        ],
        [
          "id" => "file",
          "name" => "File",
          "description" => "File data",
          // Teal, vacated by `video`. RED IS RESERVED FOR `error` ALONE — a
          // failed run and a PDF are not the same kind of thing, and sharing
          // a hue between a failure lane and a data lane blunts the one
          // distinction the palette most needs to carry. `file[]` follows.
          "color" => "var(--fd-node-teal)",
          "category" => "file",
          "enabled" => TRUE,
        ],
        [
          "id" => "image",
          "name" => "Image",
          "description" => "Image data",
          "color" => "var(--fd-node-pink)",
          "category" => "media",
          "enabled" => TRUE,
        ],
        [
          "id" => "audio",
          "name" => "Audio",
          "description" => "Audio data",
          "color" => "var(--fd-node-indigo)",
          "category" => "media",
          "enabled" => TRUE,
        ],
        [
          "id" => "video",
          "name" => "Video",
          "description" => "Video data",
          // Fuchsia, freed by `messages`. Landing beside `image`'s pink is
          // wanted, not tolerated: both are visual media, so the near
          // adjacency reads as a family rather than as a collision.
          "color" => "var(--fd-node-fuchsia)",
          "category" => "media",
          "enabled" => TRUE,
        ],
        [
          "id" => "url",
          "name" => "URL",
          "description" => "Web address",
          "color" => "var(--fd-node-cyan)",
          "category" => "special",
          "enabled" => TRUE,
        ],
        [
          "id" => "email",
          "name" => "Email",
          "description" => "Email address",
          "color" => "var(--fd-node-cyan)",
          "category" => "special",
          "enabled" => TRUE,
        ],
        [
          "id" => "date",
          "name" => "Date",
          "description" => "Date value",
          "color" => "var(--fd-node-lime)",
          "category" => "temporal",
          "enabled" => TRUE,
        ],
        [
          "id" => "datetime",
          "name" => "DateTime",
          "description" => "Date and time value",
          "color" => "var(--fd-node-lime)",
          "category" => "temporal",
          "enabled" => TRUE,
        ],
        [
          "id" => "time",
          "name" => "Time",
          "description" => "Time value",
          "color" => "var(--fd-node-lime)",
          "category" => "temporal",
          "enabled" => TRUE,
        ],
        [
          "id" => self::DATA_TYPE_TRIGGER,
          "name" => "Trigger",
          "description" => "Control signal carried by the reserved trigger ports and by a gateway's branch ports. Carries no value — the edge itself is the message.",
          // Ink, not a hue. A trigger handle must read as the same thing as
          // the trigger WIRE, and that wire is `--fd-edge-trigger`: ink that
          // FLIPS with the theme (gray-9 light, gray-3 dark), not a fixed
          // black — a literal #18181c handle vanishes against the dark
          // canvas. It sat on cyan, sharing that hue with `url` and `email`
          // and matching the wire in neither theme. Keep the node token and
          // the edge token in step.
          "color" => "var(--fd-node-ink)",
          "category" => "control",
          "enabled" => FALSE,
        ],
        [
          "id" => self::DATA_TYPE_TOOL,
          "name" => "Tool",
          "description" => "A callable exposed by one node and consumed by another. Wires a capability, not a value.",
          // Amber, to match `--fd-edge-tool`. On indigo the handle and its own
          // wire were different colours and a tool edge changed hue at both
          // ends; indigo also collided with `audio`. The library's shipped
          // defaults already said amber, so the two sides now agree.
          "color" => "var(--fd-node-amber)",
          "category" => "control",
          "enabled" => FALSE,
        ],
      ],
      "compatibilityRules" => [],
    ];

    // Shapes join the lane list BEFORE the rules are generated, so a shape
    // lane gets the sink and control-sink rules below by construction rather
    // than needing a second, parallel derivation of them.
    $defaultConfig["dataTypes"] = $this->composeShapeLanes($defaultConfig["dataTypes"]);

    // The editor's checker is exact-match by default: it seeds every type as
    // compatible with itself and adds nothing else, so the only way one type
    // accepts another is an explicit rule. A sink therefore needs one rule
    // per source type, or it accepts nothing at all.
    //
    // `mixed` is the DATA sink and needs rules in BOTH directions, because it
    // is worn by outputs as well as inputs (DataExtractor's result, ForEach's
    // item_result, StateStorage's value). One direction is not enough, and
    // neither is an alias: the checker's aliases copy the OUTGOING set only.
    //
    // `any` is the deprecated spelling of `mixed` and gets the same pair, so
    // a port declared before 2.4.0 stays wireable in both directions. See
    // self::DATA_TYPE_ANY; both calls go in 3.0.0.
    //
    // `trigger` is the CONTROL sink and needs the incoming direction alone —
    // a control port emits a signal, and a signal is only ever wired into
    // something that expects one. See self::DATA_TYPE_TRIGGER for why the
    // widening to ordinary trigger inputs is wanted rather than tolerated.
    //
    // Tool is excluded from every sink rule, in both directions: a capability
    // wire into a control port says nothing, and a sink value is not a
    // callable. Its ports stay self-compatible only.
    //
    // `messages` additionally flows one-way into `array` and `json`: today's
    // message-list ports are typed one of those two, and existing consumers
    // must keep accepting a `messages` output without being rewired. The
    // reverse is deliberately absent — an `array`/`json` port carries no
    // guarantee of provider-message shape, and accepting it into `messages`
    // is exactly the silent mistyping this type exists to catch.
    $defaultConfig["compatibilityRules"] = array_merge(
      self::rulesTargeting(
        $defaultConfig["dataTypes"],
        self::DATA_TYPE_MIXED,
        [self::DATA_TYPE_TOOL],
      ),
      self::rulesFrom(
        $defaultConfig["dataTypes"],
        self::DATA_TYPE_MIXED,
        [self::DATA_TYPE_TOOL],
      ),
      self::rulesTargeting(
        $defaultConfig["dataTypes"],
        self::DATA_TYPE_ANY,
        [self::DATA_TYPE_TOOL],
      ),
      self::rulesFrom(
        $defaultConfig["dataTypes"],
        self::DATA_TYPE_ANY,
        [self::DATA_TYPE_TOOL],
      ),
      self::rulesTargeting(
        $defaultConfig["dataTypes"],
        self::DATA_TYPE_TRIGGER,
        [self::DATA_TYPE_TOOL],
      ),
      [
        ["from" => "messages", "to" => "array"],
        ["from" => "messages", "to" => "json"],
      ],
    );

    // What the shapes derive (self-match aside, which the checker seeds) plus
    // what they declare. Unioned on the from/to pair, so a shape restating a
    // rule the payload already ships adds nothing.
    $defaultConfig["compatibilityRules"] = self::unionRules(
      $defaultConfig["compatibilityRules"],
      $this->shapes->derivedRules(),
    );

    $stored = $config->get("config");

    return $this->payload = is_array($stored)
      ? self::mergeUnderDefaults($defaultConfig, $stored)
      : $defaultConfig;
  }

  /**
   * {@inheritdoc}
   */
  public function laneIds(): array {
    $ids = [];
    $dataTypes = $this->build()["dataTypes"] ?? [];
    if (!is_array($dataTypes)) {
      return [];
    }
    foreach ($dataTypes as $dataType) {
      $id = is_array($dataType) ? ($dataType["id"] ?? NULL) : NULL;
      if (is_string($id) && $id !== "") {
        $ids[] = $id;
      }
    }
    return $ids;
  }

  /**
   * {@inheritdoc}
   */
  public function hasLane(string $id): bool {
    return $id !== "" && in_array($id, $this->laneIds(), TRUE);
  }

  /**
   * {@inheritdoc}
   */
  public function cacheTags(): array {
    return array_merge(
      ["config:" . self::CONFIG_NAME],
      $this->shapes->cacheTags(),
    );
  }

  /**
   * Folds the declared shapes into the shipped lane list.
   *
   * A shape whose id matches a shipped lane REFINES it — its label, colour,
   * category, description and enabled flag win where it declares them, and the
   * shipped entry supplies the rest. That is why a shipped shape need not
   * restate presentation it is not changing, and why a site whose shape config
   * was never installed keeps serving exactly today's payload.
   *
   * A shape with no shipped entry is a NEW lane and is appended. It gets the
   * unrecognised-lane colour and the `complex` category unless it says
   * otherwise, because a lane with no colour paints nothing at all in the
   * editor rather than falling back.
   *
   * @param array<int, array<string, mixed>> $dataTypes
   *   The shipped lane entries.
   *
   * @return list<array<string, mixed>>
   *   The composed lane entries: shipped order first, new shapes appended.
   */
  protected function composeShapeLanes(array $dataTypes): array {
    $definitions = $this->shapes->laneDefinitions();
    if ($definitions === []) {
      return array_values($dataTypes);
    }

    $composed = [];
    foreach ($dataTypes as $dataType) {
      $id = $dataType["id"] ?? NULL;
      if (is_string($id) && isset($definitions[$id])) {
        $dataType = $definitions[$id] + $dataType;
        unset($definitions[$id]);
      }
      $composed[] = $dataType;
    }

    foreach ($definitions as $definition) {
      $composed[] = $definition + [
        "description" => "",
        "color" => "var(--fd-node-slate)",
        "category" => "complex",
      ];
    }

    return $composed;
  }

  /**
   * Unions two rule lists on the from/to pair, keeping the first's order.
   *
   * @param array<int, array{from: string, to: string}> $rules
   *   The rules that win on order.
   * @param array<int, array{from: string, to: string}> $additional
   *   The rules to append when the pair is not already present.
   *
   * @return list<array{from: string, to: string}>
   *   The unioned rules.
   */
  protected static function unionRules(array $rules, array $additional): array {
    $seen = [];
    foreach ($rules as $rule) {
      $seen[$rule["from"] . "\0" . $rule["to"]] = TRUE;
    }
    $unioned = array_values($rules);
    foreach ($additional as $rule) {
      $key = $rule["from"] . "\0" . $rule["to"];
      if (!isset($seen[$key])) {
        $seen[$key] = TRUE;
        $unioned[] = $rule;
      }
    }
    return $unioned;
  }

  /**
   * Folds a stored port configuration over the shipped defaults.
   *
   * The stored value used to be served WHOLESALE, which made it a snapshot: a
   * site that had ever saved a port configuration kept serving the type list
   * it saved, and every data type added afterwards was simply absent from its
   * payload. The editor seeds compatibility from the served `dataTypes` alone,
   * so an absent type is not "unstyled" — it is compatible with nothing, not
   * even itself, and every port carrying it refuses every edge. The `messages`
   * type shipped in this release is the first one where that bites: its ports
   * would be unwireable on exactly the sites that customised port colours.
   *
   * So the stored value becomes an OVERLAY instead. Stored keys still win
   * outright — a site that recoloured `string` or renamed `json` keeps its
   * edit, and a site that deleted the shipped `compatibilityRules` keeps them
   * deleted for the rules it restates — but shipped entries the stored value
   * never mentions fill the gaps:
   * - `dataTypes` merge per `id`: a stored entry replaces the shipped one of
   *   the same id (whole-entry, not key-wise — a partial entry is a deliberate
   *   redefinition), and shipped ids the site never mentioned are appended
   *   after the stored ones, so the site's own ordering is preserved.
   * - `compatibilityRules` union on the `from`/`to` pair: shipped rules the
   *   stored list does not already contain are appended, so a new type's
   *   one-way rules arrive even on a customised site. A site cannot suppress a
   *   shipped rule by omission (there is no negative form to store) — the same
   *   trade-off exposure defaults make, and the safe direction: a missing rule
   *   silently refuses valid edges, an extra one only permits.
   * - scalar keys (`version`, `defaultDataType`): stored wins, shipped fills
   *   an absent key.
   *
   * @param array<string, mixed> $defaults
   *   The shipped port configuration.
   * @param array<mixed> $stored
   *   The site's stored `flowdrop_node_type.port_config` `config` value (an
   *   arbitrary hand-written array, so nothing about its keys is guaranteed).
   *
   * @return array<string, mixed>
   *   The merged port configuration.
   */
  private static function mergeUnderDefaults(array $defaults, array $stored): array {
    $merged = [];
    foreach ($stored as $key => $value) {
      $merged[(string) $key] = $value;
    }
    $merged += $defaults;

    $storedTypes = is_array($stored["dataTypes"] ?? NULL) ? array_values($stored["dataTypes"]) : NULL;
    if ($storedTypes !== NULL) {
      $seen = [];
      foreach ($storedTypes as $dataType) {
        $id = is_array($dataType) ? ($dataType["id"] ?? NULL) : NULL;
        if (is_string($id)) {
          $seen[$id] = TRUE;
        }
      }
      /** @var array<int, array<string, mixed>> $shippedTypes */
      $shippedTypes = is_array($defaults["dataTypes"] ?? NULL) ? $defaults["dataTypes"] : [];
      foreach ($shippedTypes as $dataType) {
        $id = $dataType["id"] ?? NULL;
        if (is_string($id) && !isset($seen[$id])) {
          $storedTypes[] = $dataType;
        }
      }
      $merged["dataTypes"] = $storedTypes;
    }

    $storedRules = is_array($stored["compatibilityRules"] ?? NULL) ? array_values($stored["compatibilityRules"]) : NULL;
    if ($storedRules !== NULL) {
      $seen = [];
      foreach ($storedRules as $rule) {
        if (is_array($rule) && is_string($rule["from"] ?? NULL) && is_string($rule["to"] ?? NULL)) {
          $seen[$rule["from"] . "\0" . $rule["to"]] = TRUE;
        }
      }
      /** @var array<int, array{from: string, to: string}> $shippedRules */
      $shippedRules = is_array($defaults["compatibilityRules"] ?? NULL) ? $defaults["compatibilityRules"] : [];
      foreach ($shippedRules as $rule) {
        if (!isset($seen[$rule["from"] . "\0" . $rule["to"]])) {
          $storedRules[] = $rule;
        }
      }
      $merged["compatibilityRules"] = $storedRules;
    }

    return $merged;
  }

  /**
   * Builds a compatibility rule from every declared type into one target.
   *
   * The target is included as its own source, so a port declaring it also
   * accepts one declaring it.
   *
   * @param array<int, array<string, mixed>> $dataTypes
   *   The declared data types.
   * @param string $target
   *   The data type id every other type may flow into.
   * @param list<string> $exclude
   *   Data type ids that get no rule, so they stay self-compatible only.
   *
   * @return list<array{from: string, to: string}>
   *   The compatibility rules.
   */
  private static function rulesTargeting(
    array $dataTypes,
    string $target,
    array $exclude = [],
  ): array {
    $rules = [];
    foreach ($dataTypes as $dataType) {
      $id = $dataType["id"] ?? NULL;
      if (!is_string($id) || $id === "" || in_array($id, $exclude, TRUE)) {
        continue;
      }
      $rules[] = ["from" => $id, "to" => $target];
    }

    return $rules;
  }

  /**
   * Builds a compatibility rule from one source into every declared type.
   *
   * The mirror of {@see self::rulesTargeting()}. Compatibility is asymmetric
   * — the checker maps an OUTPUT lane to the set of input lanes it may enter
   * — so a lane that must work in both directions needs both calls. Only the
   * data sink does; a control lane emits into things that expect a signal
   * and needs the incoming direction alone.
   *
   * @param array<int, array<string, mixed>> $dataTypes
   *   The declared data types.
   * @param string $source
   *   The data type id that may flow into every other type.
   * @param list<string> $exclude
   *   Data type ids that get no rule, so they stay self-compatible only.
   *
   * @return list<array{from: string, to: string}>
   *   The compatibility rules.
   */
  private static function rulesFrom(
    array $dataTypes,
    string $source,
    array $exclude = [],
  ): array {
    $rules = [];
    foreach ($dataTypes as $dataType) {
      $id = $dataType["id"] ?? NULL;
      if (!is_string($id) || $id === "" || in_array($id, $exclude, TRUE)) {
        continue;
      }
      $rules[] = ["from" => $source, "to" => $id];
    }

    return $rules;
  }

}
