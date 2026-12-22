<?php

namespace Drupal\entity\BundlePlugin;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleUninstallValidatorInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslationInterface;

/**
 * Prevents uninstalling modules with bundle plugins in case of found data.
 */
class BundlePluginUninstallValidator implements ModuleUninstallValidatorInterface {

  use StringTranslationTrait;

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    TranslationInterface $string_translation,
    protected BundlePluginProvider $bundlePluginProvider,
  ) {
    $this->stringTranslation = $string_translation;
  }

  /**
   * {@inheritdoc}
   */
  public function validate($module) {
    $reasons = [];

    foreach ($this->bundlePluginProvider->getBundlePluginEntityTypes() as $entity_type) {
      /** @var \Drupal\entity\BundlePlugin\BundlePluginHandler $bundle_handler */
      $bundle_handler = $this->entityTypeManager->getHandler($entity_type->id(), 'bundle_plugin');
      $bundles = $bundle_handler->getBundleInfo();

      // We find all bundles which have to be removed due to the uninstallation.
      $bundles_filtered_by_module = array_filter($bundles, function ($bundle_info) use ($module) {
        return $module === $bundle_info['provider'];
      });

      if (!empty($bundles_filtered_by_module)) {
        $bundle_keys_with_content = array_filter(array_keys($bundles_filtered_by_module), function ($bundle) use ($entity_type) {
          $result = $this->entityTypeManager->getStorage($entity_type->id())->getQuery()
            ->condition($entity_type->getKey('bundle'), $bundle)
            ->range(0, 1)
            ->accessCheck(TRUE)
            ->execute();
          return !empty($result);
        });

        $bundles_with_content = array_intersect_key($bundles_filtered_by_module, array_flip($bundle_keys_with_content));

        foreach ($bundles_with_content as $bundle) {
          $reasons[] = $this->t('There is data for the bundle @bundle on the entity type @entity_type. Please remove all content before uninstalling the module.', [
            '@bundle' => $bundle['label'],
            '@entity_type' => $entity_type->getLabel(),
          ]);
        }
      }
    }

    return $reasons;
  }

}
