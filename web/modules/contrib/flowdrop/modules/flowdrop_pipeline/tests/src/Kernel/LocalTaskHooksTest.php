<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_pipeline\Kernel;

use Drupal\Core\Url;
use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\flowdrop_pipeline\Hook\LocalTaskHooks;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\Request;

/**
 * The editor's Pipelines task gives way to the Runs list of Test mode.
 */
#[Group('flowdrop_pipeline')]
#[CoversClass(LocalTaskHooks::class)]
#[RunTestsInSeparateProcesses]
class LocalTaskHooksTest extends WorkflowExecutionTestBase {

  use UserCreationTrait;

  private const TASK = 'flowdrop.workflow.pipelines.tab';

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['flowdrop_ui_components', 'flowdrop_job', 'flowdrop_pipeline'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['system', 'flowdrop_ui_components']);
    // Burn uid 1: the superuser bypasses all access checks.
    $this->createUser();
    $this->container->get('entity_type.manager')->getStorage('flowdrop_workflow')->create([
      'id' => 'task_wf',
      'label' => 'Task workflow',
      'nodes' => [],
      'edges' => [],
    ])->save();
    $this->setUpCurrentUser([], ['edit flowdrop_workflow', 'administer flowdrop']);
  }

  /**
   * The task as the given route's task set carries it.
   *
   * @param string $route
   *   The route whose tasks are built.
   *
   * @return array{title: string, url: \Drupal\Core\Url}|null
   *   The title and URL of the task, NULL when the set has none.
   */
  private function taskLink(string $route): ?array {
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
   * The editor's task set no longer lists the task.
   */
  public function testEditorTaskIsDropped(): void {
    $this->assertNull($this->taskLink('flowdrop.workflow.editor'));
  }

  /**
   * The workflow's other pages keep the tab.
   */
  public function testOtherTaskSetsKeepTheTab(): void {
    $link = $this->taskLink('flowdrop.workflow.pipelines');
    $this->assertNotNull($link);
    $this->assertSame('Pipelines', $link['title']);
    $this->assertSame('flowdrop.workflow.pipelines', $link['url']->getRouteName());
  }

  /**
   * Without Test mode the Runs list is out of reach, so the task stays.
   */
  public function testEditorTaskStaysWhenTestModeIsOff(): void {
    $this->config('flowdrop_ui_components.settings')->set('test_mode_enabled', FALSE)->save();

    $link = $this->taskLink('flowdrop.workflow.editor');
    $this->assertNotNull($link);
    $this->assertSame('Pipelines', $link['title']);
    $this->assertSame('flowdrop.workflow.pipelines', $link['url']->getRouteName());
  }

}
