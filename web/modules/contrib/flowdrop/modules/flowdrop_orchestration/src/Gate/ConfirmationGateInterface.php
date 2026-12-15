<?php

declare(strict_types=1);

namespace Drupal\flowdrop_orchestration\Gate;

use Drupal\flowdrop_orchestration\DTO\ResolvedInterruptInterface;

/**
 * The consent protocol behind the runtime confirmation gate.
 *
 * Defined at the orchestration layer so flowdrop_runtime can enforce the
 * gate without depending on flowdrop_interrupt — the same seam as
 * {@see ResolvedInterruptInterface}. The implementation lives in
 * flowdrop_interrupt and is injected optionally; when the module is absent
 * the runtime skips the gate entirely (there is no interrupt channel to
 * pause through, and no consent store to consult).
 *
 * The protocol is args-hash bound, consume-once, re-ask on any doubt:
 * - No consent recorded for (job, node, args-hash): pause by throwing an
 *   interrupt exception. A still-pending gate interrupt for the same call
 *   is re-thrown entity-shape rather than duplicated.
 * - Confirmed consent with a matching hash: consumed exactly once, then
 *   execution proceeds. A second entry with the same consent re-asks.
 * - Declined, cancelled, or expired consent: consumed, then
 *   {@see ConfirmationDeclinedException} — the runtime converts it to the
 *   node's normal error channel (error-edge routing / tool denial).
 * - Hash mismatch: treated as no consent — re-ask, never reuse (the
 *   operator approved one exact call, not "this node from now on").
 *
 * @internal This interface is not part of the public API and may change without notice.
 */
interface ConfirmationGateInterface {

  /**
   * Enforces the gate for a node execution about to run its processor.
   *
   * Returns normally only when a confirmed, hash-matching consent was found
   * and consumed — the caller may proceed to execute the node.
   *
   * @param \Drupal\flowdrop_orchestration\Gate\ConfirmationGateRequest $request
   *   The execution about to happen.
   *
   * @throws \Drupal\flowdrop_orchestration\Exception\InterruptExceptionInterface
   *   When the run must pause for the operator's decision.
   * @throws \Drupal\flowdrop_orchestration\Exception\ConfirmationDeclinedException
   *   When the operator declined this exact call (or the consent was
   *   cancelled or expired — fail closed).
   */
  public function enforce(ConfirmationGateRequest $request): void;

  /**
   * Whether a persisted interrupt is a gate interrupt.
   *
   * The gate's interrupt is a distinct flavor owned by the runtime, wrapping
   * an untouched processor. Resume routing must never hand it to a
   * processor's own resume() hook — a node can be both resumable and
   * side-effecting (e.g. call-and-wait), so the two interrupt kinds coexist
   * on one node and must stay disjoint.
   *
   * @param \Drupal\flowdrop_orchestration\DTO\ResolvedInterruptInterface $interrupt
   *   The interrupt to classify.
   *
   * @return bool
   *   TRUE when the interrupt was raised by the confirmation gate.
   */
  public function isGateInterrupt(ResolvedInterruptInterface $interrupt): bool;

}
