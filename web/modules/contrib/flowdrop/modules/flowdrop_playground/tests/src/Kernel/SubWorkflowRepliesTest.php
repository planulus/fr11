<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_playground\Kernel;

use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\Tests\flowdrop_playground\Traits\BindsPlaygroundChatTrait;
use Drupal\flowdrop\Constants\ReservedName;
use Drupal\flowdrop_playground\Settings\PlaygroundChatSettings;
use Drupal\flowdrop_session\Constants\MessageRole;
use Drupal\flowdrop_session\DTO\TurnOptions;
use Drupal\flowdrop_session\DTO\TurnResult;
use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface;
use Drupal\flowdrop_session\Room\RoomRepositoryInterface;
use Drupal\flowdrop_session\Room\RoomSpec;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Whether a child in the session posts its own replies (F6, #3592465).
 *
 * The session's own workflow decides, through `sub_workflow_replies` in its
 * Playground settings (the interface `turn` can never set it). When it is
 * on, the child's replies post as the CHILD's own binding names them; a
 * child with no binding posts nothing. The counterpart without the
 * Playground is flowdrop_workflow_executor's SubWorkflowSessionSharingTest.
 *
 * @group flowdrop_playground
 */
#[Group('flowdrop_playground')]
#[RunTestsInSeparateProcesses]
final class SubWorkflowRepliesTest extends WorkflowExecutionTestBase {

  use BindsPlaygroundChatTrait;

  /**
   * {@inheritdoc}
   *
   * Plugin schemas carry per-property `required: bool` fragments the strict
   * checker trips on (same known gap as ToolsIntoWorkflowTest).
   */
  protected $strictConfigSchema = FALSE;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['flowdrop_session_test', 'flowdrop_playground'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['flowdrop_playground']);
  }

  /**
   * Builds the child, its Run Workflow node type and the parent.
   *
   * @param bool $parentLetsChildrenPost
   *   The parent's `sub_workflow_replies`.
   * @param bool $childBound
   *   Whether the child has Playground settings (its chat_output as reply).
   *
   * @return \Drupal\flowdrop_workflow\WorkflowDefinitionInterface
   *   The parent workflow, bound through its Playground settings.
   */
  private function parentWithChild(bool $parentLetsChildrenPost, bool $childBound): WorkflowDefinitionInterface {
    $child = $this->createStateGraphWorkflow('echo_child', [
      $this->node('text_input.1', 'text_input', [], ['name' => 'Text Input']),
      $this->node('chat_output.1', 'chat_output', [], ['name' => 'Chat Output']),
    ], [
      $this->edge('text_input.1', 'text', 'chat_output.1', 'message'),
    ]);
    $child->setInputPorts([['name' => 'topic', 'node_id' => 'text_input.1', 'port' => 'data']]);
    $child->setOutputPorts([['name' => 'reply', 'node_id' => 'chat_output.1', 'port' => 'message']]);
    if ($childBound) {
      (new PlaygroundChatSettings())->set($child, ['replies' => [['node_id' => 'chat_output.1', 'port' => 'message']]]);
    }
    $child->save();

    $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_node_type')
      ->create([
        'id' => 'workflow_echo_child',
        'label' => 'Run echo_child',
        'category' => 'tools',
        'enabled' => TRUE,
        'parameters' => [
          'topic' => ['configurable' => FALSE, 'connectable' => TRUE, 'required' => FALSE],
          ReservedName::SHARE_SESSION => ['configurable' => TRUE, 'connectable' => FALSE, 'required' => FALSE],
        ],
        'outputs' => [
          'reply' => ['exposed' => TRUE],
        ],
        'executor_plugin' => 'flowdrop_workflow_executor:flowdrop_workflow:echo_child',
      ])->save();

    $parent = $this->createStateGraphWorkflow('chat_parent', [
      $this->node('chat_input.1', 'chat_input', [], ['name' => 'Chat Input']),
      $this->node('child', 'workflow_echo_child', [], ['name' => 'Run child']),
      $this->node('chat_output.1', 'chat_output', [], ['name' => 'Chat Output']),
    ], [
      $this->edge('chat_input.1', 'message', 'child', 'topic'),
      $this->edge('child', 'reply', 'chat_output.1', 'message'),
    ]);
    return $this->bindPlaygroundChat($parent, overrides: ['sub_workflow_replies' => $parentLetsChildrenPost]);
  }

  /**
   * Runs one turn on a fresh session of the workflow.
   *
   * @return array{0: \Drupal\flowdrop_session\Entity\FlowDropSessionInterface, 1: \Drupal\flowdrop_session\DTO\TurnResult}
   *   The session and the turn result.
   */
  private function turn(WorkflowDefinitionInterface $workflow, string $content): array {
    $session = $this->container->get(RoomRepositoryInterface::class)->create(RoomSpec::forWorkflow($workflow));
    $result = $this->container->get('flowdrop_session.turn_service')
      ->executeTurn((string) $session->id(), $content, new TurnOptions(wait: TRUE));
    $this->assertInstanceOf(TurnResult::class, $result);
    return [$session, $result];
  }

  /**
   * The assistant rows of a session, oldest first.
   *
   * @return list<\Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface>
   *   The rows.
   */
  private function assistantRows(FlowDropSessionInterface $session): array {
    $storage = $this->container->get('entity_type.manager')->getStorage('flowdrop_session_message');
    $storage->resetCache();
    $ids = $storage->getQuery()->accessCheck(FALSE)
      ->condition('session_id', (int) $session->id())
      ->condition('role', MessageRole::ASSISTANT)
      ->sort('id')
      ->execute();
    $rows = [];
    foreach ($storage->loadMultiple($ids) as $row) {
      $this->assertInstanceOf(FlowDropSessionMessageInterface::class, $row);
      $rows[] = $row;
    }
    return $rows;
  }

  /**
   * With the setting on, a bound child posts its reply, as its binding says.
   */
  public function testBoundChildPostsItsOwnReplyWhenTheParentAllowsIt(): void {
    [$session, $result] = $this->turn($this->parentWithChild(TRUE, TRUE), 'Hello');

    $rows = $this->assistantRows($session);
    $this->assertCount(2, $rows, 'The child\'s reply and the parent\'s own, no row twice.');
    $this->assertNotSame((string) $result->pipelineId, $rows[0]->getExecutionId());
    $this->assertSame((string) $result->pipelineId, $rows[1]->getExecutionId());
    $this->assertSame('echo_child', $rows[0]->getMessageMetadata()['workflow_id'] ?? NULL);
    $this->assertSame('reply', $rows[0]->getMessageMetadata()['output'] ?? NULL, 'Named by the child\'s own interface entry.');
    $this->assertSame('Hello', $rows[0]->getContent());
    $this->assertSame('chat_parent', $rows[1]->getMessageMetadata()['workflow_id'] ?? NULL);
  }

  /**
   * With the setting on, a child without a binding still posts nothing.
   */
  public function testChildWithoutBindingPostsNothing(): void {
    [$session, $result] = $this->turn($this->parentWithChild(TRUE, FALSE), 'Hello');

    $rows = $this->assistantRows($session);
    $this->assertCount(1, $rows);
    $this->assertSame((string) $result->pipelineId, $rows[0]->getExecutionId());
    $this->assertSame('chat_parent', $rows[0]->getMessageMetadata()['workflow_id'] ?? NULL);
  }

  /**
   * With the setting off, even a bound child posts nothing.
   */
  public function testBoundChildPostsNothingWhenTheParentDoesNotAllowIt(): void {
    [$session, $result] = $this->turn($this->parentWithChild(FALSE, TRUE), 'Hello');

    $rows = $this->assistantRows($session);
    $this->assertCount(1, $rows);
    $this->assertSame((string) $result->pipelineId, $rows[0]->getExecutionId());
  }

}
