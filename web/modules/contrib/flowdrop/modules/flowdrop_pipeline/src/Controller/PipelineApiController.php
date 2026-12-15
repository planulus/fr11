<?php

declare(strict_types=1);

namespace Drupal\flowdrop_pipeline\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\flowdrop\Controller\Api\ApiErrorCode;
use Drupal\flowdrop\Controller\Api\ApiResponseTrait;
use Drupal\flowdrop_job\Constants\JobStatus;
use Drupal\flowdrop_job\Service\JobPayloadFormatter;
use Drupal\flowdrop_pipeline\Constants\ExecutionContextKeys;
use Drupal\flowdrop_pipeline\Constants\PausedReason;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * API Controller for FlowDrop Pipeline operations.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
final class PipelineApiController extends ControllerBase {

  use ApiResponseTrait;

  /**
   * The served top-level execution-context keys, once altered.
   *
   * @var list<string>|null
   */
  private ?array $publishedContextKeys = NULL;

  public function __construct(
    private readonly JobPayloadFormatter $jobPayloadFormatter,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get(JobPayloadFormatter::class),
    );
  }

  /**
   * Get pipelines for a workflow.
   *
   * Without query parameters every run is listed, in id order, as it always
   * was. `?limit=N` (1-100) turns the list into a page, NEWEST FIRST (created
   * then id, descending), with `?offset=M` to skip M runs: each entry carries
   * its jobs and data, so a client that lists runs asks for a page.
   *
   * @param string $workflow_id
   *   The workflow ID.
   * @param \Symfony\Component\HttpFoundation\Request|null $request
   *   The request, for the optional `limit` / `offset` parameters.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   JSON response with pipelines data.
   */
  public function getWorkflowPipelines(string $workflow_id, ?Request $request = NULL): JsonResponse {
    try {
      // Load workflow entity.
      $workflow_storage = $this->entityTypeManager()->getStorage('flowdrop_workflow');
      $workflow = $workflow_storage->load($workflow_id);

      if (!$workflow) {
        return $this->errorResponse("Workflow with ID {$workflow_id} does not exist.", Response::HTTP_NOT_FOUND, ApiErrorCode::NOT_FOUND);
      }

      // Load pipelines for this workflow.
      $pipeline_storage = $this->entityTypeManager()->getStorage('flowdrop_pipeline');
      $query = $pipeline_storage->getQuery()
        ->condition('workflow_id', $workflow_id)
        ->accessCheck(TRUE);
      $limit = self::pageParameter($request, 'limit');
      if ($limit !== NULL && $limit > 0) {
        $query->sort('created', 'DESC')
          ->sort('id', 'DESC')
          ->range(self::pageParameter($request, 'offset') ?? 0, min($limit, 100));
      }
      $pipeline_ids = $query->execute();

      $pipelines = [];
      if (!empty($pipeline_ids)) {
        $pipeline_entities = $pipeline_storage->loadMultiple($pipeline_ids);
        foreach ($pipeline_entities as $pipeline) {
          if (!$pipeline instanceof FlowDropPipelineInterface) {
            continue;
          }
          $pipelines[] = $this->formatPipelineData($pipeline);
        }
      }

      return $this->successResponse([
        'workflow_id' => $workflow_id,
        'workflow_name' => $workflow->label(),
        'pipelines' => $pipelines,
        'count' => count($pipelines),
      ]);

    }
    catch (\Exception $e) {
      $this->getLogger('flowdrop_pipeline')->error('Error fetching workflow pipelines: @message', [
        '@message' => $e->getMessage(),
      ]);

      return $this->errorResponse('Failed to fetch pipelines for workflow.', Response::HTTP_INTERNAL_SERVER_ERROR, ApiErrorCode::INTERNAL_ERROR);
    }
  }

  /**
   * Get a specific pipeline.
   *
   * @param string $pipeline_id
   *   The pipeline ID.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   JSON response with pipeline data.
   */
  public function getPipeline(string $pipeline_id): JsonResponse {
    try {
      $pipeline_storage = $this->entityTypeManager()->getStorage('flowdrop_pipeline');
      $pipeline = $pipeline_storage->load($pipeline_id);

      if (!$pipeline instanceof FlowDropPipelineInterface) {
        return $this->errorResponse("Pipeline with ID {$pipeline_id} does not exist.", Response::HTTP_NOT_FOUND, ApiErrorCode::NOT_FOUND);
      }

      if (!$pipeline->access('view')) {
        return $this->errorResponse('Access denied', Response::HTTP_FORBIDDEN, ApiErrorCode::ACCESS_DENIED);
      }

      return $this->successResponse($this->formatPipelineData($pipeline));

    }
    catch (\Exception $e) {
      $this->getLogger('flowdrop_pipeline')->error('Error fetching pipeline: @message', [
        '@message' => $e->getMessage(),
      ]);

      return $this->errorResponse('Failed to fetch pipeline.', Response::HTTP_INTERNAL_SERVER_ERROR, ApiErrorCode::INTERNAL_ERROR);
    }
  }

  /**
   * Get pipeline execution status (lightweight, poll-friendly).
   *
   * Returns only the lifecycle status, key timestamps, and the pending
   * interrupt (if any) — deliberately omits the jobs payload that
   * `getPipeline()` includes. Clients polling at sub-second intervals
   * should hit this endpoint; fetch the full pipeline (`getPipeline()`)
   * on completion or when opening a detail view.
   *
   * @param string $pipeline_id
   *   The pipeline ID.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   JSON response with pipeline status data.
   */
  public function getPipelineStatus(string $pipeline_id): JsonResponse {
    try {
      $pipeline_storage = $this->entityTypeManager()->getStorage('flowdrop_pipeline');
      $pipeline = $pipeline_storage->load($pipeline_id);

      if (!$pipeline instanceof FlowDropPipelineInterface) {
        return $this->errorResponse("Pipeline with ID {$pipeline_id} does not exist.", Response::HTTP_NOT_FOUND, ApiErrorCode::NOT_FOUND);
      }

      if (!$pipeline->access('view')) {
        return $this->errorResponse('Access denied', Response::HTTP_FORBIDDEN, ApiErrorCode::ACCESS_DENIED);
      }

      $created = $pipeline->get('created')->value;
      $completed = $pipeline->get('completed')->value ?? NULL;

      // Surface the pending interrupt so a client seeing status='paused'
      // can resolve it without a second roundtrip to the interrupt API.
      // Null when no HITL is pending — the common case for in-flight runs.
      // NOTE: stamped only by the playground HITL path, so a budget pause
      // carries NULL here — clients key "continue" affordances on
      // status='paused' + pausedReason instead.
      $pendingInterrupt = NULL;
      $interruptId = $pipeline->getPendingInterruptId();
      if ($interruptId !== NULL && $interruptId !== '') {
        $pendingInterrupt = [
          'id' => $interruptId,
          'type' => $pipeline->getPendingInterruptType(),
        ];
      }

      return $this->successResponse([
        'id' => $pipeline->id(),
        'status' => $pipeline->getStatus(),
        'createdAt' => $created ? date('c', self::intValue($created)) : NULL,
        'lastExecuted' => $completed ? date('c', self::intValue($completed)) : NULL,
        'pendingInterrupt' => $pendingInterrupt,
        // Why the run is paused when an execution budget stopped it
        // ('time_budget' / 'max_iterations'); NULL otherwise. Resumable
        // via POST /api/flowdrop/pipeline/{id}/resume.
        'pausedReason' => $pipeline->getExecutionContext()[PausedReason::CONTEXT_KEY] ?? NULL,
      ]);

    }
    catch (\Exception $e) {
      $this->getLogger('flowdrop_pipeline')->error('Error fetching pipeline status: @message', [
        '@message' => $e->getMessage(),
      ]);

      return $this->errorResponse('Failed to fetch pipeline status.', Response::HTTP_INTERNAL_SERVER_ERROR, ApiErrorCode::INTERNAL_ERROR);
    }
  }

  /**
   * Get pipeline execution logs.
   *
   * @param string $pipeline_id
   *   The pipeline ID.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   JSON response with pipeline logs.
   */
  public function getPipelineLogs(string $pipeline_id): JsonResponse {
    try {
      $pipeline_storage = $this->entityTypeManager()->getStorage('flowdrop_pipeline');
      $pipeline = $pipeline_storage->load($pipeline_id);

      if (!$pipeline instanceof FlowDropPipelineInterface) {
        return $this->errorResponse("Pipeline with ID {$pipeline_id} does not exist.", Response::HTTP_NOT_FOUND, ApiErrorCode::NOT_FOUND);
      }

      if (!$pipeline->access('view')) {
        return $this->errorResponse('Access denied', Response::HTTP_FORBIDDEN, ApiErrorCode::ACCESS_DENIED);
      }

      return $this->successResponse($this->buildLogsResponse($pipeline_id, $pipeline));

    }
    catch (\Exception $e) {
      $this->getLogger('flowdrop_pipeline')->error('Error fetching pipeline logs: @message', [
        '@message' => $e->getMessage(),
      ]);

      return $this->errorResponse('Failed to fetch pipeline logs.', Response::HTTP_INTERNAL_SERVER_ERROR, ApiErrorCode::INTERNAL_ERROR);
    }
  }

  /**
   * Reads a non-negative integer paging parameter.
   *
   * @param \Symfony\Component\HttpFoundation\Request|null $request
   *   The request, if any.
   * @param string $name
   *   The query parameter.
   *
   * @return int|null
   *   The value, or NULL when absent or not a plain non-negative integer.
   */
  private static function pageParameter(?Request $request, string $name): ?int {
    $value = $request?->query->get($name);
    return is_string($value) && ctype_digit($value) ? (int) $value : NULL;
  }

  /**
   * Format pipeline data for API response.
   *
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface $pipeline
   *   The pipeline entity.
   *
   * @return array<string, mixed>
   *   Formatted pipeline data.
   */
  protected function formatPipelineData(FlowDropPipelineInterface $pipeline): array {
    // Get creation date. A substituted stamp is indistinguishable from a
    // real one, so a missing `created` publishes NULL here, same as the
    // lightweight status document.
    $created_at = $pipeline->get('created')->value;
    $created_date = $created_at ? date('c', self::intValue($created_at)) : NULL;

    // Get completed date if available (this is the closest to "last executed")
    $completed = $pipeline->get('completed')->value ?? NULL;
    $last_executed_date = $completed ? date('c', self::intValue($completed)) : NULL;

    // Get associated jobs for this pipeline.
    $jobs_data = $this->getPipelineJobs((string) $pipeline->id());

    // Calculate execution count from jobs.
    $execution_count = count($jobs_data['jobs']);

    return [
      'id' => $pipeline->id(),
      'name' => $pipeline->label(),
      'description' => $pipeline->get('description')->value ?? '',
      'status' => $pipeline->getStatus(),
      'createdAt' => $created_date,
      'lastExecuted' => $last_executed_date,
      'executionCount' => (int) $execution_count,
      'execution_data' => [
        'input' => $pipeline->getInputData(),
        'output' => $pipeline->getOutputData(),
        'context' => $this->publicExecutionContext($pipeline->getExecutionContext()),
      ],
      'node_statuses' => $jobs_data['node_statuses'],
      'jobs' => $jobs_data['jobs'],
      'job_status_summary' => $jobs_data['status_summary'],
      'timestamp' => date('c'),
    ];
  }

  /**
   * The execution context as published: allow-listed keys only.
   *
   * `execution_data.context` used to forward the stored context verbatim, so
   * every key an orchestrator parked on the pipeline became consumer-facing
   * the moment it was written. The served set is now declared in
   * {@see ExecutionContextKeys::PUBLISHED}, as extended by other modules
   * through `hook_flowdrop_pipeline_published_context_keys_alter()`; an
   * unlisted key — an engine internal such as `loop_map`, or a key nobody
   * has classified yet — is dropped here, and `playground` and
   * `stategraph_config` are narrowed to the nested keys in
   * {@see ExecutionContextKeys::PUBLISHED_NESTED} (PIPE-8).
   *
   * @param array<string, mixed> $context
   *   The stored execution context.
   *
   * @return array<string, mixed>
   *   The context as served.
   */
  private function publicExecutionContext(array $context): array {
    return ExecutionContextKeys::publish($context, $this->publishedContextKeys());
  }

  /**
   * The top-level execution-context keys served, after other modules' say.
   *
   * @return list<string>
   *   {@see ExecutionContextKeys::PUBLISHED}, altered by
   *   `hook_flowdrop_pipeline_published_context_keys_alter()`.
   */
  private function publishedContextKeys(): array {
    if ($this->publishedContextKeys === NULL) {
      $keys = ExecutionContextKeys::PUBLISHED;
      $this->moduleHandler()->alter('flowdrop_pipeline_published_context_keys', $keys);
      // An implementation may hand back anything; keep the string keys.
      $published = [];
      foreach (is_array($keys) ? $keys : [] as $key) {
        if (is_string($key)) {
          $published[] = $key;
        }
      }
      $this->publishedContextKeys = $published;
    }
    return $this->publishedContextKeys;
  }

  /**
   * Get jobs for a specific pipeline.
   *
   * @param string $pipeline_id
   *   The pipeline ID.
   *
   * @return array{jobs: list<array<string, mixed>>, node_statuses: array<string, array<string, mixed>>, status_summary: array<string, int>}
   *   Array containing jobs, node_statuses, and status_summary. The keys and
   *   their spelling are part of the RT-PIPE polling contract consumed by
   *   fdnpm — the shape is documented here, never reshaped.
   */
  protected function getPipelineJobs(string $pipeline_id): array {
    try {
      // Load the pipeline entity to get its jobs directly.
      $pipeline_storage = $this->entityTypeManager()->getStorage('flowdrop_pipeline');
      $pipeline = $pipeline_storage->load($pipeline_id);

      if (!$pipeline instanceof FlowDropPipelineInterface) {
        return $this->emptyJobsData();
      }

      // Get jobs directly from the pipeline entity.
      $pipeline_jobs = $pipeline->getJobs();

      $jobs = [];
      $statusSummary = JobStatus::emptySummary();
      $nodeStatuses = [];
      $jobsByNode = [];
      $unknownStatuses = [];

      foreach ($pipeline_jobs as $job) {
        $status = $job->getStatus();
        $statusSummary['total']++;
        // Count into the known vocabulary only: a persisted value outside the
        // enum must not invent a key in the payload (nor raise a warning by
        // incrementing an undefined one).
        if (JobStatus::tryFrom($status) !== NULL) {
          $statusSummary[$status]++;
        }
        else {
          $unknownStatuses[$status] = TRUE;
        }

        // Group jobs per node; loop iterations create multiple jobs for the
        // same node, so the representative status is resolved afterwards.
        $nodeId = $job->getNodeId();
        if ($nodeId) {
          $jobsByNode[$nodeId][] = $job;
        }

        // Format job data. The pipeline is in hand here, so its id is
        // handed to the formatter rather than left to a lookup.
        $jobs[] = $this->jobPayloadFormatter->format($job, $pipeline_id);
      }

      if ($unknownStatuses !== []) {
        $this->getLogger('flowdrop_pipeline')->warning('Pipeline @pipeline has jobs with status values outside the job status vocabulary: @statuses. They are excluded from the status summary counts.', [
          '@pipeline' => $pipeline_id,
          '@statuses' => implode(', ', array_keys($unknownStatuses)),
        ]);
      }

      foreach ($jobsByNode as $nodeId => $nodeJobs) {
        $nodeStatuses[$nodeId] = $this->resolveNodeStatus($nodeJobs);
      }

      return [
        'jobs' => $jobs,
        'node_statuses' => $nodeStatuses,
        'status_summary' => $statusSummary,
      ];

    }
    catch (\Exception $e) {
      $this->getLogger('flowdrop_pipeline')->error('Error fetching pipeline jobs: @message', [
        '@message' => $e->getMessage(),
      ]);

      return $this->emptyJobsData();
    }
  }

  /**
   * Returns the empty jobs payload every non-productive path falls back to.
   *
   * Keeping the fallbacks on one builder is what makes `job_status_summary` a
   * single shape: the summary always carries `total` plus one counter per job
   * status, whether or not any job was read.
   *
   * @return array{jobs: list<array<string, mixed>>, node_statuses: array<string, array<string, mixed>>, status_summary: array<string, int>}
   *   Array containing empty jobs, node_statuses, and a zeroed status_summary.
   */
  protected function emptyJobsData(): array {
    return [
      'jobs' => [],
      'node_statuses' => [],
      'status_summary' => JobStatus::emptySummary(),
    ];
  }

  /**
   * Resolves a single representative status for a node from its jobs.
   *
   * Loop-orchestrated workflows create one job per iteration for the same
   * node — e.g. two completed runs plus a never-started next-iteration job
   * that is swept to "skipped" when the loop exits. The latest job (by
   * creation order) provides the status so the graph reflects where the run
   * ended up, while timing comes from the most recent job that actually
   * started. `executions` and `status_counts` carry the full per-iteration
   * picture so consumers can flag multi-execution nodes instead of
   * presenting the collapsed status as the whole story.
   *
   * @param \Drupal\flowdrop_job\FlowDropJobInterface[] $nodeJobs
   *   All jobs belonging to one node, in pipeline order.
   *
   * @return array<string, mixed>
   *   The node status data, including execution count and per-status counts.
   */
  protected function resolveNodeStatus(array $nodeJobs): array {
    $latest = NULL;
    $latestCreated = -1;
    $lastRun = NULL;
    $lastRunStarted = -1;
    $statusCounts = [];
    $executions = 0;

    foreach ($nodeJobs as $job) {
      $status = $job->getStatus();
      $statusCounts[$status] = ($statusCounts[$status] ?? 0) + 1;

      // ">=" so the later job in pipeline order wins same-second ties.
      $created = self::intValue($job->get('created')->value);
      if ($created >= $latestCreated) {
        $latestCreated = $created;
        $latest = $job;
      }

      $started = $job->get('started')->value ? self::intValue($job->get('started')->value) : NULL;
      if ($started !== NULL) {
        $executions++;
        if ($started >= $lastRunStarted) {
          $lastRunStarted = $started;
          $lastRun = $job;
        }
      }
    }

    if ($latest === NULL) {
      // Job groups are keyed by node id and never empty.
      throw new \LogicException('resolveNodeStatus() requires a non-empty job group.');
    }

    $started = $lastRun?->get('started')->value ? self::intValue($lastRun->get('started')->value) : NULL;
    $completed = $lastRun?->get('completed')->value ? self::intValue($lastRun->get('completed')->value) : NULL;
    $execution_time = ($started !== NULL && $completed !== NULL) ? ($completed - $started) * 1000 : NULL;

    return [
      'status' => $latest->getStatus(),
      'last_executed' => $started ? date('c', $started) : NULL,
      'execution_time' => $execution_time,
      // The same arithmetic the `jobs[]` entries publish, from the same
      // implementation: `node_statuses[*].execution_time_us` and
      // `jobs[].execution_time_us` are read side by side, so they must not be
      // able to drift apart (finding F3, in arithmetic rather than structure).
      'execution_time_us' => $lastRun !== NULL ? $this->jobPayloadFormatter->executionTimeUs($lastRun) : NULL,
      'error' => ($lastRun ?? $latest)->get('error_message')->value ?? NULL,
      'executions' => $executions,
      'status_counts' => $statusCounts,
    ];
  }

  /**
   * Builds the logs response array for a pipeline.
   *
   * `execution_logs` is not a field on the pipeline entity: nothing defines
   * it and nothing writes it, so no run has ever recorded logs here. Reading
   * it unguarded raised `\InvalidArgumentException` from
   * `ContentEntityBase::get()`, which the caller's blanket backstop turned
   * into a 500 for every pipeline that exists and is viewable — the
   * documented `{pipeline_id, logs, count, timestamp}` shape was unreachable.
   *
   * The read is guarded on field existence rather than removed, and the route
   * stays: it is published in this repo's own OpenAPI document
   * (`docs/development/api/openapi.yaml`) and named in the fdnpm client's
   * endpoint map, so it is contract surface even though nothing in this
   * repository can be grepped for a caller. The empty list is the truthful
   * answer to "what logs did this run record" — it does not stand in for
   * data, and the guard means the day a field IS defined the endpoint starts
   * publishing its rows without a second change here.
   *
   * @param string $pipeline_id
   *   The pipeline entity ID used in the request.
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface $pipeline
   *   The pipeline entity.
   *
   * @return array<string, mixed>
   *   Logs response data.
   */
  protected function buildLogsResponse(string $pipeline_id, FlowDropPipelineInterface $pipeline): array {
    $logs_data = $pipeline->hasField('execution_logs')
      ? $pipeline->get('execution_logs')->value ?? []
      : [];

    if (is_string($logs_data)) {
      $logs_data = json_decode($logs_data, TRUE) ?? [];
    }

    if (!is_array($logs_data)) {
      $logs_data = [];
    }

    return [
      'pipeline_id' => $pipeline_id,
      'logs' => $logs_data,
      'count' => count($logs_data),
      'timestamp' => date('c'),
    ];
  }

  /**
   * Narrows a raw field value to an int.
   *
   * Reproduces the pre-level-9 `(int) $value` reads on numeric field values;
   * non-numeric garbage narrows to 0 (which `(int)` produced for non-numeric
   * strings too). The payload keys built from this are part of the polling
   * contract (spec-registry RT-PIPE) — shapes documented as produced, not
   * reshaped.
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
