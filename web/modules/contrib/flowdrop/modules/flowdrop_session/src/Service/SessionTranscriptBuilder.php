<?php

declare(strict_types=1);

namespace Drupal\flowdrop_session\Service;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\Query\QueryInterface;
use Drupal\flowdrop_job\FlowDropJobInterface;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface;
use Drupal\flowdrop_session\Constants\MessageRole;
use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface;

/**
 * Turns a session's messages into the turns of the session page.
 *
 * The grouping is plain arrays in, plain arrays out (turns()), so it is
 * unit-testable without entities; page() does the storage work around it.
 *
 * - Order: by `sequence_number`, then `id`. Most writers stamp the sequence
 *   with the message ID; the queued executor's trigger message keeps the
 *   field default 0, and it is always the first message of a fresh session.
 * - Turns: each user message starts one. Later messages join the current
 *   turn, except a system message whose `metadata.user_message_id` names an
 *   earlier user message on the page, which joins that turn. Messages before
 *   the first user message form a leading "before" group.
 * - Runs: the `execution_id`s on a turn's messages, kept only when they name
 *   a run of this session (`flowdrop_pipeline.session_id`). A run of another
 *   session is never shown.
 * - Kinds: role `log` (and `tool`, which has no writer, decision 2) is a log
 *   line; `system` with `metadata.level = error` is an error, any other
 *   `system` a notice; `assistant` a reply.
 * - Failed: the user message has status `failed`, or the turn has an error.
 * - Pages: by turn, newest page first (page 0), oldest-first within a page.
 *   Only the page's messages are loaded, never the whole session, and at
 *   most MAX_MESSAGES of them besides the user messages.
 *
 * @phpstan-type TranscriptMessage array{
 *   id: int,
 *   role: string,
 *   status: string,
 *   content: string,
 *   timestamp: int,
 *   sequence: int,
 *   execution_id: string,
 *   node_id: string,
 *   metadata: array<string, mixed>,
 * }
 * @phpstan-type TranscriptTool array{job_id: int, label: string, duration_us: int|null}
 * @phpstan-type TranscriptRun array{id: int, tools: list<TranscriptTool>}
 * @phpstan-type TranscriptTurn array{
 *   kind: 'before'|'turn',
 *   number: int|null,
 *   user: TranscriptMessage|null,
 *   time: int|null,
 *   failed: bool,
 *   runs: list<TranscriptRun>,
 *   logs: list<TranscriptMessage>,
 *   notices: list<TranscriptMessage>,
 *   errors: list<TranscriptMessage>,
 *   replies: list<TranscriptMessage>,
 *   partial: bool,
 * }
 * @phpstan-type TranscriptPage array{
 *   turns: list<TranscriptTurn>,
 *   total_turns: int,
 *   page: int,
 *   pages: int,
 *   omitted: int,
 *   runs: array<int, FlowDropPipelineInterface>,
 *   messages: list<FlowDropSessionMessageInterface>,
 * }
 *
 * @internal This class is not part of the public API and may change without notice.
 */
final class SessionTranscriptBuilder {

  /**
   * Turns per page.
   */
  public const PER_PAGE = 20;

