<?php

declare(strict_types=1);

namespace Drupal\flowdrop_pipeline\Controller;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Session\AccountInterface;
use Drupal\flowdrop\Controller\Api\ApiErrorCode;
use Drupal\flowdrop_job\Constants\JobStatus;
use Drupal\flowdrop_job\Service\JobPayloadFormatter;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * API controller for the pipeline-scoped job endpoints.
 *
 * These two endpoints (`/api/flowdrop/pipeline/{id}/jobs` and
 * `.../job-status`) used to live in `flowdrop_job`, which sits *below*
 * `flowdrop_pipeline` in the module layering and therefore had to read the
 * pipeline's `job_id` reference field generically, through
 * `FieldableEntityInterface::hasField()`. They are pipeline endpoints; owned
 * here, the same link is read through the typed
 * `FlowDropPipelineInterface::getJobs()`.
 *
 * The paths, both envelopes and this surface's `{error, message}` error shape
 * are the contract fdnpm consumes from another repo (spec-registry RT-PIPE /
 * PIPE-5) — the route *names* changed with the move, the paths did not. The
 * error shape deliberately differs from `PipelineApiController`'s
 * `ApiResponseTrait` envelope; the two surfaces have always spelled errors
 * differently and fdnpm parses them separately.
 *
 * Every refusal also carries an `error_code` (API-8), added beside `error`
 * and `message` rather than replacing either: `NOT_FOUND` for a missing
 * pipeline and `INTERNAL_ERROR` for the 500 backstop, both returned here; a
 * denied pipeline is refused at the route and rendered by
 * `FlowDropApiExceptionSubscriber`, which stamps `ACCESS_DENIED`. Neither
 * reason is specific to this door, so it relays the shared codes and
 * declares none.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
final class PipelineJobApiController extends ControllerBase {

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
   * Route access callback for both pipeline-scoped job endpoints.
   *
   * Resolves the pipeline's own entity access and returns the
   * `AccessResultInterface` **unchanged**, so its `cachePerPermissions()` /
   * `cachePerUser()` / entity cache dependency reach the render cache. The
   * previous inline `if (!$pipeline->access('view'))` cast that object to
   * bool and threw the cacheability away; holding `view any flowdrop_job` is
   * not authority over a pipeline, and the pipeline entity carries its own
   * ownership-based access, so this check is load-bearing rather than
   * decorative.
   *
   * **Missing pipeline: deliberately not gated here (F6).** A pipeline id
   * that resolves to nothing returns `allowed()` so the controller runs and
   * answers the documented
   * `{error: 'Pipeline not found', message, error_code}` 404, matching
   * `PipelineApiController::getPipeline()`. That makes the endpoint
   * an existence oracle for a caller holding the route permission — a
   * missing pipeline is distinguishable from a denied one. This is an
   * accepted trade, not an oversight: the documented 404 shape predates the
   * access check and is parsed by fdnpm, and pipeline ids are opaque serials
   * that leak nothing beyond existence. It is recorded in PIPE-5.
   *
   * Returning `neutral()` here instead would NOT preserve that 404 —
   * `AccessManager::check()` ANDs the route's checks and treats anything
   * short of `isAllowed()` as a refusal, so a neutral result 403s exactly
   * like a forbidden one, and the controller would never run.
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The account the request runs as.
   * @param string $pipeline_id
   *   The pipeline id from the route.
   *
   * @return \Drupal\Core\Access\AccessResultInterface
   *   The pipeline's own view access result, cacheability intact.
   */
  public function accessPipelineJobs(AccountInterface $account, string $pipeline_id): AccessResultInterface {
    $pipeline_storage = $this->entityTypeManager()->getStorage('flowdrop_pipeline');
    $pipeline = $pipeline_storage->load($pipeline_id);

    if (!$pipeline instanceof FlowDropPipelineInterface) {
      // Varies with the pipeline list so the result stops being cached the
      // moment a pipeline with this id exists.
      return AccessResult::allowed()->addCacheTags(
        $pipeline_storage->getEntityType()->getListCacheTags()
      );
    }

    return $pipeline->access('view', $account, TRUE);
  }

  /**
   * Get jobs for a specific pipeline.
   *
   * @param string $pipeline_id
   *   The pipeline ID.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   JSON response with jobs data.
   */
  public function getPipelineJobs(string $pipeline_id): JsonResponse {
    try {
      // Load pipeline entity to verify it exists. Access is resolved at the
      // route by self::accessPipelineJobs().
      $pipeline_storage = $this->entityTypeManager()->getStorage('flowdrop_pipeline');
      $pipeline = $pipeline_storage->load($pipeline_id);

      if (!$pipeline instanceof FlowDropPipelineInterface) {
        return new JsonResponse([
          'error' => 'Pipeline not found',
          'message' => "Pipeline with ID {$pipeline_id} does not exist.",
          'error_code' => ApiErrorCode::NOT_FOUND,
        ], 404);
      }

      $jobs = [];
      foreach ($this->loadPipelineJobs($pipeline) as $job) {
        $jobs[] = $this->jobPayloadFormatter->format($job, $pipeline_id);
      }

      return new JsonResponse([
        'pipeline_id' => $pipeline_id,
        'pipeline_name' => $pipeline->label(),
        'jobs' => $jobs,
        'count' => count($jobs),
      ]);

    }
    catch (\Exception $e) {
      $this->getLogger('flowdrop_pipeline')->error('Error fetching pipeline jobs: @message', [
        '@message' => $e->getMessage(),
      ]);

      return new JsonResponse([
        'error' => 'Internal server error',
        'message' => 'Failed to fetch jobs for pipeline.',
        'error_code' => ApiErrorCode::INTERNAL_ERROR,
      ], 500);
    }
  }

