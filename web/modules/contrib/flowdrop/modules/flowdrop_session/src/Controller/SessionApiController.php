<?php

declare(strict_types=1);

namespace Drupal\flowdrop_session\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\flowdrop\Controller\Api\ApiErrorCode;
use Drupal\flowdrop\Controller\Api\ApiResponseTrait;
use Drupal\flowdrop_session\Api\SessionErrorCode;
use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use Drupal\flowdrop_session\Room\MessageQuery;
use Drupal\flowdrop_session\Room\RoomReaderInterface;
use Drupal\flowdrop_session\Room\RoomRepositoryInterface;
use Drupal\flowdrop_session\Run\SessionRunReaderInterface;
use Drupal\flowdrop_pipeline\Service\WorkflowStamp;
use Drupal\flowdrop_session\Serializer\SessionApiNormalizer;
use Drupal\flowdrop_session\Service\SessionRunControlInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * One session's HTTP surface: read, delete, page messages, stop, reset.
 *
 * Served under `/api/flowdrop/sessions/{uuid}` whichever client created the
 * session. The turn door on the same prefix is
 * {@see SessionTurnApiController::executeTurn()}. Every route upcasts the
 * UUID with `SessionUuidConverter` (404 for an unknown one) and is guarded
 * by `_entity_access` on the session, so access lives in
 * `FlowDropSessionAccessControlHandler` and nowhere else; stop and reset
 * also need the `execute session workflow` capability. The Playground's
 * per-session routes are deprecated aliases of these routes.
 *
 * @internal
 */
final class SessionApiController extends ControllerBase {

  use ApiResponseTrait;

