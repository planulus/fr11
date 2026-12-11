<?php

declare(strict_types=1);

namespace Drupal\Tests\modeler_api\Kernel;

use Drupal\Core\Config\Entity\ConfigEntityTypeInterface;
use Drupal\Core\Entity\Attribute\ConfigEntityType;
use Drupal\Core\Plugin\Discovery\AttributeClassDiscovery;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that the config entity types are defined by PHP attributes.
 */
#[Group('modeler_api')]
#[RunTestsInSeparateProcesses]
final class EntityTypeAttributeTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'modeler_api',
    'modeler_api_test',
    'system',
    'user',
  ];

  /**
   * The entity types are found without the annotation fallback.
   *
   * Core removes annotation discovery in Drupal 13 and deprecates it before
   * that, so an entity type that is only defined by an annotation is missing
   * here.
   */
  public function testEntityTypesAreDiscoveredFromAttributes(): void {
    $discovery = new AttributeClassDiscovery('Entity', $this->container->get('container.namespaces'), ConfigEntityType::class);
    $found = [];
    foreach ($discovery->getDefinitions() as $id => $definition) {
      if (str_starts_with($definition->getProvider(), 'modeler_api')) {
        $found[] = $id;
      }
    }
    sort($found);
    $this->assertSame(['modeler_api_data_model', 'modeler_api_test_model'], $found);
  }

  /**
   * The entity type definitions keep the keys of the former annotations.
   */
  public function testEntityTypeDefinitions(): void {
    $entity_type_manager = $this->container->get('entity_type.manager');

    $data_model = $entity_type_manager->getDefinition('modeler_api_data_model');
    $this->assertInstanceOf(ConfigEntityTypeInterface::class, $data_model);
    $this->assertSame('modeler_api.data_model', $data_model->getConfigPrefix());
    $this->assertSame('id', $data_model->getKey('id'));
    $this->assertSame(['id', 'data'], $data_model->get('config_export'));
    $this->assertSame('administer modeler_api_data_model', $data_model->getAdminPermission());
    $this->assertSame('Data Model', (string) $data_model->getLabel());
    $this->assertSame('Data Models', (string) $data_model->getCollectionLabel());
    $this->assertSame('data model', (string) $data_model->getSingularLabel());
    $this->assertSame('data models', (string) $data_model->getPluralLabel());
    $this->assertSame('1 data model', (string) $data_model->getCountLabel(1));
    $this->assertSame('2 data models', (string) $data_model->getCountLabel(2));

    $test_model = $entity_type_manager->getDefinition('modeler_api_test_model');
    $this->assertInstanceOf(ConfigEntityTypeInterface::class, $test_model);
    $this->assertSame('modeler_api_test.model', $test_model->getConfigPrefix());
    $this->assertSame('id', $test_model->getKey('id'));
    $this->assertSame('label', $test_model->getKey('label'));
    $this->assertSame('status', $test_model->getKey('status'));
    $this->assertSame(['id', 'label', 'components'], $test_model->get('config_export'));
    $this->assertSame('Test Model', (string) $test_model->getLabel());
  }

}
