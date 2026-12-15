<?php

declare(strict_types=1);

namespace Drupal\flowdrop_session\Exception;

use Drupal\flowdrop\Exception\RefusalCodeInterface;
use Drupal\flowdrop_session\Api\SessionErrorCode;

/**
 * Thrown when a turn is requested on a session that is already running one.
 *
 * A turn is a serialized unit: while the session is RUNNING a second
 * concurrent turn is refused (HTTP callers map this to 409 Conflict).
 * AWAITING_INPUT does not raise this — the next user message is the
 * resume and starts a new turn. Plain posts via
 * RoomWriterInterface::post() are never gated by this exception.
 *
 * @api
 */
final class ConcurrentTurnException extends \RuntimeException implements RefusalCodeInterface {

  public function __construct(
    public readonly string $sessionId,
  ) {
    parent::__construct(sprintf(
      'Session %s is already running a turn.',
      $sessionId,
    ));
  }

  /**
   * {@inheritdoc}
   */
  public function getErrorCode(): string {
    return SessionErrorCode::TURN_IN_PROGRESS;
  }

}
