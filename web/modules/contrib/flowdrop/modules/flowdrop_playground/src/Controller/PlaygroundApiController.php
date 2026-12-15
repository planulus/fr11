<?php

declare(strict_types=1);

namespace Drupal\flowdrop_playground\Controller;

use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\flowdrop\Controller\Api\ApiErrorCode;
use Drupal\flowdrop\Controller\Api\ApiResponseTrait;
use Drupal\flowdrop\Exception\RefusalCodeInterface;
use Drupal\flowdrop_playground\PlaygroundSessionMark;
use Drupal\flowdrop_session\Constants\Permissions as SessionPermissions;
use Drupal\flowdrop_session\DTO\TurnOptions;
use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface;
use Drupal\flowdrop_session\Exception\ConcurrentTurnException;
use Drupal\flowdrop_session\Exception\InvalidTurnInputException;
use Drupal\flowdrop_session\Exception\TurnContentRequiredException;
use Drupal\flowdrop_session\Exception\TurnMessageRefusedException;
use Drupal\flowdrop_session\Exception\MissingWorkflowException;
use Drupal\flowdrop_session\Room\RoomCriteria;
use Drupal\flowdrop_session\Room\RoomRepositoryInterface;
use Drupal\flowdrop_session\Room\RoomSpec;
use Drupal\flowdrop_session\Serializer\SessionApiNormalizer;
use Drupal\flowdrop_session\Service\SessionTurnServiceInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * API Controller for FlowDrop Playground operations.
 *
 * Lists and creates sessions for a workflow (the console's concern), and
 * serves the deprecated per-session doors that have no exact successor on
 * the session surface (send message, single message, message status). The
 * other per-session Playground routes are aliases of flowdrop_session's
 * SessionApiController. Access on every per-session route is the session
 * entity's (`_entity_access`), not this controller's.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
final class PlaygroundApiController extends ControllerBase {

  use ApiResponseTrait;

  /**
   * Constructs a PlaygroundApiController object.
   *
   * @param \Drupal\flowdrop_session\Room\RoomRepositoryInterface $roomRepository
   *   Creates, finds and deletes sessions.
   * @param \Drupal\flowdrop_session\Service\SessionTurnServiceInterface $turnService
   *   The chat-turn service.
   * @param \Drupal\flowdrop_session\Serializer\SessionApiNormalizer $normalizer
   *   The session and message wire.
   */
  public function __construct(
    protected readonly RoomRepositoryInterface $roomRepository,
    protected readonly SessionTurnServiceInterface $turnService,
    protected readonly SessionApiNormalizer $normalizer,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get(RoomRepositoryInterface::class),
      $container->get(SessionTurnServiceInterface::class),
      $container->get(SessionApiNormalizer::class),
    );
  }

  /**
   * Lists playground sessions for a workflow.
   *
   * @param string $workflow_id
   *   The workflow ID.
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request object.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   JSON response with sessions data.
   */
  public function listWorkflowSessions(string $workflow_id, Request $request): JsonResponse {
    try {
      // Verify workflow exists.
      $workflow_storage = $this->entityTypeManager()->getStorage('flowdrop_workflow');
      $workflow = $workflow_storage->load($workflow_id);

      if ($workflow === NULL) {
        return $this->errorResponse('Workflow not found', Response::HTTP_NOT_FOUND, ApiErrorCode::NOT_FOUND);
      }

      // Get query parameters with standardized defaults.
      $limit = min(100, max(1, (int) $request->query->get('limit', 50)));
      $offset = max(0, (int) $request->query->get('offset', 0));

      // Optional `?ids=` filter restricts the result to a specific set of
      // session IDs (comma-separated). The single-session playground page uses
      // it to pin the in-app session list to exactly the session whose URL the
      // user is on, so sibling sessions are never sent to the browser.
      $idsParam = trim((string) $request->query->get('ids', ''));
      $idsFilter = NULL;
      if ($idsParam !== '') {
        $idsFilter = array_values(array_filter(
          array_map('intval', explode(',', $idsParam)),
          static fn (int $id): bool => $id > 0,
        ));
        if ($idsFilter === []) {
          // The caller explicitly asked for no sessions — short-circuit.
          return $this->paginatedResponse([], 0, $limit, $offset);
        }
      }

      // Determine if user can view all sessions or only their own.
      $current_user = $this->currentUser();
      $user_id = NULL;

      if (!$current_user->hasPermission(SessionPermissions::VIEW_ANY)) {
        $user_id = (int) $current_user->id();
      }

      $criteria = RoomCriteria::forWorkflow($workflow_id)->ownedBy($user_id);
      if ($idsFilter !== NULL) {
        $criteria = $criteria->withIds($idsFilter);
      }

      $data = [];
      foreach ($this->roomRepository->find($criteria->range($limit, $offset)) as $session) {
        $data[] = $this->normalizer->normalizeSession($session);
      }

      // Total for pagination: same filters, access-checked, no page.
      $total = $this->roomRepository->count($criteria);

      return $this->paginatedResponse($data, $total, $limit, $offset);

    }
    catch (\Exception $e) {
      $this->getLogger('flowdrop_playground')->error('Error listing sessions: @message', [
        '@message' => $e->getMessage(),
      ]);

      return $this->errorResponse('Internal server error', Response::HTTP_INTERNAL_SERVER_ERROR, ApiErrorCode::INTERNAL_ERROR);
    }
  }

  /**
   * Creates a new playground session for a workflow.
   *
   * @param string $workflow_id
   *   The workflow ID.
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request object.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   JSON response with the created session.
   */
  public function createSession(string $workflow_id, Request $request): JsonResponse {
    try {
      // Verify workflow exists.
      $workflow_storage = $this->entityTypeManager()->getStorage('flowdrop_workflow');
      $workflow = $workflow_storage->load($workflow_id);

      if (!$workflow instanceof WorkflowDefinitionInterface) {
        return $this->errorResponse('Workflow not found', Response::HTTP_NOT_FOUND, ApiErrorCode::NOT_FOUND);
      }

      // The body is optional, so an absent one still means "no options" —
      // but a body that was actually sent goes through the shared decoder,
      // which bounds size and nesting. Tolerating malformed JSON here used
      // to create the session as if nothing had been sent.
      try {
        $data = $request->getContent() === '' ? [] : $this->decodeJsonRequest($request);
      }
      catch (HttpExceptionInterface $e) {
        $code = $e instanceof RefusalCodeInterface ? $e->getErrorCode() : NULL;
        return $this->errorResponse($e->getMessage(), Response::HTTP_BAD_REQUEST, $code);
      }

      $name = isset($data['name']) && is_string($data['name']) ? $data['name'] : NULL;
      $metadata = [];
      if (isset($data['metadata']) && is_array($data['metadata'])) {
        foreach ($data['metadata'] as $key => $value) {
          $metadata[(string) $key] = $value;
        }
      }

      // The editor sends a "Session N" placeholder when the user typed no
      // name; it may be stale, so it means "no name" (the workflow label).
      if ($name !== NULL && preg_match('/^Session \d+$/', $name) === 1) {
        $name = NULL;
      }
      $session = $this->roomRepository->create(
        PlaygroundSessionMark::stamp(RoomSpec::forWorkflow($workflow)->named($name)->meta($metadata)),
      );

      return $this->successResponse(
        $this->normalizer->normalizeSession($session),
        Response::HTTP_CREATED
      );

    }
    catch (\Exception $e) {
      $this->getLogger('flowdrop_playground')->error('Error creating session: @message', [
        '@message' => $e->getMessage(),
      ]);

      return $this->errorResponse('Failed to create session', Response::HTTP_INTERNAL_SERVER_ERROR, ApiErrorCode::INTERNAL_ERROR);
    }
  }

  /**
   * Sends a message to a playground session.
   *
   * Deprecated alias of the session turn route, removed in 3.0: the same
   * turn, answered with the user's message row (200) instead of the turn
   * result (202), and with this door's own refusal wording.
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionInterface $flowdrop_session
   *   The session, upcast from its UUID.
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request object.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   JSON response with the sent message.
   */
  public function sendMessage(FlowDropSessionInterface $flowdrop_session, Request $request): JsonResponse {
    try {
      // Parse request body.
      $data = $this->decodeJsonRequest($request);

      $inputs = [];
      if (isset($data['inputs']) && is_array($data['inputs'])) {
        foreach ($data['inputs'] as $key => $value) {
          $inputs[(string) $key] = $value;
        }
      }

      // Content, or inputs alone: a turn on a form-only workflow carries no
      // message.
      $content = $data['content'] ?? ($inputs !== [] ? '' : NULL);
      if (!is_string($content)) {
        return $this->errorResponse('Message content is required', Response::HTTP_BAD_REQUEST, ApiErrorCode::INVALID_REQUEST_BODY);
      }

      // The chat-turn verb owns the post + execute composition, including
      // the concurrent-turn guard that used to live here as isRunning().
      $result = $this->turnService->executeTurn(
        (string) $flowdrop_session->id(),
        $content,
        new TurnOptions(inputs: $inputs),
      );

      $message = $this->entityTypeManager()
        ->getStorage('flowdrop_session_message')
        ->load($result->userMessageId);
      if (!$message instanceof FlowDropSessionMessageInterface) {
        return $this->errorResponse('Failed to send message', Response::HTTP_INTERNAL_SERVER_ERROR, ApiErrorCode::INTERNAL_ERROR);
      }

      // Format via the batch path so the response carries the same lineage
      // fields (rootPipelineId / parentPipelineId) as the getMessages list.
      return $this->successResponse(
        $this->normalizer->normalizeMessages([$message])[0]
      );

    }
    catch (HttpExceptionInterface $e) {
      // The shared decoder signals a malformed body by throwing. Without this
      // arm the generic \Exception backstop below would report a client error
      // as a 500, because BadRequestHttpException is an \Exception too.
      $code = $e instanceof RefusalCodeInterface ? $e->getErrorCode() : NULL;
      return $this->errorResponse($e->getMessage(), Response::HTTP_BAD_REQUEST, $code);
    }
    catch (ConcurrentTurnException $e) {
      return $this->errorResponse('Session is already executing', Response::HTTP_CONFLICT, $e->getErrorCode());
    }
    catch (InvalidTurnInputException $e) {
      // Inputs the workflow does not declare — a client error, not a server
      // one. Same status and same body as the canonical turn route; without
      // this arm the generic \Exception backstop below reports it as a 500
      // and the caller never learns which input was refused.
      return $this->errorResponse($e->getMessage(), Response::HTTP_BAD_REQUEST, $e->getErrorCode());
    }
    catch (TurnMessageRefusedException $e) {
      // A message to a form-only workflow — same status and body as the
      // canonical turn route; the message names the fix.
      return $this->errorResponse($e->getMessage(), Response::HTTP_BAD_REQUEST, $e->getErrorCode());
    }
    catch (TurnContentRequiredException $e) {
      // An empty message to a workflow that takes one, with no inputs — the
      // same refusal as the canonical turn route.
      return $this->errorResponse($e->getMessage(), Response::HTTP_BAD_REQUEST, $e->getErrorCode());
    }
    catch (MissingWorkflowException $e) {
      // A state problem on the session, not a malformed request — same
      // status and body as the canonical turn route. The detail goes to
      // the logger; no wide \RuntimeException arm, so anything else falls
      // through to the 500 backstop instead of masquerading as a 409.
      $this->getLogger('flowdrop_playground')->warning('Turn refused: @message', [
        '@message' => $e->getMessage(),
      ]);
      return $this->errorResponse('Session has no associated workflow', Response::HTTP_CONFLICT, $e->getErrorCode());
    }
    catch (\Exception $e) {
      $this->getLogger('flowdrop_playground')->error('Error sending message: @message', [
        '@message' => $e->getMessage(),
      ]);

      return $this->errorResponse('Failed to send message', Response::HTTP_INTERNAL_SERVER_ERROR, ApiErrorCode::INTERNAL_ERROR);
    }
  }

  /**
   * Gets a single message by ID.
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionInterface $flowdrop_session
   *   The session, upcast from its UUID.
   * @param string $message_id
   *   The message UUID.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   JSON response with message data.
   */
  public function getMessage(FlowDropSessionInterface $flowdrop_session, string $message_id): JsonResponse {
    try {
      $message = $this->loadMessageByUuid($message_id);

      if ($message === NULL) {
        return $this->errorResponse('Message not found', Response::HTTP_NOT_FOUND, ApiErrorCode::NOT_FOUND);
      }

      // Verify message belongs to session. Cast both sides: entity keys come
      // back from storage as strings (the MySQL driver stringifies fetches)
      // while getSessionId() is typed int, so a strict comparison without the
      // cast rejects every message, including the session's own.
      if ($message->getSessionId() !== (int) $flowdrop_session->id()) {
        return $this->errorResponse('Message does not belong to this session', Response::HTTP_NOT_FOUND, ApiErrorCode::NOT_FOUND);
      }

      // Format via the batch path so the response carries the same lineage
      // fields (rootPipelineId / parentPipelineId) as the getMessages list.
      return $this->successResponse(
        $this->normalizer->normalizeMessages([$message])[0]
      );

    }
    catch (\Exception $e) {
      $this->getLogger('flowdrop_playground')->error('Error getting message: @message', [
        '@message' => $e->getMessage(),
      ]);

      return $this->errorResponse('Internal server error', Response::HTTP_INTERNAL_SERVER_ERROR, ApiErrorCode::INTERNAL_ERROR);
    }
  }

  /**
   * Gets the status of a message (lightweight polling endpoint).
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionInterface $flowdrop_session
   *   The session, upcast from its UUID.
   * @param string $message_id
   *   The message UUID.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   JSON response with message status.
   */
  public function getMessageStatus(FlowDropSessionInterface $flowdrop_session, string $message_id): JsonResponse {
    try {
      $message = $this->loadMessageByUuid($message_id);

      if ($message === NULL) {
        return $this->errorResponse('Message not found', Response::HTTP_NOT_FOUND, ApiErrorCode::NOT_FOUND);
      }

      // Verify message belongs to session. Cast both sides: entity keys come
      // back from storage as strings (the MySQL driver stringifies fetches)
      // while getSessionId() is typed int, so a strict comparison without the
      // cast rejects every message, including the session's own.
      if ($message->getSessionId() !== (int) $flowdrop_session->id()) {
        return $this->errorResponse('Message does not belong to this session', Response::HTTP_NOT_FOUND, ApiErrorCode::NOT_FOUND);
      }

      return $this->successResponse([
        'id' => $message->uuid(),
        'status' => $message->getStatus(),
        'sequenceNumber' => $message->getSequenceNumber(),
        'timestamp' => date('c', $message->getTimestamp()),
      ]);

    }
    catch (\Exception $e) {
      $this->getLogger('flowdrop_playground')->error('Error getting message status: @message', [
        '@message' => $e->getMessage(),
      ]);

      return $this->errorResponse('Internal server error', Response::HTTP_INTERNAL_SERVER_ERROR, ApiErrorCode::INTERNAL_ERROR);
    }
  }

  /**
   * Loads a message by UUID, bypassing the entity cache.
   *
   * `getMessageStatus()` is a poll and races the turn that writes the row,
   * so it reads through the cache for the same reason the session UUID
   * converter does (#3592435).
   *
   * @param string $uuid
   *   The message UUID.
   *
   * @return \Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface|null
   *   The message entity or NULL if not found.
   */
  protected function loadMessageByUuid(string $uuid): ?FlowDropSessionMessageInterface {
    $storage = $this->entityTypeManager()->getStorage('flowdrop_session_message');

    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('uuid', $uuid)
      ->range(0, 1)
      ->execute();

    if (empty($ids)) {
      return NULL;
    }

    $id = (int) reset($ids);
    $storage->resetCache([$id]);
    $entity = $storage->load($id);
    return $entity instanceof FlowDropSessionMessageInterface ? $entity : NULL;
  }

}
