<?php

declare(strict_types=1);

namespace Drupal\flowdrop_runtime\Service\RealTime;

use Drupal\flowdrop_runtime\Constants\ExecutionStatus;
use Drupal\flowdrop_runtime\Event\RealTimeBroadcastEvent;
use Psr\Log\LoggerInterface;
use Drupal\flowdrop_runtime\DTO\RealTime\RealTimeEvent;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * Broadcasts real-time events to connected clients.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
class EventBroadcaster {

  /**
   * Logger channel for this service.
   *
   * @var \Psr\Log\LoggerInterface
   */
  private readonly LoggerInterface $logger;

  public function __construct(
    LoggerChannelFactoryInterface $loggerFactory,
    private readonly EventDispatcherInterface $eventDispatcher,
  ) {
    $this->logger = $loggerFactory->get('flowdrop_runtime');
  }

  /**
   * Broadcast a real-time event.
   */
  public function broadcast(RealTimeEvent $event): void {
    // Ensure all log values are strings to prevent Html::escape() errors.
    // Convert to string to handle any edge cases where values might be null.
    $type = (string) $event->getType();
    $eventName = (string) $event->getEvent();
    $executionId = (string) $event->getExecutionId();
    $nodeId = $event->getNodeId() !== NULL ? (string) $event->getNodeId() : "";

    // Dispatch Drupal event for other modules to listen to.
    $drupalEvent = new RealTimeBroadcastEvent(
      realTimeEvent: $event,
      type: $event->getType(),
      executionId: $event->getExecutionId(),
      event: $event->getEvent(),
      data: $event->getData(),
      timestamp: $event->getTimestamp(),
      nodeId: $event->getNodeId(),
    );

    $this->eventDispatcher->dispatch($drupalEvent, RealTimeBroadcastEvent::NAME);

    // Debug-level: one entry per broadcast event roughly doubles per-node
    // log volume at info verbosity, and the event itself is routine.
    $this->logger->debug('Real-time event broadcasted: @type:@event', [
      '@type' => $type,
      '@event' => $eventName,
      '@execution_id' => $executionId,
      '@node_id' => $nodeId,
    ]);
  }

  /**
   * Broadcast execution started event.
   *
   * @param string $executionId
   *   The execution ID.
   * @param array<string, mixed> $data
   *   The event data.
   */
  public function broadcastExecutionStarted(string $executionId, array $data = []): void {
    $event = new RealTimeEvent(
      type: 'execution',
      executionId: $executionId,
      event: 'started',
      data: $data,
      timestamp: time(),
    );

    $this->broadcast($event);
  }

  /**
   * Broadcast execution completed event.
   *
   * @param string $executionId
   *   The execution ID.
   * @param array<string, mixed> $data
   *   The event data.
   */
  public function broadcastExecutionCompleted(string $executionId, array $data = []): void {
    $event = new RealTimeEvent(
      type: 'execution',
      executionId: $executionId,
      event: ExecutionStatus::COMPLETED,
      data: $data,
      timestamp: time(),
    );

    $this->broadcast($event);
  }

  /**
   * Broadcast execution failed event.
   *
   * @param string $executionId
   *   The execution ID.
   * @param array<string, mixed> $data
   *   The event data.
   */
  public function broadcastExecutionFailed(string $executionId, array $data = []): void {
    $event = new RealTimeEvent(
      type: 'execution',
      executionId: $executionId,
      event: ExecutionStatus::FAILED,
      data: $data,
      timestamp: time(),
    );

    $this->broadcast($event);
  }

  /**
   * Broadcast node started event.
   *
   * @param string $executionId
   *   The execution ID.
   * @param string $nodeId
   *   The node ID.
   * @param array<string, mixed> $data
   *   The event data.
   */
  public function broadcastNodeStarted(string $executionId, string $nodeId, array $data = []): void {
    $event = new RealTimeEvent(
      type: 'node',
      executionId: $executionId,
      event: 'started',
      data: $data,
      timestamp: time(),
      nodeId: $nodeId,
    );

    $this->broadcast($event);
  }

  /**
   * Broadcast node completed event.
   *
   * @param string $executionId
   *   The execution ID.
   * @param string $nodeId
   *   The node ID.
   * @param array<string, mixed> $data
   *   The event data.
   */
  public function broadcastNodeCompleted(string $executionId, string $nodeId, array $data = []): void {
    $event = new RealTimeEvent(
      type: 'node',
      executionId: $executionId,
      event: ExecutionStatus::COMPLETED,
      data: $data,
      timestamp: time(),
      nodeId: $nodeId,
    );

    $this->broadcast($event);
  }

  /**
   * Broadcast node failed event.
   *
   * @param string $executionId
   *   The execution ID.
   * @param string $nodeId
   *   The node ID.
   * @param array<string, mixed> $data
   *   The event data.
   */
  public function broadcastNodeFailed(string $executionId, string $nodeId, array $data = []): void {
    $event = new RealTimeEvent(
      type: 'node',
      executionId: $executionId,
      event: ExecutionStatus::FAILED,
      data: $data,
      timestamp: time(),
      nodeId: $nodeId,
    );

    $this->broadcast($event);
  }

}
