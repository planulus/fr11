<?php

namespace Drupal\entity_module_bundle_plugin_test\Attribute;

use Drupal\Component\Plugin\Attribute\AttributeBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * The bundle plugin test attribute.
 *
 * @group entity
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
class BundleTestPlugin extends AttributeBase {

  /**
   * Constructs a new BundlePluginTest instance.
   *
   * @param string $id
   *   The plugin ID.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup $label
   *   The human-readable name of the plugin.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup|null $description
   *   (optional) The human-readable description of the plugin.
   */
  public function __construct(
    public readonly string $id,
    public readonly TranslatableMarkup $label,
    public readonly TranslatableMarkup|null $description = NULL,
  ) {}

}
