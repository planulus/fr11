<?php

declare(strict_types=1);

namespace Drupal\flowdrop_node_type\Attribute;

use Drupal\Component\Plugin\Attribute\Plugin;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Declares a port shape in code.
 *
 * Use this when the shape belongs to the module rather than to the site: the
 * ports that wear it are declared in the same codebase, so the two version and
 * deploy together and neither can arrive without the other. A shape a SITE
 * owns is a `flowdrop_port_shape` config entity instead — exportable, editable
 * in the UI, and able to refine a shape declared here.
 *
 * The plugin id is the lane id, which is what a port writes in its
 * `x-data-type`. It is NOT namespaced with the provider module the way node
 * processor ids are: a lane id is a vocabulary word shared across repos and
 * written by hand into plugin schemas, so `flowdrop_commerce:order` would be
 * unusable as one. The cost is that two modules declaring `order` collide —
 * which is the correct outcome for a shared vocabulary, and is why a shape id
 * should name the domain concept rather than the module.
 *
 * @see \Drupal\flowdrop_node_type\Plugin\PortShape\PortShapePluginInterface
 *
 * @api
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class PortShape extends Plugin {

  /**
   * Constructs a PortShape attribute.
   *
   * @param string $id
   *   The lane id this shape declares.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup $label
   *   The human-readable lane name the editor badges on a port.
   * @param string $description
   *   What travels on this lane, in a sentence.
   * @param array<string, mixed> $schema
   *   The JSON Schema for the value. Omit it and override
   *   {@see \Drupal\flowdrop_node_type\Plugin\PortShape\PortShapePluginInterface::schema()}
   *   when the schema has to be COMPUTED — derived from field definitions, from
   *   a remote contract — which is the case a config entity cannot express.
   * @param string $color
   *   A CSS colour for handles on the lane, normally a `var(--fd-node-*)`
   *   token. Empty inherits the shipped lane entry of the same id, or falls
   *   back to slate for a lane nothing ships. `--fd-node-red` and
   *   `--fd-node-amber` are RESERVED for the `error` and `tool` lanes; do not
   *   take either for a data lane.
   * @param string $category
   *   The editor's lane category. Empty inherits, or defaults to `complex`.
   * @param bool $enabled
   *   Whether the lane is offered as an author-pickable port type. A disabled
   *   shape is still served and still gates edges.
   * @param list<array{to: string, reason: string}> $compatibility
   *   Extra one-way widenings, each stating why it is safe. Do NOT list the
   *   shape's own lane, `json` or `mixed` — those are derived.
   * @param class-string|null $deriver
   *   (optional) The deriver class, for minting a shape per entity type, per
   *   remote schema, or per anything else discovered at runtime. A derived
   *   shape's lane id is `base_id:derivative_id`, because that is how plugin
   *   derivatives are named — so a deriver cannot mint the bare word `order`,
   *   and a shape that wants one declares its own class. For machine-derived
   *   shapes the compound id is the better answer anyway: it cannot collide,
   *   and since the editor badges the LABEL rather than the id, an author
   *   never has to read it.
   */
  public function __construct(
    public readonly string $id,
    public readonly TranslatableMarkup $label,
    public readonly string $description = '',
    public readonly array $schema = [],
    public readonly string $color = '',
    public readonly string $category = '',
    public readonly bool $enabled = TRUE,
    public readonly array $compatibility = [],
    public readonly ?string $deriver = NULL,
  ) {}

}
