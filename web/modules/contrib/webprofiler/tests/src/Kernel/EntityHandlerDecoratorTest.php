<?php

declare(strict_types=1);

namespace Drupal\Tests\webprofiler\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\webprofiler\Entity\EntitiesCollectionDecoratorInterface;
use Drupal\webprofiler\Entity\EntityTypeManagerWrapper;
use Drupal\webprofiler_entity_handler_test\FinalTestStorage;
use Drupal\webprofiler_entity_handler_test\HandlerTestStorage;
use Drupal\webprofiler_entity_handler_test\HandlerTestViewBuilder;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the decorators of entity storages and view builders.
 *
 * @group webprofiler
 * @see https://www.drupal.org/project/webprofiler/issues/3570746
 */
#[Group('webprofiler')]
#[RunTestsInSeparateProcesses]
class EntityHandlerDecoratorTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'tracer',
    'webprofiler',
    'webprofiler_entity_handler_test',
  ];

  /**
   * Tests a storage that has its own static factory, as Drupal Canvas does.
   */
  public function testStorageWithFactory(): void {
    $entity_type_manager = $this->container->get('entity_type.manager');
    \assert($entity_type_manager instanceof EntityTypeManagerWrapper);

    $storage = $entity_type_manager->getStorage('webprofiler_handler_test');
    self::assertInstanceOf(HandlerTestStorage::class, $storage);
    self::assertInstanceOf(EntitiesCollectionDecoratorInterface::class, $storage);
    self::assertTrue($storage->builtByFactory);

    $storage->create(['id' => 'first', 'label' => 'First'])->save();
    $storage->resetCache();
    $storage->load('first');

    $loaded = $entity_type_manager->getLoaded('config', 'webprofiler_handler_test');
    self::assertNotNull($loaded);
    self::assertSame(['first'], \array_keys($loaded->getEntities()));
  }

  /**
   * Tests a view builder of a config entity type that has a custom storage.
   */
  public function testViewBuilder(): void {
    // Building the render array reads the theme registry, whose hooks need
    // the install profile.
    $this->setInstallProfile('minimal');
    $entity_type_manager = $this->container->get('entity_type.manager');
    \assert($entity_type_manager instanceof EntityTypeManagerWrapper);

    $entity = $entity_type_manager->getStorage('webprofiler_handler_test')
      ->create(['id' => 'first', 'label' => 'First']);

    $view_builder = $entity_type_manager->getViewBuilder('webprofiler_handler_test');
    self::assertInstanceOf(HandlerTestViewBuilder::class, $view_builder);
    self::assertInstanceOf(EntitiesCollectionDecoratorInterface::class, $view_builder);

    $second = $entity_type_manager->getStorage('webprofiler_handler_test')
      ->create(['id' => 'second', 'label' => 'Second']);

    $view_builder->view($entity);
    $view_builder->viewMultiple([$second]);

    $rendered = $entity_type_manager->getRendered('webprofiler_handler_test');
    self::assertNotNull($rendered);
    self::assertSame([$entity, $second], $rendered->getEntities());
  }

  /**
   * Tests that a final storage class keeps its own class.
   */
  public function testFinalStorage(): void {
    $entity_type_manager = $this->container->get('entity_type.manager');
    \assert($entity_type_manager instanceof EntityTypeManagerWrapper);

    $storage = $entity_type_manager->getStorage('webprofiler_final_test');
    self::assertSame(FinalTestStorage::class, \get_class($storage));
    self::assertNull($entity_type_manager->getLoaded('config', 'webprofiler_final_test'));
  }

}
