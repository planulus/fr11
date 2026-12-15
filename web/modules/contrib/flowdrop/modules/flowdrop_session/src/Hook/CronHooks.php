<?php

declare(strict_types=1);

namespace Drupal\flowdrop_session\Hook;

use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Queue\QueueFactory;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface;
use Drupal\flowdrop_session\Constants\MessageStatus;
use Drupal\flowdrop_session\Constants\SessionStatus;
use Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface;
use Drupal\flowdrop_session\Event\SessionTurnFailedEvent;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Cron hook implementations for the flowdrop_session module.
 *
 * Processes stale messages and cleans up the queue during cron runs.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
final class CronHooks {

  /**
   * Constructs a new CronHooks object.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\Core\Queue\QueueFactory $queueFactory
   *   The queue factory.
   * @param \Psr\Log\LoggerInterface $logger
   *   The logger channel.
   * @param \Symfony\Contracts\EventDispatcher\EventDispatcherInterface|null $eventDispatcher
   *   Announces a turn given up on and a session released from being stuck
   *   (SessionTurnFailedEvent); optional so existing direct instantiations
   *   keep working.
   */
  public function __construct(
    protected readonly EntityTypeManagerInterface $entityTypeManager,
    protected readonly QueueFactory $queueFactory,
    protected readonly LoggerInterface $logger,
    protected readonly ?EventDispatcherInterface $eventDispatcher = NULL,
  ) {}

  /**
   * Implements hook_cron().
   *
   * Processes stale messages and cleans up the queue.
   */
  #[Hook('cron')]
  public function cron(): void {
    // Process stale messages (stuck in processing status).
    // 5 minutes.
    $staleThreshold = 300;
    $staleMessages = $this->findStaleMessages($staleThreshold);

    $processed = 0;
    $failed = 0;

    foreach ($staleMessages as $message) {
      try {
        $executionId = $message->getExecutionId();

        // Check if execution is actually running.
        if ($executionId !== NULL && $this->isExecutionRunning($executionId)) {
          // Still running, skip.
          continue;
        }

        // Retry or mark as failed.
        $retryCount = $message->getRetryCount();
        if ($retryCount < 3) {
          $message->incrementRetryCount();
          $message->setStatus(MessageStatus::Pending->value);
          $message->save();

          // Re-queue for processing.
          $queue = $this->queueFactory->get('flowdrop_session_message');
          $queue->createItem([
            'message_id' => $message->id(),
            'session_id' => $message->getSessionId(),
            'sequence_number' => $message->getSequenceNumber(),
          ]);

          $processed++;
        }
        else {
          // Max retries exceeded, mark as failed and say so. Telling a
          // viewer is a console's business (the Playground's timeout
          // notice), not cron's.
          $message->setStatus(MessageStatus::Failed->value);
          $message->save();

          $this->eventDispatcher?->dispatch(
            new SessionTurnFailedEvent((string) $message->getSessionId(), (string) $message->id(), SessionTurnFailedEvent::REASON_TIMEOUT, $retryCount),
            SessionTurnFailedEvent::NAME,
          );

          $failed++;
        }
      }
      catch (\Exception $e) {
        $this->logger->error('Failed to process stale message @id: @message', [
          '@id' => $message->id(),
          '@message' => $e->getMessage(),
        ]);
      }
    }

    if ($processed > 0 || $failed > 0) {
      $this->logger->info('Cron: Processed @processed stale messages, marked @failed as failed', [
        '@processed' => $processed,
        '@failed' => $failed,
      ]);
    }

    // Recover stuck sessions (running or awaiting_input for too long).
    // 10 minutes.
    $this->recoverStuckSessions(600);

    // Clean up stuck queue items.
    $this->cleanupStuckQueueItems();
  }

  /**
   * Finds messages stuck in processing status.
   *
   * @param int $threshold
   *   Time threshold in seconds (default: 5 minutes).
   *
   * @return array<\Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface>
   *   Array of stale message entities.
   */
  private function findStaleMessages(int $threshold = 300): array {
    $storage = $this->entityTypeManager->getStorage('flowdrop_session_message');
    $cutoffTime = time() - $threshold;

    $query = $storage->getQuery()
      ->condition('status', MessageStatus::Processing->value)
      ->condition('timestamp', $cutoffTime, '<')
      // Access bypassed: system cron cleanup runs without user context.
      ->accessCheck(FALSE)
      // Limit batch size.
      ->range(0, 100);

    $ids = $query->execute();
    if (empty($ids)) {
      return [];
    }

    $messages = $storage->loadMultiple($ids);
    $result = [];
    foreach ($messages as $message) {
      if ($message instanceof FlowDropSessionMessageInterface) {
        $result[] = $message;
      }
    }

    return $result;
  }

