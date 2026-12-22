<?php

namespace Drupal\entity_module_test\Hook;

use Drupal\Core\Hook\Attribute\Hook;

/**
 * Hook implementations for entity_module_test.
 */
class EntityModuleTestHooks {
  /**
   * @file
   * Hooks for entity_module_test.
   */

  /**
   * Implements hook_entity_bundle_info().
   */
  #[Hook('entity_bundle_info')]
  public function entityBundleInfo() {
    $bundles['entity_test_enhanced']['default']['label'] = t('Default');
    $bundles['entity_test_enhanced']['first']['label'] = t('First');
    $bundles['entity_test_enhanced']['second']['label'] = t('Second');
    $bundles['entity_test_enhanced_with_owner']['default']['label'] = t('Default');
    $bundles['entity_test_enhanced_with_owner']['first']['label'] = t('First');
    $bundles['entity_test_enhanced_with_owner']['second']['label'] = t('Second');
    return $bundles;
  }

}
