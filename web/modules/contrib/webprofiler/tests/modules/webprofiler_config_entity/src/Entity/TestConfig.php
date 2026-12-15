<?php

declare(strict_types=1);

namespace Drupal\webprofiler_config_entity\Entity;

use Drupal\Core\Config\Entity\ConfigEntityBase;
use Drupal\Core\Entity\Attribute\ConfigEntityType;
use Drupal\Core\Entity\EntityDeleteForm;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\webprofiler_config_entity\Form\TestConfigForm;
use Drupal\webprofiler_config_entity\TestConfigInterface;
use Drupal\webprofiler_config_entity\TestConfigListBuilder;
use Drupal\webprofiler_config_entity\TestConfigStorage;

/**
 * Defines the testconfig entity type.
 */
#[ConfigEntityType(
  id: 'testconfig',
  label: new TranslatableMarkup('TestConfig'),
  label_collection: new TranslatableMarkup('TestConfigs'),
  label_singular: new TranslatableMarkup('testconfig'),
  label_plural: new TranslatableMarkup('testconfigs'),
  config_prefix: 'testconfig',
  entity_keys: [
    'id' => 'id',
    'label' => 'label',
    'uuid' => 'uuid',
  ],
  handlers: [
    'list_builder' => TestConfigListBuilder::class,
    'storage' => TestConfigStorage::class,
    'form' => [
      'add' => TestConfigForm::class,
      'edit' => TestConfigForm::class,
      'delete' => EntityDeleteForm::class,
    ],
  ],
  links: [
    'collection' => '/admin/structure/testconfig',
    'add-form' => '/admin/structure/testconfig/add',
    'edit-form' => '/admin/structure/testconfig/{testconfig}',
    'delete-form' => '/admin/structure/testconfig/{testconfig}/delete',
  ],
  admin_permission: 'administer testconfig',
  label_count: [
    'singular' => '@count testconfig',
    'plural' => '@count testconfigs',
  ],
  config_export: [
    'id',
    'label',
    'description',
  ],
)]
final class TestConfig extends ConfigEntityBase implements TestConfigInterface {

  /**
   * The example ID.
   */
  protected string $id;

  /**
   * The example label.
   */
  protected string $label;

  /**
   * The example description.
   */
  protected string $description;

}
