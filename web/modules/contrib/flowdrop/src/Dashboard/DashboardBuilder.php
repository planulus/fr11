<?php

declare(strict_types=1);

namespace Drupal\flowdrop\Dashboard;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Session\AccountInterface;
use Symfony\Component\Routing\Exception\RouteNotFoundException;

/**
 * Assembles dashboard pages from declared sections and cards.
 *
 * This is the one place that knows how a card becomes markup, and the one place
 * that resolves availability, access, and cacheability. Centralising all three
 * is deliberate: a card implementation states what it depends on, and cannot
 * forget to bubble it, because bubbling is not its job.
 *
 * @see \Drupal\flowdrop\Dashboard\DashboardCardInterface
 */
class DashboardBuilder implements DashboardBuilderInterface {

  /**
   * Constructs a DashboardBuilder.
   *
   * @param \Drupal\flowdrop\Dashboard\DashboardCardManagerInterface $cardManager
   *   The dashboard card plugin manager.
   * @param \Drupal\flowdrop\Dashboard\DashboardLayoutRepositoryInterface $layout
   *   The page and section repository.
   * @param \Drupal\flowdrop\Dashboard\DashboardIconRepositoryInterface $icons
   *   The icon repository.
   * @param \Drupal\Core\Session\AccountInterface $currentUser
   *   The current user.
   */
  public function __construct(
    protected readonly DashboardCardManagerInterface $cardManager,
    protected readonly DashboardLayoutRepositoryInterface $layout,
    protected readonly DashboardIconRepositoryInterface $icons,
    protected readonly AccountInterface $currentUser,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function buildPage(string $pageId): array {
    $page = $this->layout->getPage($pageId);

    // The set of cards and sections is itself a cacheable thing: installing a
    // module changes it.
    $cacheability = new CacheableMetadata();
    $cacheability->addCacheTags(['flowdrop_dashboard_cards']);

    $main = [
      '#type' => 'container',
      '#attributes' => [
        'class' => ['fd-dashboard-main', 'fd-dashboard-main--constrained'],
      ],
    ];

    if ($page !== NULL && (string) $page->description !== '') {
      $main['description'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $page->description,
        '#attributes' => ['class' => ['fd-text-secondary', 'fd-mb-6']],
      ];
    }

    foreach ($this->layout->getSectionsForPage($pageId) as $sectionId => $section) {
      $rendered = $this->buildSection($section, $cacheability);
      if ($rendered !== NULL) {
        $main[$sectionId] = $rendered;
      }
    }

    $build = [
      '#type' => 'container',
      '#attributes' => ['class' => ['fd-dashboard-layout']],
      '#attached' => [
        'library' => [
          'flowdrop_ui_components/dashboard-layout',
          'flowdrop_ui_components/base',
        ],
      ],
      'main' => $main,
    ];

    // applyTo() takes the build by reference, which widens its inferred shape.
    $cacheability->applyTo($build);

    /** @var array<string, mixed> $result */
    $result = $build;

    return $result;
  }

  /**
   * Builds one section, or NULL when it has nothing to show.
   *
   * @param \Drupal\flowdrop\Dashboard\DashboardSection $section
   *   The section.
   * @param \Drupal\Core\Cache\CacheableMetadata $cacheability
   *   Collects the cacheability of everything consulted.
   *
   * @return array<string, mixed>|null
   *   The render array, or NULL if no card in the section is visible.
   */
  protected function buildSection(DashboardSection $section, CacheableMetadata $cacheability): ?array {
    $items = [];

    foreach ($this->cardManager->getCardsForSection($section->id) as $cardId => $card) {
      $item = $this->buildCard($card, $section, $cacheability);
      if ($item !== NULL) {
        $items[$cardId] = $item;
      }
    }

    // An empty section is a heading over nothing. Drop it.
    if ($items === []) {
      return NULL;
    }

    $build = [
      '#type' => 'container',
      '#attributes' => [
        'class' => array_merge(['fd-section'], $section->classes),
      ],
    ];

    if ((string) $section->title !== '') {
      $build['header'] = [
        '#type' => 'container',
        '#attributes' => ['class' => ['fd-section__header']],
        'title' => [
          '#type' => 'html_tag',
          '#tag' => 'h2',
          '#value' => $section->title,
          '#attributes' => ['class' => ['fd-section__title']],
        ],
      ];
    }

    $build['items'] = [
      '#type' => 'component',
      '#component' => 'flowdrop_ui_components:grid',
      '#props' => [
        'variant' => $section->gridVariant,
        'stagger' => TRUE,
      ],
      '#slots' => ['default' => $items],
    ];

    return $build;
  }

  /**
   * Builds one card, or NULL when it should not be shown.
   *
   * @param \Drupal\flowdrop\Dashboard\DashboardCardInterface $card
   *   The card.
   * @param \Drupal\flowdrop\Dashboard\DashboardSection $section
   *   The section being rendered, which decides the presentation.
   * @param \Drupal\Core\Cache\CacheableMetadata $cacheability
   *   Collects the cacheability of everything consulted.
   *
   * @return array<string, mixed>|null
   *   The render array, or NULL if the card is unavailable or inaccessible.
   */
  protected function buildCard(
    DashboardCardInterface $card,
    DashboardSection $section,
    CacheableMetadata $cacheability,
  ): ?array {
    // The card is consulted either way, so its cacheability counts even when it
    // turns out to be hidden — otherwise a card appearing later would be
    // served from a cache entry built while it was absent.
    $cacheability->addCacheableDependency($card);

    $url = $card->url();
    if ($url === NULL) {
      return NULL;
    }

    try {
      $access = $card->access($this->currentUser);
      $cacheability->addCacheableDependency($access);
      if (!$access->isAllowed()) {
        return NULL;
      }

      // Generate with cacheability so anything the URL depends on — an access
      // check, a language negotiation — reaches the page.
      $generated = $url->toString(TRUE);
    }
    catch (RouteNotFoundException) {
      // The card names a route no enabled module provides. That is the normal
      // way an optional integration reports "not here", not an error.
      return NULL;
    }

    $cacheability->addCacheableDependency($generated);

    $count = $card->count();
    $icon = $card->icon();
    $iconMarkup = $icon === NULL ? NULL : $this->icons->getIcon($icon);

    return match ($section->presentation) {
      CardPresentation::StatCard => $count === NULL ? NULL : [
        '#type' => 'component',
        '#component' => $section->presentation->componentId(),
        '#props' => array_filter([
          'value' => (string) $count,
          'label' => (string) $card->label(),
          'variant' => $card->variant(),
          'url' => $generated->getGeneratedUrl(),
          'icon' => $iconMarkup,
        ], static fn (mixed $value): bool => $value !== NULL),
      ],
      CardPresentation::ActionLink => [
        '#type' => 'component',
        '#component' => $section->presentation->componentId(),
        '#props' => array_filter([
          'title' => (string) $card->label(),
          'description' => (string) $card->description(),
          'url' => $generated->getGeneratedUrl(),
          'icon' => $iconMarkup,
          'badge' => $count,
        ], static fn (mixed $value): bool => $value !== NULL),
      ],
    };
  }

}
