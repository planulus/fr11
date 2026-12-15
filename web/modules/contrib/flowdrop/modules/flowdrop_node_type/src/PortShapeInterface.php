<?php

declare(strict_types=1);

namespace Drupal\flowdrop_node_type;

use Drupal\Core\Config\Entity\ConfigEntityInterface;

/**
 * A named JSON Schema that a port may declare as its lane.
 *
 * A shape answers the question the lane vocabulary alone cannot: not "this port
 * carries an object" but "this port carries an `Order`". The shape id IS the
 * lane id — one vocabulary, one id space — so declaring a shape called
 * `order` is what makes `x-data-type: 'order'` a legal thing for a plugin or a
 * site to write.
 *
 * Three things follow from a declared shape, and a fourth deliberately does
 * not:
 *
 * - it joins the SERVED lane vocabulary, so the editor styles it, lists it and
 *   gates connections on it (SCH-41);
 * - it carries a JSON Schema anything can read, instead of a sentence in a
 *   description string;
 * - its compatibility is NOMINAL and derived: self-match plus a one-way
 *   widening into `json` and `mixed`, so consumers already typed `json` keep
 *   accepting it without being rewired (SCH-43);
 * - nothing VALIDATES a value against the schema. Enforcement is a property of
 *   the run, not of the type, and it is not built.
 *
 * @see \Drupal\flowdrop_node_type\Service\PortShapeRegistry
 * @see \Drupal\flowdrop\Enum\PortDataType
 *
 * @api
 */
interface PortShapeInterface extends ConfigEntityInterface {

  /**
   * The lane ids a shape may never take.
   *
   * These are the ids the served payload's own rule generation reads, so a
   * shape redefining one could unwire a canvas silently rather than add to it:
   * the two control lanes (a shape carries a value by definition, a control
   * lane carries none), the data sink (every rule in the payload is generated
   * from it in both directions), and the retired spelling kept alive for one
   * release by SCH-38.a. Everything else — including a shipped data lane such
   * as `messages` — a shape may refine.
   */
  public const RESERVED_IDS = ['trigger', 'tool', 'mixed', 'any'];

  /**
   * The shape's human description.
   *
   * @return string
   *   The description, or an empty string.
   */
  public function getDescription(): string;

  /**
   * The editor colour for ports wearing this lane.
   *
   * @return string
   *   A CSS colour, normally a `var(--fd-node-*)` token, or an empty string to
   *   inherit whatever the shipped lane entry of the same id declares.
   */
  public function getColor(): string;

  /**
   * The lane category the editor groups this shape under.
   *
   * @return string
   *   A category id (`basic`, `collections`, `complex`, `media`, `special`,
   *   `temporal`), or an empty string to inherit the shipped lane entry's.
   */
  public function getCategory(): string;

  /**
   * The JSON Schema describing what travels on this lane.
   *
   * @return array<string, mixed>
   *   The JSON Schema fragment, or an empty array when the shape declares
   *   none — which is a shape that names a lane and promises nothing about it.
   */
  public function getSchema(): array;

  /**
   * The extra one-way widenings this shape declares, each with its reason.
   *
   * The derived rules (self-match, and into `json`/`mixed`) are NOT listed
   * here — the registry derives those for every shape. This is only what the
   * author added on top, and SCH-39 requires each to say why.
   *
   * @return list<array{to: string, reason: string}>
   *   The declared widenings, in declaration order.
   */
  public function getCompatibility(): array;

  /**
   * Whether the editor offers this lane as an author-pickable port type.
   *
   * A disabled shape is still served, still self-compatible and still gates
   * edges — it is simply not offered in a port-type select. Mirrors the
   * `enabled` flag on the served lane entries (SCH-37).
   *
   * @return bool
   *   TRUE when the shape is author-pickable.
   */
  public function isEnabled(): bool;

}
