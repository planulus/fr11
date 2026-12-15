<?php

declare(strict_types=1);

namespace Drupal\flowdrop_job\Service;

use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\flowdrop_job\FlowDropJobInterface;

/**
 * Formats a job entity into the JSON payload the job API contract publishes.
 *
 * The union of what `JobApiController::formatJobData()` and
 * `PipelineApiController::formatJobData()` each produced before this service
 * existed (spec-registry RT-PIPE): both consumers depend downward on
 * `flowdrop_job`, so this is the single owner of the one documented shape.
 * Stateless apart from its logger — the key order below is itself part of the
 * contract, not an implementation detail, so it must not be reordered.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
final class JobPayloadFormatter {

  /**
   * Constructs the formatter.
   *
   * @param \Drupal\Core\Logger\LoggerChannelFactoryInterface $loggerFactory
   *   The logger factory, used to report metadata this service had to discard.
   */
  public function __construct(
    protected readonly LoggerChannelFactoryInterface $loggerFactory,
  ) {}

  /**
   * Formats a job entity into the job API payload.
   *
   * @param \Drupal\flowdrop_job\FlowDropJobInterface $job
   *   The job entity.
   * @param int|string|\Closure|null $pipeline_id
   *   The id of the pipeline the job was resolved from, when the caller
   *   already knows it (e.g. a pipeline-scoped list endpoint). Accepts
   *   `int|string` because entity ids do (`EntityInterface::id()`).
   *
   *   A caller that would have to *work* for the id — the single-job endpoint
   *   pays an entity query plus a pipeline load to find the owning pipeline —
   *   passes a `\Closure(): (int|string|null)` instead. It is invoked at most
   *   once, and only on the branch that actually needs it: when the job's own
   *   metadata carries no usable `pipeline_id`. The alternative would be for
   *   the caller to inspect the metadata itself to decide whether to query,
   *   which duplicates this service's narrowing rule into every consumer.
   *
   *   Either form is ignored when the metadata stamp is usable (see
   *   {@see self::resolvePipelineId()}). This service never resolves an
   *   owning pipeline itself — that stays a caller concern.
   *
   * @phpstan-param int|string|(\Closure(): (int|string|null))|null $pipeline_id
   *
   * @return array<string, mixed>
   *   The formatted job payload, in the documented key order: id, label,
   *   status, priority, node_id, pipeline_id, created_at, started, completed,
   *   execution_time_us, retry_count, max_retries, error_message, input_data,
   *   output_data, metadata, timestamp.
   */
  public function format(FlowDropJobInterface $job, int|string|\Closure|null $pipeline_id = NULL): array {
    // Get creation date.
    $created_at = $job->get('created')->value;
    $created_date = $created_at ? date('c', self::intValue($created_at)) : date('c');

    // Get started date if available.
    $started = $job->get('started')->value ?? NULL;
    $started_date = $started ? date('c', self::intValue($started)) : NULL;

    // Get completed date if available.
    $completed = $job->get('completed')->value ?? NULL;
    $completed_date = $completed ? date('c', self::intValue($completed)) : NULL;

    return [
      'id' => $job->id(),
      'label' => $job->label(),
      'status' => $job->getStatus(),
      'priority' => $job->getPriority(),
      'node_id' => $job->getNodeId(),
      'pipeline_id' => $this->resolvePipelineId($job, $pipeline_id),
      'created_at' => $created_date,
      'started' => $started_date,
      'completed' => $completed_date,
      'execution_time_us' => $this->executionTimeUs($job),
      'retry_count' => self::intValue($job->get('retry_count')->value),
      'max_retries' => self::intValue($job->get('max_retries')->value),
      'error_message' => $job->get('error_message')->value ?? NULL,
      'input_data' => $job->getInputData(),
      'output_data' => $job->getOutputData(),
      'metadata' => $job->getMetadata(),
      'timestamp' => date('c'),
    ];
  }

  /**
   * Resolves the `pipeline_id` payload value.
   *
   * Fixes F5: `getMetadataValue('pipeline_id')` reads off a JSON-decoded
   * metadata blob and is `mixed` — an externally stamped array or object must
   * not reach a payload key documented as a string. Only `int|string` is
   * honoured; anything else is discarded, not emitted, and the
   * caller-supplied id (already resolved by the caller, if at all) is used
   * instead. This service never queries for an owning pipeline itself.
   *
   * The discard is **logged**: a persisted blob is only ever written by our
   * own code, so an array, object or bool under this key means something
   * external is writing garbage into it. Discarding is the right payload
   * behaviour; discarding without a trace would mean nobody ever finds the
   * writer.
   *
   * @param \Drupal\flowdrop_job\FlowDropJobInterface $job
   *   The job entity.
   * @param int|string|\Closure|null $pipeline_id
   *   The caller-supplied pipeline id, or a closure resolving one lazily. Used
   *   only when the job metadata does not carry a usable id — a closure is
   *   therefore invoked at most once, and not at all on the stamped branch.
   *
   * @phpstan-param int|string|(\Closure(): (int|string|null))|null $pipeline_id
   *
   * @return string|null
   *   The resolved pipeline id, or NULL when neither source yields one.
   */
  private function resolvePipelineId(FlowDropJobInterface $job, int|string|\Closure|null $pipeline_id): ?string {
    $metadata_pipeline_id = $job->getMetadataValue('pipeline_id');

    if (is_int($metadata_pipeline_id) || is_string($metadata_pipeline_id)) {
      return (string) $metadata_pipeline_id;
    }

    if ($metadata_pipeline_id !== NULL) {
      $this->loggerFactory->get('flowdrop_job')->warning('Job @job carries a non-scalar `pipeline_id` in its metadata (@type); it was discarded rather than published under a key documented as a string. Something outside FlowDrop is writing to the job metadata blob.', [
        '@job' => (string) ($job->id() ?? 'unsaved'),
        '@type' => get_debug_type($metadata_pipeline_id),
      ]);
    }

    if ($pipeline_id instanceof \Closure) {
      $pipeline_id = ($pipeline_id)();
    }

    return $pipeline_id === NULL ? NULL : (string) $pipeline_id;
  }

  /**
   * Resolves a job's execution time in microseconds.
   *
   * Prefers the precise `execution_time_us` the orchestrators stamp into job
   * metadata; falls back to the second-granularity started/completed
   * timestamps for jobs that predate the metadata stamp.
   *
   * Public because this exact number is published under `execution_time_us`
   * by two different payloads: the `jobs[]` entries this service formats, and
   * `PipelineApiController::resolveNodeStatus()`'s `node_statuses[*]` entries,
   * which resolve it for a *different* job (the most recent one that actually
   * started). Those two payloads are read side by side by the same consumer,
   * so they have to be the same arithmetic — a second copy that learns to read
   * one more metadata key would make them disagree numerically while every
   * key-set contract test stayed green. One implementation, two callers.
   *
   * @param \Drupal\flowdrop_job\FlowDropJobInterface $job
   *   The job entity.
   *
   * @return int|null
   *   Execution time in microseconds, or NULL when the job never completed.
   */
  public function executionTimeUs(FlowDropJobInterface $job): ?int {
    $metadata_us = $job->getMetadataValue('execution_time_us');
    if (is_numeric($metadata_us)) {
      return (int) $metadata_us;
    }

    $started = $job->get('started')->value ? self::intValue($job->get('started')->value) : NULL;
    $completed = $job->get('completed')->value ? self::intValue($job->get('completed')->value) : NULL;
    return ($started !== NULL && $completed !== NULL) ? ($completed - $started) * 1000000 : NULL;
  }

  /**
   * Narrows a raw field value to an int.
   *
   * Reproduces the pre-level-9 `(int) ($value ?? 0)` reads on numeric field
   * values; non-numeric garbage narrows to 0 (which `(int)` produced for
   * non-numeric strings too). The payload keys built from this are part of
   * the polling contract (spec-registry RT-PIPE-*) — shapes documented as
   * produced, not reshaped.
   *
   * @param mixed $value
   *   The raw field value.
   *
   * @return int
   *   The narrowed integer.
   */
  private static function intValue(mixed $value): int {
    if (is_bool($value)) {
      return (int) $value;
    }
    return is_numeric($value) ? (int) $value : 0;
  }

}
