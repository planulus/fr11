<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_playground\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\Core\Form\FormBuilderInterface;
use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\flowdrop_playground\Controller\PlaygroundApiController;
use Drupal\flowdrop_playground\Form\WorkflowSessionAddForm;
use Drupal\flowdrop_playground\PlaygroundSessionMark;
use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use Drupal\flowdrop_session\Room\RoomRepositoryInterface;
use Drupal\flowdrop_session\Room\RoomSpec;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * The Playground's two session creators stamp the mark; nobody else does.
 *
 * @group flowdrop_playground
 */
#[Group('flowdrop_playground')]
#[RunTestsInSeparateProcesses]
class PlaygroundSessionMarkCreationTest extends WorkflowExecutionTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['flowdrop_playground'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->createUser();
    $this->setCurrentUser($this->createUser([
      'view own flowdrop_session',
      'execute session workflow',
      'create flowdrop_session',
    ]));
  }

  /**
   * The API door marks the session it creates.
   */
  public function testApiCreateSessionStampsTheMark(): void {
    $workflow = $this->createWorkflow('mark_api', [], []);
    $controller = PlaygroundApiController::create($this->container);
    $response = $controller->createSession((string) $workflow->id(), Request::create(
      '/api/flowdrop-playground/workflow/' . $workflow->id() . '/session',
      'POST',
      server: ['CONTENT_TYPE' => 'application/json'],
      content: '{"name":"From the editor"}',
    ));

    $this->assertSame(201, $response->getStatusCode());
    $session = $this->onlySession();
    $this->assertSame('From the editor', $session->getName());
    $this->assertTrue(PlaygroundSessionMark::isMarked($session));
    $this->assertSame(['flowdrop_playground'], $session->getThirdPartyProviders());
  }

  /**
   * The add form marks the session, and keeps name and owner.
   */
  public function testAddFormStampsTheMark(): void {
    $workflow = $this->createWorkflow('mark_form', [], []);
    $form_state = (new FormState())
      ->addBuildInfo('args', [$workflow])
      ->setValues(['name' => '  Form session  ']);
    $this->container->get(FormBuilderInterface::class)
      ->submitForm(WorkflowSessionAddForm::class, $form_state);

    $this->assertSame([], $form_state->getErrors());
    $session = $this->onlySession();
    $this->assertSame('Form session', $session->getName());
    $this->assertSame((string) $workflow->id(), $session->getWorkflowId());
    $this->assertSame((int) $this->container->get('current_user')->id(), (int) $session->getOwnerId());
    $this->assertTrue(PlaygroundSessionMark::isMarked($session));
  }

  /**
   * A session created through the repository without the stamp is unmarked.
   */
  public function testOtherCreatorsStampNothing(): void {
    $workflow = $this->createWorkflow('mark_none', [], []);
    $session = $this->container->get(RoomRepositoryInterface::class)
      ->create(RoomSpec::forWorkflow($workflow));
    $this->assertFalse(PlaygroundSessionMark::isMarked($session));
    $this->assertSame([], $session->getThirdPartyProviders());
  }

  /**
   * The one session in storage, loaded fresh.
   */
  private function onlySession(): FlowDropSessionInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('flowdrop_session');
    $storage->resetCache();
    $sessions = $storage->loadMultiple();
    $this->assertCount(1, $sessions);
    $session = reset($sessions);
    $this->assertInstanceOf(FlowDropSessionInterface::class, $session);
    return $session;
  }

}
