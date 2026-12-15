<?php

declare(strict_types=1);

namespace Drupal\flowdrop_node_type\Service;

/**
 * The served port configuration, and the lane vocabulary it defines.
 *
 * Two questions, one answer. The editor asks for the whole payload (lane list,
 * colours, categories, compatibility rules) and derives what an author may
 * drag from it alone. The resolver asks the narrower question — is this lane
 * served? — before it honours a port's declared `x-data-type`. Both must read
 * the same list or SCH-10's coupling breaks: a lane the payload never declares
 * is compatible with nothing in the editor, not even with another port of its
 * own lane.
 *
 * @see \Drupal\flowdrop\Enum\PortDataType
 * @see \Drupal\flowdrop_node_type\Service\PortShapeRegistry
 *
 * @internal
 *   This interface is not part of the public API and may change without notice.
 */
interface PortConfigurationInterface {

  /**
   * The full served payload: shipped lanes, shapes, then the site's overlay.
   *
   * @return array<string, mixed>
   *   The port configuration, with `version`, `defaultDataType`, `dataTypes`
   *   and `compatibilityRules`.
   */
  public function build(): array;

  /**
   * Every lane id the payload declares.
   *
   * @return list<string>
   *   The lane ids, in served order.
   */
  public function laneIds(): array;

  /**
   * Whether a lane id is one the payload declares.
   *
   * This is the question to ask before honouring a declared lane — NOT
   * `PortDataType::tryFrom()`, which answers the narrower "is it one FlowDrop
   * ships" and so silently drops a lane a site legitimately added.
   *
   * @param string $id
   *   The lane id.
   *
   * @return bool
   *   TRUE when the lane is served.
   */
  public function hasLane(string $id): bool;

  /**
   * The cache tags a response built from this payload depends on.
   *
   * @return list<string>
   *   The site overlay's config tag plus the shape list tag.
   */
  public function cacheTags(): array;

}