  /**
   * The most non-user messages loaded for one page.
   */
  public const MAX_MESSAGES = 400;

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * Loads and groups one page of a session's turns.
   *
   * A page holds PER_PAGE turns, but a turn can hold any number of messages:
   * session 313 on the dev site has one user message and 21,466 others. So
   * the page's user messages are always loaded, and of the rest only the
   * newest MAX_MESSAGES in the page's window. The turns that may have lost
   * older messages are marked `partial`.
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionInterface $session
   *   The session.
   * @param int $page
   *   The page, 0 = the newest turns. Clamped to the last page.
   * @param int $per_page
   *   Turns per page.
   * @param int $max_messages
   *   The most non-user messages loaded for the page.
   *
   * @return TranscriptPage
   *   The page's turns, the counts, the number of messages left out, the run
   *   entities the turns name (keyed by ID) and the message entities printed,
   *   for cacheability.
   */
  public function page(FlowDropSessionInterface $session, int $page = 0, int $per_page = self::PER_PAGE, int $max_messages = self::MAX_MESSAGES): array {
    $storage = $this->entityTypeManager->getStorage('flowdrop_session_message');
    $session_id = $session->id();

    $total = (int) $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('session_id', $session_id)
      ->condition('role', MessageRole::USER)
      ->count()
      ->execute();
    $pages = max(1, (int) ceil($total / $per_page));
    $page = max(0, min($page, $pages - 1));

    $users = [];
    $lower = NULL;
    $upper = NULL;
    if ($total > 0) {
      // The page's user messages, newest first, plus the one after the page
      // (its newer neighbour) as the window's upper bound.
      $offset = $page * $per_page;
      $start = max(0, $offset - 1);
      $user_ids = $storage->getQuery()
        ->accessCheck(FALSE)
        ->condition('session_id', $session_id)
        ->condition('role', MessageRole::USER)
        ->sort('sequence_number', 'DESC')
        ->sort('id', 'DESC')
        ->range($start, $per_page + ($offset - $start))
        ->execute();
      $users = array_values(array_filter(
        $storage->loadMultiple(is_array($user_ids) ? $user_ids : []),
        static fn ($m): bool => $m instanceof FlowDropSessionMessageInterface,
      ));
      usort($users, self::compareEntities(...));
      $upper = $offset > 0 ? array_pop($users) : NULL;
      // The oldest page also holds what came before the first user message.
      $lower = $page === $pages - 1 ? NULL : ($users[0] ?? NULL);
    }

    // The other messages in the window, newest first, at most $max_messages.
    $window = fn () => $this->windowQuery($session_id, $lower, $upper);
    $in_window = (int) $window()->count()->execute();
    $found = $window()
      ->sort('sequence_number', 'DESC')
      ->sort('id', 'DESC')
      ->range(0, $max_messages)
      ->execute();
    $ids = array_filter(is_array($found) ? $found : [], static fn (mixed $id): bool => is_int($id) || is_string($id));
    $messages = $users;
    foreach ($storage->loadMultiple($ids) as $message) {
      if ($message instanceof FlowDropSessionMessageInterface) {
        $messages[] = $message;
      }
    }
    usort($messages, self::compareEntities(...));
    $omitted = max(0, $in_window - count($ids));

    $rows = array_map(self::messageRow(...), $messages);
    $runs = $this->loadRuns($session, $rows);
    $tools = $this->toolCalls(array_keys($runs));

    $first_number = max(1, $total - ($page + 1) * $per_page + 1);
    $turns = self::turns($rows, array_keys($runs), $tools, $first_number);
    if ($omitted > 0) {
      $turns = self::markPartial($turns, $rows, $users);
    }
    return [
      'turns' => $turns,
      'total_turns' => $total,
      'page' => $page,
      'pages' => $pages,
      'omitted' => $omitted,
      'runs' => $runs,
      'messages' => $messages,
    ];
  }

  /**
   * Counts the runs of a session.
   *
   * Every run whose `session_id` is the session, whether or not a message
   * names it.
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionInterface $session
   *   The session.
   *
   * @return int
   *   The number of runs.
   */
  public function countRuns(FlowDropSessionInterface $session): int {
    return (int) $this->entityTypeManager->getStorage('flowdrop_pipeline')->getQuery()
      ->accessCheck(FALSE)
      ->condition('session_id', $session->id())
      ->count()
      ->execute();
  }

  /**
   * The query for the page's non-user messages, between two user messages.
   *
   * @param int|string|null $session_id
   *   The session ID.
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface|null $lower
   *   The page's oldest user message (inclusive bound), or NULL for none.
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface|null $upper
   *   The next page's oldest user message (exclusive bound), or NULL.
   *
   * @return \Drupal\Core\Entity\Query\QueryInterface
   *   The query; ties on sequence_number are cut by ID.
   */
  private function windowQuery(int|string|null $session_id, ?FlowDropSessionMessageInterface $lower, ?FlowDropSessionMessageInterface $upper): QueryInterface {
    $query = $this->entityTypeManager->getStorage('flowdrop_session_message')->getQuery()
      ->accessCheck(FALSE)
      ->condition('session_id', $session_id)
      ->condition('role', MessageRole::USER, '<>');
    if ($lower !== NULL) {
      $after = $query->orConditionGroup()
        ->condition('sequence_number', $lower->getSequenceNumber(), '>')
        ->condition($query->andConditionGroup()
          ->condition('sequence_number', $lower->getSequenceNumber())
          ->condition('id', $lower->id(), '>'));
      $query->condition($after);
    }
    if ($upper !== NULL) {
      $before = $query->orConditionGroup()
        ->condition('sequence_number', $upper->getSequenceNumber(), '<')
        ->condition($query->andConditionGroup()
          ->condition('sequence_number', $upper->getSequenceNumber())
          ->condition('id', $upper->id(), '<'));
      $query->condition($before);
    }
    return $query;
  }