  public function __construct(
    private readonly RoomRepositoryInterface $roomRepository,
    private readonly RoomReaderInterface $roomReader,
    private readonly SessionRunControlInterface $runControl,
    private readonly SessionApiNormalizer $normalizer,
    private readonly SessionRunReaderInterface $runReader,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get(RoomRepositoryInterface::class),
      $container->get(RoomReaderInterface::class),
      $container->get(SessionRunControlInterface::class),
      $container->get(SessionApiNormalizer::class),
      $container->get(SessionRunReaderInterface::class),
    );
  }

  /**
   * GET /api/flowdrop/sessions/{uuid}: the session row.
   */
  public function getSession(FlowDropSessionInterface $flowdrop_session): JsonResponse {
    try {
      return $this->successResponse($this->normalizer->normalizeSession($flowdrop_session));
    }
    catch (\Exception $e) {
      return $this->failure('Error getting session', 'Internal server error', $e);
    }
  }

  /**
   * DELETE /api/flowdrop/sessions/{uuid}.
   */
  public function deleteSession(FlowDropSessionInterface $flowdrop_session): JsonResponse {
    try {
      $this->roomRepository->delete($flowdrop_session);
      return $this->successResponse(NULL);
    }
    catch (\Exception $e) {
      return $this->failure('Error deleting session', 'Failed to delete session', $e);
    }
  }

  /**
   * GET /api/flowdrop/sessions/{uuid}/messages: one page of the room.
   *
   * Query: `limit` (1–100, default 50), `since` (forward cursor, live
   * tailing), `before` (backward cursor, scroll-up history), `latest`
   * (initial load: the newest page). Answers its own envelope
   * `{success, data, hasMore, hasOlder, sessionStatus}` — the flags sit at
   * the top level, not under `pagination`.
   */
  public function getMessages(FlowDropSessionInterface $flowdrop_session, Request $request): JsonResponse {
    try {
      $limit = min(100, max(1, (int) $request->query->get('limit', 50)));
      $since = $request->query->get('since');
      $before = $request->query->get('before');
      $latest = $request->query->getBoolean('latest', FALSE);

      // Forward cursor (live tailing): messages newer than `since`.
      $after_sequence = NULL;
      if ($since !== NULL && ctype_digit((string) $since)) {
        $after_sequence = (int) $since;
      }
      // Backward cursor (scroll-up history): messages older than `before`.
      $before_sequence = NULL;
      if ($before !== NULL && ctype_digit((string) $before)) {
        $before_sequence = (int) $before;
      }

      // The window: `before` (scroll back) wins over `latest` (initial
      // load); otherwise the oldest page. `since` (tailing) is a lower bound
      // on whichever window applies, so `?since=N` alone is the page right
      // after N.
      $query = match (TRUE) {
        $before_sequence !== NULL => MessageQuery::page($limit, $before_sequence),
        $latest => MessageQuery::latest($limit),
        default => MessageQuery::earliest($limit),
      };
      if ($after_sequence !== NULL) {
        $query = $query->above($after_sequence);
      }
      $messages = $this->roomReader->read($flowdrop_session, $query);

      // Batched so pipeline lineage (root / parent) is resolved in one query
      // per session rather than per message.
      $data = $this->normalizer->normalizeMessages($messages);

      // hasMore: page fullness — there may be more beyond this page.
      $has_more = count($data) === $limit;

      // hasOlder: whether scrolling up will yield more history. The page is
      // always ascending, so the first element carries the lowest sequence
      // number seen here. Authoritative (a bounded lookup) rather than
      // inferred from page fullness, so the client avoids a speculative
      // empty fetch at the exact-multiple boundary.
      $has_older = FALSE;
      if ($data !== []) {
        $rawOldest = $data[0]['sequenceNumber'] ?? 0;
        $oldest = is_numeric($rawOldest) ? (int) $rawOldest : 0;
        $has_older = $oldest > 0
          && $this->roomReader->count($flowdrop_session, MessageQuery::page(1, $oldest)) > 0;
      }

      return new JsonResponse([
        'success' => TRUE,
        'data' => $data,
        'hasMore' => $has_more,
        'hasOlder' => $has_older,
        'sessionStatus' => $flowdrop_session->getStatus(),
      ]);
    }
    catch (\Exception $e) {
      return $this->failure('Error getting messages', 'Internal server error', $e);
    }
  }

  /**
   * GET /api/flowdrop/sessions/{uuid}/runs: the session's runs, bounded.
   *
   * Query: `limit` (1-100, default 50): the newest runs. Answers `{success,
   * data: {workflowVersion, runs}}`: `workflowVersion` is the session's
   * workflow as it is now (NULL when the workflow is gone), each run carries
   * the version it ran (NULL for a run started before 2.7.0), so a client
   * compares the two.
   */
  public function getRuns(FlowDropSessionInterface $flowdrop_session, Request $request): JsonResponse {
    try {
      $limit = (int) $request->query->get('limit', 50);
      $workflow = $flowdrop_session->getWorkflow();
      return $this->successResponse([
        'workflowVersion' => $workflow !== NULL ? WorkflowStamp::of($workflow)['version'] : NULL,
        'runs' => $this->runReader->listForSession($flowdrop_session, $limit > 0 ? $limit : 50),
      ]);
    }
    catch (\Exception $e) {
      return $this->failure('Error getting runs', 'Internal server error', $e);
    }
  }

  /**
   * POST /api/flowdrop/sessions/{uuid}/stop: stops the running turn.
   *
   * A session waiting for input (`awaiting_input`) is stopped too: its paused
   * pipeline is cancelled and its pending interrupts end with it. 409
   * `EXECUTION_NOT_RUNNING` when the session is neither running nor waiting.
   */
  public function stop(FlowDropSessionInterface $flowdrop_session): JsonResponse {
    try {
      if (!$this->runControl->isStoppable($flowdrop_session)) {
        return $this->errorResponse('No execution is running', Response::HTTP_CONFLICT, SessionErrorCode::EXECUTION_NOT_RUNNING);
      }
      $this->runControl->stop($flowdrop_session);
      return $this->successResponse(NULL);
    }
    catch (\Exception $e) {
      return $this->failure('Error stopping execution', 'Failed to stop execution', $e);
    }
  }

  /**
   * POST /api/flowdrop/sessions/{uuid}/reset: recovers a stuck session.
   *
   * Sets the session idle, cancels pending and processing messages and
   * clears pending interrupt state. Answers `{session, resetCount}`.
   */
  public function reset(FlowDropSessionInterface $flowdrop_session): JsonResponse {
    try {
      $resetCount = $this->runControl->reset($flowdrop_session);
      return $this->successResponse([
        'session' => $this->normalizer->normalizeSession($flowdrop_session),
        'resetCount' => $resetCount,
      ]);
    }
    catch (\Exception $e) {
      return $this->failure('Error resetting session', 'Failed to reset session', $e);
    }
  }

  /**
   * Logs an unexpected failure and answers the generic 500.
   *
   * @param string $logPrefix
   *   What failed, for the log line.
   * @param string $publicMessage
   *   The fixed string the response carries (API-7: never the exception's).
   * @param \Exception $e
   *   The failure.
   */
  private function failure(string $logPrefix, string $publicMessage, \Exception $e): JsonResponse {
    $this->getLogger('flowdrop_session')->error('@prefix: @message', [
      '@prefix' => $logPrefix,
      '@message' => $e->getMessage(),
    ]);
    return $this->errorResponse($publicMessage, Response::HTTP_INTERNAL_SERVER_ERROR, ApiErrorCode::INTERNAL_ERROR);
  }

}
