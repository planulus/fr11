<?php

declare(strict_types=1);

namespace Drupal\flowdrop\Dashboard;

use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * A titled group of cards within a page.
 *
 * Declared under the `sections:` key of `MODULE.flowdrop_dashboard.yml`. The
 * section owns the presentation, so assigning a card to a stat section and a
 * link section is all it takes to render it both ways.
 *
 * @api
 */
final readonly class DashboardSection {

  /**
   * Constructs a DashboardSection.
   *
   * @param string $id
   *   The section ID, referenced by cards.
   * @param string $page
   *   The ID of the page this section appears on.
   * @param \Drupal\flowdrop\Dashboard\CardPresentation $presentation
   *   How cards in this section are rendered.
   * @param string|\Drupal\Core\StringTranslation\TranslatableMarkup $title
   *   The section heading; an empty string renders no heading.
   * @param string $gridVariant
   *   The grid component variant: stats, actions, or cards.
   * @param int $weight
   *   Sort weight within the page; lower sorts first.
   * @param list<string> $classes
   *   Extra classes added to the section wrapper alongside `fd-section`.
   * @param string $provider
   *   The module that declared the section.
   */
  public function __construct(
    public string $id,
    public string $page,
    public CardPresentation $presentation,
    public string|TranslatableMarkup $title = '',
    public string $gridVariant = 'actions',
    public int $weight = 0,
    public array $classes = [],
    public string $provider = '',
  ) {}

  /**
   * Builds a section from a declaration.
   *
   * @param string $id
   *   The section ID.
   * @param array<string, mixed> $declaration
   *   The YAML declaration.
   * @param string $provider
   *   The declaring module.
   *
   * @return self
   *   The section.
   */
  public static function fromDeclaration(string $id, array $declaration, string $provider): self {
    $presentation = CardPresentation::fromDeclaration($declaration['presentation'] ?? NULL);
    $title = $declaration['title'] ?? '';
    $gridVariant = $declaration['grid_variant'] ?? NULL;

    return new self(
      id: $id,
      page: self::asString($declaration['page'] ?? ''),
      presentation: $presentation,
      title: $title instanceof TranslatableMarkup ? $title : (string) (is_scalar($title) ? $title : ''),
      gridVariant: is_string($gridVariant) && $gridVariant !== ''
        ? $gridVariant
        : ($presentation === CardPresentation::StatCard ? 'stats' : 'actions'),
      weight: self::asInt($declaration['weight'] ?? 0),
      classes: self::classList($declaration['classes'] ?? []),
      provider: $provider,
    );
  }

  /**
   * Normalises a declared value to a string.
   *
   * @param mixed $value
   *   The declared value.
   *
   * @return string
   *   The string.
   */
  private static function asString(mixed $value): string {
    return is_scalar($value) ? (string) $value : '';
  }

  /**
   * Normalises a declared value to an integer.
   *
   * @param mixed $value
   *   The declared value.
   *
   * @return int
   *   The integer.
   */
  private static function asInt(mixed $value): int {
    return is_numeric($value) ? (int) $value : 0;
  }

  /**
   * Normalises the declared class list.
   *
   * @param mixed $value
   *   The declared value.
   *
   * @return list<string>
   *   The classes.
   */
  private static function classList(mixed $value): array {
    if (!is_array($value)) {
      return [];
    }

    $classes = [];
    foreach ($value as $class) {
      if (is_string($class) && $class !== '') {
        $classes[] = $class;
      }
    }

    return $classes;
  }

}
