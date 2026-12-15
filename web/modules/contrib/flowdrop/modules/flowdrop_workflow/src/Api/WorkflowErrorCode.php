<?php

declare(strict_types=1);

namespace Drupal\flowdrop_workflow\Api;

/**
 * The `error_code` vocabulary specific to the workflow module's doors (API-8).
 *
 * A code lives here when the reason it names has meaning only within this
 * module — {@see \Drupal\flowdrop\Controller\Api\ApiErrorCode} is for the
 * codes shared across every module's doors.
 *
 * @internal
 */
final class WorkflowErrorCode {

  /**
   * Refused because the client-supplied workflow id is already taken.
   *
   * The caller's remedy is to pick another id or update the existing
   * workflow, which is advice only this door can give. Reached from both
   * the create path and a bundle import, and it means the same thing on
   * each.
   */
  public const WORKFLOW_ID_CONFLICT = 'WORKFLOW_ID_CONFLICT';

  /**
   * Refused because the uploaded bundle is not in a format this door reads.
   *
   * Distinct from VALIDATION_FAILED: nothing was validated, because nothing
   * could be parsed as a bundle in the first place.
   */
  public const BUNDLE_FORMAT_UNSUPPORTED = 'BUNDLE_FORMAT_UNSUPPORTED';

  /**
   * Refused because the bundle's publisher is not trusted.
   *
   * Not ACCESS_DENIED, which is about the caller. This is about the
   * bundle's signer, and it is recoverable without changing who is
   * calling: trust the publisher, or resend with `confirm_untrusted` if
   * the caller holds the permission. The refusal carries `signature` and
   * `hint` saying so.
   */
  public const BUNDLE_PUBLISHER_UNTRUSTED = 'BUNDLE_PUBLISHER_UNTRUSTED';

  /**
   * Refused because processors the bundle needs are not installed here.
   *
   * A property of this site, not of the bundle: the same bundle imports
   * cleanly elsewhere. The refusal carries the `manifest` naming what is
   * missing.
   */
  public const BUNDLE_CAPABILITY_MISSING = 'BUNDLE_CAPABILITY_MISSING';

  /**
   * Refused because the workflow changed on the server since it was loaded.
   *
   * Only the editor's client (and the WebMCP `save` tool behind it) sends
   * the `revision` stamp back, so only the save endpoint can detect the
   * mismatch. Moved here alongside the other door-specific codes rather
   * than left as a `public const` on the controller, which no longer
   * publishes any refusal code directly (`ApiErrorCodeVocabularyTest::
   * testControllersDeclareNoScreamingSnakeConstants()`).
   */
  public const CONFLICT = 'CONFLICT';

  /**
   * Not instantiable: a constant holder, not a service.
   */
  private function __construct() {}

}
