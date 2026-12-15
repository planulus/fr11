<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_node_type\Kernel;

use Drupal\Core\Entity\EntityInterface;
use Drupal\KernelTests\Core\Entity\EntityKernelTestBase;
use Drupal\flowdrop_node_type\Entity\FlowDropNodeType;
use Drupal\flowdrop_node_type\FlowDropNodeTypeListBuilder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests the free-text filter on the node type admin listing.
 *
 * @group flowdrop_node_type
 */
#[Group('flowdrop_node_type')]
#[CoversClass(FlowDropNodeTypeListBuilder::class)]
final class NodeTypeListSearchFilterTest extends EntityKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'flowdrop_node_category',
    'flowdrop_node_type',
    'flowdrop',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('flowdrop_node_category');
    $this->installEntitySchema('flowdrop_node_type');

    $this->createNodeType('alpha_writer', 'Alpha Writer', 'Writes prose.');
    $this->createNodeType('beta_reader', 'Beta Reader', 'Reads ALPHA output.');
    $this->createNodeType('gamma_thing', 'Gamma Thing', 'Unrelated.');
  }

  /**
   * Tests that the search parameter matches label, ID and description.
   */
  public function testSearchMatchesLabelIdAndDescription(): void {
    // Case-insensitive: matches "Alpha Writer" by label and "Beta Reader" by
    // its description.
    $this->assertEqualsCanonicalizing(
      ['alpha_writer', 'beta_reader'],
      $this->listedIds('alpha'),
    );

    // Matches on the machine ID.
    $this->assertEqualsCanonicalizing(['gamma_thing'], $this->listedIds('gamma_thing'));

    // Substring, not prefix.
    $this->assertEqualsCanonicalizing(['beta_reader'], $this->listedIds('reader'));

    // No match yields an empty listing.
    $this->assertEqualsCanonicalizing([], $this->listedIds('nothing-here'));

    // An empty or whitespace-only filter leaves the listing untouched.
    $this->assertEqualsCanonicalizing(
      ['alpha_writer', 'beta_reader', 'gamma_thing'],
      $this->listedIds('   '),
    );
    $this->assertEqualsCanonicalizing(
      ['alpha_writer', 'beta_reader', 'gamma_thing'],
      $this->listedIds(NULL),
    );
  }

  /**
   * Tests that the search filter composes with the status filter.
   */
  public function testSearchComposesWithStatusFilter(): void {
    $beta = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_node_type')
      ->load('beta_reader');
    $this->assertInstanceOf(FlowDropNodeType::class, $beta);
    $beta->setEnabled(FALSE);
    $beta->save();

    $this->assertEqualsCanonicalizing(['alpha_writer'], $this->listedIds('alpha', ['status' => 'enabled']));
    $this->assertEqualsCanonicalizing(['beta_reader'], $this->listedIds('alpha', ['status' => 'disabled']));
  }

  /**
   * Lists the entity IDs the list builder returns for a search string.
   *
   * @param string|null $search
   *   The search query parameter, or NULL to omit it.
   * @param array<string, string> $extra
   *   Additional query parameters.
   *
   * @return array<int, string>
   *   The listed entity IDs. Compare these order-insensitively: the listings
   *   default-sort on values these fixtures tie on (a workflow's changed
   *   timestamp, a trigger's weight), so row order is not what is under test
   *   here.
   */
  private function listedIds(?string $search, array $extra = []): array {
    $query = $extra;
    if ($search !== NULL) {
      $query['search'] = $search;
    }
    $request = Request::create('/admin/flowdrop/config/node-types', 'GET', $query);
    $stack = $this->container->get('request_stack');
    $stack->push($request);
    try {
      $listBuilder = $this->container->get('entity_type.manager')
        ->getListBuilder('flowdrop_node_type');
      $ids = array_map(
        static fn (EntityInterface $entity): string => (string) $entity->id(),
        $listBuilder->load(),
      );
    }
    finally {
      $stack->pop();
    }

    return array_values($ids);
  }

  /**
   * Creates a node type entity.
   *
   * @param string $id
   *   The machine ID.
   * @param string $label
   *   The human label.
   * @param string $description
   *   The description.
   */
  private function createNodeType(string $id, string $label, string $description): void {
    FlowDropNodeType::create([
      'id' => $id,
      'label' => $label,
      'description' => $description,
      'category' => 'processing',
      'executor_plugin' => 'flowdrop_node_processor:' . $id,
      'enabled' => TRUE,
    ])->save();
  }

}
