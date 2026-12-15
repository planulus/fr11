<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_node_category\Kernel;

use Drupal\Core\Config\StorageInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\flowdrop_node_category\FlowDropNodeCategoryInterface;
use PHPUnit\Framework\Attributes\Group;

/**
 * Covers the flowdrop_node_category upgrade path for this release's config.
 *
 * `flowdrop_node_category_post_update_remove_dead_enabled_key()` strips the
 * `enabled` key that `config_export` used to declare and no property ever
 * backed. Only existing sites carry it — shipped `config/install` no longer
 * writes it — so the hook is the ONLY code path that touches those sites, it
 * runs once, unattended, against production, and there is no undo. It is also
 * the only place where the module's stored config is rewritten outside the
 * entity API (`ConfigFactory::getEditable()->clear()->save()`), which skips
 * every guard the form and the entity save path provide.
 *
 * The fixture reproduces a pre-upgrade site by writing the key back into the
 * ACTIVE STORAGE directly rather than through `ConfigFactory::save()`: the key
 * is absent from the schema, so a factory save would be rejected by the kernel
 * test's strict schema checker — which is exactly why the key had to go, and
 * exactly why the pre-state cannot be built through the normal write path.
 *
 * The load-bearing assertion is not that `enabled` disappears; it is that
 * `status` — the key that actually gates the served list in
 * `CategoriesController::getCategories()` — is carried across untouched,
 * including on a site that deliberately disabled a category.
 *
 * No `docs/development/specification-registry.md` rule governs this module
 * (it has zero mentions there, same ungoverned-surface note as
 * `FlowDropNodeCategoryKernelTest`), so this class binds no rule rather than
 * inventing one.
 *
 * @group flowdrop_node_category
 */
#[Group('flowdrop_node_category')]
class NodeCategoryUpgradePathTest extends KernelTestBase {

