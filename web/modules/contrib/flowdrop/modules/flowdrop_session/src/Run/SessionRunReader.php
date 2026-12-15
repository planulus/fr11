<?php

declare(strict_types=1);

namespace Drupal\flowdrop_session\Run;

use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\flowdrop_job\Constants\JobStatus;
use Drupal\flowdrop_job\FlowDropJobInterface;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface;
use Drupal\flowdrop_pipeline\Service\WorkflowStamp;
use Drupal\flowdrop_session\Constants\MessageRole;
use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface;
use Drupal\flowdrop_session\Room\MessageQuery;
use Drupal\flowdrop_session\Room\RoomReaderInterface;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;

/**
 * The run read model: one session's runs, and one run in detail.
 *
 * A "run" is a pipeline a session started (the pipeline id is the message's
 * execution id). This is the one reader behind the session's runs endpoint
 * (`GET /api/flowdrop/sessions/{uuid}/runs`) and behind the Assistant's
 * `get_run` and `get_node_run` tools, so the editor and the model see the same
 * facts. It does no access checks: the doors do (session `view` for the
 * endpoint, pipeline `view` for the tools). Everything it returns is bounded
 * (see BoundedValue) and every cut says so.
 *
 * Keys are camelCase, like the rest of the session wire.
 *
 * @internal
 */
final class SessionRunReader implements SessionRunReaderInterface {

  /**
   * The most runs the list returns.
   */
  public const int MAX_RUNS = 100;

  /**
   * The most characters of the starting message a run carries.
   */
  public const int MESSAGE_CHARS = 500;

  /**
   * The byte budget of a run's inputs.
   */
  public const int INPUTS_BYTES = 2048;

  /**
   * The byte budget of a run's outputs and of a node's input or output.
   */
  public const int DATA_BYTES = 6000;

  /**
   * The most nodes a run's detail lists.
   */
  public const int MAX_NODES = 60;

  /**
   * The most chat rows a run's detail carries, and the characters of each.
   */
  public const int MAX_TURNS = 6;

  public const int TURN_CHARS = 600;

  /**
   * The most characters of an error text.
   */
  public const int ERROR_CHARS = 800;

  /**
   * Constructs the reader.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\Core\Database\Connection $database
   *   The database connection.
   * @param \Drupal\flowdrop_session\Room\RoomReaderInterface $roomReader
   *   Bounded message reads.
   */
  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly Connection $database,
    private readonly RoomReaderInterface $roomReader,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function listForSession(FlowDropSessionInterface $session, int $limit = 50): array {
    $sessionId = $session->id();
    if ($sessionId === NULL) {
      return [];
    }
    $limit = max(1, min(self::MAX_RUNS, $limit));
    $rows = $this->database->select('flowdrop_session_message', 'm')
      ->fields('m', ['id', 'execution_id'])
      ->condition('m.session_id', (int) $sessionId)
      ->condition('m.role', MessageRole::USER)
      ->isNotNull('m.execution_id')
      ->orderBy('m.id', 'DESC')
      ->range(0, $limit)
      ->execute()
      ?->fetchAll() ?? [];

    // Newest first from the query; the list reads oldest first.
    $pairs = [];
    foreach (array_reverse($rows) as $row) {
      if ($row instanceof \stdClass && is_scalar($row->id) && is_scalar($row->execution_id)) {
        $pairs[] = [(int) $row->id, (string) $row->execution_id];
      }
    }
    if ($pairs === []) {
      return [];
    }
    $messages = $this->entityTypeManager->getStorage('flowdrop_session_message')
      ->loadMultiple(array_column($pairs, 0));
    $pipelines = $this->entityTypeManager->getStorage('flowdrop_pipeline')
      ->loadMultiple(array_column($pairs, 1));

    $runs = [];
    foreach ($pairs as [$messageId, $executionId]) {
      $message = $messages[$messageId] ?? NULL;
      $pipeline = $pipelines[$executionId] ?? NULL;
      $runs[] = $this->summarize(
        $executionId,
        $pipeline instanceof FlowDropPipelineRuntimeInterface ? $pipeline : NULL,
        $message instanceof FlowDropSessionMessageInterface ? $message : NULL,
      );
    }
    return $runs;
  }

