<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Kernel;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\flowdrop_runtime\FlowDropWorkflowSnapshotListBuilder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Core\Routing\RouteObjectInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Routing\Route;

/**
 * Tests the filters and the total line of the snapshot admin list.
 *
 * @group flowdrop_runtime
 */
#[Group('flowdrop_runtime')]
#[CoversClass(FlowDropWorkflowSnapshotListBuilder::class)]
final class SnapshotListFilterTest extends WorkflowExecutionTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['system']);
    // Burn uid 1: the superuser bypasses all access checks.
    $this->createUser();
    $this->createSnapshot('exec_1', 'wf_a', 'completed');
    $this->createSnapshot('exec_2', 'wf_a', 'failed');
    $this->createSnapshot('exec_3', 'wf_b', 'completed');
  }

  /**
   * Creates and saves a snapshot.
   */
  private function createSnapshot(string $executionId, string $workflowId, string $status): void {
    $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_workflow_snapshot')
      ->create([
        'label' => 'Snapshot ' . $executionId,
        'workflow_id' => $workflowId,
        'workflow_version' => '1.0',
        'snapshot_status' => $status,
        'execution_id' => $executionId,
        'uid' => 1,
      ])->save();
  }

  /**
   * Runs a callback with a request carrying the given query on the stack.
   *
   * @param array<string, string> $query
   *   The query parameters.
   * @param callable $callback
   *   Called with the list builder.
   *
   * @return mixed
   *   What the callback returns.
   */
  private function withRequest(array $query, callable $callback): mixed {
    $stack = $this->container->get('request_stack');
    $request = Request::create('/admin/flowdrop/snapshots', 'GET', $query);
    // The filter form needs a session and a route.
    $request->setSession(new Session(new MockArraySessionStorage()));
    $request->attributes->set(RouteObjectInterface::ROUTE_NAME, 'system.admin');
    $request->attributes->set(RouteObjectInterface::ROUTE_OBJECT, new Route('/admin'));
    $stack->push($request);
    try {
      return $callback($this->container->get('entity_type.manager')->getListBuilder('flowdrop_workflow_snapshot'));
    }
    finally {
      $stack->pop();
    }
  }

  /**
   * Lists the execution ids the list returns for a query.
   *
   * @param array<string, string> $query
   *   The query parameters.
   *
   * @return array<int, string>
   *   The execution ids, sorted.
   */
  private function listed(array $query): array {
    /** @var array<int, string> $ids */
    $ids = $this->withRequest($query, function (object $listBuilder): array {
      $this->assertInstanceOf(FlowDropWorkflowSnapshotListBuilder::class, $listBuilder);
      $ids = array_map(
        static fn (EntityInterface $entity): string => substr((string) $entity->label(), strlen('Snapshot ')),
        $listBuilder->load(),
      );
      sort($ids);
      return $ids;
    });
    return $ids;
  }

  /**
   * The workflow filter reads `workflow`, and `workflow_id` as a fallback.
   */
  public function testWorkflowFilterAndLegacyParameter(): void {
    $this->assertSame(['exec_1', 'exec_2'], $this->listed(['workflow' => 'wf_a']));
    $this->assertSame(['exec_3'], $this->listed(['workflow' => 'wf_b']));
    $this->assertSame(['exec_1', 'exec_2'], $this->listed(['workflow_id' => 'wf_a']));
    $this->assertSame(['exec_3'], $this->listed(['workflow' => 'wf_b', 'workflow_id' => 'wf_a']));
    $this->assertSame(['exec_1', 'exec_2', 'exec_3'], $this->listed([]));
  }

  /**
   * Renders the list for a query and returns the total line as text.
   *
   * @param array<string, string> $query
   *   The query parameters.
   */
  private function totalLine(array $query): string {
    /** @var string $line */
    $line = $this->withRequest($query, function (object $listBuilder): string {
      $this->assertInstanceOf(FlowDropWorkflowSnapshotListBuilder::class, $listBuilder);
      $build = $listBuilder->render();
      $summary = $build['summary'];
      $this->assertIsArray($summary);
      $total = $summary['total'];
      $this->assertIsArray($total);
      $markup = $total['#markup'];
      $this->assertIsString($markup);
      return strip_tags($markup);
    });
    return $line;
  }

  /**
   * The total line counts with the active filters.
   */
  public function testTotalLineRespectsFilters(): void {
    $this->assertSame('2 of 3 snapshots', $this->totalLine(['status' => 'completed']));
    $this->assertSame('2 of 3 snapshots', $this->totalLine(['workflow_id' => 'wf_a']));
    $this->assertSame('Total snapshots: 3', $this->totalLine([]));
  }

}
