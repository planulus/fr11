<?php

declare(strict_types=1);

namespace Drupal\flowdrop\Dashboard;

use Drupal\Component\Plugin\Discovery\DiscoveryInterface;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Plugin\DefaultPluginManager;
use Drupal\Core\Plugin\Discovery\ContainerDerivativeDiscoveryDecorator;
use Drupal\Core\Plugin\Discovery\YamlDiscovery;
use Drupal\Core\Plugin\Factory\ContainerFactory;

/**
 * Manages dashboard card plugins declared in YAML.
 *
 * Cards are discovered from `MODULE.flowdrop_dashboard_cards.yml`, following
 * the same shape as core's local task and local action definitions. A module
 * that only needs to link somewhere writes YAML and no PHP; supplying `class:`
 * or `deriver:` opts into a plugin class when the card has to compute
 * something.
 *
 * Discovery only visits enabled modules, which is what lets the base module
 * stop asking `moduleExists()` about its own dependents: an uninstalled module
 * simply contributes no cards.
 *
 * @see \Drupal\flowdrop\Dashboard\DashboardCardInterface
 *
 * @api
 */
class DashboardCardManager extends DefaultPluginManager implements DashboardCardManagerInterface {

  /**
   * Default values for every dashboard card definition.
   *
   * @var array<string, mixed>
   */
  protected $defaults = [
    // The plugin ID, set by the discovery from the top-level YAML key.
    'id' => NULL,
    // The card title.
    'title' => '',
    // Supporting copy, shown by action-link presentations.
    'description' => '',
    // The route the card links to.
    'route_name' => NULL,
    // Parameters for that route.
    'route_parameters' => [],
    // IDs of the sections the card appears in.
    'sections' => [],
    // Icon name, resolved by the icon repository.
    'icon' => NULL,
    // Stat-card colour variant.
    'variant' => 'default',
    // Sort weight within each section.
    'weight' => 0,
    // Entity type ID, read by EntityCollectionCard.
    'entity_type' => NULL,
    // Default implementation: a link with no computed state.
    'class' => 'Drupal\flowdrop\Plugin\DashboardCard\StaticCard',
  ];

  /**
   * Constructs a DashboardCardManager.
   *
   * @param \Drupal\Core\Extension\ModuleHandlerInterface $module_handler
   *   The module handler.
   * @param \Drupal\Core\Cache\CacheBackendInterface $cache_backend
   *   The cache backend for discovered definitions.
   */
  public function __construct(ModuleHandlerInterface $module_handler, CacheBackendInterface $cache_backend) {
    // Bypass the parent constructor: it assumes attribute-based discovery, and
    // this manager is YAML-first.
    $this->factory = new ContainerFactory($this, DashboardCardInterface::class);
    $this->moduleHandler = $module_handler;
    $this->alterInfo('flowdrop_dashboard_cards');
    $this->setCacheBackend($cache_backend, 'flowdrop_dashboard_cards', ['flowdrop_dashboard_cards']);
  }

  /**
   * {@inheritdoc}
   */
  protected function getDiscovery() {
    if (!$this->discovery instanceof DiscoveryInterface) {
      $discovery = new YamlDiscovery('flowdrop_dashboard_cards', $this->moduleHandler->getModuleDirectories());
      $discovery->addTranslatableProperty('title', 'title_context');
      $discovery->addTranslatableProperty('description', 'description_context');
      $this->discovery = new ContainerDerivativeDiscoveryDecorator($discovery);
    }

    return $this->discovery;
  }

  /**
   * {@inheritdoc}
   */
  public function getCardsForSection(string $sectionId): array {
    $cards = [];

    foreach ($this->getDefinitions() as $id => $definition) {
      if (!is_array($definition)) {
        continue;
      }
      // Cheap pre-filter on the definition so only cards that could belong to
      // this section are instantiated.
      $sections = $definition['sections'] ?? [];
      if (!is_array($sections) || !$this->declaresSection($sections, $sectionId)) {
        continue;
      }

      $card = $this->createInstance((string) $id);
      if ($card instanceof DashboardCardInterface && in_array($sectionId, $card->sections(), TRUE)) {
        $cards[(string) $id] = $card;
      }
    }

    uasort(
      $cards,
      static fn (DashboardCardInterface $a, DashboardCardInterface $b): int =>
        $a->weightInSection($sectionId) <=> $b->weightInSection($sectionId),
    );

    return $cards;
  }

  /**
   * Checks whether a declaration names a section, in either shape.
   *
   * @param array<int|string, mixed> $sections
   *   The declared `sections` value: a list of IDs, or a mapping of ID to
   *   weight.
   * @param string $sectionId
   *   The section ID to look for.
   *
   * @return bool
   *   TRUE if the declaration names the section.
   */
  private function declaresSection(array $sections, string $sectionId): bool {
    return in_array($sectionId, $sections, TRUE) || array_key_exists($sectionId, $sections);
  }

}
