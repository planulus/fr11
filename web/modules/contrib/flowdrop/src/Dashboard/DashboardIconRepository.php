<?php

declare(strict_types=1);

namespace Drupal\flowdrop\Dashboard;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Discovery\YamlDiscovery;
use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\Extension\ModuleHandlerInterface;

/**
 * Loads dashboard icons declared in `MODULE.flowdrop_dashboard_icons.yml`.
 *
 * The resolved markup is cached, so the per-request cost is a single cache get
 * regardless of how many icons a page renders.
 *
 * @see \Drupal\flowdrop\Dashboard\DashboardIconRepositoryInterface
 */
class DashboardIconRepository implements DashboardIconRepositoryInterface {

  private const CACHE_ID = 'flowdrop_dashboard_icons';

  /**
   * Icon markup keyed by name, or NULL before the first load.
   *
   * @var array<string, string>|null
   */
  private ?array $icons = NULL;

  /**
   * Constructs a DashboardIconRepository.
   *
   * @param \Drupal\Core\Extension\ModuleHandlerInterface $moduleHandler
   *   The module handler.
   * @param \Drupal\Core\Extension\ModuleExtensionList $moduleExtensionList
   *   The module extension list, used to resolve declared paths.
   * @param \Drupal\Core\Cache\CacheBackendInterface $cacheBackend
   *   The cache backend.
   */
  public function __construct(
    protected readonly ModuleHandlerInterface $moduleHandler,
    protected readonly ModuleExtensionList $moduleExtensionList,
    protected readonly CacheBackendInterface $cacheBackend,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getIcon(string $name): ?string {
    return $this->icons()[$name] ?? NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function getIconNames(): array {
    $names = array_keys($this->icons());
    sort($names);

    return $names;
  }

  /**
   * Returns all icon markup keyed by name.
   *
   * @return array<string, string>
   *   The icons.
   */
  private function icons(): array {
    if ($this->icons !== NULL) {
      return $this->icons;
    }

    $cached = $this->cacheBackend->get(self::CACHE_ID);
    if ($cached !== FALSE && is_array($cached->data)) {
      /** @var array<string, string> $data */
      $data = $cached->data;
      $this->icons = $data;

      return $this->icons;
    }

    $this->icons = $this->load();
    $this->cacheBackend->set(
      self::CACHE_ID,
      $this->icons,
      CacheBackendInterface::CACHE_PERMANENT,
      ['flowdrop_dashboard_cards'],
    );

    return $this->icons;
  }

  /**
   * Reads every declared icon file.
   *
   * @return array<string, string>
   *   Icon markup keyed by name.
   */
  private function load(): array {
    $discovery = new YamlDiscovery('flowdrop_dashboard_icons', $this->moduleHandler->getModuleDirectories());

    $icons = [];
    foreach ($discovery->findAll() as $provider => $declarations) {
      if (!is_array($declarations)) {
        continue;
      }
      foreach ($declarations as $name => $relativePath) {
        if (!is_string($name) || !is_string($relativePath) || $relativePath === '') {
          continue;
        }
        $markup = $this->read((string) $provider, $relativePath);
        if ($markup !== NULL) {
          $icons[$name] = $markup;
        }
      }
    }

    return $icons;
  }

  /**
   * Reads one icon file relative to its declaring module.
   *
   * @param string $provider
   *   The declaring module.
   * @param string $relativePath
   *   The module-relative path.
   *
   * @return string|null
   *   The markup, or NULL if the file is missing or unreadable.
   */
  private function read(string $provider, string $relativePath): ?string {
    try {
      $modulePath = $this->moduleExtensionList->getPath($provider);
    }
    catch (\InvalidArgumentException) {
      // The declaring module vanished between discovery and read.
      return NULL;
    }

    // Refuse to escape the declaring module's directory. Icon paths come from
    // YAML, and YAML is a file an attacker with repository access could edit.
    if (str_contains($relativePath, '..')) {
      return NULL;
    }

    $path = $modulePath . '/' . ltrim($relativePath, '/');
    if (!is_file($path) || !is_readable($path)) {
      return NULL;
    }

    $markup = file_get_contents($path);

    return $markup === FALSE ? NULL : trim($markup);
  }

}
