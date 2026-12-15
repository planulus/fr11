<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_trigger\Kernel;

use Drupal\Core\Entity\EntityInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\flowdrop_trigger\Controller\TriggerConfigListBuilder;
use Drupal\flowdrop_trigger\Entity\FlowDropTriggerConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests the free-text filter on the trigger config admin listing.
 *
 * @group flowdrop_trigger
 */
#[Group('flowdrop_trigger')]
#[CoversClass(TriggerConfigListBuilder::class)]
final class TriggerConfigListSearchFilterTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'flowdrop',
    'flowdrop_node_category',
    'flowdrop_node_type',
    'flowdrop_orchestration',
    'flowdrop_workflow',
    'flowdrop_runtime',
    'flowdrop_pipeline',
    'flowdrop_trigger',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['flowdrop_trigger']);
    $this->installEntitySchema('user');

    $this->createTrigger('alpha_cron', 'Alpha Cron', 'wf_alpha', 'cron.run', 'Fires nightly.');
    $this->createTrigger('beta_entity', 'Beta Entity', 'wf_beta', 'entity.update', 'Mirrors ALPHA.');
    $this->createTrigger('gamma_form', 'Gamma Form', 'wf_gamma', 'form.submit', 'Unrelated.');
  }

  /**
   * Tests that search matches label, ID, description and event type.
   */
  public function testSearchMatchesLabelIdDescriptionAndEventType(): void {
    // Case-insensitive: "Alpha Cron" by label, "Beta Entity" by description.
    $this->assertEqualsCanonicalizing(['alpha_cron', 'beta_entity'], $this->listedIds('alpha'));

    // Matches on the machine ID.
    $this->assertEqualsCanonicalizing(['gamma_form'], $this->listedIds('gamma_form'));

    // Matches on the event type shown in the Event Type column.
    $this->assertEqualsCanonicalizing(['beta_entity'], $this->listedIds('entity.update'));

    // No match yields an empty listing.
    $this->assertEqualsCanonicalizing([], $this->listedIds('nothing-here'));

    // An empty, whitespace-only or absent filter leaves the listing untouched.
    $all = ['alpha_cron', 'beta_entity', 'gamma_form'];
    $this->assertEqualsCanonicalizing($all, $this->listedIds('   '));
    $this->assertEqualsCanonicalizing($all, $this->listedIds(NULL));
  }

  /**
   * Tests that the search filter composes with the workflow filter.
   */
  public function testSearchComposesWithWorkflowFilter(): void {
    $this->assertEqualsCanonicalizing(['alpha_cron'], $this->listedIds('alpha', ['workflow' => 'wf_alpha']));
    $this->assertEqualsCanonicalizing(['beta_entity'], $this->listedIds('alpha', ['workflow' => 'wf_beta']));
    $this->assertEqualsCanonicalizing([], $this->listedIds('alpha', ['workflow' => 'wf_gamma']));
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
    $stack->push(Request::create('/admin/flowdrop/triggers', 'GET', $query));
    try {
      $listBuilder = $this->container->get('entity_type.manager')
        ->getListBuilder('flowdrop_trigger_config');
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
   * Creates a trigger config entity.
   *
   * @param string $id
   *   The machine ID.
   * @param string $label
   *   The human label.
   * @param string $workflowId
   *   The workflow the trigger belongs to.
   * @param string $eventType
   *   The event type ID.
   * @param string $description
   *   The description.
   */
  private function createTrigger(string $id, string $label, string $workflowId, string $eventType, string $description): void {
    FlowDropTriggerConfig::create([
      'id' => $id,
      'label' => $label,
      'description' => $description,
      'workflow_id' => $workflowId,
      'node_id' => 'n1',
      'event_type' => $eventType,
      'status' => TRUE,
    ])->save();
  }

}
