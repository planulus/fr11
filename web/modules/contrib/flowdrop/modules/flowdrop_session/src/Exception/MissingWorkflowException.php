<?php

declare(strict_types=1);

namespace Drupal\flowdrop_session\Exception;

use Drupal\flowdrop\Exception\RefusalCodeInterface;
use Drupal\flowdrop_session\Api\SessionErrorCode;

/**
 * Thrown when a turn is requested on a session that has no workflow.
 *
 * A session executes turns against its associated workflow; without one
 * there is nothing to run. This is a state problem on the session — the
 * request itself is well-formed — so HTTP callers map this to 409 Conflict
 * with a generic message. The session id stays on the exception for
 * logging; it never travels in a response body.
 *
 * @api
 */
final class MissingWorkflowException extends \RuntimeException implements RefusalCodeInterface {

  public function __construct(
    public readonly string $sessionId,
  ) {
    parent::__construct(sprintf(
      'Session %s has no associated workflow.',
      $sessionId,
    ));
  }

  /**
   * {@inheritdoc}
   */
  public function getErrorCode(): string {
    return SessionErrorCode::NO_ASSOCIATED_WORKFLOW;
  }

}