  /**
   * The config name prefix every category entity is stored under.
   */
  private const PREFIX = 'flowdrop_node_category.flowdrop_node_category.';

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
    $this->installConfig(['flowdrop_node_category']);
    $this->container->get('module_handler')->loadInclude('flowdrop_node_category', 'post_update.php');
  }

  /**
   * The active config storage.
   *
   * @return \Drupal\Core\Config\StorageInterface
   *   The storage the fixture writes the pre-upgrade shape into.
   */
  private function activeStorage(): StorageInterface {
    $storage = $this->container->get('config.storage');
    $this->assertInstanceOf(StorageInterface::class, $storage);
    return $storage;
  }

  /**
   * The config names of every stored category.
   *
   * `ConfigFactoryInterface::listAll()` is untyped past `array`, which is why
   * the hook itself carries an `is_string()` guard; the same narrowing happens
   * once here rather than at every call site.
   *
   * @return list<string>
   *   The config names.
   */
  private function categoryConfigNames(): array {
    $names = [];
    foreach (\Drupal::configFactory()->listAll(self::PREFIX) as $name) {
      $this->assertIsString($name);
      $names[] = $name;
    }
    return $names;
  }

  /**
   * Raw stored data for one category, as the update hook sees it.
   *
   * @param string $id
   *   The category id.
   *
   * @return array<mixed>
   *   The raw config data.
   */
  private function rawData(string $id): array {
    return \Drupal::configFactory()->get(self::PREFIX . $id)->getRawData();
  }

  /**
   * Raw stored data for every category, keyed by config name.
   *
   * @return array<string, array<mixed>>
   *   The raw config data of every stored category.
   */
  private function allRawData(): array {
    $data = [];
    foreach ($this->categoryConfigNames() as $name) {
      $data[$name] = \Drupal::configFactory()->get($name)->getRawData();
    }
    return $data;
  }

  /**
   * Writes the dead key back onto a stored category.
   *
   * Goes through the active storage, not the config factory: `enabled` is not
   * in the schema any more, so the factory write path would refuse it.
   *
   * @param string $id
   *   The category id.
   * @param bool $enabled
   *   The value the pre-upgrade site had stored under the dead key.
   */
  private function restoreDeadEnabledKey(string $id, bool $enabled = TRUE): void {
    $name = self::PREFIX . $id;
    $data = $this->activeStorage()->read($name);
    $this->assertIsArray($data, sprintf('The %s category must ship in config/install for the fixture to alter it.', $id));
    $this->assertArrayNotHasKey('enabled', $data,
      'Shipped config must NOT carry the dead key, or fresh installs need the hook too.');
    $data['enabled'] = $enabled;
    $this->activeStorage()->write($name, $data);
    \Drupal::configFactory()->reset($name);
  }

  /**
   * Loads a category entity, or NULL when the site has none.
   *
   * @param string $id
   *   The category id.
   *
   * @return \Drupal\flowdrop_node_category\FlowDropNodeCategoryInterface|null
   *   The entity, or NULL.
   */
  private function category(string $id): ?FlowDropNodeCategoryInterface {
    $entity = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_node_category')->load($id);
    return $entity instanceof FlowDropNodeCategoryInterface ? $entity : NULL;
  }

  /**
   * The dead key is stripped and nothing else in the config moves.
   */
  public function testDeadEnabledKeyIsStripped(): void {
    $this->restoreDeadEnabledKey('ai');
    $before = $this->rawData('ai');
    $this->assertArrayHasKey('enabled', $before, 'The fixture must produce a pre-upgrade site.');

    flowdrop_node_category_post_update_remove_dead_enabled_key();

    $after = $this->rawData('ai');
    $this->assertArrayNotHasKey('enabled', $after);
    unset($before['enabled']);
    $this->assertSame($before, $after,
      'Stripping the dead key is the whole change — every other key keeps its value and its position.');
  }

  /**
   * The converged config still loads as a usable entity.
   *
   * The hook writes through the config factory, bypassing the entity save
   * path, so "the config is valid" and "the entity still resolves" are two
   * different claims and the second is the one every module above depends on.
   */
  public function testConvergedConfigStillLoadsAsAnEntity(): void {
    $this->restoreDeadEnabledKey('ai');

    flowdrop_node_category_post_update_remove_dead_enabled_key();

    $category = $this->category('ai');
    $this->assertInstanceOf(FlowDropNodeCategoryInterface::class, $category);
    $this->assertSame('AI', $category->label());
    $this->assertSame('mdi:shimmer', $category->getIcon());
    $this->assertSame('#a855f7', $category->getColor());
    $this->assertNotSame('', $category->getDescription());
    $this->assertTrue($category->status());
  }

  /**
   * A site that disabled a category keeps it disabled.
   *
   * `status` is what `CategoriesController::getCategories()` gates the served
   * list on, and the dead key it sat next to could hold the opposite value.
   * The hook must remove the key that meant nothing without disturbing the one
   * that meant everything.
   */
  public function testDisabledCategoryKeepsItsStatusAcrossTheUpdate(): void {
    $category = $this->category('logic');
    $this->assertInstanceOf(FlowDropNodeCategoryInterface::class, $category);
    $category->setStatus(FALSE)->save();
    $this->restoreDeadEnabledKey('logic', TRUE);

    flowdrop_node_category_post_update_remove_dead_enabled_key();

    $this->assertArrayNotHasKey('enabled', $this->rawData('logic'));
    $this->assertFalse($this->category('logic')?->status(),
      'The site disabled this category; a dead key claiming otherwise must not resurrect it.');
  }

  /**
   * Every stored category is converted, not just the first one found.
   */
  public function testEveryStoredCategoryIsConverted(): void {
    $names = $this->categoryConfigNames();
    $this->assertNotEmpty($names);
    foreach ($names as $name) {
      $this->restoreDeadEnabledKey(substr($name, strlen(self::PREFIX)));
    }

    flowdrop_node_category_post_update_remove_dead_enabled_key();

    foreach ($names as $name) {
      $this->assertArrayNotHasKey('enabled', \Drupal::configFactory()->get($name)->getRawData(), $name);
    }
  }

  /**
   * A site that is already converged is left byte-for-byte alone.
   *
   * The common case in practice: a fresh install, or a site that ran the hook
   * on an earlier deploy. The hook must not rewrite config it has no work to
   * do on.
   */
  public function testAlreadyConvergedSiteIsUntouched(): void {
    $before = $this->allRawData();
    $this->assertNotEmpty($before);

    flowdrop_node_category_post_update_remove_dead_enabled_key();

    $this->assertSame($before, $this->allRawData());
  }

  /**
   * Re-running the update changes nothing.
   */
  public function testUpdateIsIdempotent(): void {
    $this->restoreDeadEnabledKey('ai');
    $this->restoreDeadEnabledKey('tools');

    flowdrop_node_category_post_update_remove_dead_enabled_key();
    $after = $this->allRawData();

    flowdrop_node_category_post_update_remove_dead_enabled_key();
    $this->assertSame($after, $this->allRawData());
  }

  /**
   * A site with no categories at all is a no-op rather than a fatal.
   *
   * A site can legitimately have deleted every shipped category. The hook must
   * not take the update batch down with it.
   */
  public function testUpdateSurvivesSiteWithNoCategories(): void {
    $storage = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_node_category');
    $storage->delete($storage->loadMultiple());
    $this->assertSame([], \Drupal::configFactory()->listAll(self::PREFIX));

    flowdrop_node_category_post_update_remove_dead_enabled_key();

    $this->assertSame([], \Drupal::configFactory()->listAll(self::PREFIX));
  }

  /**
   * Config outside the entity prefix keeps its own `enabled` key.
   *
   * `enabled` is an ordinary key name; the hook's licence to delete it comes
   * entirely from the config-name prefix it lists. A widened prefix would
   * silently strip a live setting from a neighbouring config object.
   */
  public function testForeignConfigKeepsItsOwnEnabledKey(): void {
    $foreign = 'flowdrop_node_category.settings';
    $this->activeStorage()->write($foreign, ['enabled' => TRUE]);
    \Drupal::configFactory()->reset($foreign);

    flowdrop_node_category_post_update_remove_dead_enabled_key();

    $this->assertSame(['enabled' => TRUE], \Drupal::configFactory()->get($foreign)->getRawData(),
      'Only the category entity prefix is in scope.');
  }

  /**
   * Shipped config carries `status` and not the dead key.
   *
   * The half the hook cannot cover: a fresh install must already be in the
   * converged shape, or the two sides disagree the moment the module is
   * installed.
   */
  public function testShippedConfigIsAlreadyConverged(): void {
    $names = $this->categoryConfigNames();
    $this->assertNotEmpty($names);
    foreach ($names as $name) {
      $data = \Drupal::configFactory()->get($name)->getRawData();
      $this->assertArrayNotHasKey('enabled', $data, $name);
      $this->assertArrayHasKey('status', $data, $name);
    }
  }

}
