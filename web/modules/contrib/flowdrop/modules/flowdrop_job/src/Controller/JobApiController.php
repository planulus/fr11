<?php

declare(strict_types=1);

namespace Drupal\flowdrop_job\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\flowdrop\Controller\Api\ApiErrorCode;
use Drupal\flowdrop_job\Service\JobPayloadFormatter;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Drupal\flowdrop_job\FlowDropJobInterface;

/**
 * API Controller for FlowDrop Job operations.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
final class JobApiController extends ControllerBase {

  /**
   * How many referencing pipelines the owning-pipeline lookup will consider.
   *
   * Bounds the per-request work of resolving `pipeline_id`: the lookup walks
   * candidates until one is viewable, and without a cap a job referenced by
   * an unbounded number of pipelines would load them all. Nothing in
   * production creates more than one owning pipeline (see
   * self::resolveOwningPipelineId()), so any value above 1 is slack for the
   * denied-candidate walk, and if every candidate in range is denied the
   * answer degrades to NULL — the same answer a fully denied job already
   * gets, which never leaks an id.
   *
   * Held deliberately low. The earlier value of 50 was chosen when a second
   * candidate was a silent event; now that more than one candidate raises a
   * warning naming them, quietly loading up to fifty pipelines to paper over
   * a broken invariant is the wrong trade. Five leaves room for the walk and
   * keeps the worst case on a polling endpoint bounded at a handful of loads.
   */
  private const int OWNING_PIPELINE_CANDIDATE_LIMIT = 5;

  public function __construct(
    private readonly JobPayloadFormatter $payloadFormatter,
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
   * Get a specific job.
   *
   * @param string $job_id
   *   The job ID.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   JSON response with job data.
   */
  public function getJob(string $job_id): JsonResponse {
    try {
      $job_storage = $this->entityTypeManager()->getStorage('flowdrop_job');
      $job = $job_storage->load($job_id);

      if (!$job instanceof FlowDropJobInterface) {
        return new JsonResponse([
          'error' => 'Job not found',
          'message' => "Job with ID {$job_id} does not exist.",
          'error_code' => ApiErrorCode::NOT_FOUND,
        ], 404);
      }

      // The owning-pipeline lookup costs an entity query plus a pipeline load,
      // on a polling endpoint. It is handed to the formatter as a closure so
      // it runs only on the branch that needs it — when the job's metadata
      // carries no usable `pipeline_id` stamp. That today is every job is not
      // something this controller may rely on: resolveOwningPipelineId()
      // refuses to assume the one-pipeline invariant for correctness, so this
      // must not assume the data shape for performance either. Deciding here
      // instead would mean copying the formatter's metadata-narrowing rule
      // into the controller, which is the duplication F3 was about.
      return new JsonResponse(
        $this->payloadFormatter->format($job, fn (): ?string => $this->resolveOwningPipelineId($job)),
      );

    }
    catch (\Exception $e) {
      $this->getLogger('flowdrop_job')->error('Error fetching job: @message', [
        '@message' => $e->getMessage(),
      ]);

      return new JsonResponse([
        'error' => 'Internal server error',
        'message' => 'Failed to fetch job.',
        'error_code' => ApiErrorCode::INTERNAL_ERROR,
      ], 500);
    }
  }

  /**
   * Resolves the id of the pipeline that owns a job, if any.
   *
   * For the single-job endpoint, which has no pipeline in hand.
   * `flowdrop_job.module`'s preprocess hook runs the same query unchecked, but
   * this one feeds an API payload rather than a page the user is already
   * authorised for, so the resolved pipeline is access-checked before its id
   * is published: seeing a job is not authority to learn which run it belonged
   * to. A denied pipeline yields NULL, and the contract's `pipeline_id` key is
   * reported null rather than omitted.
   *
   * A job has at most one owning pipeline in practice — `PipelineRerunService`
   * regenerates jobs rather than sharing them across pipelines — but nothing
   * enforces that, so this must not assume it. Three rules follow.
   *
   * The candidate set is **ordered**, because a bare `range(0, 1)` returns
   * whichever row storage happened to hand back first: an arbitrary, unstable
   * answer that can change between two identical requests. The order is
   * `sort('id', 'DESC')` — most recent first. If a job ever does end up shared,
   * the realistic cause is a rerun path that started reusing jobs instead of
   * regenerating them, and in that case the *oldest* referencing pipeline is
   * the stalest possible answer: the run the caller is polling is the newest
   * one.
   *
   * The candidates are **walked** rather than sampled, because access-checking
   * a single pick withholds a perfectly viewable pipeline's id whenever the
   * pick lands on a denied one. Only "no candidate is viewable" is NULL.
   *
   * And more than one candidate is **logged**. Picking a winner among several
   * is a tiebreak, not an answer; the fact that a job is shared at all means
   * the invariant `PipelineRerunService` maintains has been broken somewhere,
   * which is information the team wants rather than something to paper over
   * with an arbitrary-but-stable pick.
   *
   * @param \Drupal\flowdrop_job\FlowDropJobInterface $job
   *   The job entity.
   *
   * @return string|null
   *   The highest-id (most recent) referencing pipeline the caller may view, or
   *   NULL when no pipeline references the job or the caller may view none of
   *   them.
   */
  protected function resolveOwningPipelineId(FlowDropJobInterface $job): ?string {
    $pipeline_storage = $this->entityTypeManager()->getStorage('flowdrop_pipeline');

    $pipeline_ids = $pipeline_storage->getQuery()
      ->condition('job_id', $job->id())
      ->accessCheck(TRUE)
      ->sort('id', 'DESC')
      ->range(0, self::OWNING_PIPELINE_CANDIDATE_LIMIT)
      ->execute();

    if (!is_array($pipeline_ids)) {
      return NULL;
    }

    if (count($pipeline_ids) > 1) {
      $this->getLogger('flowdrop_job')->warning('Job @job is referenced by more than one pipeline (@pipelines). Jobs are expected to belong to exactly one run — a rerun path sharing jobs instead of regenerating them would produce this. The most recent referencing pipeline the caller may view is reported as `pipeline_id`.', [
        '@job' => (string) ($job->id() ?? 'unsaved'),
        '@pipelines' => implode(', ', array_map(
          static fn (mixed $id): string => is_scalar($id) ? (string) $id : get_debug_type($id),
          array_values($pipeline_ids),
        )),
      ]);
    }

    foreach ($pipeline_ids as $pipeline_id) {
      if (!is_int($pipeline_id) && !is_string($pipeline_id)) {
        continue;
      }

      // The query's access check narrows the candidates to the pipelines the
      // caller may view ("view own" honoured); the per-entity check stays as
      // the guarantee that a denied pipeline's id is never published.
      $pipeline = $pipeline_storage->load($pipeline_id);
      if ($pipeline !== NULL && $pipeline->access('view')) {
        return (string) $pipeline_id;
      }
    }

    return NULL;
  }

  /**
   * Access callback for the single-job API route.
   *
   * Wired as `_custom_access` on `flowdrop_job.api.job` alongside that route's
   * `_permission` requirement, which Drupal ANDs with this result.
   *
   * For an existing job this delegates to the entity access system and returns
   * its result verbatim. `FlowDropJobAccessControlHandler` is **the** single
   * authorization model for a job: the `administer flowdrop` bypass, the entity
   * type's `administer flowdrop_job types` admin permission, `view any
   * flowdrop_job`, and the ownership-checked `view own flowdrop_job` tier, plus
   * any `hook_flowdrop_job_access()` implementation. Re-deciding any of that
   * here would be a second, narrower model that silently disagrees with the
   * handler — which is exactly how a role holding only `administer flowdrop`
   * passed `_permission` and was then forbidden by this callback. Delegating
   * also keeps this endpoint aligned with
   * `PipelineJobApiController::accessPipelineJobs()`, which delegates the same
   * way, and with `PipelineJobApiController::loadPipelineJobs()`, which filters
   * its list with `$job->access('view')`.
   *
   * Returning the handler's result unwrapped is what propagates its
   * cacheability — `cachePerPermissions()`, the ownership tier's
   * `cachePerUser()`, and the entity dependency — rather than flattening it.
   *
   * A missing job is **allowed** here, deliberately, so the controller runs and
   * answers the documented, coded `Job not found` 404 body instead
   * of the access layer turning an unknown id into a 403. Returning
   * `AccessResult::neutral()` for that branch does not achieve this and must
   * not be reintroduced: `AccessManager::check()` seeds the chain with
   * `AccessResult::allowed()` and `andIf()`s every check, `allowed()->andIf(
   * neutral())` is neutral, and `AccessAwareRouter` throws
   * `AccessDeniedHttpException` for anything that is not `isAllowed()` — so
   * neutral renders exactly the 403 this branch exists to avoid. The
   * allowed-because-missing result carries the job list cache tags so it stops
   * being cached the moment a job with this id exists. This mirrors
   * `PipelineJobApiController::accessPipelineJobs()`.
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The user account.
   * @param string $job_id
   *   The job ID.
   *
   * @return \Drupal\Core\Access\AccessResultInterface
   *   The access result.
   */
  public function accessJob(AccountInterface $account, string $job_id): AccessResultInterface {
    $job_storage = $this->entityTypeManager()->getStorage('flowdrop_job');
    $job = $job_storage->load($job_id);

    if (!$job instanceof FlowDropJobInterface) {
      return AccessResult::allowed()
        ->cachePerPermissions()
        ->addCacheTags($job_storage->getEntityType()->getListCacheTags());
    }

    return $job->access('view', $account, TRUE);
  }

}
