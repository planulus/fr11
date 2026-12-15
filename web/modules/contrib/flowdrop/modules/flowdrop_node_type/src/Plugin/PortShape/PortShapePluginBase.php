<?php

declare(strict_types=1);

namespace Drupal\flowdrop_node_type\Plugin\PortShape;

use Drupal\Core\Plugin\PluginBase;
use Drupal\flowdrop_node_type\PortShapeDefinition;

/**
 * Base class for a port shape declared in code.
 *
 * A shape whose schema is static needs nothing but the attribute and an empty
 * subclass of this. A shape that computes one overrides {@see self::schema()};
 * everything else about the declaration keeps coming from the attribute, so a
 * computed shape does not have to restate its label, colour or compatibility.
 *
 * **Extend this rather than implementing the interface bare.** The interface
 * names the contract, but one of its methods —
 * {@see PortShapePluginInterface::definition()} — returns
 * `PortShapeDefinition`, which is `@internal` and stays that way: it is the
 * registry's own value object, and freezing it would freeze the shape of every
 * field the served payload happens to carry. Implementing the interface
 * directly therefore means building an internal type, which is not a supported
 * position to be in. `definition()` is `final` here for the same reason —
 * subclasses have nothing to say about it, and the schema they DO compute
 * reaches it through `schema()`.
 *
 * What is frozen for subclasses: this class stays extensible, `schema()` stays
 * an overridable no-argument method returning a JSON Schema array, and
 * `values()` keeps returning the attribute's declared values so a computed
 * shape can read its own extra declaration.
 *
 * @see PortShapePluginInterface
 * @see \Drupal\flowdrop_node_type\Attribute\PortShape
 *
 * @api
 */
abstract class PortShapePluginBase extends PluginBase implements PortShapePluginInterface {

  /**
   * {@inheritdoc}
   */
  public function schema(): array {
    $schema = $this->values()['schema'] ?? NULL;

    /** @var array<string, mixed> $narrowed */
    $narrowed = is_array($schema) ? $schema : [];

    return $narrowed;
  }

  /**
   * {@inheritdoc}
   *
   * Final: it assembles an `@internal` value object, so a subclass overriding
   * it would be building one. Compute the schema in {@see self::schema()} —
   * this method asks.
   */
  final public function definition(): PortShapeDefinition {
    $values = $this->values();
    // The computed schema wins over the declared one: a plugin that overrode
    // schema() did so in order to be asked.
    $values['schema'] = $this->schema();

    return PortShapeDefinition::fromValues($this->getPluginId(), $values);
  }

  /**
   * The plugin definition as an array of declared values.
   *
   * Attribute discovery hands the manager an array, but the property is typed
   * to allow a definition OBJECT as well, so the narrowing happens once here
   * rather than at every read.
   *
   * @return array<string, mixed>
   *   The declared values, or an empty array for an object definition.
   */
  protected function values(): array {
    /** @var array<string, mixed> $values */
    $values = is_array($this->pluginDefinition) ? $this->pluginDefinition : [];

    return $values;
  }

}
