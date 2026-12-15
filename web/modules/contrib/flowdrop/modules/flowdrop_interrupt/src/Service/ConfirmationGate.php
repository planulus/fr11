<?php

declare(strict_types=1);

namespace Drupal\flowdrop_interrupt\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\flowdrop_interrupt\Entity\FlowDropInterruptInterface;
use Drupal\flowdrop_interrupt\Enum\InterruptStatus;
use Drupal\flowdrop_interrupt\Enum\InterruptType;
use Drupal\flowdrop_interrupt\Exception\InterruptRequiredException;
use Drupal\flowdrop_interrupt\Message\HitlInterruptMessage;
use Drupal\flowdrop_orchestration\DTO\ResolvedInterruptInterface;
use Drupal\flowdrop_orchestration\Exception\ConfirmationDeclinedException;
use Drupal\flowdrop_orchestration\Gate\ConfirmationGateInterface;
use Drupal\flowdrop_orchestration\Gate\ConfirmationGateRequest;
use Drupal\user\EntityOwnerInterface;

/**
 * The consent store behind the runtime confirmation gate.
 *
 * Gate interrupts are ordinary SchemaForm HITL interrupts — the same boolean
 * `presentation: confirmation` schema ConfirmationNode emits, so the inbox
 * and fdnpm render them with zero new UI. What makes them a distinct flavor
 * is the marker under {@see self::CONTEXT_KEY} in the entity's context
 * payload: it carries the args-hash consent binds to and the consumed-once
 * bookkeeping, and it is what {@see self::isGateInterrupt()} classifies on
 * so resume routing never hands a gate interrupt to a processor's own
 * resume() hook.
 *
 * The context payload is written and read only by this service — the
 * framework rule that context is never a lookup key holds: interrupts are
 * located by the real job_id/node_id columns, and context is only inspected
 * afterwards.
 *
 * Consent protocol (per D2 of the design record):
 * - hash(node_id, canonicalized resolved args) binds a resolution to one
 *   exact call. Canonicalization sorts keys recursively; internal keys were
 *   already excluded by the runtime when it built the request.
 * - Confirmed + hash match: consumed exactly once, execution proceeds. The
 *   consumed marker survives on the entity, so a second entry — e.g. the
 *   next iteration of an agent loop re-issuing the same call — re-asks
 *   instead of silently reusing the approval.
 * - Declined / cancelled / expired: consumed, then the decline exception.
 * - Hash mismatch or no consent: pause (fail closed, re-ask).
 *
 * The check-consume sequence is lock-guarded per (job, node): two workers
 * entering concurrently for the same call could otherwise both read an
 * unconsumed consent and each authorize a side effect with one approval.
 * The loser of the lock pauses on whatever the winner left behind —
 * contention is not "no consent", so it never mints a duplicate question.
 *
 * @internal
 */
final class ConfirmationGate implements ConfirmationGateInterface {

  /**
   * The context key marking an interrupt as a gate interrupt.
   */
  public const CONTEXT_KEY = 'confirmation_gate';

  /**
   * Maximum length of the rendered args summary in the operator prompt.
   */
  private const SUMMARY_MAX_LENGTH = 600;

  /**
   * Fallback for `gate_expiry` when the config key is absent.
   *
   * 72 hours, matching config/install — deliberately below the cleanup
   * sweep's `cleanup_max_age` (7 days), so an expired gate interrupt's
   * pipeline cancellation is processed before cleanup could delete the row.
   * Sites updated from a pre-expiry release won't have the key until they
   * re-import config.
   */
  private const GATE_EXPIRY_FALLBACK = 259200;

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly LockBackendInterface $lock,
    private readonly ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function enforce(ConfirmationGateRequest $request): void {
    $hash = $this->hashArgs($request->nodeId, $request->consentArgs);

    // Without a job there is nothing to correlate consent against — the
    // gate always asks fresh (fail closed), and with no consent row to
    // consume there is no race to guard, so no lock either.
    if ($request->jobId === NULL) {
      $this->raise($request, $hash);
    }

    // The check-consume sequence must be atomic per call site. The consume
    // itself is fast (a couple of entity operations), so one short wait
    // covers a live lock holder; anything longer means the holder is stuck
    // and the run pauses rather than stalling a queue worker.
    $lockName = "flowdrop_interrupt_gate_{$request->jobId}_{$request->nodeId}";
    if (!$this->lock->acquire($lockName, 30)) {
      $this->lock->wait($lockName, 5);
      if (!$this->lock->acquire($lockName, 30)) {
        $this->pauseContended($request, $hash);
      }
    }

    try {
      $this->checkConsume($request, $hash);
    }
    finally {
      $this->lock->release($lockName);
    }
  }