  /**
   * {@inheritdoc}
   */
  public function detail(FlowDropPipelineRuntimeInterface $pipeline, ?WorkflowDefinitionInterface $current): array {
    $executionId = (string) $pipeline->id();
    $session = $this->sessionOf($pipeline);
    $message = $session !== NULL ? $this->triggerMessage($session, $executionId) : NULL;
    $summary = $this->summarize($executionId, $pipeline, $message);

    $stamp = WorkflowStamp::fromContext($pipeline->getExecutionContext());
    $nowStamp = $current !== NULL ? WorkflowStamp::of($current) : NULL;
    $changed = ['known' => FALSE, 'edited' => [], 'added' => [], 'removed' => []];
    if ($stamp !== NULL && $nowStamp !== NULL) {
      $changed = ['known' => TRUE] + WorkflowStamp::changes($stamp, $nowStamp);
    }

    $jobs = $this->jobs($pipeline);
    $failing = NULL;
    $nodes = [];
    foreach ($jobs as $job) {
      $nodeId = $job->getNodeId();
      $nodes[$nodeId] = ($nodes[$nodeId] ?? ['nodeId' => $nodeId, 'label' => '', 'status' => '', 'runs' => 0]);
      $nodes[$nodeId]['label'] = (string) $job->label();
      $nodes[$nodeId]['status'] = $job->getStatus();
      $nodes[$nodeId]['runs']++;
      if ($failing === NULL && $job->getStatus() === JobStatus::Failed->value) {
        $truncated = FALSE;
        $failing = [
          'nodeId' => $nodeId,
          'label' => (string) $job->label(),
          'nodeType' => $this->nodeType($job),
          'error' => BoundedValue::text($job->getErrorMessage(), self::ERROR_CHARS, $truncated),
        ];
      }
    }
    $nodesTruncated = count($nodes) > self::MAX_NODES;
    $nodes = array_slice(array_values($nodes), 0, self::MAX_NODES);

    $truncated = FALSE;
    $outputsTruncated = FALSE;
    $error = $pipeline->getErrorMessage();
    $outputs = BoundedValue::fit($pipeline->getOutputData(), self::DATA_BYTES, 1000, 25, 4, $outputsTruncated);

    return $summary + [
      'workflowId' => $pipeline->getWorkflowId(),
      'currentWorkflowVersion' => $nowStamp['version'] ?? NULL,
      'changedSince' => $changed,
      'error' => $error === '' ? ($failing['error'] ?? NULL) : BoundedValue::text($error, self::ERROR_CHARS, $truncated),
      'failingNode' => $failing,
      'nodes' => $nodes,
      'nodesTruncated' => $nodesTruncated,
      'outputs' => $outputs === [] ? new \stdClass() : $outputs,
      'outputsTruncated' => $outputsTruncated,
      'turns' => $session !== NULL ? $this->turns($session, $executionId, $message) : [],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function nodeRun(FlowDropPipelineRuntimeInterface $pipeline, string $nodeId, ?int $occurrence = NULL): ?array {
    $runs = array_values(array_filter(
      $this->jobs($pipeline),
      static fn (FlowDropJobInterface $job): bool => $job->getNodeId() === $nodeId,
    ));
    if ($runs === []) {
      return NULL;
    }
    $count = count($runs);
    $index = $occurrence === NULL ? $count - 1 : max(1, min($count, $occurrence)) - 1;
    $job = $runs[$index];

    $truncated = FALSE;
    $inputTruncated = FALSE;
    $outputTruncated = FALSE;
    $input = BoundedValue::fit($job->getInputData(), self::DATA_BYTES, 1000, 25, 4, $inputTruncated);
    $output = BoundedValue::fit($job->getOutputData(), self::DATA_BYTES, 1000, 25, 4, $outputTruncated);
    $error = $job->getErrorMessage();
    return [
      'runId' => (string) $pipeline->id(),
      'nodeId' => $nodeId,
      'label' => (string) $job->label(),
      'nodeType' => $this->nodeType($job),
      'status' => $job->getStatus(),
      'occurrence' => $index + 1,
      'occurrences' => $count,
      'startedAt' => self::iso($job->getStarted()),
      'completedAt' => self::iso($job->getCompleted()),
      'error' => $error === '' ? NULL : BoundedValue::text($error, self::ERROR_CHARS, $truncated),
      'input' => $input === [] ? new \stdClass() : $input,
      'inputTruncated' => $inputTruncated,
      'output' => $output === [] ? new \stdClass() : $output,
      'outputTruncated' => $outputTruncated,
    ];
  }

  /**
   * The summary of one run.
   *
   * @return array<string, mixed>
   *   See listForSession().
   */
  private function summarize(string $executionId, ?FlowDropPipelineRuntimeInterface $pipeline, ?FlowDropSessionMessageInterface $message): array {
    $metadata = $message?->getMessageMetadata() ?? [];
    $rawInputs = $metadata['inputs'] ?? [];
    $inputsTruncated = FALSE;
    $inputs = BoundedValue::fit(is_array($rawInputs) ? $rawInputs : [], self::INPUTS_BYTES, 500, 25, 4, $inputsTruncated);
    $text = NULL;
    if ($message !== NULL && $message->getContent() !== '') {
      $textTruncated = FALSE;
      $text = BoundedValue::text($message->getContent(), self::MESSAGE_CHARS, $textTruncated);
    }
    $stamp = $pipeline !== NULL ? WorkflowStamp::fromContext($pipeline->getExecutionContext()) : NULL;

    return [
      'id' => $executionId,
      'startedAt' => $pipeline !== NULL && $pipeline->getStarted() > 0
        ? self::iso($pipeline->getStarted())
        : ($message !== NULL ? self::iso($message->getTimestamp()) : NULL),
      'completedAt' => $pipeline !== NULL ? self::iso($pipeline->getCompleted()) : NULL,
      'status' => $pipeline !== NULL ? $pipeline->getStatus() : 'unknown',
      'workflowVersion' => $stamp['version'] ?? NULL,
      'message' => $text,
      'inputs' => $inputs === [] ? new \stdClass() : $inputs,
      'inputsTruncated' => $inputsTruncated,
    ];
  }

  /**
   * The session a run belongs to.
   */
  private function sessionOf(FlowDropPipelineRuntimeInterface $pipeline): ?FlowDropSessionInterface {
    if (!$pipeline instanceof FlowDropPipelineInterface) {
      return NULL;
    }
    $sessionId = $pipeline->getSessionId();
    if ($sessionId === NULL || $sessionId === '') {
      return NULL;
    }
    $session = $this->entityTypeManager->getStorage('flowdrop_session')->load($sessionId);
    return $session instanceof FlowDropSessionInterface ? $session : NULL;
  }

  /**
   * The person's message that started a run.
   */
  private function triggerMessage(FlowDropSessionInterface $session, string $executionId): ?FlowDropSessionMessageInterface {
    $rows = $this->roomReader->read($session, MessageQuery::earliest(1)->roles(MessageRole::USER)->execution($executionId));
    return $rows[0] ?? NULL;
  }

  /**
   * The chat around a run: up to four rows before it, then its own rows.
   *
   * @return list<array{role: string, content: string}>
   *   At most MAX_TURNS rows, oldest first, each cut to TURN_CHARS.
   */
  private function turns(FlowDropSessionInterface $session, string $executionId, ?FlowDropSessionMessageInterface $message): array {
    $roles = [MessageRole::USER, MessageRole::ASSISTANT];
    $own = $this->roomReader->read($session, MessageQuery::latest(self::MAX_TURNS)->roles(...$roles)->execution($executionId));
    $before = [];
    $room = self::MAX_TURNS - count($own);
    if ($room > 0 && $message !== NULL && $message->getSequenceNumber() > 0) {
      $before = $this->roomReader->read($session, MessageQuery::page($room, $message->getSequenceNumber())->roles(...$roles));
    }
    $turns = [];
    foreach ([...$before, ...$own] as $row) {
      $truncated = FALSE;
      $turns[] = [
        'role' => $row->getRole(),
        'content' => BoundedValue::text($row->getContent(), self::TURN_CHARS, $truncated),
      ];
    }
    return array_slice($turns, -self::MAX_TURNS);
  }

  /**
   * A run's jobs, oldest first.
   *
   * @return list<\Drupal\flowdrop_job\FlowDropJobInterface>
   *   The jobs.
   */
  private function jobs(FlowDropPipelineRuntimeInterface $pipeline): array {
    $jobs = array_values($pipeline->getJobs());
    usort($jobs, static fn (FlowDropJobInterface $a, FlowDropJobInterface $b): int => (int) $a->id() <=> (int) $b->id());
    return $jobs;
  }

  /**
   * The node-type id of a job.
   */
  private function nodeType(FlowDropJobInterface $job): string {
    $value = $job->get('node_type_id')->target_id;
    return is_scalar($value) ? (string) $value : '';
  }

  /**
   * An ISO-8601 time, or NULL for an unset (zero) timestamp.
   */
  private static function iso(int $timestamp): ?string {
    return $timestamp > 0 ? date('c', $timestamp) : NULL;
  }

}
