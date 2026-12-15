<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_session\Kernel;

use Drupal\flowdrop_session\Room\RoomSpec;
use Drupal\flowdrop_session\Room\RoomRepositoryInterface;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface;
use Drupal\flowdrop_session\Constants\MessageRole;
use Drupal\flowdrop_session\Constants\MessageStatus;
use Drupal\flowdrop_session\Constants\SessionStatus;
use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;

/**
 * Covers the cron recovery paths of flowdrop_session.
 *
 * Both paths decide "is this execution still running?" by looking at the
 * pipeline whose id is the execution id. They used to query a non-existent
 * execution_id field on the pipeline entity, which threw on every call and
 * left stale messages and stuck sessions never recovered.
 *
 * @group flowdrop_session
 */
class CronHooksTest extends WorkflowExecutionTestBase {

  /**
   * The workflow the sessions under test run.
   */
  protected WorkflowDefinitionInterface $workflow;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->workflow = $this->createStateGraphWorkflow('cron_recovery', [
      $this->node('chat_input.1', 'chat_input', [], [
        'name' => 'Chat Input',
        'category' => 'input',
      ]),
      $this->node('chat_output.1', 'chat_output', [], [
        'name' => 'Chat Output',
        'category' => 'output',
      ]),
    ], [
      $this->edge('chat_input.1', 'message', 'chat_output.1', 'message'),
    ]);
  }

  /**
   * Creates a session bound to the test workflow.
   */
  protected function createSession(): FlowDropSessionInterface {
    return $this->container->get(RoomRepositoryInterface::class)->create(RoomSpec::forWorkflow($this->workflow));
  }

  /**
   * Creates a pipeline bound to a session, in the given status.
   */
  protected function createPipeline(FlowDropSessionInterface $session, string $status): FlowDropPipelineInterface {
    /** @var \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface $pipeline */
    $pipeline = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_pipeline')
      ->create([
        'label' => 'Cron recovery pipeline',
        'bundle' => 'default',
        'workflow_id' => $this->workflow->id(),
        'status' => $status,
        'session_id' => $session->id(),
      ]);
    $pipeline->save();
    return $pipeline;
  }

  /**
   * Creates a message stuck in processing for an hour.
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionInterface $session
   *   The owning session.
   * @param string|null $executionId
   *   The execution id recorded on the message.
   */
  protected function createStaleMessage(FlowDropSessionInterface $session, ?string $executionId): FlowDropSessionMessageInterface {
    /** @var \Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface $message */
    $message = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_session_message')
      ->create([
        'session_id' => $session->id(),
        'role' => MessageRole::USER,
        'content' => 'hello',
        'status' => MessageStatus::Processing->value,
        'sequence_number' => 1,
        'execution_id' => $executionId,
        'timestamp' => time() - 3600,
      ]);
    $message->save();
    return $message;
  }

  /**
   * Runs flowdrop_session's cron implementation.
   */
  protected function runCron(): void {
    $this->container->get('module_handler')->invoke('flowdrop_session', 'cron');
  }

  /**
   * Reloads a message from storage.
   */
  protected function reloadMessage(FlowDropSessionMessageInterface $message): FlowDropSessionMessageInterface {
    /** @var \Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface $reloaded */
    $reloaded = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_session_message')
      ->loadUnchanged((int) $message->id());
    return $reloaded;
  }

  /**
   * Reloads a session from storage.
   */
  protected function reloadSession(FlowDropSessionInterface $session): FlowDropSessionInterface {
    /** @var \Drupal\flowdrop_session\Entity\FlowDropSessionInterface $reloaded */
    $reloaded = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_session')
      ->loadUnchanged((int) $session->id());
    return $reloaded;
  }

  /**
   * Backdates a session's changed time so cron treats it as stuck.
   */
  protected function backdateSession(FlowDropSessionInterface $session, int $seconds): void {
    $this->container->get('database')
      ->update('flowdrop_session')
      ->fields(['changed' => time() - $seconds])
      ->condition('id', $session->id())
      ->execute();
  }

  /**
   * A stale message whose pipeline finished is retried, not left processing.
   */
  public function testStaleMessageWithFinishedPipelineIsRequeued(): void {
    $session = $this->createSession();
    $pipeline = $this->createPipeline($session, PipelineStatus::Completed->value);
    $message = $this->createStaleMessage($session, (string) $pipeline->id());

    $this->runCron();

    $reloaded = $this->reloadMessage($message);
    $this->assertSame(MessageStatus::Pending->value, $reloaded->getStatus(), 'The stale message is reset to pending for a retry.');
    $this->assertSame(1, $reloaded->getRetryCount());
    $this->assertSame(1, $this->container->get('queue')->get('flowdrop_session_message')->numberOfItems(), 'The retry is queued.');
  }

  /**
   * A stale message whose pipeline is still running is left alone.
   */
  public function testStaleMessageWithRunningPipelineIsSkipped(): void {
    $session = $this->createSession();
    $pipeline = $this->createPipeline($session, PipelineStatus::Running->value);
    $message = $this->createStaleMessage($session, (string) $pipeline->id());

    $this->runCron();

    $reloaded = $this->reloadMessage($message);
    $this->assertSame(MessageStatus::Processing->value, $reloaded->getStatus(), 'A message of a running pipeline is not touched.');
    $this->assertSame(0, $reloaded->getRetryCount());
    $this->assertSame(0, $this->container->get('queue')->get('flowdrop_session_message')->numberOfItems());
  }

  /**
   * A non-pipeline execution id is never "running": the message is retried.
   *
   * The message execution_id field is generic, so an external id must not
   * be mistaken for a pipeline id — and must not throw either.
   */
  public function testStaleMessageWithForeignExecutionIdIsRequeued(): void {
    $session = $this->createSession();
    $message = $this->createStaleMessage($session, 'external-run-42');

    $this->runCron();

    $this->assertSame(MessageStatus::Pending->value, $this->reloadMessage($message)->getStatus());
  }

  /**
   * A stale message past its retry budget is failed.
   */
  public function testStaleMessagePastRetryBudgetIsFailed(): void {
    $session = $this->createSession();
    $pipeline = $this->createPipeline($session, PipelineStatus::Failed->value);
    $message = $this->createStaleMessage($session, (string) $pipeline->id());
    $message->setRetryCount(3)->save();

    $this->runCron();

    $this->assertSame(MessageStatus::Failed->value, $this->reloadMessage($message)->getStatus());
  }

  /**
   * A running session whose pipeline finished long ago is reset to idle.
   */
  public function testStuckRunningSessionWithoutActivePipelineIsReset(): void {
    $session = $this->createSession();
    $this->createPipeline($session, PipelineStatus::Completed->value);
    $session->setStatus(SessionStatus::Running->value)->save();
    $this->backdateSession($session, 3600);

    $this->runCron();

    $this->assertSame(SessionStatus::Idle->value, $this->reloadSession($session)->getStatus());
  }

  /**
   * A running session with a pipeline still running is left running.
   *
   * The pipeline is not interrupted, so it holds no pending-interrupt slot;
   * the check must look at pipeline status, not only at interrupted ones.
   */
  public function testRunningSessionWithActivePipelineIsNotReset(): void {
    $session = $this->createSession();
    $this->createPipeline($session, PipelineStatus::Running->value);
    $session->setStatus(SessionStatus::Running->value)->save();
    $this->backdateSession($session, 3600);

    $this->runCron();

    $this->assertSame(SessionStatus::Running->value, $this->reloadSession($session)->getStatus());
  }

}
