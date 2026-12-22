<?php

namespace Drupal\entity_module_bundle_plugin_test;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Plugin\DefaultPluginManager;
use Drupal\entity_module_bundle_plugin_test\Attribute\BundleTestPlugin;

/**
 * Manages discovery and instantiation of BundlePluginTest plugins.
 *
 * @see \Drupal\entity_module_bundle_plugin_test\Attribute\BundleTestPlugin
 * @see plugin_api
 */
class BundlePluginTestManager extends DefaultPluginManager {

  public function __construct(\Traversable $namespaces, CacheBackendInterface $cache_backend, ModuleHandlerInterface $module_handler) {
    parent::__construct('Plugin/BundlePluginTest', $namespaces, $module_handler, 'Drupal\entity_module_bundle_plugin_test\Plugin\BundlePluginTest\BundlePluginTestInterface', BundleTestPlugin::class);

    $this->alterInfo('bundle_plugin_test_info');
    $this->setCacheBackend($cache_backend, 'bundle_plugin_test_plugins');
  }

}