  /**
   * Get job status summary for a pipeline.
   *
   * @param string $pipeline_id
   *   The pipeline ID.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   JSON response with job status summary.
   */
  public function getPipelineJobStatus(string $pipeline_id): JsonResponse {
    try {
      // Load pipeline entity to verify it exists. Access is resolved at the
      // route by self::accessPipelineJobs().
      $pipeline_storage = $this->entityTypeManager()->getStorage('flowdrop_pipeline');
      $pipeline = $pipeline_storage->load($pipeline_id);

      if (!$pipeline instanceof FlowDropPipelineInterface) {
        return new JsonResponse([
          'error' => 'Pipeline not found',
          'message' => "Pipeline with ID {$pipeline_id} does not exist.",
          'error_code' => ApiErrorCode::NOT_FOUND,
        ], 404);
      }

      $statusSummary = JobStatus::emptySummary();
      $unknownStatuses = [];

      $nodeStatuses = [];

      // Group jobs per node; loop iterations create multiple jobs for the
      // same node. The latest job (by creation order) provides the status,
      // and `executions` carries how many jobs actually ran so consumers
      // can flag multi-execution nodes.
      $jobsByNode = [];
      foreach ($this->loadPipelineJobs($pipeline) as $job) {
        $status = $job->getStatus();
        $statusSummary['total']++;
        // Count into the known vocabulary only: a persisted value outside
        // the enum must not invent a key in the payload (nor raise a warning
        // by incrementing an undefined one).
        if (JobStatus::tryFrom($status) !== NULL) {
          $statusSummary[$status]++;
        }
        else {
          $unknownStatuses[$status] = TRUE;
        }

        $nodeId = $job->getNodeId();
        if ($nodeId) {
          $jobsByNode[$nodeId][] = $job;
        }
      }

      if ($unknownStatuses !== []) {
        $this->getLogger('flowdrop_pipeline')->warning('Pipeline @pipeline has jobs with status values outside the job status vocabulary: @statuses. They are excluded from the status summary counts.', [
          '@pipeline' => $pipeline_id,
          '@statuses' => implode(', ', array_keys($unknownStatuses)),
        ]);
      }

      foreach ($jobsByNode as $nodeId => $nodeJobs) {
        $latest = NULL;
        $latestCreated = -1;
        $executions = 0;
        foreach ($nodeJobs as $job) {
          // ">=" so the later job in pipeline order wins same-second ties.
          $created = self::intValue($job->get('created')->value);
          if ($created >= $latestCreated) {
            $latestCreated = $created;
            $latest = $job;
          }
          if ($job->get('started')->value) {
            $executions++;
          }
        }

        if ($latest === NULL) {
          // Groups are keyed by node id and never empty.
          continue;
        }

        $nodeStatuses[$nodeId] = [
          'status' => $latest->getStatus(),
          'job_id' => $latest->id(),
          'started' => $latest->get('started')->value ? date('c', self::intValue($latest->get('started')->value)) : NULL,
          'completed' => $latest->get('completed')->value ? date('c', self::intValue($latest->get('completed')->value)) : NULL,
          'error_message' => $latest->get('error_message')->value ?? NULL,
          'retry_count' => self::intValue($latest->get('retry_count')->value),
          'executions' => $executions,
        ];
      }

      return new JsonResponse([
        'pipeline_id' => $pipeline_id,
        'pipeline_name' => $pipeline->label(),
        'status_summary' => $statusSummary,
        'node_statuses' => $nodeStatuses,
        'timestamp' => date('c'),
      ]);

    }
    catch (\Exception $e) {
      $this->getLogger('flowdrop_pipeline')->error('Error fetching pipeline job status: @message', [
        '@message' => $e->getMessage(),
      ]);

      return new JsonResponse([
        'error' => 'Internal server error',
        'message' => 'Failed to fetch job status for pipeline.',
        'error_code' => ApiErrorCode::INTERNAL_ERROR,
      ], 500);
    }
  }

  /**
   * Resolves the jobs a pipeline owns that the caller may view.
   *
   * The pipeline's `job_id` entity-reference field is the authoritative link
   * (PIPE-5); `getJobs()` reads it. The per-job `access('view')` filter on
   * top is this surface's own guarantee and is not redundant with the route:
   * the route gates on *pipeline* access, and
   * `PipelineJobAccessControlTest::testPipelineAndJobPermissionsAreIndependent`
   * pins that pipeline permissions never imply job access. It preserves the
   * behaviour of the access-checked entity query these endpoints ran before
   * they resolved jobs from the reference field.
   *
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface $pipeline
   *   The already-loaded pipeline entity.
   *
   * @return list<\Drupal\flowdrop_job\FlowDropJobInterface>
   *   The pipeline's jobs the current user may view, in the pipeline's own
   *   job order.
   */
  protected function loadPipelineJobs(FlowDropPipelineInterface $pipeline): array {
    $jobs = [];
    foreach ($pipeline->getJobs() as $job) {
      if ($job->access('view')) {
        $jobs[] = $job;
      }
    }

    return $jobs;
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
