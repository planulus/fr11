<?php

declare(strict_types=1);

namespace Drupal\flowdrop_orchestration\Exception;

/**
 * The operator declined a confirmation-gated node execution.
 *
 * Extends \RuntimeException deliberately: a decline is a node-level verdict,
 * not a run-level failure. The runtime's processor error channel converts
 * \RuntimeException into an error-status Output, which takes the node's
 * reserved error edge when the author wired one (graph plane) or comes back
 * to the tool consumer as a structured denial result (tool plane) — a human
 * saying "no" to one call must not blow up the whole run.
 *
 * Carries the resolution facts so the error payload can say who declined,
 * when, and through which interrupt.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
class ConfirmationDeclinedException extends \RuntimeException {

  /**
   * Machine-readable error code for the decline verdict.
   */
  public const ERROR_CODE = 'confirmation_declined';

  /**
   * Constructs a ConfirmationDeclinedException.
   *
   * @param string $message
   *   The human-readable denial message.
   * @param string $interruptId
   *   UUID of the gate interrupt that recorded the decision.
   * @param int|null $declinedBy
   *   UID of the operator who declined, or NULL when the consent was
   *   cancelled or expired rather than explicitly declined.
   * @param int|null $declinedAt
   *   Unix timestamp of the decision, or NULL when unknown.
   * @param string $reason
   *   How the consent ended: "declined", "cancelled", or "expired".
   */
  public function __construct(
    string $message,
    public readonly string $interruptId,
    public readonly ?int $declinedBy = NULL,
    public readonly ?int $declinedAt = NULL,
    public readonly string $reason = 'declined',
  ) {
    parent::__construct($message);
  }

}
