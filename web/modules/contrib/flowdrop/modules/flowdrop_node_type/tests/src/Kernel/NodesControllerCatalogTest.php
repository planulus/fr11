<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_node_type\Kernel;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\flowdrop\Traits\FlowDropArrayAssertionsTrait;
use Drupal\flowdrop_node_type\Controller\Api\NodesController;

/**
 * Pins the editor catalog listing: enabled types only, category→name order.
 *
 * The node palette endpoint serves every *enabled* node type — a disabled
 * type disappears from the catalog without being deleted — sorted
 * case-insensitively by category name first, then by node name within each
 * category, regardless of storage order.
 *
 * Covers spec-registry: SCH-26 (enabled only, sorted category→name).
 *
 * @group flowdrop_node_type
 */
#[Group('flowdrop_node_type')]
#[RunTestsInSeparateProcesses]
#[CoversClass(NodesController::class)]
class NodesControllerCatalogTest extends KernelTestBase {

  use FlowDropArrayAssertionsTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'flowdrop',
    'flowdrop_node_category',
    'flowdrop_node_type',
    'flowdrop_node_processor',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('flowdrop_node_category');
    $this->installEntitySchema('flowdrop_node_type');
  }

  /**
   * Creates a node type entity for the catalog.
   *
   * @param string $id
   *   The node type ID.
   * @param string $label
   *   The node type label (the catalog "name").
   * @param string $category
   *   The category name.
   * @param bool $enabled
   *   Whether the type is enabled.
   */
  private function createNodeType(string $id, string $label, string $category, bool $enabled = TRUE): void {
    $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_node_type')
      ->create([
        'id' => $id,
        'label' => $label,
        'category' => $category,
        'enabled' => $enabled,
        'executor_plugin' => 'flowdrop_node_processor:nop',
      ])->save();
  }

  /**
   * Fetches the catalog from the endpoint.
   *
   * @return list<array<string, mixed>>
   *   The node metadata arrays as served.
   */
  private function catalog(): array {
    $controller = NodesController::create($this->container);
    $response = $controller->getNodes();
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());

    $payload = $this->getJsonArray($response);
    return $this->assertArrayPathList($payload, 'data');
  }

  /**
   * A disabled node type is absent from the catalog; enabled ones are served.
   *
   * Covers spec-registry: SCH-26 (enabled node types only).
   */
  public function testDisabledNodeTypesExcluded(): void {
    $this->createNodeType('visible', 'Visible', 'Test');
    $this->createNodeType('invisible', 'Invisible', 'Test', FALSE);

    $ids = array_column($this->catalog(), 'node_type_id');

    $this->assertContains('visible', $ids);
    $this->assertNotContains('invisible', $ids);
  }

  /**
   * The catalog sorts by category then name, case-insensitively.
   *
   * Storage order is by entity id; the served order must instead be category
   * A→Z then name A→Z. The lowercase "alpha" category sorting before the
   * capitalised "Zeta" proves the comparison is case-insensitive (a
   * byte-order sort would put "Zeta" first).
   *
   * Covers spec-registry: SCH-26 (sorted category→name).
   */
  public function testCatalogSortedByCategoryThenName(): void {
    $this->createNodeType('a_zeta_alpha', 'Alpha', 'Zeta');
    $this->createNodeType('b_alpha_beta', 'beta', 'alpha');
    $this->createNodeType('c_alpha_alpha', 'Alpha', 'alpha');

    $served = array_map(
      static fn (array $node): array => [$node['category'], $node['name']],
      $this->catalog(),
    );

    $this->assertSame(
      [
        ['alpha', 'Alpha'],
        ['alpha', 'beta'],
        ['Zeta', 'Alpha'],
      ],
      $served,
    );
  }

}
