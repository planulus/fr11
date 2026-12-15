<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_playground\Kernel;

use Drupal\Core\Entity\EntityListBuilderInterface;
use Drupal\Core\Url;
use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\flowdrop_playground\Hook\SessionLinkHooks;
use Drupal\flowdrop_playground\PlaygroundSessionMark;
use Drupal\flowdrop_session\Constants\SessionStatus;
use Drupal\flowdrop_session\Entity\FlowDropSession;
use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use Drupal\flowdrop_session\FlowDropSessionListBuilder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * Where a session's links go with the Playground installed (#3592465, F10).
 *
 * The session name always opens the session page. The Playground adds its own
 * way in, an operation on the row and a button on the page, and only for the
 * sessions that carry its mark.
 */
#[Group('flowdrop_playground')]
#[CoversClass(SessionLinkHooks::class)]
#[RunTestsInSeparateProcesses]
class SessionListLinksTest extends WorkflowExecutionTestBase {

  use UserCreationTrait;

  /**
   * Every permission the pages and links here ask for.
   */
  private const VIEW_ALL = [
    'view any flowdrop_session',
    'view any flowdrop_pipeline',
    'view any flowdrop_job',
    'view flowdrop_workflow',
    'view any flowdrop interrupts',
  ];

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['flowdrop_playground'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['system', 'flowdrop_playground']);
    // Burn uid 1: the superuser bypasses all access checks.
    $this->createUser();
    $this->container->get('entity_type.manager')->getStorage('flowdrop_workflow')->create([
      'id' => 'links_wf',
      'label' => 'Links workflow',
      'nodes' => [],
      'edges' => [],
    ])->save();
  }

  /**
   * Creates a session, marked as a Playground one or not.
   */
  private function createSession(bool $marked): FlowDropSessionInterface {
    $session = FlowDropSession::create([
      'workflow_id' => 'links_wf',
      'name' => $marked ? 'Marked' : 'Unmarked',
      'status' => SessionStatus::Completed->value,
      'uid' => 0,
      'metadata' => '{}',
    ]);
    if ($marked) {
      $session->setThirdPartySetting(PlaygroundSessionMark::MODULE, PlaygroundSessionMark::KEY, TRUE);
    }
    $session->save();
    return $session;
  }

  /**
   * The session list builder.
   */
  private function listBuilder(): FlowDropSessionListBuilder {
    $builder = $this->container->get('entity_type.manager')->getListBuilder('flowdrop_session');
    $this->assertInstanceOf(FlowDropSessionListBuilder::class, $builder);
    $this->assertInstanceOf(EntityListBuilderInterface::class, $builder);
    return $builder;
  }

  /**
   * The URL the name cell of a row links to.
   */
  private function nameUrl(FlowDropSessionInterface $session): Url {
    $row = $this->listBuilder()->buildRow($session);
    $cell = $row['name'];
    $this->assertIsArray($cell, 'The name is a link.');
    $link = $cell['data'];
    $this->assertIsArray($link);
    $url = $link['#url'];
    $this->assertInstanceOf(Url::class, $url);
    return $url;
  }

  /**
   * The URL of the row's "Open in Playground" operation.
   */
  private function playgroundOperationUrl(FlowDropSessionInterface $session): Url {
    $operation = $this->listBuilder()->getOperations($session)['playground'] ?? NULL;
    $this->assertIsArray($operation);
    $url = $operation['url'];
    $this->assertInstanceOf(Url::class, $url);
    return $url;
  }

  /**
   * Renders the session page.
   */
  private function renderPage(FlowDropSessionInterface $session): string {
    $this->container->get('request_stack')->push(Request::create('/admin/flowdrop/sessions/' . $session->id()));
    try {
      $build = $this->container->get('entity_type.manager')
        ->getViewBuilder('flowdrop_session')
        ->view($session, 'full');
      return (string) $this->container->get('renderer')->renderInIsolation($build);
    }
    finally {
      $this->container->get('request_stack')->pop();
    }
  }

  /**
   * The name opens the session page, marked or not.
   */
  public function testNameLinksToTheSessionPageForMarkedAndUnmarkedSessions(): void {
    $this->setUpCurrentUser([], self::VIEW_ALL);
    foreach ([TRUE, FALSE] as $marked) {
      $session = $this->createSession($marked);
      $url = $this->nameUrl($session);
      $this->assertSame('entity.flowdrop_session.canonical', $url->getRouteName());
      $this->assertEquals(['flowdrop_session' => $session->id()], $url->getRouteParameters());
    }
  }

  /**
   * Only a marked session gets "Open in Playground", and it is the first one.
   */
  public function testOperationOnlyOnMarkedSessions(): void {
    $this->setUpCurrentUser([], self::VIEW_ALL);
    $builder = $this->listBuilder();

    $operations = $builder->getOperations($this->createSession(TRUE));
    $this->assertArrayHasKey('playground', $operations);
    $operation = $operations['playground'];
    $this->assertIsArray($operation);
    $title = $operation['title'];
    $this->assertInstanceOf(\Stringable::class, $title);
    $this->assertSame('Open in Playground', (string) $title);
    $this->assertSame(-10, $operation['weight']);
    $url = $operation['url'];
    $this->assertInstanceOf(Url::class, $url);
    $this->assertSame('flowdrop_playground.workflow.session.page', $url->getRouteName());
    $this->assertSame('playground', array_key_first($operations), 'The Playground link leads the row.');

    $this->assertArrayNotHasKey('playground', $builder->getOperations($this->createSession(FALSE)));
  }

  /**
   * Nobody sees the operation without access to the Playground route.
   */
  public function testOperationNeedsAccessToThePlaygroundRoute(): void {
    $session = $this->createSession(TRUE);
    $this->setUpCurrentUser();

    $hooks = $this->container->get('class_resolver')->getInstanceFromDefinition(SessionLinkHooks::class);
    $this->assertInstanceOf(SessionLinkHooks::class, $hooks);
    $this->assertSame([], $hooks->entityOperation($session));
  }

  /**
   * A session whose workflow is gone has no Playground to open.
   */
  public function testNoOperationWhenTheWorkflowIsGone(): void {
    $this->setUpCurrentUser([], self::VIEW_ALL);
    $session = $this->createSession(TRUE);
    $this->container->get('entity_type.manager')->getStorage('flowdrop_workflow')->load('links_wf')?->delete();

    $session = $this->container->get('entity_type.manager')->getStorage('flowdrop_session')->loadUnchanged((int) $session->id());
    $this->assertInstanceOf(FlowDropSessionInterface::class, $session);
    $this->assertArrayNotHasKey('playground', $this->listBuilder()->getOperations($session));
  }

  /**
   * The session page shows the button and the chip for a marked session only.
   *
   * The session module prints no "Started in Playground" of its own (Q20).
   */
  public function testSessionPageButtonOnlyOnMarkedSessions(): void {
    $this->setUpCurrentUser([], self::VIEW_ALL);

    $marked = $this->createSession(TRUE);
    $html = $this->renderPage($marked);
    $this->assertStringContainsString('Open in Playground', $html);
    $this->assertStringContainsString('/admin/flowdrop/workflows/links_wf/session/' . $marked->id(), $html);
    $this->assertStringContainsString('Started in Playground', $html);

    $unmarked = $this->createSession(FALSE);
    $html = $this->renderPage($unmarked);
    $this->assertStringNotContainsString('Open in Playground', $html);
    $this->assertStringNotContainsString('Started in Playground', $html);
  }

  /**
   * A user who may open the editor lands in its Test mode, not the old page.
   *
   * The row operation and the session page button both follow (Q18). The
   * session id is not passed on: Test mode runs the workflow's own session.
   */
  public function testLinksOpenTestModeForUserWhoMayEdit(): void {
    $this->setUpCurrentUser([], [...self::VIEW_ALL, 'edit flowdrop_workflow']);
    $session = $this->createSession(TRUE);

    $url = $this->playgroundOperationUrl($session);
    $this->assertSame('flowdrop.workflow.editor', $url->getRouteName());
    $this->assertEquals(['flowdrop_workflow' => 'links_wf'], $url->getRouteParameters());
    $this->assertSame(['mode' => 'test'], $url->getOption('query'));

    $html = $this->renderPage($session);
    $this->assertStringContainsString('Open in Playground', $html);
    $this->assertStringContainsString('/admin/flowdrop/workflows/links_wf/editor?mode=test', $html);
    $this->assertStringNotContainsString('/session/' . $session->id(), $html);
  }

  /**
   * With Test mode switched off the standalone page stays the destination.
   */
  public function testLinksKeepTheStandalonePageWhenTestModeIsOff(): void {
    $this->config('flowdrop_ui_components.settings')->set('test_mode_enabled', FALSE)->save();
    $this->setUpCurrentUser([], [...self::VIEW_ALL, 'edit flowdrop_workflow']);
    $session = $this->createSession(TRUE);

    $url = $this->playgroundOperationUrl($session);
    $this->assertSame('flowdrop_playground.workflow.session.page', $url->getRouteName());
  }

}
