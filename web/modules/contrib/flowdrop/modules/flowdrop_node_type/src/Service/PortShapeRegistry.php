<?php

declare(strict_types=1);

namespace Drupal\flowdrop_node_type\Service;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\flowdrop\Enum\PortDataType;
use Drupal\flowdrop_node_type\Plugin\PortShape\PortShapePluginInterface;
use Drupal\flowdrop_node_type\PortShapeDefinition;
use Drupal\flowdrop_node_type\PortShapeInterface;

/**
 * The open half of the lane vocabulary: every declared port shape.
 *
 * `PortDataType` is the set FlowDrop ships and this registry is everything a
 * module or a site added on top, which together with the stored `port_config`
 * overlay is the whole vocabulary (SCH-41). Read it through
 * {@see \Drupal\flowdrop_node_type\Service\PortConfigurationInterface} when
 * what you want is "is this lane served" — that service composes all three and
 * is the single source of truth; this one only knows about shapes.
 *
 * ## Two declaration sites, one precedence rule
 *
 * A shape arrives either from a PLUGIN (code: ships with the ports that wear
 * it, updates with them, and may compute its schema through a deriver — one
 * shape per order type, per entity type, per remote contract) or from a CONFIG
 * ENTITY (the site: added in the UI, exported with the site's config). Where
 * both declare the same lane id, **config wins**, so a site can rename or
 * recolour a lane a module shipped, or attach a stricter schema to it, without
 * patching the module.
 *
 * Precedence is applied HERE, in one statement, rather than by routing config
 * through a deriver too — plugin discovery has no merge step, so same-id
 * declarations would resolve by discovery order and the answer to "who wins"
 * would depend on module weight.
 *
 * Two rules are enforced here rather than trusted from config:
 *
 * - a shape whose id is reserved (`PortShapeInterface::RESERVED_IDS`) is
 *   IGNORED, not honoured and not fatal. The form refuses to save one, but
 *   config import and `drush cset` reach around the form, and a shape that
 *   redefined the sink or a control lane would silently unwire a canvas.
 * - compatibility is nominal and derived (SCH-43): every shape self-matches
 *   and widens one way into `json` and `mixed`. Declared rules are added on
 *   top, never instead.
 *
 * @internal
 *   Not part of the public API. The declaration format is — see
 *   PortShapeInterface.
 */
class PortShapeRegistry {

  /**
   * The lanes every shape widens into, one way.
   *
   * A shaped value IS acceptable where an unshaped object or an unconstrained
   * value is expected — that is what keeps a consumer typed `json` working
   * without being rewired when a producer starts declaring `order`. The
   * reverse is deliberately absent: a bare object carries no guarantee of the
   * shape, and accepting it is the silent mistyping shapes exist to catch.
   */
  private const DERIVED_WIDENINGS = ['json', PortDataType::SINK->value];

  /**
   * Loaded shapes, keyed by id, or NULL before the first load.
   *
   * @var array<string, \Drupal\flowdrop_node_type\PortShapeDefinition>|null
   */
  private ?array $shapes = NULL;

  public function __construct(
    protected readonly EntityTypeManagerInterface $entityTypeManager,
    protected readonly PortShapePluginManager $pluginManager,
  ) {}

  /**
   * Every declared shape, keyed and sorted by id.
   *
   * @return array<string, \Drupal\flowdrop_node_type\PortShapeDefinition>
   *   The shapes, reserved ids already dropped.
   */
  public function all(): array {
    if ($this->shapes !== NULL) {
      return $this->shapes;
    }

    $shapes = [];
    // Plugins first, config entities second: the later assignment wins, which
    // is the precedence rule stated once.
    foreach ([...$this->pluginShapes(), ...$this->configShapes()] as $definition) {
      if ($definition->id === '' || in_array($definition->id, PortShapeInterface::RESERVED_IDS, TRUE)) {
        continue;
      }
      $shapes[$definition->id] = $definition;
    }
    ksort($shapes);

    return $this->shapes = $shapes;
  }

  /**
   * Whether a lane id names a declared shape.
   *
   * @param string $id
   *   The lane id.
   *
   * @return bool
   *   TRUE when a shape declares it.
   */
  public function has(string $id): bool {
    return isset($this->all()[$id]);
  }

  /**
   * A single shape.
   *
   * @param string $id
   *   The lane id.
   *
   * @return \Drupal\flowdrop_node_type\PortShapeDefinition|null
   *   The shape, or NULL when nothing declares it.
   */
  public function get(string $id): ?PortShapeDefinition {
    return $this->all()[$id] ?? NULL;
  }

  /**
   * The JSON Schema a lane promises.
   *
   * Served on the lane entry (see ::laneDefinitions()) and read by the admin
   * UI. No runtime path checks a value against it: the schema is authoring
   * information — it tells the editor what fields a value carries so template
   * autocomplete can offer them — and nothing yet verifies that a value
   * arriving on the lane actually has them.
   *
   * @param string $id
   *   The lane id.
   *
   * @return array<string, mixed>|null
   *   The JSON Schema, an empty array for a shape that declares none, or NULL
   *   when no shape declares the lane at all.
   */
  public function schemaFor(string $id): ?array {
    return $this->get($id)?->schema;
  }