  /**
   * Runs the consent table for one entry. Callers hold the gate lock.
   *
   * @param \Drupal\flowdrop_orchestration\Gate\ConfirmationGateRequest $request
   *   The execution being gated.
   * @param string $hash
   *   The consent hash for this call.
   */
  private function checkConsume(ConfirmationGateRequest $request, string $hash): void {
    $latest = $this->loadLatestGateInterrupt($request->jobId, $request->nodeId);

    if ($latest !== NULL && !$this->isConsumed($latest) && $this->argsHashOf($latest) === $hash) {
      // Still waiting on the operator: re-enter the same pause rather than
      // duplicating the question (idempotent under resume races). The
      // entity shape means the catch-side subscriber only stamps fields —
      // no second entity is persisted.
      if ($latest->isPending() && !$latest->isExpired()) {
        throw new InterruptRequiredException(
          $latest,
          [],
          'Execution paused for operator confirmation',
        );
      }

      // A terminal decision for exactly this call: consume it once,
      // whatever the verdict — approval must not leak into later entries,
      // and a decline must not re-fire either.
      $this->markConsumed($latest);
      if ($latest->isResolved() && $this->isConfirmedResponse($latest->getResponseData())) {
        return;
      }
      throw $this->buildDeclined($request, $latest);
    }

    // No consent for this exact call (none recorded, already consumed, or
    // the args drifted from what the operator saw). A stale pending
    // question for different args is withdrawn so the inbox never shows two
    // open questions for one call site.
    if ($latest !== NULL && $latest->isPending() && $this->argsHashOf($latest) !== $hash) {
      $latest->cancel();
      $latest->save();
    }
    $this->raise($request, $hash);
  }

  /**
   * Pauses a contended entry without duplicating the winner's question.
   *
   * Contention is not "no consent": the lock holder is mid-consume on the
   * same (job, node) question, and raising here would mint a second pending
   * interrupt for one decision — an orphan in the inbox once the winner's
   * copy is resolved. The loser pauses on whatever the winner left behind
   * and re-reads the settled state when the run re-enters.
   *
   * @param \Drupal\flowdrop_orchestration\Gate\ConfirmationGateRequest $request
   *   The execution being gated.
   * @param string $hash
   *   The consent hash for this call.
   *
   * @throws \Drupal\flowdrop_interrupt\Exception\InterruptRequiredException
   *   Always.
   */
  private function pauseContended(ConfirmationGateRequest $request, string $hash): never {
    $latest = $this->loadLatestGateInterrupt($request->jobId, $request->nodeId);
    if ($latest !== NULL) {
      throw new InterruptRequiredException(
        $latest,
        [],
        'Execution paused for operator confirmation',
      );
    }
    // Nothing is persisted yet — the stuck holder never raised its question,
    // so there is no duplicate to mint and the run still needs an operator:
    // ask (the pathological sub-case of a holder stuck pre-raise).
    $this->raise($request, $hash);
  }

  /**
   * {@inheritdoc}
   */
  public function isGateInterrupt(ResolvedInterruptInterface $interrupt): bool {
    return $interrupt instanceof FlowDropInterruptInterface
      && isset($interrupt->getContext()[self::CONTEXT_KEY]);
  }

  /**
   * Computes the consent hash binding a resolution to one exact call.
   *
   * Deterministic by construction: keys are sorted recursively and encoded
   * with a stable scalar encoding, so two semantically identical arg sets
   * always collide and anything else never reuses a consent.
   *
   * @param string $nodeId
   *   The node instance ID.
   * @param array<string, mixed> $args
   *   The resolved semantic arguments (internal keys already excluded).
   *
   * @return string
   *   The sha256 hex hash.
   */
  public function hashArgs(string $nodeId, array $args): string {
    return hash('sha256', $nodeId . ':' . $this->canonicalize($args));
  }

  /**
   * Encodes a value deterministically (recursively sorted keys).
   */
  private function canonicalize(mixed $value): string {
    if (is_array($value)) {
      ksort($value);
      $parts = [];
      foreach ($value as $key => $item) {
        $parts[] = json_encode((string) $key) . ':' . $this->canonicalize($item);
      }
      return '{' . implode(',', $parts) . '}';
    }
    if (is_float($value) && $value === floor($value) && is_finite($value)) {
      // 1.0 and 1 must hash identically: json round-trips through storage
      // do not preserve the distinction, and a resume must not re-ask
      // because a float lost its ".0".
      return json_encode((int) $value) ?: 'null';
    }
    return json_encode($value) ?: 'null';
  }

