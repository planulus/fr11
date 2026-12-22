<?php

namespace Drupal\entity_module_bundle_plugin_test\Entity;

use Drupal\Core\Entity\Attribute\ContentEntityType;
use Drupal\Core\Entity\ContentEntityBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Defines the 'entity_test_bundle_plugin' entity class.
 *
 * @ContentEntityType(
 *   id = "entity_test_bundle_plugin",
 *   label = @Translation("Entity test bundle plugin"),
 *   bundle_label = @Translation("Bundle Plugin Test"),
 *   bundle_plugin_type = "bundle_plugin_test",
 *   base_table = "entity_test_bundle_plugin",
 *   admin_permission = "administer content",
 *   fieldable = TRUE,
 *   entity_keys = {
 *     "id" = "method_id",
 *     "uuid" = "uuid",
 *     "bundle" = "type"
 *   },
 * )
 */
#[ContentEntityType(
  id: 'entity_test_bundle_plugin',
  label: new TranslatableMarkup('Entity test bundle plugin'),
  entity_keys: [
    'id' => 'method_id',
    'uuid' => 'uuid',
    'bundle' => 'type',
  ],
  admin_permission: 'administer content',
  bundle_label: new TranslatableMarkup('Bundle Plugin Test'),
  base_table: 'entity_test_bundle_plugin',
  additional: [
    'bundle_plugin_type' => 'bundle_plugin_test',
  ]
)]
class EntityTestBundlePlugin extends ContentEntityBase {

}
