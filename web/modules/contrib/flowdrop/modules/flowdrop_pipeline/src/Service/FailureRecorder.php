<?php

declare(strict_types=1);

namespace Drupal\flowdrop_pipeline\Service;

use Drupal\flowdrop_job\FlowDropJobInterface;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface;
use Psr\Log\LoggerInterface;

/**
 * The default failure recorder: save, retry with a generic message, report.
 *
 * A message the storage refuses would lose the status transition with it; the
 * row then looks like a live run forever, and the save exception escapes the
 * orchestrator's catch block before the events, snapshot update and logs that
 * follow it, so nothing else records the failure either (#3592447).
 *
 * The transition matters more than the text. The save is tried with the real
 * message; if that throws, once more with a generic message that points at
 * the watchdog log, where the failure was logged in full; and if that fails
 * too the recorder logs at critical and returns FALSE rather than throwing.
 *
 * The message goes through the entity setter, which sanitizes it
 * ({@see \Drupal\flowdrop_job\ErrorMessageSanitizer}), so the retry is the
 * backstop for causes the sanitizer cannot see: a lost connection, a
 * deadlock, a rejected value in another field.
 */
class FailureRecorder implements FailureRecorderInterface {

  /**
   * The message stored when the real one could not be.
   */
  public const FALLBACK_MESSAGE = 'Failed; the error text could not be stored. See the watchdog log for the original failure.';

  public function __construct(
    protected readonly LoggerInterface $logger,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function markFailed(
    FlowDropPipelineRuntimeInterface|FlowDropJobInterface $entity,
    \Closure $save,
    string $message,
    ?\Throwable $cause = NULL,
  ): bool {
    $kind = $entity instanceof FlowDropJobInterface ? 'job' : 'pipeline';

    $entity->markAsFailed($message);
    try {
      $save();
      return TRUE;
    }
    catch (\Throwable $first) {
      $this->logger->error('Failed to record the failure of @kind @id (@class: @message); retrying with a generic message so the @kind leaves running. Original failure: @original', [
        '@kind' => $kind,
        '@id' => (string) $entity->id(),
        '@class' => get_class($first),
        '@message' => $first->getMessage(),
        '@original' => $message,
        'exception' => $cause,
      ]);
    }

    $entity->markAsFailed(self::FALLBACK_MESSAGE);
    try {
      $save();
      return TRUE;
    }
    catch (\Throwable $second) {
      $this->logger->critical('@kind @id could not be marked failed even with a generic message (@class: @message); its stored status is unchanged and needs manual attention.', [
        '@kind' => ucfirst($kind),
        '@id' => (string) $entity->id(),
        '@class' => get_class($second),
        '@message' => $second->getMessage(),
        'exception' => $cause,
      ]);
      return FALSE;
    }
  }

}
