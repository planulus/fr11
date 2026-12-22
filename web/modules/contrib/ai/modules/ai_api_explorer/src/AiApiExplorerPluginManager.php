<?php

declare(strict_types=1);

namespace Drupal\ai_api_explorer;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Plugin\DefaultPluginManager;
use Drupal\ai_api_explorer\Attribute\AiApiExplorer;

/**
 * AiApiExplorer plugin manager.
 */
final class AiApiExplorerPluginManager extends DefaultPluginManager {

  /**
   * Constructs the object.
   */
  public function __construct(\Traversable $namespaces, CacheBackendInterface $cache_backend, ModuleHandlerInterface $module_handler) {
    parent::__construct('Plugin/AiApiExplorer', $namespaces, $module_handler, AiApiExplorerInterface::class, AiApiExplorer::class);
    $this->alterInfo('ai_api_explorer_info');
    $this->setCacheBackend($cache_backend, 'ai_api_explorer_plugins');
  }

  /**
   * The services explorers share, set by the container.
   */
  protected ?ExplorerRunManager $runManager = NULL;

  /**
   * The date formatter.
   */
  protected ?DateFormatterInterface $dateFormatter = NULL;

  /**
   * The time service.
   */
  protected ?TimeInterface $time = NULL;

  /**
   * Sets the services handed to every explorer the manager creates.
   *
   * Explorers from other modules override create() with their own
   * constructor arguments, so these are set after creation instead.
   *
   * @param \Drupal\ai_api_explorer\ExplorerRunManager $run_manager
   *   The run manager.
   * @param \Drupal\Core\Datetime\DateFormatterInterface $date_formatter
   *   The date formatter.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   The time service.
   */
  public function setExplorerServices(ExplorerRunManager $run_manager, DateFormatterInterface $date_formatter, TimeInterface $time): void {
    $this->runManager = $run_manager;
    $this->dateFormatter = $date_formatter;
    $this->time = $time;
  }

  /**
   * {@inheritdoc}
   */
  public function createInstance($plugin_id, array $configuration = []) {
    $instance = parent::createInstance($plugin_id, $configuration);
    if ($instance instanceof AiApiExplorerPluginBase && $this->runManager && $this->dateFormatter && $this->time) {
      $instance->setExplorerServices($this->runManager, $this->dateFormatter, $this->time);
    }
    return $instance;
  }

}
