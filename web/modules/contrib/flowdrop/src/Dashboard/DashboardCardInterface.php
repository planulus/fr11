<?php

declare(strict_types=1);

namespace Drupal\flowdrop\Dashboard;

use Drupal\Component\Plugin\PluginInspectionInterface;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Cache\CacheableDependencyInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;

/**
 * Defines a card shown on a FlowDrop dashboard page.
 *
 * A card is a single tile — an entity count, a link to a settings form, a
 * task shortcut. Cards declare which sections they belong to; the section
 * decides how the card is presented (as a stat tile or as an action link), so
 * one card can appear in more than one place without being declared twice.
 *
 * Modules contribute cards from `MODULE.flowdrop_dashboard_cards.yml`. A purely
 * static card — title, description, route, icon — needs no PHP at all and is
 * served by the default plugin class. Supply `class:` (or `deriver:`) only when
 * the card needs to compute something, such as a count.
 *
 * Implementations are cache-aware by contract: whatever a card reads to
 * produce its label, count, URL, or access result must be reflected in its
 * cache tags and contexts. The dashboard merges those into the page, so a card
 * that reports its dependencies honestly cannot go stale, and one that does
 * not will.
 *
 * @see \Drupal\flowdrop\Plugin\DashboardCard\StaticCard
 * @see \Drupal\flowdrop\Plugin\DashboardCard\EntityCollectionCard
 * @see \Drupal\flowdrop\Dashboard\DashboardCardManager
 * @see flowdrop.api.php
 *
 * @api
 */
interface DashboardCardInterface extends PluginInspectionInterface, CacheableDependencyInterface {

  /**
   * Returns the card's human-readable title.
   *
   * @return string|\Drupal\Core\StringTranslation\TranslatableMarkup
   *   The title.
   */
  public function label(): string|TranslatableMarkup;

  /**
   * Returns the card's supporting description.
   *
   * Shown by action-link presentations and ignored by stat presentations, which
   * have no room for it.
   *
   * @return string|\Drupal\Core\StringTranslation\TranslatableMarkup
   *   The description, or an empty string when the card has none.
   */
  public function description(): string|TranslatableMarkup;

  /**
   * Returns the card's destination.
   *
   * Returning NULL removes the card from the dashboard entirely. That is the
   * supported way to say "the thing I point at is not available here" — a
   * missing route, an uninstalled entity type, an unconfigured backend.
   *
   * @return \Drupal\Core\Url|null
   *   The destination URL, or NULL if the card is unavailable.
   */
  public function url(): ?Url;

  /**
   * Returns the name of the icon to render.
   *
   * Resolved against the icon repository. Unknown names render no icon rather
   * than failing, so an icon typo never takes a dashboard down.
   *
   * @return string|null
   *   The icon name, or NULL for no icon.
   *
   * @see \Drupal\flowdrop\Dashboard\DashboardIconRepositoryInterface
   */
  public function icon(): ?string;

  /**
   * Returns the numeric value associated with the card.
   *
   * Used as the value of a stat presentation and as the badge of an action-link
   * presentation. Cards with nothing to count return NULL; a stat section will
   * then skip them, since a stat tile with no number is not a stat tile.
   *
   * @return int|null
   *   The count, or NULL if the card has no associated number.
   */
  public function count(): ?int;

  /**
   * Returns the visual variant for the card.
   *
   * Lets a card signal urgency — for example, pending human-in-the-loop
   * interrupts turning "warning" once the count is above zero.
   *
   * @return string
   *   One of: default, primary, success, warning, error.
   */
  public function variant(): string;

  /**
   * Checks whether the given account may see this card.
   *
   * Defaults to the access result of the card's own URL, so a card is hidden
   * from anyone who could not follow it. Override only to add a condition the
   * destination route does not already express.
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The account to check.
   *
   * @return \Drupal\Core\Access\AccessResultInterface
   *   The access result, carrying its own cacheability.
   */
  public function access(AccountInterface $account): AccessResultInterface;

  /**
   * Returns the card's default sort weight.
   *
   * @return int
   *   The weight; lower sorts first.
   */
  public function weight(): int;

  /**
   * Returns the card's sort weight within one section.
   *
   * A card can sit in a different position in each section it belongs to — a
   * card may be the last stat but the first configuration link. Declare that by
   * giving `sections` a mapping of section ID to weight instead of a list.
   *
   * @param string $sectionId
   *   The section ID.
   *
   * @return int
   *   The weight within that section, defaulting to the card's own weight.
   */
  public function weightInSection(string $sectionId): int;

  /**
   * Returns the IDs of the sections this card belongs to.
   *
   * @return list<string>
   *   The section IDs.
   */
  public function sections(): array;

}
