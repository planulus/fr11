<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_playground\Kernel;

use Drupal\Component\Serialization\Json;
use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface;
use Drupal\flowdrop_session\Constants\MessageAnnotation;
use Drupal\flowdrop_session\Constants\MessageRole;
use Drupal\flowdrop_session\Constants\MessageStatus;
use Drupal\flowdrop_session\Constants\SessionStatus;
use Drupal\flowdrop_session\DTO\TurnOptions;
use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface;
use Drupal\flowdrop_session\Room\MessageDraft;
use Drupal\flowdrop_session\Room\MessageQuery;
use Drupal\flowdrop_session\Room\RoomReaderInterface;
use Drupal\flowdrop_session\Room\RoomRepositoryInterface;
use Drupal\flowdrop_session\Room\RoomSpec;
use Drupal\flowdrop_session\Room\RoomWriterInterface;
use Drupal\flowdrop_session\Service\SessionRunControlInterface;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use Drupal\Tests\flowdrop_playground\Traits\BindsPlaygroundChatTrait;
use Drupal\flowdrop_playground\Settings\PlaygroundChatSettings;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Pins the room transcript of representative turns with the Playground on.
 *
 * The reporting rows ("started", the per-node job logs, the completion
 * notice or card, "no output", the stop and reset notices, the cron timeout
 * notice) were written by flowdrop_session itself until #3592465 moved them
 * into Playground observers, and the failure rows ("Execution failed" on
 * the turn and resume paths, cron's recovery notice) until #3592467 did.
 * The moves must not change what a viewer sees: every row's role, content,
 * display and metadata here equals the transcript the session-side writers
 * produced before the move, captured in fixtures/reporting-transcripts.json.
 * Only the origin is new: the moved rows say `playground`.
 *
 * Durations, ids and uuids vary per run and are normalised before the
 * comparison; everything else is compared as stored.
 *
 * @group flowdrop_playground
 */
#[Group('flowdrop_playground')]
#[RunTestsInSeparateProcesses]
final class PlaygroundReportingRowsTest extends WorkflowExecutionTestBase {

  use BindsPlaygroundChatTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['flowdrop_session_test', 'flowdrop_playground'];

  /**
   * The fixture holding the pre-move transcripts, keyed by scenario.
   */
  private const string FIXTURE = __DIR__ . '/../../fixtures/reporting-transcripts.json';

  /**
   * Metadata keys whose values are per-run ids.
   */
  private const array ID_KEYS = [
    'execution_id',
    'user_message_id',
    'pipeline_id',
    'interrupt_id',
    'message_id',
    'session_id',
    'parent_message_id',
    'interruptId',
    'pipelineId',
    'executionId',
  ];

  /**
   * A successful chat turn: started, job logs, completion notice, reply.
   */
  public function testSuccessfulTurn(): void {
    $session = $this->createSession($this->createChatWorkflow('pin_chat'));
    $this->executeTurn($session, 'Hello');
    $this->assertTranscript('success', $session);
  }

  /**
   * A turn that stops before any node produced output: "no output".
   *
   * An iteration budget of zero pauses the run (a reasoned pause) before
   * the first node, so the results are empty. That is the one shape the
   * notice is written for today besides an empty completed run, which no
   * shipped orchestrator produces (they refuse a workflow without nodes).
   */
  public function testTurnWithNoOutput(): void {
    $session = $this->createSession($this->createStateGraphWorkflow('pin_empty', [
      $this->chatInputNode(),
      $this->loggerNode('log.1', 'hi'),
    ], [], [
      'stategraph' => ['checkpointer_type' => 'memory', 'create_checkpoints' => TRUE, 'max_iterations' => 0],
    ]));
    $this->executeTurn($session, 'Anything?');
    $this->assertTranscript('no_output', $session);
  }

  /**
   * A turn whose first node asks a question: no "no output" notice.
   */
  public function testTurnPausingOnItsFirstNode(): void {
    $workflow = $this->createStateGraphWorkflow('pin_hitl_first', [
      $this->confirmationNode('confirm'),
    ], []);
    // The message needs somewhere to go; the confirmation node is the only
    // node, so it takes it on a port it does not read (the prompt stays
    // as pinned, and no chat input node joins the transcript).
    $workflow->setInputPorts([['name' => 'message', 'node_id' => 'confirm', 'port' => 'chat_message']]);
    (new PlaygroundChatSettings())->set($workflow, ['message' => 'message']);
    $workflow->save();
    $session = $this->createSession($workflow);
    $this->executeTurn($session, 'Q');
    $this->assertTranscript('hitl_first', $session);
  }

  /**
   * A failing turn: the failed job log, the failure card, the error row.
   */
  public function testFailedTurn(): void {
    $this->registerExplodingNodeType();
    $session = $this->createSession($this->createStateGraphWorkflow('pin_boom', [
      $this->chatInputNode(),
      $this->node('boom', 'exploding_node', [], ['name' => 'Boom']),
      $this->chatOutputNode(),
    ], [
      ['id' => 'e1', 'source' => 'chat_input.1', 'target' => 'boom'],
      ['id' => 'e2', 'source' => 'boom', 'target' => 'chat_output.1'],
    ]));
    try {
      $this->executeTurn($session, 'Boom please');
    }
    catch (\Throwable) {
      // The transcript is what this test pins, not how the failure surfaces.
    }
    $this->assertTranscript('failure', $session);
  }

  /**
   * A HITL pause and its resume: the question, then the resumed run's rows.
   */
  public function testPausedAndResumedTurn(): void {
    $session = $this->createSession($this->createStateGraphWorkflow('pin_hitl', [
      $this->chatInputNode(),
      $this->confirmationNode('confirm'),
      $this->chatOutputNode(),
    ], [
      ['id' => 'e1', 'source' => 'chat_input.1', 'target' => 'confirm'],
      $this->edge('chat_input.1', 'message', 'chat_output.1', 'message'),
      ['id' => 'e2', 'source' => 'confirm', 'target' => 'chat_output.1'],
    ]));
    $this->executeTurn($session, 'Needs approval');

    $interrupts = $this->container->get('entity_type.manager')->getStorage('flowdrop_interrupt')->loadMultiple();
    $this->assertCount(1, $interrupts);
    $interrupt = reset($interrupts);
    $this->container->get('flowdrop_interrupt.manager')->resolveInterrupt((string) $interrupt->uuid(), TRUE);

    $this->assertTranscript('resume', $session);
  }

  /**
   * A resumed run that fails: the resume's "Execution failed" row.
   */
  public function testResumedRunFails(): void {
    $this->registerExplodingNodeType();
    $session = $this->createSession($this->createStateGraphWorkflow('pin_resume_boom', [
      $this->chatInputNode(),
      $this->confirmationNode('confirm'),
      $this->node('boom', 'exploding_node', [], ['name' => 'Boom']),
    ], [
      ['id' => 'e1', 'source' => 'chat_input.1', 'target' => 'confirm'],
      ['id' => 'e2', 'source' => 'confirm', 'target' => 'boom'],
    ]));
    $this->executeTurn($session, 'Approve the boom');

    $this->resolveTheInterrupt();

    $this->assertTranscript('resume_failure', $session);
  }

  /**
   * A resume that throws: the "Execution failed" resume error row.
   *
   * The session's workflow is gone by the time the person answers, so the
   * resume throws before the run continues.
   */
  public function testResumeThrows(): void {
    $workflow = $this->createStateGraphWorkflow('pin_resume_error', [
      $this->chatInputNode(),
      $this->confirmationNode('confirm'),
      $this->chatOutputNode(),
    ], [
      ['id' => 'e1', 'source' => 'chat_input.1', 'target' => 'confirm'],
      $this->edge('chat_input.1', 'message', 'chat_output.1', 'message'),
      ['id' => 'e2', 'source' => 'confirm', 'target' => 'chat_output.1'],
    ]);
    $session = $this->createSession($workflow);
    $this->executeTurn($session, 'Needs approval');
    $workflow->delete();

    $this->resolveTheInterrupt();

    $this->assertTranscript('resume_error', $session);
  }

  /**
   * Stop: the cancellation notice and the "stopped by user" notice.
   */
  public function testStop(): void {
    $session = $this->createSession($this->createChatWorkflow('pin_stop'));
    $pipeline = $this->container->get('entity_type.manager')->getStorage('flowdrop_pipeline')->create([
      'label' => 'Stop pin',
      'bundle' => 'default',
      'workflow_id' => $session->getWorkflowId(),
      'status' => PipelineStatus::Running->value,
      'session_id' => $session->id(),
    ]);
    $this->assertInstanceOf(FlowDropPipelineInterface::class, $pipeline);
    $pipeline->setExecutionContext(['session' => ['session_id' => (string) $session->id()]]);
    $pipeline->save();
    $session->setStatus(SessionStatus::Running->value)->setCurrentPipelineId((int) $pipeline->id())->save();

    $this->container->get(SessionRunControlInterface::class)->stop($session);

    $this->assertTranscript('stop', $session);
  }

  /**
   * Reset: both notices, with and without rows to cancel.
   */
  public function testReset(): void {
    $session = $this->createSession($this->createChatWorkflow('pin_reset'));
    $writer = $this->container->get(RoomWriterInterface::class);
    $writer->post($session, MessageDraft::user('stuck'));
    $writer->post($session, MessageDraft::user('also stuck')->status(MessageStatus::Processing));
    $session->setStatus(SessionStatus::AwaitingInput->value)->save();
    $runControl = $this->container->get(SessionRunControlInterface::class);

    $runControl->reset($session);
    $runControl->reset($session);

    $this->assertTranscript('reset', $session);
  }

  /**
   * Cron gives up on a stale message: the timeout notice.
   */
  public function testCronTimeout(): void {
    $session = $this->createSession($this->createChatWorkflow('pin_cron'));
    $message = $this->container->get('entity_type.manager')->getStorage('flowdrop_session_message')->create([
      'session_id' => $session->id(),
      'role' => MessageRole::USER,
      'content' => 'hello',
      'status' => MessageStatus::Processing->value,
      'sequence_number' => 1,
      'timestamp' => time() - 3600,
      'retry_count' => 3,
    ]);
    $message->save();

    $this->container->get('module_handler')->invoke('flowdrop_session', 'cron');

    $this->assertTranscript('cron_timeout', $session);
  }

  /**
   * Cron recovers a session stuck in running: the recovery notice.
   */
  public function testCronRecovery(): void {
    $session = $this->createSession($this->createChatWorkflow('pin_recovery'));
    $session->setStatus(SessionStatus::Running->value)->save();
    $this->container->get('database')->update('flowdrop_session')
      ->fields(['changed' => time() - 3600])
      ->condition('id', $session->id())
      ->execute();
    $this->container->get('entity_type.manager')->getStorage('flowdrop_session')->resetCache();

    $this->container->get('module_handler')->invoke('flowdrop_session', 'cron');

    $this->assertTranscript('cron_recovery', $session);
  }

  /**
   * Compares a session's transcript with the pinned one.
   *
   * @param string $scenario
   *   The fixture key.
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionInterface $session
   *   The session.
   */
  private function assertTranscript(string $scenario, FlowDropSessionInterface $session): void {
    $rows = $this->container->get(RoomReaderInterface::class)->read($session, MessageQuery::earliest(MessageQuery::MAX_LIMIT));
    $actual = array_map(fn (FlowDropSessionMessageInterface $row): array => $this->normalizeRow($row), $rows);

    $fixture = Json::decode((string) file_get_contents(self::FIXTURE));
    $this->assertIsArray($fixture);
    $expected = $fixture[$scenario] ?? NULL;
    $this->assertIsArray($expected, "The fixture pins scenario $scenario.");
    $this->assertSame($expected, array_map(
      static function (array $row): array {
        unset($row['origin']);
        return $row;
      },
      $actual,
    ), "The $scenario transcript equals the one written before the move.");

    // The reporting rows are the Playground's now; no other row is.
    foreach ($actual as $index => $row) {
      $this->assertSame(
        $this->isReportingRow($row),
        $row['origin'] === 'playground',
        "Row $index of $scenario (" . Json::encode([$row['role'], $row['content']]) . ') is posted by the Playground exactly when it is a reporting row.',
      );
    }
  }

  /**
   * Whether a normalised row is one of the Playground's reporting rows.
   *
   * @param array<string, mixed> $row
   *   The normalised row.
   */
  private function isReportingRow(array $row): bool {
    if ($row['role'] === MessageRole::LOG) {
      return TRUE;
    }
    if ($row['role'] !== MessageRole::SYSTEM) {
      return FALSE;
    }
    $content = is_string($row['content']) ? $row['content'] : '';
    return $content === 'started'
      || $content === 'Workflow execution completed with no output.'
      || $content === 'Execution stopped by user.'
      || str_starts_with($content, 'Session reset')
      || str_starts_with($content, 'Message processing timeout')
      || $content === 'Execution failed'
      || str_starts_with($content, 'Session recovered from stuck')
      || preg_match('/^(completed in|failed after|paused after|cancelled after) /', $content) === 1;
  }

  /**
   * One row as compared: role, content, display, origin, metadata.
   *
   * @return array<string, mixed>
   *   The normalised row.
   */
  private function normalizeRow(FlowDropSessionMessageInterface $row): array {
    $metadata = $row->getMessageMetadata();
    $display = $metadata[MessageAnnotation::METADATA_KEY_DISPLAY] ?? NULL;
    unset($metadata[MessageAnnotation::METADATA_KEY_DISPLAY]);
    ksort($metadata);
    return [
      'role' => $row->getRole(),
      'content' => $this->normalizeValue($row->getContent()),
      'display' => $display,
      'status' => $row->getStatus(),
      'node_id' => $row->getNodeId(),
      'has_execution_id' => $row->getExecutionId() !== NULL,
      'metadata' => $this->normalizeValue($metadata),
      'origin' => $row->getOrigin()->value,
    ];
  }

  /**
   * Replaces per-run values (durations, ids, uuids) with placeholders.
   */
  private function normalizeValue(mixed $value, ?string $key = NULL): mixed {
    if ($key !== NULL && in_array($key, self::ID_KEYS, TRUE) && $value !== NULL && $value !== '') {
      return '<id>';
    }
    if (is_array($value)) {
      $normalized = [];
      foreach ($value as $childKey => $child) {
        $normalized[$childKey] = $this->normalizeValue($child, is_string($childKey) ? $childKey : NULL);
      }
      return $normalized;
    }
    if (is_string($value)) {
      $value = (string) preg_replace('/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/', '<uuid>', $value);
      return (string) preg_replace('/\b\d+(?:\.\d+)?(?:µs|ms|s|m|h)(?: \d+(?:s|m))?(?![a-z])/u', '<duration>', $value);
    }
    return $value;
  }

  /**
   * Answers the one pending interrupt with TRUE.
   */
  private function resolveTheInterrupt(): void {
    $interrupts = $this->container->get('entity_type.manager')->getStorage('flowdrop_interrupt')->loadMultiple();
    $this->assertCount(1, $interrupts);
    $interrupt = reset($interrupts);
    $this->container->get('flowdrop_interrupt.manager')->resolveInterrupt((string) $interrupt->uuid(), TRUE);
  }

  /**
   * Runs a waited turn.
   */
  private function executeTurn(FlowDropSessionInterface $session, string $content): void {
    $this->container->get('flowdrop_session.turn_service')
      ->executeTurn((string) $session->id(), $content, new TurnOptions(wait: TRUE));
  }

  /**
   * Creates a session bound to the workflow.
   */
  private function createSession(WorkflowDefinitionInterface $workflow): FlowDropSessionInterface {
    return $this->container->get(RoomRepositoryInterface::class)->create(RoomSpec::forWorkflow($workflow));
  }

  /**
   * A chat-shaped StateGraph workflow: chat input → chat output.
   */
  private function createChatWorkflow(string $id): WorkflowDefinitionInterface {
    return $this->createStateGraphWorkflow($id, [
      $this->chatInputNode(),
      $this->chatOutputNode(),
    ], [
      $this->edge('chat_input.1', 'message', 'chat_output.1', 'message'),
    ]);
  }

  /**
   * The chat input node.
   *
   * @return array<string, mixed>
   *   The node definition.
   */
  private function chatInputNode(): array {
    return $this->node('chat_input.1', 'chat_input', [], ['name' => 'Chat Input', 'category' => 'input']);
  }

  /**
   * The chat output node.
   *
   * @return array<string, mixed>
   *   The node definition.
   */
  private function chatOutputNode(): array {
    return $this->node('chat_output.1', 'chat_output', [], ['name' => 'Chat Output', 'category' => 'output']);
  }

  /**
   * Registers the test-only node type that always throws.
   */
  private function registerExplodingNodeType(): void {
    $this->container->get('entity_type.manager')->getStorage('flowdrop_node_type')->create([
      'id' => 'exploding_node',
      'label' => 'Exploding Node',
      'category' => 'data',
      'enabled' => TRUE,
      'parameters' => [],
      'outputs' => ['ok' => ['exposed' => TRUE]],
      'executor_plugin' => 'flowdrop_session_test:exploding_node',
    ])->save();
  }

  /**
   * {@inheritdoc}
   *
   * Every chat fixture is bound through the workflow's Playground settings.
   */
  protected function createStateGraphWorkflow(string $id, array $nodes, array $edges, array $orchestratorSettings = []): WorkflowDefinitionInterface {
    return $this->bindPlaygroundChatIfChat(parent::createStateGraphWorkflow($id, $nodes, $edges, $orchestratorSettings), $nodes);
  }

}
