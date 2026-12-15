<?php

declare(strict_types=1);

namespace Drupal\flowdrop_runtime\Service\RealTime;

use Drupal\flowdrop_runtime\Constants\ExecutionStatus as ExecutionStatusConstants;
use Drupal\flowdrop_runtime\Event\MonitoringStartedEvent;
use Psr\Log\LoggerInterface;
use Drupal\flowdrop_runtime\DTO\RealTime\RealTimeEvent;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * Manages real-time execution updates.
 *
 * Every update is broadcast through the EventBroadcaster; nothing is
 * accumulated for later reading. The in-memory StatusTracker this service
 * used to feed — and the /api/flowdrop-runtime/status/* endpoints that read
 * it — were removed in 2.x: the tracker was request-scoped, so a cross-request
 * poll always saw an empty map. The live run-status contract is the pipeline
 * status API, which reads persisted entity state.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
class RealTimeManager implements RealTimeManagerInterface {

  /**
   * Logger channel for this service.
   *
   * @var \Psr\Log\LoggerInterface
   */
  private readonly LoggerInterface $logger;

  public function __construct(
    LoggerChannelFactoryInterface $loggerFactory,
    private readonly EventBroadcaster $eventBroadcaster,
    private readonly EventDispatcherInterface $eventDispatcher,
  ) {
    $this->logger = $loggerFactory->get('flowdrop_runtime');
  }

  /**
   * Start real-time monitoring for an execution.
   */
  public function startMonitoring(string $executionId, array $workflow): void {
    $this->logger->info('Starting real-time monitoring for execution @id', [
      '@id' => $executionId,
    ]);

    // Broadcast execution started event.
    $nodes = $workflow['nodes'] ?? [];
    $this->broadcastExecutionEvent($executionId, 'started', [
      'workflow_id' => $workflow['id'] ?? '',
      'node_count' => is_countable($nodes) ? count($nodes) : 0,
      'timestamp' => time(),
    ]);

    // Dispatch Drupal event for other modules.
    $event = new MonitoringStartedEvent(
      executionId: $executionId,
      workflow: $workflow,
      timestamp: time(),
    );
    $this->eventDispatcher->dispatch($event, MonitoringStartedEvent::NAME);
  }

  /**
   * Update node status in real-time.
   */
  public function updateNodeStatus(
    string $executionId,
    string $nodeId,
    string $status,
    array $data = [],
  ): void {
    // Broadcast node status update.
    $this->broadcastNodeEvent($executionId, $nodeId, $status, $data);

    $this->logger->debug('Updated node status: @execution_id:@node_id = @status', [
      '@execution_id' => $executionId,
      '@node_id' => $nodeId,
      '@status' => $status,
    ]);
  }

  /**
   * Update overall execution status.
   */
  public function updateExecutionStatus(
    string $executionId,
    string $status,
    array $data = [],
  ): void {
    // Broadcast execution status update.
    $this->broadcastExecutionEvent($executionId, $status, $data);

    $this->logger->info('Updated execution status: @execution_id = @status', [
      '@execution_id' => $executionId,
      '@status' => $status,
    ]);
  }

  /**
   * {@inheritdoc}
   */
  public function broadcastSessionEvent(
    string $sessionId,
    string $event,
    array $data = [],
  ): void {
    $this->eventBroadcaster->broadcast(new RealTimeEvent(
      type: 'session',
      executionId: $sessionId,
      event: $event,
      data: $data,
      timestamp: time(),
    ));

    $this->logger->debug('Broadcast session event: @session_id @event', [
      '@session_id' => $sessionId,
      '@event' => $event,
    ]);
  }

  /**
   * Broadcast execution event to connected clients.
   *
   * @param string $executionId
   *   The execution ID.
   * @param string $event
   *   The event name.
   * @param array<string, mixed> $data
   *   The event data.
   */
  private function broadcastExecutionEvent(string $executionId, string $event, array $data): void {
    switch ($event) {
      case 'started':
        $this->eventBroadcaster->broadcastExecutionStarted($executionId, $data);
        break;

      case ExecutionStatusConstants::COMPLETED:
        $this->eventBroadcaster->broadcastExecutionCompleted($executionId, $data);
        break;

      case ExecutionStatusConstants::FAILED:
        $this->eventBroadcaster->broadcastExecutionFailed($executionId, $data);
        break;

      default:
        // For other events, use the generic broadcast method.
        $this->eventBroadcaster->broadcast(new RealTimeEvent(
          type: 'execution',
          executionId: $executionId,
          event: $event,
          data: $data,
          timestamp: time(),
        ));
    }
  }

  /**
   * Broadcast node event to connected clients.
   *
   * @param string $executionId
   *   The execution ID.
   * @param string $nodeId
   *   The node ID.
   * @param string $status
   *   The node status.
   * @param array<string, mixed> $data
   *   The event data.
   */
  private function broadcastNodeEvent(string $executionId, string $nodeId, string $status, array $data): void {
    switch ($status) {
      case ExecutionStatusConstants::RUNNING:
        $this->eventBroadcaster->broadcastNodeStarted($executionId, $nodeId, $data);
        break;

      case ExecutionStatusConstants::COMPLETED:
        $this->eventBroadcaster->broadcastNodeCompleted($executionId, $nodeId, $data);
        break;

      case ExecutionStatusConstants::FAILED:
        $this->eventBroadcaster->broadcastNodeFailed($executionId, $nodeId, $data);
        break;

      default:
        // For other statuses, use the generic broadcast method.
        $this->eventBroadcaster->broadcast(new RealTimeEvent(
          type: 'node',
          executionId: $executionId,
          event: $status,
          data: $data,
          timestamp: time(),
          nodeId: $nodeId,
        ));
    }
  }

}
