<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_playground\Kernel;

use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface;
use Drupal\flowdrop_session\Constants\MessageRole;
use Drupal\flowdrop_session\Constants\MessageStatus;
use Drupal\flowdrop_session\Constants\Origin;
use Drupal\flowdrop_session\Constants\SessionStatus;
use Drupal\flowdrop_session\DTO\TurnOptions;
use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface;
use Drupal\flowdrop_session\Room\MessageQuery;
use Drupal\flowdrop_session\Room\RoomReaderInterface;
use Drupal\flowdrop_session\Room\RoomRepositoryInterface;
use Drupal\flowdrop_session\Room\RoomSpec;
use Drupal\flowdrop_session\Service\SessionRunControlInterface;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use Drupal\Tests\flowdrop_playground\Traits\BindsPlaygroundChatTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the reporting keys of flowdrop_playground.settings per value.
 *
 * `persist_job_logs` decides the per-job log rows. `notice_level` decides
 * the notices: `full` posts every one (pinned row by row in
 * PlaygroundReportingRowsTest), `outcome_only` all but "started", `none`
 * none. The conversation (user and assistant rows) is never filtered, and
 * neither are the failure rows (#3592467): "Execution failed" and cron's
 * recovery notice.
 *
 * @group flowdrop_playground
 */
#[Group('flowdrop_playground')]
#[RunTestsInSeparateProcesses]
final class PlaygroundReportingSettingsTest extends WorkflowExecutionTestBase {

  use BindsPlaygroundChatTrait;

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
   * A fresh install seeds today's behaviour: job logs on, every notice.
   */
  public function testInstallSeedsTodaysBehaviour(): void {
    $config = $this->config('flowdrop_playground.settings');
    $this->assertTrue($config->get('persist_job_logs'));
    $this->assertSame('full', $config->get('notice_level'));
    $this->assertFalse($config->get('auto_run'));

    $session = $this->createSession($this->createChatWorkflow('rs_full'));
    $this->executeTurn($session, 'Hello');
    $this->assertSame([
      'user:Hello',
      'system:started',
      'log:completed in',
      'log:completed in',
      'system:completed in',
      'assistant:Hello',
    ], $this->transcript($session));
  }

  /**
   * Job logs off: no log row is written, the notices stay.
   */
  public function testJobLogsOff(): void {
    $this->setReporting(FALSE, 'full');

    $session = $this->createSession($this->createChatWorkflow('rs_nologs'));
    $this->executeTurn($session, 'Hello');

    $this->assertSame([
      'user:Hello',
      'system:started',
      'system:completed in',
      'assistant:Hello',
    ], $this->transcript($session));
  }

  /**
   * Level `outcome_only` drops "started" and keeps every outcome notice.
   */
  public function testOutcomeOnly(): void {
    $this->setReporting(TRUE, 'outcome_only');

    $session = $this->createSession($this->createChatWorkflow('rs_outcome'));
    $this->executeTurn($session, 'Hello');
    $this->assertSame([
      'user:Hello',
      'log:completed in',
      'log:completed in',
      'system:completed in',
      'assistant:Hello',
    ], $this->transcript($session));

    // A stop that returns nothing: outcome notices only.
    $empty = $this->createSession($this->createStateGraphWorkflow('rs_outcome_empty', [
      $this->node('chat_input.1', 'chat_input', [], ['name' => 'Chat Input', 'category' => 'input']),
      $this->loggerNode('log.1', 'hi'),
    ], [], [
      'stategraph' => ['checkpointer_type' => 'memory', 'create_checkpoints' => TRUE, 'max_iterations' => 0],
    ]));
    $this->executeTurn($empty, 'Anything?');
    $rows = $this->transcript($empty);
    $this->assertNotContains('system:started', $rows);
    $this->assertContains('system:paused after', $rows);
    $this->assertContains('system:Workflow execution completed with no output.', $rows);

    // Operator actions and the cron timeout are outcomes too.
    $this->assertSame([
      'system:cancelled after',
      'system:Execution stopped by user.',
      'system:Session reset to idle state. You can continue the conversation.',
      'system:Message processing timeout after 3 retries',
    ], $this->operatorNotices('rs_outcome_ops'));
  }

  /**
   * Level `none` posts no notice but the error rows; job logs follow theirs.
   */
  public function testNone(): void {
    $this->setReporting(TRUE, 'none');

    $session = $this->createSession($this->createChatWorkflow('rs_none'));
    $this->executeTurn($session, 'Hello');
    $this->assertSame([
      'user:Hello',
      'log:completed in',
      'log:completed in',
      'assistant:Hello',
    ], $this->transcript($session));

    // The cron timeout reports an error, and error rows are never filtered.
    $this->assertSame([
      'system:Message processing timeout after 3 retries',
    ], $this->operatorNotices('rs_none_ops'));
  }

  /**
   * Both keys off: a room holds only the conversation.
   */
  public function testEverythingOff(): void {
    $this->setReporting(FALSE, 'none');

    $session = $this->createSession($this->createChatWorkflow('rs_off'));
    $this->executeTurn($session, 'Hello');
    $this->assertSame(['user:Hello', 'assistant:Hello'], $this->transcript($session));
    foreach ($this->rows($session) as $row) {
      $this->assertNotSame(Origin::Playground, $row->getOrigin());
    }
  }

  /**
   * Both keys off: the failure rows are still posted, by the Playground.
   */
  public function testFailureRowsAreNeverFiltered(): void {
    $this->setReporting(FALSE, 'none');
    $this->container->get('entity_type.manager')->getStorage('flowdrop_node_type')->create([
      'id' => 'exploding_node',
      'label' => 'Exploding Node',
      'category' => 'data',
      'enabled' => TRUE,
      'parameters' => [],
      'outputs' => ['ok' => ['exposed' => TRUE]],
      'executor_plugin' => 'flowdrop_session_test:exploding_node',
    ])->save();

    $session = $this->createSession($this->createStateGraphWorkflow('rs_boom', [
      $this->node('chat_input.1', 'chat_input', [], ['name' => 'Chat Input', 'category' => 'input']),
      $this->node('boom', 'exploding_node', [], ['name' => 'Boom']),
    ], []));
    try {
      $this->executeTurn($session, 'Boom');
    }
    catch (\Throwable) {
      // The row is what this test pins, not how the failure surfaces.
    }

    // A session stuck in running with no run behind it, released by cron.
    $stuck = $this->createSession($this->createChatWorkflow('rs_stuck'));
    $stuck->setStatus(SessionStatus::Running->value)->save();
    $this->container->get('database')->update('flowdrop_session')
      ->fields(['changed' => time() - 3600])
      ->condition('id', $stuck->id())
      ->execute();
    $this->container->get('entity_type.manager')->getStorage('flowdrop_session')->resetCache();
    $this->container->get('module_handler')->invoke('flowdrop_session', 'cron');

    $this->assertSame(['user:Boom', 'system:Execution failed'], $this->transcript($session));
    $this->assertSame(["system:Session recovered from stuck 'running' state by cron."], $this->transcript($stuck));
    foreach ([...$this->rows($session), ...$this->rows($stuck)] as $row) {
      if ($row->getRole() === MessageRole::SYSTEM) {
        $this->assertSame(Origin::Playground, $row->getOrigin());
      }
    }
  }

  /**
   * An unknown stored level reads as `full`.
   */
  public function testUnknownLevelReadsAsFull(): void {
    $this->config('flowdrop_playground.settings')->set('notice_level', 'loud')->save();

    $session = $this->createSession($this->createChatWorkflow('rs_unknown'));
    $this->executeTurn($session, 'Hello');
    $this->assertContains('system:started', $this->transcript($session));
  }

  /**
   * Stops, resets and times out a turn; returns the Playground notices.
   *
   * @param string $workflowId
   *   The workflow id to create.
   *
   * @return list<string>
   *   The Playground's system rows, as "role:content".
   */
  private function operatorNotices(string $workflowId): array {
    $session = $this->createSession($this->createChatWorkflow($workflowId));

    // Stop a running pipeline.
    $pipeline = $this->container->get('entity_type.manager')->getStorage('flowdrop_pipeline')->create([
      'label' => 'Stop',
      'bundle' => 'default',
      'workflow_id' => $session->getWorkflowId(),
      'status' => PipelineStatus::Running->value,
      'session_id' => $session->id(),
    ]);
    $this->assertInstanceOf(FlowDropPipelineInterface::class, $pipeline);
    $pipeline->setExecutionContext(['session' => ['session_id' => (string) $session->id()]]);
    $pipeline->save();
    $session->setStatus(SessionStatus::Running->value)->setCurrentPipelineId((int) $pipeline->id())->save();
    $runControl = $this->container->get(SessionRunControlInterface::class);
    $runControl->stop($session);

    // Reset with nothing pending.
    $runControl->reset($session);

    // Cron gives up on a stale row.
    $this->container->get('entity_type.manager')->getStorage('flowdrop_session_message')->create([
      'session_id' => $session->id(),
      'role' => MessageRole::USER,
      'content' => 'hello',
      'status' => MessageStatus::Processing->value,
      'sequence_number' => 99,
      'timestamp' => time() - 3600,
      'retry_count' => 3,
    ])->save();
    $this->container->get('module_handler')->invoke('flowdrop_session', 'cron');

    $notices = [];
    foreach ($this->rows($session) as $row) {
      if ($row->getRole() === MessageRole::SYSTEM && $row->getOrigin() === Origin::Playground) {
        $notices[] = $this->describe($row);
      }
    }
    return $notices;
  }

  /**
   * Sets both reporting keys.
   */
  private function setReporting(bool $persistJobLogs, string $noticeLevel): void {
    $this->config('flowdrop_playground.settings')
      ->set('persist_job_logs', $persistJobLogs)
      ->set('notice_level', $noticeLevel)
      ->save();
  }

  /**
   * A session's rows in order.
   *
   * @return list<\Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface>
   *   The rows.
   */
  private function rows(FlowDropSessionInterface $session): array {
    return array_values($this->container->get(RoomReaderInterface::class)->read($session, MessageQuery::earliest(MessageQuery::MAX_LIMIT)));
  }

  /**
   * A session's transcript as "role:content", durations cut off.
   *
   * @return list<string>
   *   One entry per row.
   */
  private function transcript(FlowDropSessionInterface $session): array {
    return array_map($this->describe(...), $this->rows($session));
  }

  /**
   * One row as "role:content", the duration of an outcome cut off.
   */
  private function describe(FlowDropSessionMessageInterface $row): string {
    $content = (string) preg_replace('/^(completed in|failed after|paused after|cancelled after) .*$/', '$1', (string) $row->getContent());
    return $row->getRole() . ':' . $content;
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
      $this->node('chat_input.1', 'chat_input', [], ['name' => 'Chat Input', 'category' => 'input']),
      $this->node('chat_output.1', 'chat_output', [], ['name' => 'Chat Output', 'category' => 'output']),
    ], [
      $this->edge('chat_input.1', 'message', 'chat_output.1', 'message'),
    ]);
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
