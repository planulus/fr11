<?php

declare(strict_types=1);

namespace Drupal\flowdrop_runtime\Service\Observer;

use Drupal\flowdrop_runtime\Event\JobCompletedEvent;
use Psr\Log\LoggerInterface;

/**
 * Default {@see JobObserverRegistryInterface} implementation.
 *
 * A plain in-memory map, request-scoped by ordinary Drupal service sharing
 * (one instance per container, one container per request). Not persisted,
 * not serialized, never touches storage.
 *
 * @internal
 */
final class JobObserverRegistry implements JobObserverRegistryInterface {

  /**
   * Registered observers, keyed by pipeline id.
   *
   * @var array<string, callable(\Drupal\flowdrop_runtime\Event\JobCompletedEvent): void>
   */
  private array $observers = [];

  public function __construct(
    private readonly LoggerInterface $logger,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function register(string $pipelineId, callable $observer): void {
    if ($pipelineId === '') {
      return;
    }
    $this->observers[$pipelineId] = $observer;
  }

  /**
   * {@inheritdoc}
   */
  public function notify(JobCompletedEvent $event): void {
    $pipelineId = $event->getExecutionId();
    if ($pipelineId === '' || !isset($this->observers[$pipelineId])) {
      return;
    }
    try {
      ($this->observers[$pipelineId])($event);
    }
    catch (\Throwable $e) {
      // The observer is a side-watcher, never a run participant: a failure
      // here must never fail, retry or otherwise alter the pipeline.
      // The job id is what lets an operator line the warning up with the
      // job row the observer was handed.
      $this->logger->warning('Job-completion observer for pipeline @pipeline threw on job @job: @message', [
        '@pipeline' => $pipelineId,
        '@job' => (string) $event->getJob()->id(),
        '@message' => $e->getMessage(),
      ]);
    }
  }

  /**
   * {@inheritdoc}
   */
  public function release(string $pipelineId): void {
    unset($this->observers[$pipelineId]);
  }

}
