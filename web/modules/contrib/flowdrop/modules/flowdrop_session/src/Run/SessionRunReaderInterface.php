<?php

declare(strict_types=1);

namespace Drupal\flowdrop_session\Run;

use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface;
use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;

/**
 * The run read model: a session's runs, and one run in detail.
 *
 * Does no access checks; the door that calls it does. Everything it returns
 * is bounded and every cut says so (BoundedValue).
 *
 * @internal
 */
interface SessionRunReaderInterface {

  /**
   * The runs a session started, oldest first.
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionInterface $session
   *   The session.
   * @param int $limit
   *   The most runs: the newest this many are returned (1 to MAX_RUNS).
   *
   * @return list<array<string, mixed>>
   *   Run summaries: `id`, `startedAt`, `completedAt`, `status`,
   *   `workflowVersion`, `message`, `inputs`, `inputsTruncated`.
   */
  public function listForSession(FlowDropSessionInterface $session, int $limit = 50): array;

  /**
   * One run in detail, for the Assistant.
   *
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface $pipeline
   *   The run.
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface|null $current
   *   The workflow as it is now, to name the nodes edited since the run.
   *
   * @return array<string, mixed>
   *   The summary keys plus `workflowId`, `currentWorkflowVersion`,
   *   `changedSince`, `error`, `failingNode`, `nodes`, `nodesTruncated`,
   *   `outputs`, `outputsTruncated`, `turns`.
   */
  public function detail(FlowDropPipelineRuntimeInterface $pipeline, ?WorkflowDefinitionInterface $current): array;

  /**
   * One node's input, output and error in a run.
   *
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface $pipeline
   *   The run.
   * @param string $nodeId
   *   The node id.
   * @param int|null $occurrence
   *   Which time the node ran, 1-based (a node in a loop runs many times);
   *   NULL for the last.
   *
   * @return array<string, mixed>|null
   *   The node's run, or NULL when the node did not run in this pipeline.
   */
  public function nodeRun(FlowDropPipelineRuntimeInterface $pipeline, string $nodeId, ?int $occurrence = NULL): ?array;

}
