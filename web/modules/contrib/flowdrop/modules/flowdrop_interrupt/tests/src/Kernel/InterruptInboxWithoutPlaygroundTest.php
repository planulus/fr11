<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_interrupt\Kernel;

use Drupal\Core\Render\RendererInterface;
use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\flowdrop_interrupt\Enum\InterruptStatus;
use Drupal\flowdrop_interrupt\Enum\InterruptType;
use Drupal\flowdrop_interrupt\Form\InterruptInboxForm;
use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The inbox's Session cell links to the Playground only when it is installed.
 *
 * The Playground is optional (#3592465, D20). Its session page was linked
 * unconditionally, so rendering the inbox on a site without it threw
 * RouteNotFoundException. Without the module the cell is the plain label.
 *
 * @group flowdrop_interrupt
 */
#[Group('flowdrop_interrupt')]
#[CoversClass(InterruptInboxForm::class)]
#[RunTestsInSeparateProcesses]
final class InterruptInboxWithoutPlaygroundTest extends WorkflowExecutionTestBase {

  use UserCreationTrait;

  /**
   * The session the interrupt belongs to.
   */
  private FlowDropSessionInterface $session;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['system']);
    $operator = $this->createUser(['resolve own flowdrop interrupts', 'view own flowdrop interrupts']);
    $this->setCurrentUser($operator);

    $workflow = $this->createWorkflow('wf_inbox', [$this->loggerNode('log.1', 'hi')], []);
    $session = $this->container->get('entity_type.manager')->getStorage('flowdrop_session')->create([
      'workflow_id' => $workflow->id(),
      'title' => 'Inbox session',
    ]);
    $this->assertInstanceOf(FlowDropSessionInterface::class, $session);
    $session->save();
    $this->session = $session;

    $this->container->get('entity_type.manager')->getStorage('flowdrop_interrupt')->create([
      'type' => InterruptType::SchemaForm->value,
      'workflow_id' => 'wf_inbox',
      'node_id' => 'log.1',
      'message' => 'Approve?',
      'status' => InterruptStatus::Pending->value,
      'session_id' => $session->id(),
      'uid' => (int) $operator->id(),
    ])->save();
  }

  /**
   * Without the Playground the cell is the plain label and the form renders.
   */
  public function testSessionCellIsPlainLabelWithoutPlayground(): void {
    $this->assertFalse($this->container->get('module_handler')->moduleExists('flowdrop_playground'));

    $form = $this->container->get('form_builder')->getForm(InterruptInboxForm::class);
    $cell = $this->sessionCell($form);
    $this->assertSame(['#markup' => '#' . $this->session->id()], $cell);

    // Rendering the whole table is what threw before the guard.
    $renderer = $this->container->get('renderer');
    $this->assertInstanceOf(RendererInterface::class, $renderer);
    $html = (string) $renderer->renderInIsolation($form);
    $this->assertStringContainsString('#' . $this->session->id(), $html);
  }

  /**
   * With the Playground installed the cell links to its session page.
   */
  public function testSessionCellLinksWithPlayground(): void {
    $this->enableModules(['flowdrop_playground']);
    $this->container->get('router.builder')->rebuild();

    $form = $this->container->get('form_builder')->getForm(InterruptInboxForm::class);
    $cell = $this->sessionCell($form);
    $this->assertSame('link', $cell['#type'] ?? NULL);
  }

  /**
   * The Session cell of the inbox's only row.
   *
   * @param array<mixed> $form
   *   The built inbox form.
   *
   * @return array<mixed>
   *   The cell's render array.
   */
  private function sessionCell(array $form): array {
    $interrupts = $form['interrupts'] ?? NULL;
    $this->assertIsArray($interrupts);
    $options = $interrupts['#options'] ?? NULL;
    $this->assertIsArray($options);
    $this->assertCount(1, $options);
    $row = reset($options);
    $this->assertIsArray($row);
    $session = $row['session'] ?? NULL;
    $this->assertIsArray($session);
    $data = $session['data'] ?? NULL;
    $this->assertIsArray($data);
    return $data;
  }

}
