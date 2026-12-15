<?php

declare(strict_types=1);

namespace Drupal\flowdrop_pipeline\Entity;

/**
 * Cheap, partial access to a pipeline's jobs.
 *
 * The getJobs() method loads every job on the pipeline and sorts the set by
 * priority and created date — the right cost for callers that need the whole
 * ordered set, and the wrong one for a caller that only needs part of the
 * history, such as the newest jobs carrying a given stamp. getJobIds()
 * answers that caller with nothing loaded and nothing sorted, and
 * getJobsById() then loads just the ids it asked for (#3592398).
 *
 * Which method a caller wants:
 * - **getJobsNewestFirst()** — a caller walking the history from the newest
 *   job until it has seen enough, which is what every "what happened most
 *   recently on this run" reader is doing. One ranged, indexed query per
 *   page; the pages after the first are never asked for once the walk stops.
 *   Prefer it to paging getJobIds() by hand, which has to read the whole id
 *   list and order it in PHP before it can take the first page. Paging is by
 *   a keyset cursor, not an offset: an offset window shifts when a job is
 *   inserted on the pipeline between two pages, so page two repeats page
 *   one's tail, and at depth the database still reads and discards every
 *   skipped row. A cursor on the indexed id is stable under concurrent
 *   inserts and is a seek on every page.
 * - **getJobIds()** — a caller that needs the identities and not the
 *   entities: a membership test, a count, an intersection against ids it
 *   already holds.
 * - **getJobsById()** — the companion to that, once such a caller knows which
 *   of those ids it actually wants loaded.
 * - **getJobs()** (on the runtime interface, not here) — a caller that
 *   genuinely needs every job in priority-and-created order, and nothing
 *   less.
 *
 * In flowdrop 3.0.0 these methods move onto
 * \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface itself
 * and this interface is removed. Implementing this interface now, ahead of
 * that move, is how a third-party FlowDropPipelineRuntimeInterface
 * implementer avoids the deprecation
 * \Drupal\flowdrop_stategraph\Service\StateGraphOrchestrator raises for one
 * that does not.
 *
 * @api
 */
interface FlowDropPipelineJobLookupInterface {

  /**
   * Get the ids of every job on this pipeline, in insertion order.
   *
   * Cheap by design: no job is loaded and nothing is sorted. A caller that
   * only needs part of the history — the newest jobs carrying a given stamp,
   * say — walks these ids and loads what it needs with getJobsById(), instead
   * of paying getJobs() for the whole set (#3592398).
   *
   * @return array<int, string>
   *   Job ids, in the order they were attached to the pipeline.
   */
  public function getJobIds(): array;

  /**
   * Get just these jobs, unsorted.
   *
   * The companion to getJobIds(). Unlike getJobs() it imposes no order, so
   * the caller pays for neither the sort nor the jobs it did not ask for.
   * Ids that name no job on this pipeline are skipped rather than reported.
   *
   * @param array<int, string|int> $ids
   *   The job ids to load.
   *
   * @return array<string, \Drupal\flowdrop_job\FlowDropJobInterface>
   *   The jobs that exist, keyed by job id, in no guaranteed order.
   */
  public function getJobsById(array $ids): array;

  /**
   * Get this pipeline's jobs newest first, one page at a time.
   *
   * The pipeline's jobs in descending id order (creation order, newest
   * first), $limit at a time, strictly before $before_id.
   *
   * Cheap by design: an implementer answers from an index, never by loading
   * the whole set. For the stored pipeline that is a ranged entity query on
   * the job's `pipeline_id` reference; the ordering and the range are the
   * database's, so a caller that stops after the first page has read only
   * that page.
   *
   * @param int $limit
   *   How many jobs to return. The page size.
   * @param string|null $before_id
   *   The job id to page before: only jobs with a lower id are returned.
   *   NULL for the newest page. Pass the last key of the previous page to
   *   get the next one.
   *
   * @return array<string, \Drupal\flowdrop_job\FlowDropJobInterface>
   *   The jobs, keyed by job id, newest first. Shorter than $limit only at
   *   the end of the history.
   */
  public function getJobsNewestFirst(int $limit, ?string $before_id = NULL): array;

}
