<?php

declare(strict_types=1);

namespace Drupal\flowdrop_node_type\Plugin\PortShape;

use Drupal\Component\Plugin\PluginInspectionInterface;
use Drupal\flowdrop_node_type\PortShapeDefinition;

/**
 * A port shape declared in code.
 *
 * Declare one when the shape belongs to the module: it ships and updates with
 * the ports that wear it, needs no config installed to exist, and — the part a
 * config entity cannot do — it may COMPUTE what it declares.
 *
 * Extend {@see PortShapePluginBase}; do not implement this interface bare.
 * {@see self::definition()} returns an `@internal` value object, so a bare
 * implementation would have to build one. The base implements it `final` and
 * asks {@see self::schema()} for the part a shape actually decides.
 *
 * Computing is the interesting case, and derivers are how it scales. A deriver
 * mints one plugin per thing its module already knows about, so a shape can be
 * backed by whatever the real source of truth is:
 *
 * - one shape per commerce order type, read from those config entities;
 * - one shape per content entity type, its schema built from live field
 *   definitions, so adding a field updates the shape;
 * - one shape per remote contract fetched from an API schema.
 *
 * None of that can be typed into a form, because nobody would be visiting the
 * form when the source changes. The trade is cache correctness: a derived
 * shape's discovery cache is stale the moment its source moves, so a deriver
 * over a source this module does not already tag must invalidate the plugin
 * discovery cache itself.
 *
 * @see \Drupal\flowdrop_node_type\Plugin\PortShape\PortShapePluginBase
 * @see \Drupal\flowdrop_node_type\Attribute\PortShape
 * @see \Drupal\flowdrop_node_type\Service\PortShapePluginManager
 *
 * @api
 */
interface PortShapePluginInterface extends PluginInspectionInterface {

  /**
   * The JSON Schema for the value travelling on this lane.
   *
   * Defaults to whatever the attribute declared. Override it to compute one;
   * that is the whole reason this is a method and not just attribute data.
   *
   * @return array<string, mixed>
   *   The JSON Schema, or an empty array for a shape that names a lane and
   *   promises nothing about it.
   */
  public function schema(): array;

  /**
   * The shape as the registry reads it.
   *
   * @return \Drupal\flowdrop_node_type\PortShapeDefinition
   *   The definition, with {@see self::schema()} already folded in.
   */
  public function definition(): PortShapeDefinition;

}