  /**
   * Pauses the run with a fresh gate interrupt for this exact call.
   *
   * The interrupt carries the configured `gate_expiry` TTL, so an
   * unattended question cannot hold a run open forever: once the cron
   * sweeper expires it, the reaper cancels the owning pipeline (terminal,
   * announced), and an interrupt found already expired on re-entry takes
   * the decline path instead.
   *
   * The question is assigned to the execution initiator (the job owner)
   * rather than to whoever's context persists it — a queue worker runs as
   * uid 0, and an interrupt owned by uid 0 matches no `*_own` permission.
   * A run with no initiator (cron, webhook, anonymous trigger) stays
   * unassigned and surfaces through the inbox's resolve-any fallback.
   *
   * @param \Drupal\flowdrop_orchestration\Gate\ConfirmationGateRequest $request
   *   The execution being gated.
   * @param string $hash
   *   The consent hash for this call.
   *
   * @throws \Drupal\flowdrop_interrupt\Exception\InterruptRequiredException
   *   Always.
   */
  private function raise(ConfirmationGateRequest $request, string $hash): never {
    $message = sprintf(
      "'%s' (%s) performs an external action. Approve?",
      $request->nodeLabel !== '' ? $request->nodeLabel : $request->nodeId,
      $request->nodeTypeLabel,
    );
    $summary = $this->renderSummary($request->promptArgs);
    if ($summary !== '') {
      $message .= "\n\n" . $summary;
    }

    throw new InterruptRequiredException(new HitlInterruptMessage(
      type: InterruptType::SchemaForm,
      message: $message,
      schema: [
        'type' => 'boolean',
        'presentation' => 'confirmation',
        'confirmLabel' => 'Approve',
        'declineLabel' => 'Decline',
      ],
      expiresIn: $this->gateExpiry(),
      assignedToUid: $this->initiatorUid($request->jobId),
      context: [
        self::CONTEXT_KEY => [
          'args_hash' => $hash,
          'consumed_at' => NULL,
        ],
      ],
    ), [], 'Execution paused for operator confirmation');
  }

  /**
   * Resolves the execution initiator a fresh gate question is assigned to.
   *
   * Jobs are created in the launching user's context (the request that
   * started the run), so the job owner is what the pipeline carries as
   * "who started this". Background origins with no initiator create jobs
   * as uid 0 — those return NULL and the interrupt persists unassigned.
   *
   * @param int|null $jobId
   *   The executing job's entity ID, or NULL on stateless paths.
   *
   * @return int|null
   *   The initiator's uid, or NULL when the run has none.
   */
  private function initiatorUid(?int $jobId): ?int {
    if ($jobId === NULL) {
      return NULL;
    }
    $job = $this->entityTypeManager->getStorage('flowdrop_job')->load($jobId);
    if (!$job instanceof EntityOwnerInterface) {
      return NULL;
    }
    $uid = (int) $job->getOwnerId();
    return $uid > 0 ? $uid : NULL;
  }

