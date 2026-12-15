<?php

declare(strict_types=1);

namespace Drupal\flowdrop\Service\Tool;

/**
 * Collector of typed tool-call artifacts for a pipeline run, opt-in per run.
 *
 * A tool-consuming processor (e.g. the `ToolInvoke` node processor) collects
 * each artifact a tool call produced — via
 * {@see \Drupal\flowdrop\DTO\Tool\ToolResultWithArtifactsInterface}'s
 * `getArtifacts()` — here, keyed by the pipeline (execution) id it ran
 * under. The session write-back path drains the collected list once the
 * run completes and persists it onto the assistant message the turn
 * produced — the pipeline's own persisted job outputs are
 * exposure-dependent (a hidden port strips its value), so this in-memory
 * side channel is what makes artifact delivery independent of that.
 *
 * **Collection is opt-in.** `collect()` keeps an artifact only for a pipeline
 * id some drain owner registered first with `expect()`; anything else is
 * dropped on the floor. The container is per-process, not per-request, in a
 * queue worker or a long-running drush command, so an always-on map would
 * accumulate payloads for the life of that process on every path that never
 * drains — trigger-launched pipelines, playground direct runs, drush, and
 * `AsynchronousOrchestrator` jobs run by a queue worker. Expectation makes
 * every one of those a structural no-op instead of a leak: the only paths
 * that hold memory are the ones that also release it.
 *
 * An implementation MUST therefore:
 * - ignore `collect()` for an un-expected (or empty) pipeline id;
 * - bound what it retains per run — an artifact payload is untrusted tool
 *   output, so both a per-artifact size cap and a per-run count cap apply,
 *   with anything over the cap dropped and logged rather than kept;
 * - keep one run's entries invisible to another (a distinct pipeline id keys
 *   them apart) and never persist or serialize what it holds.
 *
 * Owners register with `expect()` before the run starts and MUST `release()`
 * in a `finally`, so nothing survives the call that opted in.
 *
 * @api
 */
interface ToolArtifactCollectorInterface {

  /**
   * Declares that a drain owner will collect artifacts for a pipeline run.
   *
   * Until this is called for a pipeline id, `collect()` for that id is a
   * no-op. Idempotent: expecting an already-expected run changes nothing
   * and never discards what it already holds.
   *
   * @param string $pipelineId
   *   The pipeline (execution) id about to run. A no-op when empty.
   */
  public function expect(string $pipelineId): void;

  /**
   * Records one artifact produced by a tool call on the given pipeline run.
   *
   * A no-op unless `expect()` registered the pipeline id first. Over-cap
   * artifacts (payload too large, or too many on one run) are dropped with
   * a warning; the retained list simply does not contain them, and carries
   * no placeholder for them.
   *
   * @param string $pipelineId
   *   The pipeline (execution) id the tool call ran under. A no-op when
   *   empty or un-expected.
   * @param array{type: string, payload: array<string, mixed>, tool_call_id: string} $artifact
   *   The artifact, with the originating tool call's id attached.
   * @param string|null $toolName
   *   The name of the tool that produced it, for diagnostics only — it
   *   names the tool in the drop warning and is never retained.
   */
  public function collect(string $pipelineId, array $artifact, ?string $toolName = NULL): void;

  /**
   * Returns and clears all artifacts collected for a pipeline run.
   *
   * Draining is destructive by design: it is the write-back path's one
   * chance to persist the list, and a second drain must not re-deliver
   * (and so re-persist) the same entries. The run stays expected after a
   * drain — a tool call that runs after it still collects — so a drain is
   * never a substitute for `release()`.
   *
   * @param string $pipelineId
   *   The pipeline (execution) id to drain.
   *
   * @return list<array{type: string, payload: array<string, mixed>, tool_call_id: string}>
   *   The collected artifacts, in collection order. Empty when none were
   *   collected (the common case — most runs call no tool that emits one).
   */
  public function drain(string $pipelineId): array;

  /**
   * Drops a run's expectation and any artifacts still held for it.
   *
   * Callers must release in a `finally` alongside drain() so a run that
   * throws before the write-back path drains it cannot leak entries for the
   * lifetime of the process. After release the pipeline id is un-expected
   * again, so a late `collect()` is ignored.
   *
   * @param string $pipelineId
   *   The pipeline (execution) id to release.
   */
  public function release(string $pipelineId): void;

}
