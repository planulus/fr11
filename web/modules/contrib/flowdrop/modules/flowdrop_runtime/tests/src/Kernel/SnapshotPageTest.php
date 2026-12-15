<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Kernel;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\EntityViewBuilder;
use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\flowdrop_runtime\Controller\SnapshotController;
use Drupal\flowdrop_runtime\Entity\FlowDropWorkflowSnapshotInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * The snapshot page's plumbing: theme hook, title, view modes and /view.
 */
#[Group('flowdrop_runtime')]
#[RunTestsInSeparateProcesses]
class SnapshotPageTest extends WorkflowExecutionTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // Burn uid 1: the superuser bypasses all access checks.
    $this->createUser();
    $this->installConfig(['system']);
  }

  /**
   * The canonical route's title callback returns the workflow's label.
   *
   * The snapshot names its workflow by machine name, not by reference.
   */
  public function testTitleCallbackReturnsTheWorkflowLabel(): void {
    $this->setUpCurrentUser([], ['view flowdrop_workflow']);
    $this->saveWorkflow('support_triage', 'Support triage');
    $snapshot = $this->createSnapshot('support_triage');

    $route = $this->container->get('router.route_provider')
      ->getRouteByName('entity.flowdrop_workflow_snapshot.canonical');
    $this->assertSame('\Drupal\flowdrop_runtime\Controller\SnapshotController::viewTitle', $route->getDefault('_title_callback'));

    $title = SnapshotController::create($this->container)->viewTitle($snapshot);
    $this->assertSame('Support triage', $title['#plain_text']);
    $cache = CacheableMetadata::createFromRenderArray($title);
    $this->assertContains('user.permissions', $cache->getCacheContexts(), 'The title depends on who may view the workflow.');
    $this->assertContains('config:flowdrop_workflow.flowdrop_workflow.support_triage', $cache->getCacheTags());
    $this->assertContains('flowdrop_workflow_snapshot:' . $snapshot->id(), $cache->getCacheTags());
  }

  /**
   * A workflow that does not exist leaves "Snapshot #id", not the stored label.
   */
  public function testTitleFallsBackWhenTheWorkflowIsMissing(): void {
    $this->setUpCurrentUser([], ['view flowdrop_workflow']);
    $snapshot = $this->createSnapshot('no_such_workflow');

    $title = SnapshotController::create($this->container)->viewTitle($snapshot);
    $this->assertSame('Snapshot #' . $snapshot->id(), $title['#plain_text']);
    $this->assertNotSame($snapshot->label(), $title['#plain_text']);
    $cache = $title['#cache'] ?? NULL;
    $this->assertIsArray($cache);
    $tags = $cache['tags'] ?? NULL;
    $this->assertIsArray($tags);
    $this->assertContains('flowdrop_workflow_list', $tags, 'A workflow created under that name later replaces the fallback.');
  }

  /**
   * A viewer who may not view the workflow gets the same fallback.
   */
  public function testTitleFallsBackWithoutAccessToTheWorkflow(): void {
    $this->saveWorkflow('secret_wf', 'Secret workflow');
    $snapshot = $this->createSnapshot('secret_wf');

    $this->setUpCurrentUser([], ['view any flowdrop_workflow_snapshot']);
    $title = SnapshotController::create($this->container)->viewTitle($snapshot);
    $this->assertSame('Snapshot #' . $snapshot->id(), $title['#plain_text']);
    $cache = CacheableMetadata::createFromRenderArray($title);
    $this->assertContains('user.permissions', $cache->getCacheContexts(), 'The denial is cached per permission set.');

    $this->setUpCurrentUser([], ['view any flowdrop_workflow_snapshot', 'view flowdrop_workflow']);
    $this->assertSame('Secret workflow', SnapshotController::create($this->container)->viewTitle($snapshot)['#plain_text']);
  }

  /**
   * The label field is gone in full, so core cannot title the page by it.
   */
  public function testLabelFieldIsDroppedInFullOnly(): void {
    $snapshot = $this->createSnapshot('test_workflow');
    $view_builder = $this->container->get('entity_type.manager')->getViewBuilder('flowdrop_workflow_snapshot');
    $this->assertInstanceOf(EntityViewBuilder::class, $view_builder);

    $full = $view_builder->build($view_builder->view($snapshot, 'full'));
    $this->assertIsArray($full);
    $this->assertArrayNotHasKey('label', $full);

    $other = $view_builder->build($view_builder->view($snapshot, 'default'));
    $this->assertIsArray($other);
    $this->assertArrayHasKey('label', $other, 'Other view modes keep the field.');
  }

  /**
   * The theme hook is set in full only; other modes keep core's rendering.
   */
  public function testThemeIsSetInFullOnly(): void {
    $snapshot = $this->createSnapshot('test_workflow');
    $view_builder = $this->container->get('entity_type.manager')->getViewBuilder('flowdrop_workflow_snapshot');
    $this->assertInstanceOf(EntityViewBuilder::class, $view_builder);

    $this->assertSame('flowdrop_workflow_snapshot', $view_builder->view($snapshot, 'full')['#theme'] ?? NULL);
    $this->assertArrayNotHasKey('#theme', $view_builder->view($snapshot, 'default'));
    $this->assertArrayNotHasKey('#theme', $view_builder->view($snapshot, 'teaser'));
  }

  /**
   * The full page renders through the template and varies by time zone.
   */
  public function testFullPageRendersTheScaffold(): void {
    $this->setUpCurrentUser([], ['view any flowdrop_workflow_snapshot']);
    $snapshot = $this->createSnapshot('test_workflow');
    $build = $this->container->get('entity_type.manager')->getViewBuilder('flowdrop_workflow_snapshot')->view($snapshot, 'full');
    $html = (string) $this->container->get('renderer')->renderInIsolation($build);
    $this->assertStringContainsString('class="fd-snapshot"', $html);
    $this->assertContains('timezone', CacheableMetadata::createFromRenderArray($build)->getCacheContexts());
  }

  /**
   * The old /view path redirects permanently to the canonical page.
   */
  public function testViewPathRedirectsToCanonical(): void {
    $snapshot = $this->createSnapshot('test_workflow');
    $http_kernel = $this->container->get('http_kernel');

    $this->setCurrentUser($this->createUser(['view any flowdrop_workflow_snapshot']));
    $response = $http_kernel->handle(Request::create('/admin/flowdrop/snapshots/' . $snapshot->id() . '/view'));
    $this->assertInstanceOf(RedirectResponse::class, $response);
    $this->assertSame(301, $response->getStatusCode());
    $this->assertStringEndsWith('/admin/flowdrop/snapshots/' . $snapshot->id(), $response->getTargetUrl());
  }

  /**
   * The redirect keeps the old route's access requirement.
   */
  public function testViewPathStillRequiresAccess(): void {
    $snapshot = $this->createSnapshot('test_workflow');
    $this->setCurrentUser($this->createUser([]));
    $response = $this->container->get('http_kernel')
      ->handle(Request::create('/admin/flowdrop/snapshots/' . $snapshot->id() . '/view'));
    $this->assertSame(403, $response->getStatusCode());
  }

  /**
   * The deprecated page controller says so, and still renders.
   */
  #[IgnoreDeprecations]
  public function testViewIsDeprecated(): void {
    $this->setCurrentUser($this->createUser(['view any flowdrop_workflow_snapshot']));
    $snapshot = $this->createSnapshot('test_workflow');
    $messages = [];
    set_error_handler(static function (int $errno, string $message) use (&$messages): bool {
      $messages[] = $message;
      return TRUE;
    }, E_USER_DEPRECATED);
    try {
      $build = SnapshotController::create($this->container)->view($snapshot);
    }
    finally {
      restore_error_handler();
    }
    $this->assertArrayHasKey('info', $build);
    $this->assertCount(1, $messages);
    $this->assertStringContainsString('deprecated in flowdrop:2.7.0 and is removed from flowdrop:3.0.0', $messages[0]);
  }

  /**
   * Creates and saves a workflow.
   */
  private function saveWorkflow(string $id, string $label): void {
    $this->container->get('entity_type.manager')->getStorage('flowdrop_workflow')->create([
      'id' => $id,
      'label' => $label,
      'nodes' => [],
      'edges' => [],
    ])->save();
  }

  /**
   * Creates and saves a snapshot for a workflow machine name.
   */
  private function createSnapshot(string $workflow_id): FlowDropWorkflowSnapshotInterface {
    $snapshot = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_workflow_snapshot')
      ->create([
        'label' => 'Stored snapshot label',
        'workflow_id' => $workflow_id,
        'workflow_version' => '1.0',
        'snapshot_status' => 'completed',
        'execution_id' => 'exec_page',
        'uid' => 0,
      ]);
    $this->assertInstanceOf(FlowDropWorkflowSnapshotInterface::class, $snapshot);
    $snapshot->save();
    return $snapshot;
  }

}
