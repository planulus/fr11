<?php

declare(strict_types=1);

namespace Drupal\flowdrop\Dashboard;

use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * A dashboard page: a route's worth of sections.
 *
 * Pages are declared under the `pages:` key of `MODULE.flowdrop_dashboard.yml`.
 * A module adding a page also adds a route pointing at
 * FlowDropDashboardController::page() with a matching `page` default; nothing
 * else in the base module has to change.
 *
 * @api
 */
final readonly class DashboardPage {

  /**
   * Constructs a DashboardPage.
   *
   * @param string $id
   *   The page ID, matched against the route's `page` default.
   * @param string|\Drupal\Core\StringTranslation\TranslatableMarkup $title
   *   The page title.
   * @param string|\Drupal\Core\StringTranslation\TranslatableMarkup $description
   *   Introductory copy shown above the sections, or an empty string.
   * @param string $provider
   *   The module that declared the page.
   */
  public function __construct(
    public string $id,
    public string|TranslatableMarkup $title = '',
    public string|TranslatableMarkup $description = '',
    public string $provider = '',
  ) {}

  /**
   * Builds a page from a declaration.
   *
   * @param string $id
   *   The page ID.
   * @param array<string, mixed> $declaration
   *   The YAML declaration.
   * @param string $provider
   *   The declaring module.
   *
   * @return self
   *   The page.
   */
  public static function fromDeclaration(string $id, array $declaration, string $provider): self {
    return new self(
      id: $id,
      title: self::asText($declaration['title'] ?? ''),
      description: self::asText($declaration['description'] ?? ''),
      provider: $provider,
    );
  }

  /**
   * Normalises a declared value to renderable text.
   *
   * @param mixed $value
   *   The declared value.
   *
   * @return string|\Drupal\Core\StringTranslation\TranslatableMarkup
   *   The text.
   */
  private static function asText(mixed $value): string|TranslatableMarkup {
    return $value instanceof TranslatableMarkup ? $value : (string) (is_scalar($value) ? $value : '');
  }

}
