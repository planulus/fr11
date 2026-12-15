<?php

declare(strict_types=1);

namespace Drupal\flowdrop_session\Exception;

use Drupal\flowdrop\Exception\RefusalCodeInterface;
use Drupal\flowdrop_session\Api\SessionErrorCode;

/**
 * Thrown when a turn sends a message to a workflow that takes none.
 *
 * A workflow whose chat binding has no `message` input (a form-only one, or
 * one nobody set a chat up for) runs on its named `inputs`, like the
 * launcher. A message would have nowhere to go, so it is refused rather than
 * dropped (HTTP callers map this to 400 Bad Request; the exception message
 * names the fix).
 *
 * @api
 */
final class TurnMessageRefusedException extends \InvalidArgumentException implements RefusalCodeInterface {

  /**
   * Constructs the exception for one workflow.
   *
   * @param string $workflowId
   *   The workflow that takes no message.
   */
  public function __construct(string $workflowId) {
    parent::__construct(sprintf(
      'Workflow "%s" takes no message: choose the input the chat message fills in its Playground settings, or send only "inputs".',
      $workflowId,
    ));
  }

  /**
   * {@inheritdoc}
   */
  public function getErrorCode(): string {
    return SessionErrorCode::MESSAGE_NOT_ACCEPTED;
  }

}
