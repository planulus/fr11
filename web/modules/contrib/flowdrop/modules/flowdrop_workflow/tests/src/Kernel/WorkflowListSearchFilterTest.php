<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_workflow\Kernel;

use Drupal\Core\Entity\EntityInterface;
use Drupal\KernelTests\Core\Entity\EntityKernelTestBase;
use Drupal\flowdrop_workflow\FlowDropWorkflowInterface;
use Drupal\flowdrop_workflow\FlowDropWorkflowListBuilder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests the free-text filter on the workflow admin listing.
 *
 * @group flowdrop_workflow
 */
#[Group('flowdrop_workflow')]
#[CoversClass(FlowDropWorkflowListBuilder::class)]
final class WorkflowListSearchFilterTest extends EntityKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'flowdrop_node_category',
    'flowdrop_node_type',
    'flowdrop_workflow',
    'flowdrop',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('flowdrop_node_category');
    $this->installEntitySchema('flowdrop_node_type');
    $this->installEntitySchema('flowdrop_workflow');

    $this->createWorkflow('alpha_flow', 'Alpha Flow', 'Runs first.');
    $this->createWorkflow('beta_flow', 'Beta Flow', 'Depends on ALPHA.');
    $this->createWorkflow('gamma_flow', 'Gamma Flow', 'Unrelated.');
  }

  /**
   * Tests that the search parameter matches label, ID and description.
   */
  public function testSearchMatchesLabelIdAndDescription(): void {
    // Case-insensitive: "Alpha Flow" by label, "Beta Flow" by description.
    $this->assertEqualsCanonicalizing(['alpha_flow', 'beta_flow'], $this->listedIds('alpha'));

    // Matches on the machine ID.
    $this->assertEqualsCanonicalizing(['gamma_flow'], $this->listedIds('gamma_flow'));

    // No match yields an empty listing.
    $this->assertEqualsCanonicalizing([], $this->listedIds('nothing-here'));

    // An empty, whitespace-only or absent filter leaves the listing untouched.
    $all = ['alpha_flow', 'beta_flow', 'gamma_flow'];
    $this->assertEqualsCanonicalizing($all, $this->listedIds('   '));
    $this->assertEqualsCanonicalizing($all, $this->listedIds(NULL));
  }

  /**
   * Tests that the search filter composes with the status filter.
   */
  public function testSearchComposesWithStatusFilter(): void {
    $beta = $this->entityTypeManager
      ->getStorage('flowdrop_workflow')
      ->load('beta_flow');
    $this->assertInstanceOf(FlowDropWorkflowInterface::class, $beta);
    $beta->disable();
    $beta->save();

    $this->assertEqualsCanonicalizing(['alpha_flow'], $this->listedIds('alpha', ['status' => 'enabled']));
    $this->assertEqualsCanonicalizing(['beta_flow'], $this->listedIds('alpha', ['status' => 'disabled']));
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
    $stack = $this->container->get('request_stack');
    $stack->push(Request::create('/admin/flowdrop/workflows', 'GET', $query));
    try {
      $ids = array_map(
        static fn (EntityInterface $entity): string => (string) $entity->id(),
        $this->entityTypeManager->getListBuilder('flowdrop_workflow')->load(),
      );
    }
    finally {
      $stack->pop();
    }

    return array_values($ids);
  }

  /**
   * Creates a workflow entity.
   *
   * @param string $id
   *   The machine ID.
   * @param string $label
   *   The human label.
   * @param string $description
   *   The description.
   */
  private function createWorkflow(string $id, string $label, string $description): void {
    $this->entityTypeManager->getStorage('flowdrop_workflow')->create([
      'id' => $id,
      'label' => $label,
      'description' => $description,
    ])->save();
  }

}
