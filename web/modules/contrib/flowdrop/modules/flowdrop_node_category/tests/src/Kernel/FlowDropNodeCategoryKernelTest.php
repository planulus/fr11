<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_node_category\Kernel;

use Drupal\KernelTests\Core\Entity\EntityKernelTestBase;
use Drupal\flowdrop_node_category\Entity\FlowDropNodeCategory;
use Drupal\flowdrop_node_category\FlowDropNodeCategoryInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Pins the FlowDropNodeCategory entity contract.
 *
 * `flowdrop_node_category` is a base-layer module under the module layering
 * rules (`node_type` -> `node_category`): `FlowDropNodeType::getCategory()`
 * stores a category id and `NodesController`/`CategoriesController` both
 * resolve category metadata (label, icon, color, description) through this
 * entity, so its defaults and accessor contract are load-bearing for every
 * module above it.
 *
 * No `docs/development/specification-registry.md` rule governs this entity —
 * it has zero mentions in the registry (same ungoverned-surface note as
 * `entity_save`/`entity_query`/`dataframe_operations`/`state_storage`; W5's
 * plan section defers proposing new rules to a future wave rather than
 * inventing one here).
 *
 * @group flowdrop_node_category
 */
#[Group('flowdrop_node_category')]
#[RunTestsInSeparateProcesses]
#[CoversClass(FlowDropNodeCategory::class)]
class FlowDropNodeCategoryKernelTest extends EntityKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'flowdrop',
    'flowdrop_node_category',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('flowdrop_node_category');
  }

  /**
   * Creates a bare entity via storage, exercising the entity type definition.
   *
   * @param array<string, mixed> $values
   *   Property values to override on top of the id/label defaults.
   *
   * @return \Drupal\flowdrop_node_category\FlowDropNodeCategoryInterface
   *   The created (unsaved) entity.
   */
  private function createTestEntity(array $values = []): FlowDropNodeCategoryInterface {
    $storage = $this->entityTypeManager->getStorage('flowdrop_node_category');
    $entity = $storage->create($values + [
      'id' => 'test_category',
      'label' => 'Test Category',
    ]);
    if (!$entity instanceof FlowDropNodeCategoryInterface) {
      throw new \RuntimeException('Failed to create "FlowDrop Node Category" test entity.');
    }
    return $entity;
  }

  /**
   * A freshly created entity carries the declared property defaults.
   *
   * `description` defaults to the empty string, `icon` to `mdi:cog`, `color`
   * to `#007cba` — anything relying on these as "unset means this value"
   * (the category API, the editor palette) depends on these exact literals.
   */
  public function testDefaultValues(): void {
    $entity = $this->createTestEntity();

    $this->assertSame('', $entity->getDescription());
    $this->assertSame('mdi:cog', $entity->getIcon());
    $this->assertSame('#007cba', $entity->getColor());
  }

  /**
   * Every setter/getter pair round-trips the value it was given.
   */
  public function testEntityPropertySettersAndGetters(): void {
    $entity = $this->createTestEntity();

    $this->assertSame($entity, $entity->setDescription('A test description'));
    $this->assertSame('A test description', $entity->getDescription());

    $this->assertSame($entity, $entity->setIcon('mdi:folder'));
    $this->assertSame('mdi:folder', $entity->getIcon());

    $this->assertSame($entity, $entity->setColor('#ff0000'));
    $this->assertSame('#ff0000', $entity->getColor());
  }

  /**
   * Setters accept the empty string without falling back to the default.
   *
   * A naive implementation guarded by `?:` or `empty()` would silently
   * restore the class default instead of storing an explicit blank value;
   * these assert the literal value given is what comes back.
   */
  public function testSettersAcceptEmptyString(): void {
    $entity = $this->createTestEntity();

    $entity->setDescription('');
    $this->assertSame('', $entity->getDescription());

    $entity->setIcon('');
    $this->assertSame('', $entity->getIcon());

    $entity->setColor('');
    $this->assertSame('', $entity->getColor());
  }

  /**
   * The entity persists through save/load with every custom property intact.
   *
   * Exercises the config entity storage round trip (the `config_export` list
   * declared on the entity type attribute), not just the in-memory getters.
   */
  public function testEntitySaveAndLoad(): void {
    $entity = $this->createTestEntity([
      'id' => 'persisted_category',
      'label' => 'Persisted Category',
      'description' => 'Persisted description',
      'icon' => 'mdi:database',
      'color' => '#123456',
    ]);
    $entity->save();

    $this->entityTypeManager->getStorage('flowdrop_node_category')->resetCache();
    $loaded = $this->entityTypeManager
      ->getStorage('flowdrop_node_category')
      ->load('persisted_category');

    $this->assertInstanceOf(FlowDropNodeCategoryInterface::class, $loaded);
    $this->assertSame('Persisted Category', $loaded->label());
    $this->assertSame('Persisted description', $loaded->getDescription());
    $this->assertSame('mdi:database', $loaded->getIcon());
    $this->assertSame('#123456', $loaded->getColor());
    $this->assertTrue($loaded->status());
  }

  /**
   * A category can be disabled and re-enabled through the status API.
   *
   * `CategoriesController::getCategories()` filters on `$entity->status()`,
   * so a category disappearing from the API when disabled depends on this
   * inherited `ConfigEntityBase` behaviour actually toggling for this entity
   * type.
   */
  public function testEntityCanBeDisabledAndEnabled(): void {
    $entity = $this->createTestEntity(['id' => 'disable_me']);
    $entity->save();
    $this->assertTrue($entity->status());

    $entity->disable();
    $entity->save();
    $this->assertFalse($entity->status());

    $entity->enable();
    $entity->save();
    $this->assertTrue($entity->status());
  }

  /**
   * Status is the only exported enabled/disabled key.
   *
   * `config_export` used to declare an `enabled` entry that no property on
   * this class backed. A plain list entry is read as
   * `$property_name = $export_name` (the numeric-key branch of
   * `ConfigEntityType::getPropertiesToExport()`), so `toArray()` called
   * `$this->get('enabled')` and exported a dead `NULL`. Meanwhile the same
   * core method always injects `'status' => 'status'` regardless of what
   * `config_export` lists, and `status()` is what `CategoriesController`
   * gates the served list on.
   *
   * Seventeen shipped configs set `enabled: true` and never set `status:`,
   * so the key the examples taught was inert and the key that worked was
   * undocumented. Both halves are fixed; this pins that the dead key is gone
   * and the real one still round-trips.
   *
   * @see https://git.drupalcode.org/project/flowdrop/-/work_items/3592395
   */
  public function testConfigExportCarriesStatusAndNoDeadEnabledKey(): void {
    $entity = $this->createTestEntity(['id' => 'export_shape']);
    $entity->disable();

    $exported = $entity->toArray();

    $this->assertArrayHasKey('status', $exported);
    $this->assertFalse($exported['status']);

    $this->assertArrayNotHasKey('enabled', $exported);
  }

}
