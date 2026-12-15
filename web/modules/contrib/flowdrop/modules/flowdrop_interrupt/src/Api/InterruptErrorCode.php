<?php

declare(strict_types=1);

namespace Drupal\flowdrop_interrupt\Api;

/**
 * The `error_code` vocabulary specific to the interrupt module's doors (API-8).
 *
 * Shared by `PipelineSignalController` and `InterruptApiController` — both
 * doors sit on the same interrupt/signal state machine, so a code naming
 * one of its states means the same thing regardless of which door reached
 * it. {@see \Drupal\flowdrop\Controller\Api\ApiErrorCode} is for codes
 * shared across every module's doors.
 *
 * `PIPELINE_TERMINAL`, `INWARD_SIGNAL_ALREADY_PENDING` and
 * `NO_ACTIVE_PAUSE` are the first three codes API-8 ever published — INT-16
 * minted them before the shared vocabulary existed. Their wire values
 * cannot move; see `ApiErrorCodeVocabularyTest::
 * testTheFirstPublishedCodesAreUnchanged()`.
 *
 * @internal
 */
final class InterruptErrorCode {

  /**
   * Refused because the pipeline has already finished.
   *
   * The three constants below are API-8's first retrofit. Until now the
   * only way to tell these refusals apart was their status code — all
   * 409 — so `@flowdrop/flowdrop`'s `classifyRefusal()` matched substrings
   * of the human message, which made the wording load-bearing (INT-16): a
   * reword that dropped a substring silently reclassified the refusal, the
   * operator got the wrong explanation, and nothing errored.
   *
   * The codes are additive. The consumer now reads `error_code` instead of
   * matching message substrings, so the wording is prose: free to reword
   * without reclassifying anything. Once published a code's meaning never
   * changes.
   */
  public const PIPELINE_TERMINAL = 'PIPELINE_TERMINAL';

  /**
   * Refused because an inward signal is already pending on this pipeline.
   */
  public const INWARD_SIGNAL_ALREADY_PENDING = 'INWARD_SIGNAL_ALREADY_PENDING';

  /**
   * Refused because there is no pause to resume.
   */
  public const NO_ACTIVE_PAUSE = 'NO_ACTIVE_PAUSE';

  /**
   * Refused because the callback route only resolves `external_call` rows.
   *
   * Every other interrupt type is a HITL prompt meant for a human, and the
   * reason only this route can give is "wrong kind of interrupt for this
   * route" — a shared CONFLICT would say nothing a client could act on.
   */
  public const CALLBACK_WRONG_TYPE = 'CALLBACK_WRONG_TYPE';

  /**
   * Refused because the callback route only resolves Outward interrupts.
   *
   * An inward-stamped `external_call` is an operator signal, not something
   * a remote system was invited to answer, and telling the two refusals
   * apart matters to a caller debugging why a callback URL failed.
   */
  public const CALLBACK_WRONG_DIRECTION = 'CALLBACK_WRONG_DIRECTION';

  /**
   * Refused because the interrupt is not in a cancellable (pending) status.
   *
   * The remedy ("nothing to cancel") is specific to this action, unlike
   * NOT_FOUND/ACCESS_DENIED which mean the same thing on every door.
   */
  public const NOT_CANCELLABLE = 'NOT_CANCELLABLE';

  /**
   * Refused because another resolution of this interrupt holds the lock.
   *
   * Resolution is serialised per interrupt. Unlike the two codes below this
   * one is transient: nothing about the interrupt is settled, the caller
   * simply arrived while someone else was writing, and the same request
   * succeeds once the holder finishes.
   */
  public const RESOLUTION_IN_PROGRESS = 'RESOLUTION_IN_PROGRESS';

  /**
   * Refused because the interrupt has already been settled.
   *
   * Resolved, cancelled and expired rows are all settled. An interrupt is
   * answerable exactly once, so the answer already on record stands rather
   * than being overwritten by a later one.
   */
  public const INTERRUPT_NOT_PENDING = 'INTERRUPT_NOT_PENDING';

  /**
   * Refused because the interrupt's deadline passed before the answer came.
   *
   * Distinct from `INTERRUPT_NOT_PENDING` in the remedy it implies: nobody
   * answered in time, rather than somebody already did. Expiry is detected
   * at resolution time too, not only by the sweeper, so a row that read as
   * pending a moment ago can still refuse with this code.
   */
  public const INTERRUPT_EXPIRED = 'INTERRUPT_EXPIRED';

  /**
   * Not instantiable: a constant holder, not a service.
   */
  private function __construct() {}

}
