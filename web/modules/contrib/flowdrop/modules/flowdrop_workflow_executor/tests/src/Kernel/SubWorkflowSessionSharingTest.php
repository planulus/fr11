<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_workflow_executor\Kernel;

use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\Tests\flowdrop_session\Traits\DeclaresChatTurnPortsTrait;
use Drupal\flowdrop\Constants\ReservedName;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface;
use Drupal\flowdrop_session\Constants\MessageRole;
use Drupal\flowdrop_session\DTO\TurnOptions;
use Drupal\flowdrop_session\DTO\TurnResult;
use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface;
use Drupal\flowdrop_session\Event\SessionTurnCompletedEvent;
use Drupal\flowdrop_session\Event\SessionTurnResultsEvent;
use Drupal\flowdrop_session\Room\RoomRepositoryInterface;
use Drupal\flowdrop_session\Room\RoomSpec;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Where a Run Workflow node's child runs, and what the parent's room shows.
 *
 * The parent is a chat: chat_input -> Run Workflow (child) -> chat_output,
 * bound through the (deprecated) interface `turn`; flowdrop_playground is not
 * installed, so the parent's binding never lets children post their own
 * replies (that switch is a Playground setting: see flowdrop_playground's
 * SubWorkflowRepliesTest). The child is the #3592465 shape: its interface
 * binds an input to a text_input node and its output to a chat_output node.
 *
 * Shared (the default): the child runs in the parent's session, writes no
 * row to start (D17: its pipeline is the record), receives exactly its
 * declared inputs, and every row it writes is stamped with the child
 * workflow and points at the person's message. A shared child writes NO
 * assistant rows unless the session's own workflow lets children post (F6,
 * #3592465), whether or not the child declares a reply: the parent answers
 * with the child's output, so the room holds one answer, the parent's. A
 * child's own `message`/`history` turn ports are never filled from the
 * parent's turn. Not shared: the child gets a session of its own and the
 * parent's room holds one reply, the parent's.
 *
 * spec-registry: MAN-25
 * spec-registry: TURN-8
 *
 * @group flowdrop_workflow_executor
 */
#[Group('flowdrop_workflow_executor')]
#[RunTestsInSeparateProcesses]
class SubWorkflowSessionSharingTest extends WorkflowExecutionTestBase {

  use DeclaresChatTurnPortsTrait;

  /**
   * {@inheritdoc}
   *
   * Plugin schemas carry per-property `required: bool` fragments the strict
   * checker trips on (same known gap as ToolsIntoWorkflowTest).
   */
  protected $strictConfigSchema = FALSE;