  /**
   * Marks the turns that may have lost older messages to the cap.
   *
   * Every turn that starts before the oldest loaded non-user message may have
   * had messages before it that were left out.
   *
   * @param list<TranscriptTurn> $turns
   *   The turns.
   * @param list<TranscriptMessage> $rows
   *   The loaded messages.
   * @param list<\Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface> $users
   *   The page's user messages.
   *
   * @return list<TranscriptTurn>
   *   The turns, `partial` set where it applies.
   */
  private static function markPartial(array $turns, array $rows, array $users): array {
    $user_ids = [];
    foreach ($users as $user) {
      $user_ids[(int) $user->id()] = TRUE;
    }
    $cutoff = NULL;
    foreach ($rows as $row) {
      if (!isset($user_ids[$row['id']]) && ($cutoff === NULL || self::compareRows($row, $cutoff) < 0)) {
        $cutoff = $row;
      }
    }
    foreach ($turns as &$turn) {
      $start = $turn['user'];
      $turn['partial'] = $cutoff !== NULL && ($start === NULL || self::compareRows($start, $cutoff) < 0);
    }
    unset($turn);
    return $turns;
  }

  /**
   * Groups messages into turns.
   *
   * @param list<TranscriptMessage> $messages
   *   The page's messages, in any order.
   * @param list<int> $run_ids
   *   The IDs of this session's runs; other execution IDs are ignored.
   * @param array<int, list<TranscriptTool>> $tools
   *   The tool calls of each run, by run ID.
   * @param int $first_number
   *   The number of the page's first turn.
   *
   * @return list<TranscriptTurn>
   *   The turns, oldest first; a leading 'before' group when messages precede
   *   the first user message.
   */
  public static function turns(array $messages, array $run_ids, array $tools, int $first_number = 1): array {
    usort($messages, self::compareRows(...));
    $known_runs = array_flip($run_ids);

    /** @var list<TranscriptTurn> $turns */
    $turns = [];
    $by_user = [];
    $run_seen = [];
    foreach ($messages as $message) {
      if ($message['role'] === MessageRole::USER) {
        $by_user[$message['id']] = count($turns);
        $turns[] = self::emptyTurn('turn', $first_number + count($by_user) - 1, $message);
        $run_seen[] = [];
      }
      if ($turns === []) {
        $turns[] = self::emptyTurn('before', NULL, NULL);
        $run_seen[] = [];
      }

      $index = count($turns) - 1;
      $named = $message['metadata']['user_message_id'] ?? NULL;
      if ($message['role'] === MessageRole::SYSTEM && (is_int($named) || (is_string($named) && ctype_digit($named))) && isset($by_user[(int) $named])) {
        $index = $by_user[(int) $named];
      }

      $execution = $message['execution_id'];
      if (ctype_digit($execution) && isset($known_runs[(int) $execution]) && !isset($run_seen[$index][(int) $execution])) {
        $run_seen[$index][(int) $execution] = TRUE;
        $turns[$index]['runs'][] = ['id' => (int) $execution, 'tools' => $tools[(int) $execution] ?? []];
      }

      switch ($message['role']) {
        case MessageRole::USER:
          break;

        case MessageRole::LOG:
          $turns[$index]['logs'][] = $message;
          break;

        case MessageRole::ASSISTANT:
          $turns[$index]['replies'][] = $message;
          break;

        case MessageRole::SYSTEM:
          if (($message['metadata']['level'] ?? NULL) === 'error') {
            $turns[$index]['errors'][] = $message;
            break;
          }
          $turns[$index]['notices'][] = $message;
          break;

        default:
          // An unknown role is shown, as a notice, rather than dropped.
          $turns[$index]['notices'][] = $message;
      }
    }

    foreach ($turns as &$turn) {
      $turn['failed'] = $turn['errors'] !== [] || ($turn['user']['status'] ?? NULL) === 'failed';
    }
    unset($turn);

    return $turns;
  }

