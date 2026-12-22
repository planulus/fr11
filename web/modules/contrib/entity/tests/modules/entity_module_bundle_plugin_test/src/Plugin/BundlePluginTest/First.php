<?php

namespace Drupal\entity_module_bundle_plugin_test\Plugin\BundlePluginTest;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\entity\BundleFieldDefinition;
use Drupal\Core\Plugin\PluginBase;
use Drupal\entity_module_bundle_plugin_test\Attribute\BundleTestPlugin;

/**
 * Provides the first bundle plugin.
 */
#[BundleTestPlugin(
  id: 'first',
  label: new TranslatableMarkup('First'),
  description: new TranslatableMarkup('Some description'),
)]
class First extends PluginBase implements BundlePluginTestInterface {

  /**
   * {@inheritdoc}
   */
  public function buildFieldDefinitions() {
    $fields = [];
    $fields['first_mail'] = BundleFieldDefinition::create('email')
      ->setLabel($this->t('Email'))
      ->setRequired(TRUE);

    return $fields;
  }

}
