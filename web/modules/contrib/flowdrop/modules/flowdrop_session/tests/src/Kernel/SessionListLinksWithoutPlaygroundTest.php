<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_session\Kernel;

use Drupal\Core\Url;
use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\flowdrop_session\Constants\SessionStatus;
use Drupal\flowdrop_session\Entity\FlowDropSession;
use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use Drupal\flowdrop_session\FlowDropSessionListBuilder;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * Without the Playground the session lists and page link nowhere but home.
 *
 * The session module knows nothing about the Playground (#3592465, F10): the
 * name opens the session page, the row has no Playground operation and the
 * page no Playground button.
 */
#[Group('flowdrop_session')]
#[RunTestsInSeparateProcesses]
class SessionListLinksWithoutPlaygroundTest extends WorkflowExecutionTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->assertFalse($this->container->get('module_handler')->moduleExists('flowdrop_playground'));
    $this->installConfig(['system']);
    // Burn uid 1: the superuser bypasses all access checks.
    $this->createUser();
    $this->setUpCurrentUser([], [
      'view any flowdrop_session',
      'view any flowdrop_pipeline',
      'view any flowdrop_job',
      'view flowdrop_workflow',
      'view any flowdrop interrupts',
    ]);
    $this->container->get('entity_type.manager')->getStorage('flowdrop_workflow')->create([
      'id' => 'alone_wf',
      'label' => 'Alone workflow',
      'nodes' => [],
      'edges' => [],
    ])->save();
  }

  /**
   * Creates a session, even one that carries a Playground-looking mark.
   */
  private function createSession(bool $withMark): FlowDropSessionInterface {
    $session = FlowDropSession::create([
      'workflow_id' => 'alone_wf',
      'name' => 'Alone',
      'status' => SessionStatus::Completed->value,
      'uid' => 0,
      'metadata' => '{}',
    ]);
    if ($withMark) {
      $session->setThirdPartySetting('flowdrop_playground', 'created', TRUE);
    }
    $session->save();
    return $session;
  }

  /**
   * The list links the name to the session page and offers no Playground.
   */
  public function testListLinksToTheSessionPageOnly(): void {
    $builder = $this->container->get('entity_type.manager')->getListBuilder('flowdrop_session');
    $this->assertInstanceOf(FlowDropSessionListBuilder::class, $builder);

    foreach ([FALSE, TRUE] as $withMark) {
      $session = $this->createSession($withMark);
      $cell = $builder->buildRow($session)['name'];
      $this->assertIsArray($cell);
      $link = $cell['data'];
      $this->assertIsArray($link);
      $url = $link['#url'];
      $this->assertInstanceOf(Url::class, $url);
      $this->assertSame('entity.flowdrop_session.canonical', $url->getRouteName());
      $this->assertArrayNotHasKey('playground', $builder->getOperations($session));
    }
  }

  /**
   * The page has no Playground button.
   */
  public function testPageHasNoPlaygroundButton(): void {
    $session = $this->createSession(TRUE);
    $this->container->get('request_stack')->push(Request::create('/admin/flowdrop/sessions/' . $session->id()));
    try {
      $build = $this->container->get('entity_type.manager')->getViewBuilder('flowdrop_session')->view($session, 'full');
      $html = (string) $this->container->get('renderer')->renderInIsolation($build);
    }
    finally {
      $this->container->get('request_stack')->pop();
    }
    $this->assertStringContainsString('fd-session', $html);
    $this->assertStringNotContainsString('Open in Playground', $html);
    $this->assertStringNotContainsString('/admin/flowdrop/workflows/alone_wf/session/', $html);
  }

}