  /**
   * Turns a message entity into the array turns() takes.
   *
   * @return TranscriptMessage
   *   The message.
   */
  public static function messageRow(FlowDropSessionMessageInterface $message): array {
    $id = $message->id();
    return [
      'id' => is_numeric($id) ? (int) $id : 0,
      'role' => $message->getRole(),
      'status' => $message->getStatus(),
      'content' => $message->getContent(),
      'timestamp' => $message->getTimestamp(),
      'sequence' => $message->getSequenceNumber(),
      'execution_id' => (string) $message->getExecutionId(),
      'node_id' => (string) $message->getNodeId(),
      'metadata' => self::stringKeyed($message->getMessageMetadata()),
    ];
  }

  /**
   * Loads the runs the messages name that belong to this session.
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionInterface $session
   *   The session.
   * @param list<TranscriptMessage> $rows
   *   The page's messages.
   *
   * @return array<int, \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface>
   *   The runs, by ID, in ID order.
   */
  private function loadRuns(FlowDropSessionInterface $session, array $rows): array {
    $ids = [];
    foreach ($rows as $row) {
      if (ctype_digit($row['execution_id'])) {
        $ids[(int) $row['execution_id']] = TRUE;
      }
    }
    if ($ids === []) {
      return [];
    }
    $storage = $this->entityTypeManager->getStorage('flowdrop_pipeline');
    $found = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('id', array_keys($ids), 'IN')
      ->condition('session_id', $session->id())
      ->sort('id')
      ->execute();
    $runs = [];
    foreach ($storage->loadMultiple($found) as $id => $run) {
      if ($run instanceof FlowDropPipelineInterface) {
        $runs[(int) $id] = $run;
      }
    }
    return $runs;
  }

  /**
   * The tool calls of the given runs, with one query for all of them.
   *
   * @param list<int> $run_ids
   *   Run IDs.
   *
   * @return array<int, list<TranscriptTool>>
   *   By run ID, in job ID order.
   */
  private function toolCalls(array $run_ids): array {
    if ($run_ids === []) {
      return [];
    }
    $storage = $this->entityTypeManager->getStorage('flowdrop_job');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('pipeline_id', $run_ids, 'IN')
      ->sort('id')
      ->execute();
    $tools = [];
    foreach ($storage->loadMultiple($ids) as $job) {
      if (!$job instanceof FlowDropJobInterface) {
        continue;
      }
      $metadata = $job->getMetadata();
      if (empty($metadata['tool_invocation'])) {
        continue;
      }
      $run = $job->get('pipeline_id')->target_id;
      $id = $job->id();
      if (!is_numeric($run) || !is_numeric($id)) {
        continue;
      }
      $us = $metadata['execution_time_us'] ?? NULL;
      $tools[(int) $run][] = [
        'job_id' => (int) $id,
        'label' => (string) $job->label(),
        'duration_us' => is_int($us) ? $us : (is_numeric($us) ? (int) $us : NULL),
      ];
    }
    return $tools;
  }

  /**
   * An empty turn.
   *
   * @param 'before'|'turn' $kind
   *   The kind.
   * @param int|null $number
   *   The turn number.
   * @param TranscriptMessage|null $user
   *   The user message.
   *
   * @return TranscriptTurn
   *   The turn.
   */
  private static function emptyTurn(string $kind, ?int $number, ?array $user): array {
    return [
      'kind' => $kind,
      'number' => $number,
      'user' => $user,
      'time' => $user['timestamp'] ?? NULL,
      'failed' => FALSE,
      'runs' => [],
      'logs' => [],
      'notices' => [],
      'errors' => [],
      'replies' => [],
      'partial' => FALSE,
    ];
  }

  /**
   * Orders message arrays by sequence number, then ID.
   *
   * @param TranscriptMessage $a
   *   A message.
   * @param TranscriptMessage $b
   *   Another message.
   */
  private static function compareRows(array $a, array $b): int {
    return [$a['sequence'], $a['id']] <=> [$b['sequence'], $b['id']];
  }

  /**
   * Orders message entities by sequence number, then ID.
   */
  private static function compareEntities(FlowDropSessionMessageInterface $a, FlowDropSessionMessageInterface $b): int {
    return [$a->getSequenceNumber(), (int) $a->id()] <=> [$b->getSequenceNumber(), (int) $b->id()];
  }

  /**
   * Keeps the string keys of an array.
   *
   * @param array<mixed> $value
   *   An array.
   *
   * @return array<string, mixed>
   *   Its string-keyed entries.
   */
  private static function stringKeyed(array $value): array {
    return array_filter($value, 'is_string', ARRAY_FILTER_USE_KEY);
  }

}