  /**
   * Builds the child, its Run Workflow node type and the parent.
   *
   * @param array<string, mixed> $childNodeConfig
   *   The Run Workflow node's config in the parent.
   * @param bool $childDeclaresTurns
   *   Whether the child's interface declares its chat turn ports: its
   *   output as `turn: reply`, and a `chat_input` node's `message` and
   *   `history` as turn inputs the Run Workflow node does not map.
   *
   * @return \Drupal\flowdrop_workflow\WorkflowDefinitionInterface
   *   The parent workflow.
   */
  private function parentWithChild(array $childNodeConfig = [], bool $childDeclaresTurns = TRUE): WorkflowDefinitionInterface {
    $nodes = [
      $this->node('text_input.1', 'text_input', [], ['name' => 'Text Input']),
      $this->node('chat_output.1', 'chat_output', [], ['name' => 'Chat Output']),
    ];
    $inputPorts = [
      ['name' => 'topic', 'node_id' => 'text_input.1', 'port' => 'data'],
    ];
    if ($childDeclaresTurns) {
      $nodes[] = $this->node('chat_input.1', 'chat_input', [], ['name' => 'Chat Input']);
      $inputPorts[] = ['name' => 'message', 'node_id' => 'chat_input.1', 'port' => 'message', 'turn' => 'message'];
      $inputPorts[] = ['name' => 'history', 'node_id' => 'chat_input.1', 'port' => 'history', 'turn' => 'history'];
    }
    $child = $this->createStateGraphWorkflow('echo_child', $nodes, [
      $this->edge('text_input.1', 'text', 'chat_output.1', 'message'),
    ]);
    $child->setInputPorts($inputPorts);
    $child->setOutputPorts([
      ['name' => 'reply', 'node_id' => 'chat_output.1', 'port' => 'message'] + ($childDeclaresTurns ? ['turn' => 'reply'] : []),
    ]);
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
      $this->node('child', 'workflow_echo_child', $childNodeConfig, ['name' => 'Run child']),
      $this->node('chat_output.1', 'chat_output', [], ['name' => 'Chat Output']),
    ], [
      $this->edge('chat_input.1', 'message', 'child', 'topic'),
      $this->edge('child', 'reply', 'chat_output.1', 'message'),
    ]);
    return $this->declareChatTurn($parent);
  }

  /**
   * Runs one turn on a fresh session of the given workflow.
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
   * The session's rows, oldest first.
   *
   * @return list<\Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface>
   *   The rows.
   */
  private function rows(FlowDropSessionInterface $session): array {
    $storage = $this->container->get('entity_type.manager')->getStorage('flowdrop_session_message');
    $storage->resetCache();
    $ids = $storage->getQuery()->accessCheck(FALSE)
      ->condition('session_id', (int) $session->id())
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
   * The one child pipeline the parent run spawned.
   */
  private function childPipeline(): FlowDropPipelineInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('flowdrop_pipeline');
    $ids = $storage->getQuery()->accessCheck(FALSE)
      ->condition('workflow_id', 'echo_child')
      ->execute();
    $this->assertCount(1, $ids, 'Exactly one child pipeline ran.');
    $storage->resetCache();
    $pipeline = $storage->load((string) reset($ids));
    $this->assertInstanceOf(FlowDropPipelineInterface::class, $pipeline);
    return $pipeline;
  }

  /**
   * A shared child runs in the parent's room with no row of its own to start.
   */
  public function testSharedChildWritesNoTriggerRowAndOnlyItsDeclaredInputs(): void {
    $resultsEvents = [];
    $this->container->get('event_dispatcher')->addListener(SessionTurnResultsEvent::NAME, static function (SessionTurnResultsEvent $event) use (&$resultsEvents): void {
      $resultsEvents[] = $event;
    });
    [$session, $result] = $this->turn($this->parentWithChild(), 'Hello');
    $this->assertSame(PipelineStatus::Completed->value, $this->loadPipeline((string) $result->pipelineId)->getStatus());

    $child = $this->childPipeline();
    $this->assertSame((string) $session->id(), (string) $child->getSessionId(), 'The child ran in the parent session.');
    $this->assertSame((string) $result->pipelineId, (string) $child->getParentPipelineId());
    $this->assertSame(PipelineStatus::Completed->value, $child->getStatus());
    // #3592465: exactly the input the node mapped, nothing injected beside
    // it — no guess at `text_input.1` as a chat input, and the child's own
    // `message`/`history` turn ports stay unfilled: a nested child is never
    // filled from the parent's turn.
    $this->assertSame(['text_input.1' => ['data' => 'Hello']], $child->getInputData());

    $rows = $this->rows($session);
    $userRows = array_values(array_filter($rows, static fn ($row): bool => $row->getRole() === MessageRole::USER));
    $this->assertCount(1, $userRows, 'One person message, no synthetic trigger.');
    $userMessageId = (int) $userRows[0]->id();
    foreach ($rows as $row) {
      $this->assertStringNotContainsString('Execute workflow', $row->getContent());
      $this->assertNotSame(MessageRole::SYSTEM, $row->getRole(), 'No system row: the child is not announced by a carrier.');
    }

    // The child posts nothing (the parent's binding has no
    // subWorkflowReplies), though it declares a `reply` output.
    $childRows = array_values(array_filter($rows, static fn ($row): bool => $row->getExecutionId() === (string) $child->id()));
    $this->assertSame([], $childRows, 'A shared child writes no assistant rows by default.');
    $parentRows = array_values(array_filter($rows, static fn ($row): bool => $row->getRole() === MessageRole::ASSISTANT
      && $row->getExecutionId() === (string) $result->pipelineId));
    $this->assertCount(1, $parentRows);
    $this->assertSame('Hello', $parentRows[0]->getContent());
    $this->assertSame('chat_parent', $parentRows[0]->getMessageMetadata()['workflow_id'] ?? NULL);

    // The child's stop is announced like any other: nested, carrying the
    // child workflow and its declared outputs, under the person's turn.
    $childEvents = array_values(array_filter($resultsEvents, static fn (SessionTurnResultsEvent $event): bool => $event->pipelineId === (string) $child->id()));
    $this->assertCount(1, $childEvents);
    $this->assertTrue($childEvents[0]->nested);
    $this->assertFalse($childEvents[0]->resumed);
    $this->assertSame('echo_child', (string) $childEvents[0]->workflow->id());
    $this->assertSame(SessionTurnCompletedEvent::STATUS_COMPLETED, $childEvents[0]->status);
    $this->assertSame((string) $userMessageId, $childEvents[0]->turnId);
    $this->assertSame(['reply' => 'Hello'], $childEvents[0]->outputs);
  }

  /**
   * A shared child that declares no turn ports writes nothing to the room.
   *
   * Its chat_output's value is not guessed into a reply. The person sees one
   * answer, the parent's, not the child's and then the parent's echo of it.
   */
  public function testSharedUndeclaredChildDoesNotDuplicateTheReply(): void {
    [$session, $result] = $this->turn($this->parentWithChild([], FALSE), 'Hello');
    $child = $this->childPipeline();
    $this->assertSame((string) $session->id(), (string) $child->getSessionId());

    $rows = $this->rows($session);
    $this->assertSame([MessageRole::USER, MessageRole::ASSISTANT], array_map(static fn ($row): string => $row->getRole(), $rows));
    $this->assertSame((string) $result->pipelineId, $rows[1]->getExecutionId(), 'The one reply is the parent\'s.');
    // The parent answered with the child's output: it still came back.
    $this->assertSame('Hello', $rows[1]->getContent());
  }

  /**
   * A shared child with a declared reply does not post it by default (F6).
   *
   * The parent's binding is the interface `turn` one, which never sets
   * subWorkflowReplies: the room holds the person's message and the
   * parent's one answer, not the child's reply as well.
   */
  public function testSharedDeclaredChildPostsNothingUnlessTheParentAllowsIt(): void {
    [$session, $result] = $this->turn($this->parentWithChild(), 'Hello');
    $this->childPipeline();

    $assistantRows = array_values(array_filter($this->rows($session), static fn ($row): bool => $row->getRole() === MessageRole::ASSISTANT));
    $this->assertSame(
      [(string) $result->pipelineId],
      array_map(static fn ($row): ?string => $row->getExecutionId(), $assistantRows),
      'Only the parent\'s row: the child\'s reply port is not posted.',
    );
    $this->assertSame('chat_parent', $assistantRows[0]->getMessageMetadata()['workflow_id'] ?? NULL);
  }

  /**
   * A node configured not to share gives the child a room of its own.
   *
   * The parent's room then holds the person's message and ONE reply.
   */
  public function testUnsharedChildRunsInItsOwnRoomAndTheReplyIsNotDuplicated(): void {
    [$session, $result] = $this->turn($this->parentWithChild([ReservedName::SHARE_SESSION => FALSE]), 'Hello');
    $this->assertSame(PipelineStatus::Completed->value, $this->loadPipeline((string) $result->pipelineId)->getStatus());

    $child = $this->childPipeline();
    $this->assertNotSame((string) $session->id(), (string) $child->getSessionId(), 'The child has a session of its own.');
    $this->assertSame((string) $result->pipelineId, (string) $child->getParentPipelineId());

    $rows = $this->rows($session);
    $this->assertSame([MessageRole::USER, MessageRole::ASSISTANT], array_map(static fn ($row): string => $row->getRole(), $rows));
    $this->assertSame('Hello', $rows[1]->getContent());
    $this->assertSame((string) $result->pipelineId, $rows[1]->getExecutionId());
  }

  /**
   * The site default decides for a node that sets nothing.
   */
  public function testSiteDefaultOffKeepsChildrenOutOfTheParentRoom(): void {
    $this->config('flowdrop_workflow_executor.settings')->set('sub_workflow_share_session', FALSE)->save();
    [$session] = $this->turn($this->parentWithChild(), 'Hello');

    $this->assertNotSame((string) $session->id(), (string) $this->childPipeline()->getSessionId());
    $this->assertCount(2, $this->rows($session));
  }

}
