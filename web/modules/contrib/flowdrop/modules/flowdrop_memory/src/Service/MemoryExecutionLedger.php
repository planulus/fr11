<?php

declare(strict_types=1);

namespace Drupal\flowdrop_memory\Service;

use Drupal\flowdrop\Service\Tool\ExecutionLedgerInterface;

/**
 * Persisted, pipeline-scoped implementation of the tool at-most-once ledger.
 *
 * Overrides `flowdrop.execution_ledger` (core's always-allowing {@see
 * \Drupal\flowdrop\Service\Tool\NullExecutionLedger}) once this module is
 * enabled, the same override shape `flowdrop_ai_provider` uses for
 * `flowdrop.chat_reasoner`. Storage is the PIPELINE scope on the `entity`
 * backend: `pipeline` = one console turn, so the ledger survives a
 * pause/resume of the same run (the retry/loop-clone case this guards
 * against) while a genuinely new turn always starts empty.
 *
 * Each claim stores the call's result (`content` + `success`), not a bare
 * flag, so a suppressed repeat can re-emit the identical tool-role message —
 * see {@see ExecutionLedgerInterface} for why a paused-mid-batch resume
 * depends on that.
 *
 * One memory record PER CLAIM (`invoked_tool_calls:<tool_call_id>`), not one
 * array per run: a claim is a single O(1) write with no read-modify-write of
 * shared state, so two node executions claiming different ids in the same
 * pipeline cannot lose each other's updates — the at-most-once guarantee
 * holds without assuming the stategraph never schedules nodes concurrently —
 * and a lookup reads one record, not the whole run's history.
 *
 * @internal
 */
final class MemoryExecutionLedger implements ExecutionLedgerInterface {

  /**
   * Memory scope of the per-run execution ledger.
   */
  private const SCOPE = 'pipeline';

  /**
   * Memory key prefix a claim is stored under, within the scope id.
   */
  private const KEY_PREFIX = 'invoked_tool_calls:';

  /**
   * Memory backend: persisted, so a pause/resume still sees it.
   */
  private const BACKEND = 'entity';

  /**
   * Ledger lifetime in seconds: 30 days.
   *
   * The whole reason this ledger persists is a run paused for HITL approval,
   * and an approval routinely arrives days later (a Friday request answered
   * on Monday). Expiry silently reopens duplicate execution on a late
   * approval — exactly the failure the ledger exists to prevent — so err
   * long: a run's ledger is tiny, and 30 days outlives any plausible
   * approval latency.
   */
  private const TTL = 2592000;

  public function __construct(
    private readonly MemoryManager $memoryManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getExecuted(string $scopeId, string $toolCallId): ?array {
    if ($scopeId === '' || $toolCallId === '') {
      return NULL;
    }
    // A record that does not match the stored shape is treated as absent
    // rather than guessed at — the shape never shipped in a tagged release,
    // so there is nothing to migrate.
    $record = $this->memoryManager->get(self::SCOPE, $scopeId, self::KEY_PREFIX . $toolCallId, NULL, self::BACKEND);
    if (!is_array($record) || !is_string($record['content'] ?? NULL)) {
      return NULL;
    }
    return [
      'content' => $record['content'],
      'success' => (bool) ($record['success'] ?? FALSE),
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function markExecuted(string $scopeId, string $toolCallId, string $content, bool $success): void {
    if ($scopeId === '' || $toolCallId === '') {
      return;
    }
    $this->memoryManager->set(
      self::SCOPE,
      $scopeId,
      self::KEY_PREFIX . $toolCallId,
      ['content' => $content, 'success' => $success],
      self::TTL,
      self::BACKEND,
    );
  }

}
