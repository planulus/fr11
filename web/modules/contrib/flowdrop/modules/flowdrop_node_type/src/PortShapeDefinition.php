<?php

declare(strict_types=1);

namespace Drupal\flowdrop_node_type;

/**
 * One declared port shape, whatever declared it.
 *
 * Shapes arrive from two places and the difference matters at the declaration
 * site, not afterwards:
 *
 * - a **plugin**, for a shape that belongs to code — it ships and updates with
 *   the module that declares the ports wearing it, needs no config to be
 *   installed, and can COMPUTE its schema (from field definitions, from a
 *   remote contract) rather than only hold one somebody typed;
 * - a **config entity**, for a shape that belongs to the site — a site builder
 *   adds `Order` in the UI, it exports with the rest of the site's config, and
 *   it is reviewable in a diff.
 *
 * Everything downstream — the served payload, the resolver's gate, the derived
 * compatibility — reads this value object and cannot tell which it was. That is
 * deliberate: a plugin shape and a config shape are the same kind of thing, and
 * the one asymmetry between them is precedence, which the registry applies
 * (config wins, so a site can refine a shape a module shipped).
 *
 * @internal
 *   This class is not part of the public API and may change without notice.
 */
final class PortShapeDefinition {

  /**
   * Constructs a port shape definition.
   *
   * @param string $id
   *   The lane id this shape declares.
   * @param string $label
   *   The human-readable lane name.
   * @param string $description
   *   What travels on the lane, or ''.
   * @param string $color
   *   A CSS colour, or '' to inherit the shipped lane entry of the same id.
   * @param string $category
   *   The editor's lane category, or '' to inherit.
   * @param bool $enabled
   *   Whether the lane is offered as an author-pickable port type.
   * @param array<string, mixed> $schema
   *   The JSON Schema, or [] for a shape that names a lane and promises
   *   nothing about it.
   * @param list<array{to: string, reason: string}> $compatibility
   *   Extra one-way widenings beyond the derived ones, each with its reason.
   */
  public function __construct(
    public readonly string $id,
    public readonly string $label,
    public readonly string $description = '',
    public readonly string $color = '',
    public readonly string $category = '',
    public readonly bool $enabled = TRUE,
    public readonly array $schema = [],
    public readonly array $compatibility = [],
  ) {}

  /**
   * Builds a definition from a config-entity shape.
   *
   * @param \Drupal\flowdrop_node_type\PortShapeInterface $shape
   *   The shape entity.
   *
   * @return self
   *   The definition.
   */
  public static function fromEntity(PortShapeInterface $shape): self {
    return new self(
      id: (string) $shape->id(),
      label: (string) $shape->label(),
      description: $shape->getDescription(),
      color: $shape->getColor(),
      category: $shape->getCategory(),
      enabled: $shape->isEnabled(),
      schema: $shape->getSchema(),
      compatibility: $shape->getCompatibility(),
    );
  }

  /**
   * Builds a definition from raw declaration values.
   *
   * The plugin path: a discovered attribute is an array of loosely typed
   * values, and this is where they are narrowed once rather than at each
   * reader. A malformed widening is dropped rather than fatal — a shape with
   * one bad rule is still a useful shape, and a discovery-time exception would
   * take the whole plugin list down with it.
   *
   * @param string $id
   *   The lane id.
   * @param array<string, mixed> $values
   *   The declared values.
   *
   * @return self
   *   The definition.
   */
  public static function fromValues(string $id, array $values): self {
    $string = static fn(string $key): string => is_string($values[$key] ?? NULL)
      ? $values[$key]
      : (isset($values[$key]) && $values[$key] instanceof \Stringable ? (string) $values[$key] : '');

    /** @var array<string, mixed> $schema */
    $schema = is_array($values['schema'] ?? NULL) ? $values['schema'] : [];
    $rules = [];
    foreach (is_array($values['compatibility'] ?? NULL) ? $values['compatibility'] : [] as $rule) {
      if (!is_array($rule)) {
        continue;
      }
      $to = $rule['to'] ?? NULL;
      $reason = $rule['reason'] ?? '';
      if (is_string($to) && $to !== '') {
        $rules[] = ['to' => $to, 'reason' => is_string($reason) ? $reason : ''];
      }
    }

    return new self(
      id: $id,
      label: $string('label') !== '' ? $string('label') : $id,
      description: $string('description'),
      color: $string('color'),
      category: $string('category'),
      enabled: (bool) ($values['enabled'] ?? TRUE),
      schema: $schema,
      compatibility: $rules,
    );
  }

}