  /**
   * Checks if a workflow execution is still running.
   *
   * The execution id of a pipeline-backed run is the pipeline entity id:
   * SessionExecutionService creates the pipeline first and hands its id out
   * as the execution id. There is no execution_id field on the pipeline
   * entity, so the pipeline is loaded by id rather than queried.
   *
   * @param string $execution_id
   *   The execution ID.
   *
   * @return bool
   *   TRUE if execution is running, FALSE otherwise.
   */
  private function isExecutionRunning(string $execution_id): bool {
    // The message execution_id field is generic ("the workflow execution ID
    // that generated this message"), so a non-numeric id was never a
    // pipeline and cannot be running one.
    if (!ctype_digit($execution_id)) {
      return FALSE;
    }

    $pipeline = $this->entityTypeManager
      ->getStorage('flowdrop_pipeline')
      ->load($execution_id);

    return $pipeline instanceof FlowDropPipelineInterface
      && in_array($pipeline->getStatus(), [PipelineStatus::Pending->value, PipelineStatus::Running->value], TRUE);
  }

  /**
   * Recovers sessions stuck in running or awaiting_input status.
   *
   * Sessions may get stuck if execution fails without properly resetting
   * the session status (e.g., due to a PHP fatal error or timeout).
   *
   * @param int $threshold
   *   Time threshold in seconds for considering a session stuck.
   */
  private function recoverStuckSessions(int $threshold): void {
    $storage = $this->entityTypeManager->getStorage('flowdrop_session');
    $cutoffTime = time() - $threshold;

    $ids = $storage->getQuery()
      ->condition('status', [SessionStatus::Running->value, SessionStatus::AwaitingInput->value], 'IN')
      ->condition('changed', $cutoffTime, '<')
      // Access bypassed: system cron cleanup runs without user context.
      ->accessCheck(FALSE)
      ->range(0, 50)
      ->execute();

    if (empty($ids)) {
      return;
    }

    $sessions = $storage->loadMultiple($ids);
    $recovered = 0;

    foreach ($sessions as $session) {
      if (!$session instanceof FlowDropSessionInterface) {
        continue;
      }

      try {
        $previousStatus = $session->getStatus();

        $pipelineStorage = $this->entityTypeManager->getStorage('flowdrop_pipeline');

        // For running sessions, verify no pipeline bound to this session is
        // still active. A pipeline that is genuinely pending or running is
        // usually not interrupted, so this must look at every pipeline of
        // the session, not only the ones holding a pending-interrupt slot.
        if ($previousStatus === SessionStatus::Running->value) {
          $activePipelineIds = $pipelineStorage->getQuery()
            ->condition('session_id', $session->id())
            ->condition('status', [PipelineStatus::Pending->value, PipelineStatus::Running->value], 'IN')
            ->accessCheck(FALSE)
            ->range(0, 1)
            ->execute();
          if (!empty($activePipelineIds)) {
            continue;
          }
        }

        // Pipelines carry the pending-interrupt slot; collect the ones for
        // this session so the slots can be cleared along with the reset.
        $pendingPipelineIds = $pipelineStorage->getQuery()
          ->condition('session_id', $session->id())
          ->condition('pending_interrupt_id', NULL, 'IS NOT NULL')
          ->accessCheck(FALSE)
          ->execute();

        // Reset session to idle and clear any lingering pipeline pause
        // slots so the stuck session can accept fresh input.
        $session->setStatus(SessionStatus::Idle->value);
        $session->save();
        foreach ($pipelineStorage->loadMultiple($pendingPipelineIds) as $pipeline) {
          if ($pipeline instanceof FlowDropPipelineInterface) {
            $pipeline->setPendingInterruptId(NULL);
            $pipeline->setPendingInterruptType(NULL);
            $pipeline->save();
          }
        }

        // Say so. Telling a viewer is a console's business (the
        // Playground's recovery notice), not cron's (#3592467).
        $this->eventDispatcher?->dispatch(
          new SessionTurnFailedEvent(
            sessionId: (string) $session->id(),
            turnId: NULL,
            reason: SessionTurnFailedEvent::REASON_STUCK,
            previousStatus: $previousStatus,
          ),
          SessionTurnFailedEvent::NAME,
        );

        $recovered++;
      }
      catch (\Exception $e) {
        $this->logger->error('Failed to recover stuck session @id: @message', [
          '@id' => $session->id(),
          '@message' => $e->getMessage(),
        ]);
      }
    }

    if ($recovered > 0) {
      $this->logger->info('Cron: Recovered @count stuck sessions', [
        '@count' => $recovered,
      ]);
    }
  }

  /**
   * Cleans up stuck queue items.
   */
  private function cleanupStuckQueueItems(): void {
    $queue = $this->queueFactory->get('flowdrop_session_message');

    $numberOfItems = $queue->numberOfItems();

    if ($numberOfItems > 0) {
      $this->logger->debug('Queue has @count items', ['@count' => $numberOfItems]);
    }
  }

}