  /**
   * Renders the resolved-args summary shown to the operator, truncated.
   *
   * @param array<string, mixed> $promptArgs
   *   The display-safe argument subset (the runtime applied the same
   *   ceiling as what a model may see before building the request).
   */
  private function renderSummary(array $promptArgs): string {
    if ($promptArgs === []) {
      return '';
    }
    $rendered = json_encode($promptArgs, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if (!is_string($rendered)) {
      return '';
    }
    if (mb_strlen($rendered) > self::SUMMARY_MAX_LENGTH) {
      $rendered = mb_substr($rendered, 0, self::SUMMARY_MAX_LENGTH) . '…';
    }
    return 'Arguments: ' . $rendered;
  }

  /**
   * Reads the TTL stamped on fresh gate interrupts, in seconds.
   *
   * A non-positive configured value disables the expiry (nothing is
   * stamped), matching the factory's TTL handling.
   */
  private function gateExpiry(): int {
    $configured = $this->configFactory->get('flowdrop_interrupt.settings')
      ->get('gate_expiry');
    return is_numeric($configured) ? (int) $configured : self::GATE_EXPIRY_FALLBACK;
  }

  /**
   * Loads the newest gate interrupt recorded for (job, node), if any.
   *
   * Older gate interrupts for the same call site are already-consumed
   * history; only the latest one is the current question. Without a job
   * there is nothing to correlate against — consent cannot be consumed on
   * stateless paths, so the gate always re-asks there (fail closed).
   *
   * The gate-flavor condition lives IN the query: a range-1 lookup without
   * it would return a non-gate interrupt whenever one is newer for the same
   * (job, node) — the gate would see nothing and re-ask spuriously.
   */
  private function loadLatestGateInterrupt(?int $jobId, string $nodeId): ?FlowDropInterruptInterface {
    if ($jobId === NULL) {
      return NULL;
    }
    $storage = $this->entityTypeManager->getStorage('flowdrop_interrupt');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('job_id', $jobId)
      ->condition('node_id', $nodeId)
      ->condition('context', '"' . self::CONTEXT_KEY . '"', 'CONTAINS')
      ->sort('id', 'DESC')
      ->range(0, 1)
      ->execute();
    if ($ids === []) {
      return NULL;
    }
    // The consume decision must be made against current storage, not the
    // static cache: enforce() holds the gate lock, and a copy cached before
    // acquisition would defeat it (another worker may have consumed since).
    $id = (string) reset($ids);
    $storage->resetCache([$id]);
    $fresh = $storage->load($id);
    return $fresh instanceof FlowDropInterruptInterface
      && isset($fresh->getContext()[self::CONTEXT_KEY]) ? $fresh : NULL;
  }

  /**
   * Reads the consent hash recorded on a gate interrupt.
   */
  private function argsHashOf(FlowDropInterruptInterface $interrupt): string {
    $marker = $interrupt->getContext()[self::CONTEXT_KEY] ?? [];
    if (!is_array($marker)) {
      return '';
    }
    $hash = $marker['args_hash'] ?? '';
    return is_scalar($hash) ? (string) $hash : '';
  }

  /**
   * Whether a gate interrupt's resolution has already been consumed.
   */
  private function isConsumed(FlowDropInterruptInterface $interrupt): bool {
    $marker = $interrupt->getContext()[self::CONTEXT_KEY] ?? [];
    return is_array($marker) && ($marker['consumed_at'] ?? NULL) !== NULL;
  }

  /**
   * Stamps the consumed-once marker on a gate interrupt.
   */
  private function markConsumed(FlowDropInterruptInterface $interrupt): void {
    $context = $interrupt->getContext();
    $marker = is_array($context[self::CONTEXT_KEY] ?? NULL) ? $context[self::CONTEXT_KEY] : [];
    $marker['consumed_at'] = time();
    $context[self::CONTEXT_KEY] = $marker;
    $interrupt->setContext($context);
    $interrupt->save();
  }

  /**
   * Coerces a resolution's response data to the confirmed verdict.
   *
   * Same coercion as ConfirmationNode::resume(): anything that is not an
   * explicit affirmative is a decline — the safe direction for a consent
   * gate.
   */
  private function isConfirmedResponse(mixed $responseData): bool {
    if (is_bool($responseData)) {
      return $responseData;
    }
    if (is_string($responseData)) {
      return strtolower($responseData) === 'true' || $responseData === '1';
    }
    if (is_array($responseData) && isset($responseData['value'])) {
      $value = $responseData['value'];
      return $value === TRUE || $value === 'true' || $value === '1';
    }
    return FALSE;
  }

  /**
   * Builds the decline verdict for a terminal, non-confirmed consent.
   */
  private function buildDeclined(ConfirmationGateRequest $request, FlowDropInterruptInterface $interrupt): ConfirmationDeclinedException {
    $reason = match ($interrupt->getStatus()) {
      InterruptStatus::Cancelled => 'cancelled',
      InterruptStatus::Expired => 'expired',
      default => $interrupt->isExpired() ? 'expired' : 'declined',
    };
    $label = $request->nodeLabel !== '' ? $request->nodeLabel : $request->nodeId;
    $message = match ($reason) {
      'declined' => sprintf("Operator declined this action: '%s' was not approved.", $label),
      'cancelled' => sprintf("Confirmation for '%s' was cancelled; the action did not run.", $label),
      'expired' => sprintf("Confirmation for '%s' expired without a decision; the action did not run.", $label),
    };
    return new ConfirmationDeclinedException(
      $message,
      $interrupt->getInterruptId(),
      $interrupt->getResolvedBy(),
      $interrupt->getResolvedAt(),
      $reason,
    );
  }

}
