<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Kernel;

use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\flowdrop_runtime\Entity\FlowDropWorkflowSnapshotInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Pins the ownership model of snapshot viewing.
 *
 * Two surfaces expose stored snapshots (node outputs, initial input) and
 * both must scope "view own" holders to their own entities:
 *
 * - the admin view route, which must run entity access (the ownership
 *   check lives in the access control handler, not in a permission), and
 * - the list API, whose entity queries must carry an explicit owner
 *   condition because the entity type has no query-access handler and
 *   accessCheck(TRUE) alone does not scope rows.
 *
 * @group flowdrop_runtime
 */
class SnapshotAccessTest extends WorkflowExecutionTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // Burn uid 1: the superuser bypasses all access checks.
    $this->createUser();
  }

  /**
   * Creates and saves a snapshot entity owned by the given user id.
   *
   * @param string $executionId
   *   The execution id.
   * @param int $ownerId
   *   The owning user id.
   *
   * @return \Drupal\flowdrop_runtime\Entity\FlowDropWorkflowSnapshotInterface
   *   The saved snapshot.
   */
  private function createSnapshot(string $executionId, int $ownerId): FlowDropWorkflowSnapshotInterface {
    /** @var \Drupal\flowdrop_runtime\Entity\FlowDropWorkflowSnapshotInterface $snapshot */
    $snapshot = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_workflow_snapshot')
      ->create([
        'label' => 'Snapshot ' . $executionId,
        'workflow_id' => 'test_workflow',
        'workflow_version' => '1.0',
        'snapshot_status' => 'completed',
        'execution_id' => $executionId,
        'uid' => $ownerId,
      ]);
    $snapshot->save();
    return $snapshot;
  }

  /**
   * The view route denies "view own" holders access to foreign snapshots.
   */
  public function testViewRouteEnforcesOwnership(): void {
    $accessManager = $this->container->get('access_manager');

    $owner = $this->createUser(['view own flowdrop_workflow_snapshot']);
    $other = $this->createUser(['view own flowdrop_workflow_snapshot']);
    $viewAny = $this->createUser(['view any flowdrop_workflow_snapshot']);
    $nobody = $this->createUser([]);

    $snapshot = $this->createSnapshot('exec_owned', (int) $owner->id());
    $parameters = ['flowdrop_workflow_snapshot' => $snapshot->id()];

    $this->assertTrue(
      $accessManager->checkNamedRoute('flowdrop_runtime.snapshot_view', $parameters, $owner),
      'The owner with "view own" may view their snapshot.',
    );
    $this->assertFalse(
      $accessManager->checkNamedRoute('flowdrop_runtime.snapshot_view', $parameters, $other),
      'A "view own" holder must not view another user\'s snapshot.',
    );
    $this->assertTrue(
      $accessManager->checkNamedRoute('flowdrop_runtime.snapshot_view', $parameters, $viewAny),
      '"view any" grants the view route for foreign snapshots.',
    );
    $this->assertFalse(
      $accessManager->checkNamedRoute('flowdrop_runtime.snapshot_view', $parameters, $nobody),
      'The view route is denied without a snapshot permission.',
    );
  }

  /**
   * The list API returns only own snapshots to "view own" holders.
   */
  public function testListApiScopedToOwner(): void {
    $owner = $this->createUser(['view own flowdrop_workflow_snapshot']);
    $viewAny = $this->createUser(['view any flowdrop_workflow_snapshot']);

    $this->createSnapshot('exec_mine', (int) $owner->id());
    $this->createSnapshot('exec_foreign', (int) $viewAny->id());

    $httpKernel = $this->container->get('http_kernel');

    $this->setCurrentUser($owner);
    $response = $httpKernel->handle(Request::create('/api/flowdrop/snapshots'));
    $this->assertSame(200, $response->getStatusCode());
    $payload = $this->getJsonArray((string) $response->getContent());
    $executionIds = array_column($this->assertArrayPathArray($payload, 'data'), 'execution_id');
    $this->assertSame(['exec_mine'], $executionIds, 'A "view own" holder sees only their own snapshots.');
    $this->assertSame(1, $this->assertArrayPath($payload, 'pagination.total'), 'The pagination total is scoped to own snapshots.');

    $this->setCurrentUser($viewAny);
    $response = $httpKernel->handle(Request::create('/api/flowdrop/snapshots'));
    $payload = $this->getJsonArray((string) $response->getContent());
    $executionIds = array_column($this->assertArrayPathArray($payload, 'data'), 'execution_id');
    sort($executionIds);
    $this->assertSame(['exec_foreign', 'exec_mine'], $executionIds, '"view any" sees all snapshots.');
    $this->assertSame(2, $this->assertArrayPath($payload, 'pagination.total'));
  }

  /**
   * Refusals thrown before the controller runs are coded JSON at the wire.
   *
   * The snapshot routes live under `/api/flowdrop/`, so
   * `FlowDropApiExceptionSubscriber` renders a `_permission` denial and the
   * router's 404 for an `execution_id` the route requirement rejects.
   *
   * Covers spec-registry: API-8
   */
  public function testRouteRefusalsAreCodedAtTheWire(): void {
    $httpKernel = $this->container->get('http_kernel');

    $this->setCurrentUser($this->createUser([]));
    $denied = $httpKernel->handle(Request::create('/api/flowdrop/snapshots?_format=json'));
    $this->assertSame(403, $denied->getStatusCode());
    $this->assertSame([
      'error' => 'Access denied',
      'message' => 'You do not have permission to access this resource.',
      'error_code' => 'ACCESS_DENIED',
    ], json_decode((string) $denied->getContent(), TRUE));

    $this->setCurrentUser($this->createUser(['view any flowdrop_workflow_snapshot']));
    $missing = $httpKernel->handle(Request::create('/api/flowdrop/snapshot/not.a.valid.id?_format=json'));
    $this->assertSame(404, $missing->getStatusCode());
    $this->assertSame([
      'error' => 'Not found',
      'message' => 'The requested resource does not exist.',
      'error_code' => 'NOT_FOUND',
    ], json_decode((string) $missing->getContent(), TRUE));
  }

  /**
   * The deprecated pre-move paths still reach the same controller.
   *
   * Each `.legacy` route carries the moved route's controller, permissions,
   * requirements and methods; one live list request on the old path shows the
   * alias is wired end to end. A refusal thrown there stays outside the
   * subscriber's prefix and so carries no `error_code`, as before the move.
   */
  public function testLegacyPathsStillReachTheController(): void {
    $provider = $this->container->get('router.route_provider');
    foreach (['get', 'save', 'delete', 'list'] as $name) {
      $route = $provider->getRouteByName('flowdrop_runtime.api.snapshot.' . $name);
      $legacy = $provider->getRouteByName('flowdrop_runtime.api.snapshot.' . $name . '.legacy');
      $this->assertStringStartsWith('/api/flowdrop/snapshot', $route->getPath());
      $this->assertSame(
        str_replace('/api/flowdrop/', '/api/flowdrop-runtime/', $route->getPath()),
        $legacy->getPath(),
      );
      $this->assertSame($route->getDefaults(), $legacy->getDefaults(), $name);
      $this->assertSame($route->getRequirements(), $legacy->getRequirements(), $name);
      $this->assertSame($route->getMethods(), $legacy->getMethods(), $name);
      $this->assertSame('flowdrop_runtime.api.snapshot.' . $name, $legacy->getOption('_flowdrop_successor_route'), $name);
    }

    $owner = $this->createUser(['view own flowdrop_workflow_snapshot']);
    $this->createSnapshot('exec_legacy', (int) $owner->id());
    $httpKernel = $this->container->get('http_kernel');

    $this->setCurrentUser($owner);
    $response = $httpKernel->handle(Request::create('/api/flowdrop-runtime/snapshots'));
    $this->assertSame(200, $response->getStatusCode());
    $payload = $this->getJsonArray((string) $response->getContent());
    $this->assertSame(['exec_legacy'], array_column($this->assertArrayPathArray($payload, 'data'), 'execution_id'));
    // The alias says it is deprecated and where to go instead.
    $this->assertSame('@1791072000', $response->headers->get('Deprecation'));
    $this->assertSame('</api/flowdrop/snapshots>; rel="successor-version"', $response->headers->get('Link'));

    // The path it moved to is not deprecated.
    $current = $httpKernel->handle(Request::create('/api/flowdrop/snapshots'));
    $this->assertSame(200, $current->getStatusCode());
    $this->assertFalse($current->headers->has('Deprecation'));

    $this->setCurrentUser($this->createUser([]));
    $denied = $httpKernel->handle(Request::create('/api/flowdrop-runtime/snapshots?_format=json'));
    $this->assertSame(403, $denied->getStatusCode());
    $this->assertStringNotContainsString('error_code', (string) $denied->getContent());
    // A refusal thrown before the controller ran is marked too.
    $this->assertSame('@1791072000', $denied->headers->get('Deprecation'));
  }

}
