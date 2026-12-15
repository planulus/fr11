<?php

declare(strict_types=1);

namespace Drupal\flowdrop\Dashboard;

/**
 * How a section renders the cards assigned to it.
 *
 * The presentation belongs to the section, not the card. That separation is
 * what lets a single card declaration appear as a stat tile in one section and
 * as a navigation link in another, instead of being written out twice.
 *
 * @api
 */
enum CardPresentation: string {

  // A compact tile showing a number and a label. Cards with no count are
  // skipped: a stat tile without a number is not one.
  case StatCard = 'stat_card';

  // A link card showing a title, a description, and an optional count badge.
  case ActionLink = 'action_link';

  /**
   * Returns the presentation for a declared value, falling back to a default.
   *
   * A section declaring an unknown presentation renders as action links rather
   * than failing, so an unrecognised value in contrib YAML degrades instead of
   * breaking the page.
   *
   * @param mixed $value
   *   The value declared in YAML.
   *
   * @return self
   *   The presentation.
   */
  public static function fromDeclaration(mixed $value): self {
    return is_string($value) ? (self::tryFrom($value) ?? self::ActionLink) : self::ActionLink;
  }

  /**
   * Returns the SDC component ID that renders this presentation.
   *
   * @return string
   *   The component ID.
   */
  public function componentId(): string {
    return match ($this) {
      self::StatCard => 'flowdrop_ui_components:stat-card',
      self::ActionLink => 'flowdrop_ui_components:action-link',
    };
  }

}
