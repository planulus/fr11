<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_node_category\Kernel;

use Drupal\Core\Cache\CacheableJsonResponse;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\flowdrop\Traits\FlowDropArrayAssertionsTrait;
use Drupal\flowdrop\Controller\Api\ApiErrorCode;
use Drupal\flowdrop_node_category\Controller\Api\CategoriesController;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Pins the JSON shape of `GET /api/flowdrop/categories`.
 *
 * The editor sidebar (fdnpm) consumes this endpoint for category metadata
 * (label, icon, color, description); a field rename or casing change breaks
 * it silently in a consumer repo with its own release cadence — the same
 * shape-stability concern the RT-PIPE-bound job/pipeline API tests protect.
 * The endpoint went unnamed by the registry while it shipped; RT-META now
 * governs it, and these tests are its bindings.
 *
 * @group flowdrop_node_category
 */
#[Group('flowdrop_node_category')]
#[RunTestsInSeparateProcesses]
#[CoversClass(CategoriesController::class)]
class CategoriesControllerTest extends KernelTestBase {

  use FlowDropArrayAssertionsTrait;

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
   * Creates a category entity with explicit, distinguishable field values.
   *
   * @param string $id
   *   The category id.
   * @param array<string, mixed> $values
   *   Property values to override on top of the id/label defaults.
   */
  private function createCategory(string $id, array $values = []): void {
    $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_node_category')
      ->create($values + [
        'id' => $id,
        'label' => 'Label for ' . $id,
      ])->save();
  }

  /**
   * Builds the controller the way `ControllerBase::create()` would.
   */
  private function controller(): CategoriesController {
    $controller = CategoriesController::create($this->container);
    $this->assertInstanceOf(CategoriesController::class, $controller);
    return $controller;
  }

  /**
   * No categories in storage yields a success envelope with an empty list.
   *
   * Exercises the "no exception, but nothing to add" path: the try block
   * completes and `$categories` stays `[]`.
   *
   * Covers spec-registry: META-1 (the categories door serves the standard
   * {success, data} envelope on a CacheableJsonResponse)
   */
  public function testNoCategoriesReturnsEmptySuccessEnvelope(): void {
    $response = $this->controller()->getCategories();

    $this->assertInstanceOf(CacheableJsonResponse::class, $response);
    $this->assertSame(200, $response->getStatusCode());

    $payload = $this->getJsonArray($response);
    $this->assertSame(['success', 'data'], array_keys($payload));
    $this->assertTrue($payload['success']);
    $this->assertSame([], $payload['data']);
  }

  /**
   * Exercises the exact key set, order, and casing of one served category.
   *
   * Asserts every value round-trips from the entity untouched, including
   * type: all five fields are JSON strings, `name` carries the entity id
   * (not a separate machine-name field), and the key order matches what
   * `getCategories()` builds the array literal in.
   *
   * Covers spec-registry: META-1 (the five row keys, their order, and `name`
   * being the entity id rather than a label)
   */
  public function testCategoryPayloadShape(): void {
    $this->createCategory('automation', [
      'label' => 'Automation',
      'description' => 'Nodes that automate things.',
      'icon' => 'mdi:robot',
      'color' => '#ABCDEF',
    ]);

    $response = $this->controller()->getCategories();
    $payload = $this->getJsonArray($response);
    $categories = $this->assertArrayPathList($payload, 'data');

    $this->assertCount(1, $categories);
    $category = $categories[0];

    $this->assertSame(
      ['name', 'label', 'icon', 'color', 'description'],
      array_keys($category),
    );
    $this->assertSame('automation', $category['name']);
    $this->assertSame('Automation', $category['label']);
    $this->assertSame('mdi:robot', $category['icon']);
    $this->assertSame('#ABCDEF', $category['color']);
    $this->assertSame('Nodes that automate things.', $category['description']);

    foreach (['name', 'label', 'icon', 'color', 'description'] as $key) {
      $this->assertIsString($category[$key], sprintf('"%s" must serialize as a JSON string.', $key));
    }
  }

  /**
   * A disabled category is excluded; enabled ones alongside it are served.
   *
   * `getCategories()` guards each entity on `$entity->status()`, so this is
   * the one production branch besides the try/catch worth pinning directly.
   *
   * Covers spec-registry: META-1 (only enabled categories are published)
   */
  public function testDisabledCategoryExcluded(): void {
    $this->createCategory('visible', ['label' => 'Visible']);
    $this->createCategory('hidden', ['label' => 'Hidden', 'status' => FALSE]);

    $payload = $this->getJsonArray($this->controller()->getCategories());
    $categories = $this->assertArrayPathList($payload, 'data');
    $names = array_column($categories, 'name');

    $this->assertContains('visible', $names);
    $this->assertNotContains('hidden', $names);
  }

