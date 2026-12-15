<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_playground\Kernel;

use Drupal\Core\Url;
use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\flowdrop_playground\Hook\LocalTaskHooks;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\Request;

/**
 * The editor's Playground task gives way to Test mode (#3592465, T11).
 *
 * On the editor's own task set (what its navbar lists) the task is gone where
 * Test mode is offered: the Edit | Test switch covers it. On the other pages
 * of the workflow it stays the "Playground Sessions" tab.
 */
#[Group('flowdrop_playground')]
#[CoversClass(LocalTaskHooks::class)]
#[RunTestsInSeparateProcesses]
class LocalTaskHooksTest extends WorkflowExecutionTestBase {

  use UserCreationTrait;

  private const TASK = 'flowdrop_playground.workflow.editor.playground';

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
      'id' => 'task_wf',
      'label' => 'Task workflow',
      'nodes' => [],
      'edges' => [],
    ])->save();
  }

  /**
   * The Playground task as the given route's task set carries it.
   *
   * @param string $route
   *   The route whose tasks are built.
   *
   * @return array{title: string, url: \Drupal\Core\Url}|null
   *   The title and URL of the task, NULL when the set has none.
   */
  private function playgroundLink(string $route): ?array {
    // Tasks are built for a route and its parameters; the manager reads the
    // parameters from the current request, so pin them with a stub request.
    $request = Request::create('/admin/flowdrop/workflows/task_wf/editor');
    $request->attributes->set('_route', $route);
    $request->attributes->set('_route_object', $this->container->get('router.route_provider')->getRouteByName($route));
    $request->attributes->set('flowdrop_workflow', 'task_wf');
    $request->attributes->set('_raw_variables', new InputBag(['flowdrop_workflow' => 'task_wf']));
    $this->container->get('request_stack')->push($request);
    try {
      $tasks = $this->container->get('plugin.manager.menu.local_task')->getLocalTasks($route, 0);
    }
    finally {
      $this->container->get('request_stack')->pop();
    }
    $tabs = $tasks['tabs'] ?? [];
    $this->assertIsArray($tabs);
    $task = $tabs[self::TASK] ?? NULL;
    if (!is_array($task)) {
      return NULL;
    }
    $link = $task['#link'];
    $this->assertIsArray($link);
    $title = $link['title'];
    $this->assertTrue(is_string($title) || $title instanceof \Stringable);
    $url = $link['url'];
    $this->assertInstanceOf(Url::class, $url);
    return ['title' => (string) $title, 'url' => $url];
  }

  /**
   * The editor's task set no longer lists the task (the switch covers it).
   */
  public function testEditorTaskIsDroppedWhereTestModeIsOffered(): void {
    $this->setUpCurrentUser([], ['edit flowdrop_workflow', 'view any flowdrop_session', 'view own flowdrop_session']);

    $this->assertNull($this->playgroundLink('flowdrop.workflow.editor'));
    // The Drupal-theme page keeps the tab.
    $this->assertNotNull($this->playgroundLink('flowdrop_playground.workflow.sessions'));
  }

  /**
   * Without Test mode the task stays what it was: the sessions list.
   */
  public function testEditorTaskStaysTheSessionsTabWhenTestModeIsOff(): void {
    $this->config('flowdrop_ui_components.settings')->set('test_mode_enabled', FALSE)->save();
    $this->setUpCurrentUser([], ['edit flowdrop_workflow', 'view any flowdrop_session', 'view own flowdrop_session']);

    $link = $this->playgroundLink('flowdrop.workflow.editor');
    $this->assertNotNull($link);
    $this->assertSame('Playground Sessions', $link['title']);
    $url = $link['url'];
    $this->assertSame('flowdrop_playground.workflow.sessions', $url->getRouteName());
  }

  /**
   * On the sessions list's own task set the tab is untouched.
   */
  public function testOtherTaskSetsKeepTheSessionsTab(): void {
    $this->setUpCurrentUser([], ['edit flowdrop_workflow', 'view any flowdrop_session', 'view own flowdrop_session']);

    $link = $this->playgroundLink('flowdrop_playground.workflow.sessions');
    $this->assertNotNull($link);
    $this->assertSame('Playground Sessions', $link['title']);
    $url = $link['url'];
    $this->assertSame('flowdrop_playground.workflow.sessions', $url->getRouteName());
  }

}
