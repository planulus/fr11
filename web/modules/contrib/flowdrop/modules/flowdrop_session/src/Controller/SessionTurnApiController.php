<?php

declare(strict_types=1);

namespace Drupal\flowdrop_session\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\flowdrop\Controller\Api\ApiErrorCode;
use Drupal\flowdrop\Controller\Api\ApiResponseTrait;
use Drupal\flowdrop\Exception\RefusalCodeInterface;
use Drupal\flowdrop_session\DTO\TurnOptions;
use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use Drupal\flowdrop_session\Exception\ConcurrentTurnException;
use Drupal\flowdrop_session\Exception\InvalidTurnInputException;
use Drupal\flowdrop_session\Exception\MissingWorkflowException;
use Drupal\flowdrop_session\Exception\TurnContentRequiredException;
use Drupal\flowdrop_session\Exception\TurnMessageRefusedException;
use Drupal\flowdrop_session\Service\SessionTurnServiceInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * HTTP boundary for the chat-turn verb.
 *
 * Thin layer over {@see SessionTurnServiceInterface}. Parses the request,
 * hands off to the turn service, maps the result (or typed exceptions) to
 * HTTP status codes. No `wait` over HTTP — the session turn events are the
 * completion signal (see docs/reference/api/session-turn-events.md).
 *
 * @internal
 */
final class SessionTurnApiController extends ControllerBase {

  use ApiResponseTrait;

  public function __construct(
    private readonly SessionTurnServiceInterface $turnService,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get(SessionTurnServiceInterface::class),
    );
  }

  /**
   * POST /api/flowdrop/session/{flowdrop_session}/turn.
   *
   * Body: `{ "content"?: "...", "inputs"?: { <port_name>: <value>, ... } }`.
   * A workflow that takes a message needs `content` unless the turn carries
   * `inputs` (400, INVALID_REQUEST_BODY). A turn on a form-only workflow runs
   * on `inputs` alone and refuses `content` (400, MESSAGE_NOT_ACCEPTED); a
   * workflow that takes no message and declares no inputs runs on an empty
   * body (`{}`).
   *
   * Returns 202 with the TurnResult shape: `{ sessionId, userMessageId,
   * pipelineId, status, assistantMessageIds, finalAssistantMessageId,
   * finalAssistantMessage, artifacts, outputs }` (`outputs` is filled only
   * by a waited turn, so always empty here). The userMessageId doubles
   * as the turn id in the session turn events. pipelineId is null at this
   * point — the pipeline entity is created after the HTTP response; the
   * `session.turn.started` event carries it once execution starts.
   *
   * 409 when the session is already running a turn (post again once the
   * `session.turn.completed` event for the in-flight turn arrives), or
   * when the session has no associated workflow — a state problem on the
   * session, not a malformed request.
   */
  public function executeTurn(FlowDropSessionInterface $flowdrop_session, Request $request): JsonResponse {
    // An absent body fails the "content" check below; anything else goes
    // through the shared decoder, so this door bounds size and nesting
    // exactly like every other JSON door.
    try {
      $payload = $request->getContent() === '' ? [] : $this->decodeJsonRequest($request);
    }
    catch (HttpExceptionInterface $e) {
      $code = $e instanceof RefusalCodeInterface ? $e->getErrorCode() : NULL;
      return $this->errorResponse($e->getMessage(), Response::HTTP_BAD_REQUEST, $code);
    }

    $inputs = $payload['inputs'] ?? [];
    if (!is_array($inputs)) {
      return $this->errorResponse('"inputs" must be an object', Response::HTTP_BAD_REQUEST, ApiErrorCode::INVALID_REQUEST_BODY);
    }

    // A turn on inputs alone, or on nothing (a run-only workflow), has no
    // content. Whether a workflow that takes a message may go without one is
    // the service's call: it holds the binding.
    $content = $payload['content'] ?? '';
    if (!is_string($content)) {
      return $this->errorResponse('"content" is required and must be a non-empty string', Response::HTTP_BAD_REQUEST, ApiErrorCode::INVALID_REQUEST_BODY);
    }
    $namedInputs = [];
    foreach ($inputs as $name => $value) {
      $namedInputs[(string) $name] = $value;
    }

    try {
      $result = $this->turnService->executeTurn(
        (string) $flowdrop_session->id(),
        $content,
        new TurnOptions(inputs: $namedInputs),
      );
    }
    catch (ConcurrentTurnException $e) {
      return $this->errorResponse($e->getMessage(), Response::HTTP_CONFLICT, $e->getErrorCode());
    }
    catch (InvalidTurnInputException $e) {
      // Inputs the workflow does not declare — the same refusal, and the
      // same status, the launch endpoint gives for the same body.
      return $this->errorResponse($e->getMessage(), Response::HTTP_BAD_REQUEST, $e->getErrorCode());
    }
    catch (TurnMessageRefusedException $e) {
      // A message to a form-only workflow: the body names the fix.
      return $this->errorResponse($e->getMessage(), Response::HTTP_BAD_REQUEST, $e->getErrorCode());
    }
    catch (TurnContentRequiredException $e) {
      // A message-taking workflow with neither content nor inputs.
      return $this->errorResponse($e->getMessage(), Response::HTTP_BAD_REQUEST, $e->getErrorCode());
    }
    catch (MissingWorkflowException $e) {
      // A state problem on the session, not a malformed request. The
      // response body stays generic; the detail goes to the logger. No
      // wide \RuntimeException arm here — anything else is a real 500 and
      // must surface as one.
      $this->getLogger('flowdrop_session')->warning('Turn refused: @message', [
        '@message' => $e->getMessage(),
      ]);
      return $this->errorResponse('Session has no associated workflow', Response::HTTP_CONFLICT, $e->getErrorCode());
    }

    return $this->successResponse(
      [
        'sessionId' => $result->sessionId,
        'userMessageId' => $result->userMessageId,
        'pipelineId' => $result->pipelineId,
        'status' => $result->status,
        'assistantMessageIds' => $result->assistantMessageIds,
        'finalAssistantMessageId' => $result->finalAssistantMessageId,
        'finalAssistantMessage' => $result->finalAssistantMessage,
        'artifacts' => $result->artifacts,
        'outputs' => $result->outputs,
      ],
      Response::HTTP_ACCEPTED,
    );
  }

}
