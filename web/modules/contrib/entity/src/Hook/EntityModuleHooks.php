<?php

namespace Drupal\entity\Hook;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\entity\BundlePlugin\BundlePluginInstallerInterface;
use Drupal\entity\BundlePlugin\BundlePluginProvider;

/**
 * Module hooks for entity module.
 */
class EntityModuleHooks {

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected BundlePluginProvider $bundlePluginProvider,
    protected BundlePluginInstallerInterface $bundlePluginInstaller,
  ) {

  }

  /**
   * Implements hook_modules_installed().
   */
  #[Hook('modules_installed')]
  public function modulesInstalled($modules) {
    foreach ($this->bundlePluginProvider->getBundlePluginEntityTypes() as $entity_type) {
      $this->bundlePluginInstaller->installBundles($entity_type, $modules);
    }
  }

  /**
   * Implements hook_module_preuninstall().
   */
  #[Hook('module_preuninstall')]
  public function modulePreuninstall($module) {
    foreach ($this->bundlePluginProvider->getBundlePluginEntityTypes() as $entity_type) {
      $this->bundlePluginInstaller->uninstallBundles($entity_type, [
        $module,
      ]);
    }
  }

}