  /**
   * Multiple enabled categories are all served, each with its own shape.
   */
  public function testMultipleCategoriesAllServed(): void {
    $this->createCategory('alpha', ['label' => 'Alpha']);
    $this->createCategory('beta', ['label' => 'Beta']);

    $payload = $this->getJsonArray($this->controller()->getCategories());
    $categories = $this->assertArrayPathList($payload, 'data');
    $names = array_column($categories, 'name');

    $this->assertCount(2, $categories);
    $this->assertContains('alpha', $names);
    $this->assertContains('beta', $names);
  }

  /**
   * The response declares what it varies by and what invalidates it.
   *
   * Cacheability on this door is not decoration: the route opts out of the
   * internal page cache (`no_cache: TRUE`) precisely so the dynamic page
   * cache serves it from these declarations instead, and a missing context
   * would then hand one user's permission-filtered list to another. The list
   * tag covers additions and deletions; each entity is added as a dependency
   * so an edit to one category invalidates the list too.
   *
   * Covers spec-registry: META-2 (the categories door's cache contexts, its
   * list tag, and the per-entity dependencies it adds)
   */
  public function testResponseDeclaresItsCacheability(): void {
    $this->createCategory('automation', ['label' => 'Automation']);

    $response = $this->controller()->getCategories();
    $this->assertInstanceOf(CacheableJsonResponse::class, $response);
    $metadata = $response->getCacheableMetadata();

    $contexts = $metadata->getCacheContexts();
    $this->assertContains('user.permissions', $contexts);
    $this->assertContains('languages:language_interface', $contexts);

    $tags = $metadata->getCacheTags();
    $this->assertContains('config:flowdrop_node_category_list', $tags);
    // The per-entity tag carries the config prefix twice — the entity type's
    // `config_prefix` plus the config object name — which is what Drupal's
    // own `ConfigEntityBase::getCacheTagsToInvalidate()` produces for this
    // entity type. Asserted verbatim rather than tidied, because an fdnpm
    // consumer or a purge integration keying on it needs the real string.
    $this->assertContains('config:flowdrop_node_category.flowdrop_node_category.automation', $tags);
  }

  /**
   * A storage failure is caught and reported as the documented error shape.
   *
   * Replaces the real `entity_type.manager` with a stub whose
   * `getStorage()` throws, so the catch block in `getCategories()` — the
   * `HTTP_INTERNAL_SERVER_ERROR` path with the cacheable error envelope —
   * actually executes rather than being trusted by inspection.
   *
   * Covers spec-registry: META-3 (the backstop logs the caught message and
   * publishes a fixed generic string, API-7's obligation on the cacheable
   * arm too)
   * Covers spec-registry: API-8 (the 500 is exactly `{success, error,
   * error_code: INTERNAL_ERROR}`, and the cacheability assembled before the
   * failure still travels with it)
   */
  public function testStorageExceptionYieldsCacheableErrorEnvelope(): void {
    // A minimal stand-in is simplest as an anonymous class implementing only
    // the one method the controller calls —
    // `ControllerBase::entityTypeManager()` resolves the
    // `entity_type.manager` service dynamically, so swapping the container
    // service is enough; a full `EntityTypeManagerInterface` implementation
    // would add nothing this test exercises.
    $failingManager = new class() {

      /**
       * Always throws, simulating a storage-layer failure.
       */
      public function getStorage(string $entity_type): EntityStorageInterface {
        throw new \RuntimeException('Storage backend unavailable');
      }

    };

    $this->container->set('entity_type.manager', $failingManager);

    $response = $this->controller()->getCategories();

    $this->assertInstanceOf(CacheableJsonResponse::class, $response);
    $this->assertSame(500, $response->getStatusCode());

    // The caught message is logged, never published: this door used to return
    // `$e->getMessage()` verbatim, so the storage layer's internal wording
    // reached any caller holding the read permission.
    $this->assertSame([
      'success' => FALSE,
      'error' => 'Failed to fetch categories',
      'error_code' => ApiErrorCode::INTERNAL_ERROR,
    ], $this->getJsonArray($response));
    $this->assertStringNotContainsString('Storage backend unavailable', (string) $response->getContent());

    $metadata = $response->getCacheableMetadata();
    $this->assertEqualsCanonicalizing(['user.permissions', 'languages:language_interface'], $metadata->getCacheContexts());
    $this->assertSame(['config:flowdrop_node_category_list'], $metadata->getCacheTags());
  }

}