  /**
   * The served lane entries the shapes contribute.
   *
   * Keys mirror the shipped entries in the port-configuration payload, minus
   * any the shape leaves empty: an absent `color`/`category` means "inherit
   * whatever the shipped entry of this id declares", which is how a shape can
   * refine a shipped lane (`messages`) without restating its presentation.
   *
   * `schema` travels HERE, on the lane, rather than on each port that declares
   * the lane. Three reasons, and the third is the one that decided it:
   *
   * - one copy. A schema stamped per port repeats on every node type wearing
   *   the lane, and `error` is on every node there is;
   * - the invalidation is already right. This payload carries the shape
   *   registry's cache tag (PortConfiguration::cacheTags()); the node payload
   *   carries only `config:flowdrop_node_type_list`, so a schema baked into
   *   ports would go stale when a site edited a shape;
   * - it leaves the per-port slot free. A port's own `schema` is the place a
   *   NARROWER schema belongs — one a run observed, where a lane promising
   *   `object` turns out to carry `{title, description}` for this node in this
   *   workflow. That is per-instance information and could never live in a
   *   payload cached per node TYPE. Spending the slot on the lane's own static
   *   schema would leave it nowhere to go.
   *
   * @return array<string, array<string, mixed>>
   *   Partial lane entries, keyed by lane id.
   */
  public function laneDefinitions(): array {
    $definitions = [];
    foreach ($this->all() as $id => $shape) {
      $entry = [
        'id' => $id,
        'name' => $shape->label,
        'enabled' => $shape->enabled,
      ];
      if ($shape->description !== '') {
        $entry['description'] = $shape->description;
      }
      if ($shape->color !== '') {
        $entry['color'] = $shape->color;
      }
      if ($shape->category !== '') {
        $entry['category'] = $shape->category;
      }
      if ($shape->schema !== []) {
        $entry['schema'] = $shape->schema;
      }
      $definitions[$id] = $entry;
    }
    return $definitions;
  }

  /**
   * Every compatibility rule the shapes imply, derived plus declared.
   *
   * Self-match is NOT emitted: the editor's checker seeds it, and the payload
   * declares no self-rules for the shipped lanes either.
   *
   * @return list<array{from: string, to: string}>
   *   The rules, in shape order then declaration order.
   */
  public function derivedRules(): array {
    $rules = [];
    foreach ($this->all() as $id => $shape) {
      foreach (self::DERIVED_WIDENINGS as $to) {
        if ($to !== $id) {
          $rules[] = ['from' => $id, 'to' => $to];
        }
      }
      foreach ($shape->compatibility as $rule) {
        if ($rule['to'] !== $id) {
          $rules[] = ['from' => $id, 'to' => $rule['to']];
        }
      }
    }
    return $rules;
  }

  /**
   * The cache tags a consumer of this registry depends on.
   *
   * @return list<string>
   *   The entity-type list tag, so adding, editing or deleting any shape
   *   invalidates every payload built from it.
   */
  public function cacheTags(): array {
    return ['config:flowdrop_port_shape_list'];
  }

  /**
   * The shapes declared in code, derivatives included.
   *
   * A plugin that cannot be instantiated is skipped rather than fatal: one
   * broken deriver must not take the whole lane vocabulary down with it, which
   * would leave every port in the editor compatible with nothing.
   *
   * @return list<\Drupal\flowdrop_node_type\PortShapeDefinition>
   *   The plugin-declared shapes, in discovery order.
   */
  protected function pluginShapes(): array {
    $shapes = [];
    foreach (array_keys($this->pluginManager->getDefinitions()) as $id) {
      try {
        $plugin = $this->pluginManager->createInstance((string) $id);
      }
      catch (\Exception) {
        continue;
      }
      if ($plugin instanceof PortShapePluginInterface) {
        $shapes[] = $plugin->definition();
      }
    }
    return $shapes;
  }

  /**
   * The shapes the site declared, as config entities.
   *
   * Isolated so a site whose entity storage is not available (an install in
   * progress, a partially built container) degrades to "no config shapes" — the
   * vocabulary then falls back to the plugins and the shipped enum, which is
   * narrower than the truth rather than a fatal.
   *
   * @return list<\Drupal\flowdrop_node_type\PortShapeDefinition>
   *   The site-declared shapes.
   */
  protected function configShapes(): array {
    try {
      $storage = $this->entityTypeManager->getStorage('flowdrop_port_shape');
    }
    catch (\Exception) {
      return [];
    }

    $shapes = [];
    foreach ($storage->loadMultiple() as $entity) {
      if ($entity instanceof PortShapeInterface) {
        $shapes[] = PortShapeDefinition::fromEntity($entity);
      }
    }
    return $shapes;
  }

}
