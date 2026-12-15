<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_session\Kernel;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\EntityViewBuilder;
use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\flowdrop_session\Constants\SessionStatus;
use Drupal\flowdrop_session\Controller\SessionController;
use Drupal\flowdrop_session\Entity\FlowDropSession;
use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The session page's plumbing: theme hook, title and view modes.
 */
#[Group('flowdrop_session')]
#[RunTestsInSeparateProcesses]
class SessionPageTest extends WorkflowExecutionTestBase {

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
   */
  public function testTitleCallbackReturnsTheWorkflowLabel(): void {
    $this->setUpCurrentUser([], ['view flowdrop_workflow']);
    $this->saveWorkflow('support_triage', 'Support triage');
    $session = $this->createSession('support_triage');

    $route = $this->container->get('router.route_provider')
      ->getRouteByName('entity.flowdrop_session.canonical');
    $this->assertSame('\Drupal\flowdrop_session\Controller\SessionController::viewTitle', $route->getDefault('_title_callback'));

    $title = SessionController::create($this->container)->viewTitle($session);
    $this->assertSame('Support triage', $title['#plain_text']);
    $cache = CacheableMetadata::createFromRenderArray($title);
    $this->assertContains('user.permissions', $cache->getCacheContexts(), 'The title depends on who may view the workflow.');
    $this->assertContains('config:flowdrop_workflow.flowdrop_workflow.support_triage', $cache->getCacheTags());
    $this->assertContains('flowdrop_session:' . $session->id(), $cache->getCacheTags());
  }

  /**
   * A deleted workflow leaves "Session #id", never the stored name.
   */
  public function testTitleFallsBackWhenTheWorkflowIsGone(): void {
    $this->setUpCurrentUser([], ['view flowdrop_workflow']);
    $this->saveWorkflow('doomed', 'Doomed');
    $session = $this->createSession('doomed');
    $this->container->get('entity_type.manager')->getStorage('flowdrop_workflow')->load('doomed')?->delete();
    $session = $this->reload($session);

    $title = SessionController::create($this->container)->viewTitle($session);
    $this->assertSame('Session #' . $session->id(), $title['#plain_text']);
    $this->assertStringNotContainsString('playground_session_1072', $title['#plain_text']);
  }

  /**
   * A viewer who may not view the workflow gets the same fallback.
   */
  public function testTitleFallsBackWithoutAccessToTheWorkflow(): void {
    $this->saveWorkflow('secret_wf', 'Secret workflow');
    $session = $this->createSession('secret_wf');

    $this->setUpCurrentUser([], ['view any flowdrop_session']);
    $title = SessionController::create($this->container)->viewTitle($session);
    $this->assertSame('Session #' . $session->id(), $title['#plain_text']);
    $cache = CacheableMetadata::createFromRenderArray($title);
    $this->assertContains('user.permissions', $cache->getCacheContexts(), 'The denial is cached per permission set.');

    $this->setUpCurrentUser([], ['view any flowdrop_session', 'view flowdrop_workflow']);
    $this->assertSame('Secret workflow', SessionController::create($this->container)->viewTitle($session)['#plain_text']);
  }

  /**
   * The label field is gone in full, so core cannot title the page by it.
   */
  public function testLabelFieldIsDroppedInFullOnly(): void {
    $session = $this->createSession(NULL);
    $view_builder = $this->container->get('entity_type.manager')->getViewBuilder('flowdrop_session');
    $this->assertInstanceOf(EntityViewBuilder::class, $view_builder);

    $full = $view_builder->build($view_builder->view($session, 'full'));
    $this->assertIsArray($full);
    $this->assertArrayNotHasKey('name', $full);

    $other = $view_builder->build($view_builder->view($session, 'default'));
    $this->assertIsArray($other);
    $this->assertArrayHasKey('name', $other, 'Other view modes keep the field.');
  }

  /**
   * The theme hook is set in full only; other modes keep core's rendering.
   */
  public function testThemeIsSetInFullOnly(): void {
    $session = $this->createSession(NULL);
    $view_builder = $this->container->get('entity_type.manager')->getViewBuilder('flowdrop_session');
    $this->assertInstanceOf(EntityViewBuilder::class, $view_builder);

    $this->assertSame('flowdrop_session', $view_builder->view($session, 'full')['#theme'] ?? NULL);
    $this->assertArrayNotHasKey('#theme', $view_builder->view($session, 'default'));
    $this->assertArrayNotHasKey('#theme', $view_builder->view($session, 'teaser'));
  }

  /**
   * The full page renders through the template and varies by time zone.
   */
  public function testFullPageRendersTheScaffold(): void {
    $this->setUpCurrentUser([], ['view any flowdrop_session']);
    $session = $this->createSession(NULL);
    $build = $this->container->get('entity_type.manager')->getViewBuilder('flowdrop_session')->view($session, 'full');
    $html = (string) $this->container->get('renderer')->renderInIsolation($build);
    $this->assertStringContainsString('class="fd-session"', $html);
    $this->assertContains('timezone', CacheableMetadata::createFromRenderArray($build)->getCacheContexts());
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
   * Creates and saves a session.
   */
  private function createSession(?string $workflow_id): FlowDropSessionInterface {
    $session = FlowDropSession::create([
      'workflow_id' => $workflow_id,
      'name' => 'playground_session_1072',
      'status' => SessionStatus::Idle->value,
      'uid' => 0,
      'metadata' => '{}',
    ]);
    $session->save();
    return $session;
  }

  /**
   * Loads a session afresh.
   */
  private function reload(FlowDropSessionInterface $session): FlowDropSessionInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('flowdrop_session');
    $id = $session->id();
    $this->assertNotNull($id);
    $storage->resetCache([$id]);
    $fresh = $storage->load($id);
    $this->assertInstanceOf(FlowDropSessionInterface::class, $fresh);
    return $fresh;
  }

}
