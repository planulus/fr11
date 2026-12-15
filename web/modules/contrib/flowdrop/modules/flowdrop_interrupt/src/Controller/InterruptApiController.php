<?php

declare(strict_types=1);

namespace Drupal\flowdrop_interrupt\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\flowdrop\Controller\Api\ApiErrorCode;
use Drupal\flowdrop\Controller\Api\ApiResponseTrait;
use Drupal\flowdrop\Exception\RefusalCodeInterface;
use Drupal\flowdrop_interrupt\Api\InterruptErrorCode;
use Drupal\flowdrop_interrupt\Enum\InterruptDirection;
use Drupal\flowdrop_interrupt\Enum\InterruptType;
use Drupal\flowdrop_interrupt\Service\InterruptManagerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Controller for FlowDrop Interrupt API endpoints.
 *
 * Provides REST API endpoints for managing interrupt requests,
 * including listing, viewing, resolving, and cancelling interrupts.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
final class InterruptApiController extends ControllerBase {

  use ApiResponseTrait;

  /**
   * Constructs a new InterruptApiController.
   *
   * @param \Drupal\flowdrop_interrupt\Service\InterruptManagerInterface $interruptManager
   *   The interrupt manager service.
   */
  public function __construct(
    protected readonly InterruptManagerInterface $interruptManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get("flowdrop_interrupt.manager")
    );
  }

  /**
   * Gets an interrupt by UUID.
   *
   * @param string $interrupt_id
   *   The interrupt UUID.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   JSON response with interrupt details.
   */
  public function getInterrupt(string $interrupt_id): JsonResponse {
    $interrupt = $this->interruptManager->getInterrupt($interrupt_id);

    if ($interrupt === NULL) {
      return $this->errorResponse("Interrupt not found", Response::HTTP_NOT_FOUND, ApiErrorCode::NOT_FOUND);
    }

    // Check entity-level access for ownership-based permissions.
    if (!$interrupt->access('view', $this->currentUser())) {
      return $this->errorResponse("Access denied", Response::HTTP_FORBIDDEN, ApiErrorCode::ACCESS_DENIED);
    }

    return $this->successResponse($interrupt->toApiArray());
  }

  /**
   * Resolves an interrupt with user input.
   *
   * @param string $interrupt_id
   *   The interrupt UUID.
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The HTTP request.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   JSON response with resolution result.
   */
  public function resolveInterrupt(string $interrupt_id, Request $request): JsonResponse {
    $data = $this->decodeJsonRequest($request);

    if (!array_key_exists("value", $data)) {
      return $this->errorResponse("Missing required field: value", Response::HTTP_BAD_REQUEST, ApiErrorCode::INVALID_REQUEST_BODY);
    }

    $value = $data["value"];

    // Check entity-level access for ownership-based permissions.
    $interruptEntity = $this->interruptManager->getInterrupt($interrupt_id);
    if ($interruptEntity === NULL) {
      return $this->errorResponse("Interrupt not found", Response::HTTP_NOT_FOUND, ApiErrorCode::NOT_FOUND);
    }
    if (!$interruptEntity->access('resolve', $this->currentUser())) {
      return $this->errorResponse("Access denied", Response::HTTP_FORBIDDEN, ApiErrorCode::ACCESS_DENIED);
    }

    try {
      $currentUser = $this->currentUser();
      $userId = $currentUser->isAuthenticated() ? (int) $currentUser->id() : NULL;

      $interrupt = $this->interruptManager->resolveInterrupt(
        $interrupt_id,
        $value,
        $userId
      );

      if ($interrupt === NULL) {
        return $this->errorResponse("Interrupt not found", Response::HTTP_NOT_FOUND, ApiErrorCode::NOT_FOUND);
      }

      return $this->successResponse($interrupt->toApiArray());
    }
    catch (\InvalidArgumentException $e) {
      // The manager throws a typed refusal for each of the three conditions
      // it refuses on — lock contention, "not pending", "expired" — and each
      // carries its own code (API-8), so nothing here reads the message. The
      // instanceof guard leaves any other \InvalidArgumentException from the
      // call path answering the same 409 uncoded, rather than borrowing a
      // code that would not fit it.
      return $this->errorResponse(
        $e->getMessage(),
        Response::HTTP_CONFLICT,
        $e instanceof RefusalCodeInterface ? $e->getErrorCode() : NULL,
      );
    }
    catch (\Exception $e) {
      $this->getLogger("flowdrop_interrupt")->error(
        "Error resolving interrupt @id: @message",
        ["@id" => $interrupt_id, "@message" => $e->getMessage()]
      );

      return $this->errorResponse(
        "An error occurred while resolving the interrupt",
        Response::HTTP_INTERNAL_SERVER_ERROR,
        ApiErrorCode::INTERNAL_ERROR
      );
    }
  }

  /**
   * Resolves an interrupt from a machine caller.
   *
   * The human-facing resolve route requires a session-bound CSRF token, which
   * a machine caller has no way to obtain — a basic-auth POST there is a flat
   * 403. This route is the same operation with the machine's threat model:
   * CSRF protection guards cookie-authenticated browsers, so the route
   * declares `_auth: [basic_auth]` and drops the token requirement rather
   * than keeping a check that only blocks legitimate callers.
   *
   * Authorisation is the dedicated `resolve flowdrop interrupts via callback`
   * permission plus the unguessable interrupt UUID. It deliberately does NOT
   * accept the human resolve permissions: a service account that may answer
   * an outbound call should not thereby gain the inbox.
   *
   * Scoped to the machine-facing interrupt TYPE, not merely the direction.
   * Only {@see InterruptType::ExternalCall} is answerable here: it is the one
   * interrupt a remote system was actually invited to answer. Every HITL
   * shape (confirmation / choice / text / form / schema_form) is outward too,
   * so a direction-only guard would let a callback credential answer a
   * human's approval prompt — exactly the grant this permission promises not
   * to include.
   *
   * The direction guard is kept behind it as defence in depth: nothing at the
   * storage layer forbids an inward-stamped `external_call` row, and an
   * inward signal is an operator acting on a pipeline from outside — resolving
   * a Pause is what resumes a run, not a callback credential's business.
   *
   * @param string $interrupt_id
   *   The interrupt UUID.
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The HTTP request.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   JSON response with resolution result.
   */
  public function callbackResolveInterrupt(string $interrupt_id, Request $request): JsonResponse {
    $data = $this->decodeJsonRequest($request);

    if (!array_key_exists("value", $data)) {
      return $this->errorResponse("Missing required field: value", Response::HTTP_BAD_REQUEST, ApiErrorCode::INVALID_REQUEST_BODY);
    }

    $interrupt = $this->interruptManager->getInterrupt($interrupt_id);
    if ($interrupt === NULL) {
      return $this->errorResponse("Interrupt not found", Response::HTTP_NOT_FOUND, ApiErrorCode::NOT_FOUND);
    }
    if ($interrupt->getType() !== InterruptType::ExternalCall) {
      return $this->errorResponse(
        "Interrupt {$interrupt_id} is a {$interrupt->getType()->value} interrupt; only external_call interrupts can be resolved via callback",
        Response::HTTP_CONFLICT,
        InterruptErrorCode::CALLBACK_WRONG_TYPE,
      );
    }
    if ($interrupt->getDirection() !== InterruptDirection::Outward) {
      return $this->errorResponse(
        "Interrupt {$interrupt_id} is an inward signal and cannot be resolved via callback",
        Response::HTTP_CONFLICT,
        InterruptErrorCode::CALLBACK_WRONG_DIRECTION,
      );
    }

    try {
      // Pending-ness and expiry are the manager's checks, not ours; it throws
      // a typed \InvalidArgumentException for both, which is the 409 below.
      $resolved = $this->interruptManager->resolveInterrupt($interrupt_id, $data["value"]);

      if ($resolved === NULL) {
        return $this->errorResponse("Interrupt not found", Response::HTTP_NOT_FOUND, ApiErrorCode::NOT_FOUND);
      }

      return $this->successResponse($resolved->toApiArray());
    }
    catch (\InvalidArgumentException $e) {
      // Coded the same way as resolveInterrupt() above: the manager's typed
      // refusals name the condition, so "not pending" and "expired" reach a
      // callback caller as distinct codes (API-8).
      return $this->errorResponse(
        $e->getMessage(),
        Response::HTTP_CONFLICT,
        $e instanceof RefusalCodeInterface ? $e->getErrorCode() : NULL,
      );
    }
    catch (\Exception $e) {
      $this->getLogger("flowdrop_interrupt")->error(
        "Error resolving interrupt @id via callback: @message",
        ["@id" => $interrupt_id, "@message" => $e->getMessage()]
      );

      return $this->errorResponse(
        "An error occurred while resolving the interrupt",
        Response::HTTP_INTERNAL_SERVER_ERROR,
        ApiErrorCode::INTERNAL_ERROR
      );
    }
  }

  /**
   * Cancels an interrupt.
   *
   * @param string $interrupt_id
   *   The interrupt UUID.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   JSON response with cancellation result.
   */
  public function cancelInterrupt(string $interrupt_id): JsonResponse {
    // Check entity-level access for ownership-based permissions.
    $interruptEntity = $this->interruptManager->getInterrupt($interrupt_id);
    if ($interruptEntity === NULL) {
      return $this->errorResponse("Interrupt not found", Response::HTTP_NOT_FOUND, ApiErrorCode::NOT_FOUND);
    }
    if (!$interruptEntity->access('cancel', $this->currentUser())) {
      return $this->errorResponse("Access denied", Response::HTTP_FORBIDDEN, ApiErrorCode::ACCESS_DENIED);
    }

    $success = $this->interruptManager->cancelInterrupt($interrupt_id);

    if (!$success) {
      // Check if interrupt exists.
      $interrupt = $this->interruptManager->getInterrupt($interrupt_id);

      if ($interrupt === NULL) {
        return $this->errorResponse("Interrupt not found", Response::HTTP_NOT_FOUND, ApiErrorCode::NOT_FOUND);
      }

      return $this->errorResponse(
        "Cannot cancel interrupt: status is " . $interrupt->getStatus()->value,
        Response::HTTP_CONFLICT,
        InterruptErrorCode::NOT_CANCELLABLE
      );
    }

    // Reload to get the updated entity state after cancellation.
    $interrupt = $this->interruptManager->getInterrupt($interrupt_id);
    return $this->successResponse($interrupt?->toApiArray());
  }

  /**
   * Lists pending interrupts for a playground session.
   *
   * @param string $session_id
   *   The playground session UUID.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   JSON response with list of interrupts.
   */
  public function listSessionInterrupts(string $session_id): JsonResponse {
    $session = $this->entityTypeManager()
      ->getStorage('flowdrop_session')
      ->loadByProperties(['uuid' => $session_id]);
    $session = reset($session);

    if (!$session) {
      return $this->errorResponse("Session not found", Response::HTTP_NOT_FOUND, ApiErrorCode::NOT_FOUND);
    }

    $interrupts = $this->interruptManager->getPendingInterruptsForSession((int) $session->id());

    $currentUser = $this->currentUser();
    $interrupts = array_filter($interrupts, fn($i) => $i->access('view', $currentUser));

    $data = array_map(
      fn($interrupt) => $interrupt->toApiArray(),
      $interrupts
    );

    return $this->successResponse(array_values($data));
  }

  /**
   * Lists pending interrupts for a pipeline.
   *
   * @param string $pipeline_id
   *   The pipeline ID.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   JSON response with list of interrupts.
   */
  public function listPipelineInterrupts(string $pipeline_id): JsonResponse {
    $interrupts = $this->interruptManager->getPendingInterruptsForPipeline($pipeline_id);

    $currentUser = $this->currentUser();
    $interrupts = array_filter($interrupts, fn($i) => $i->access('view', $currentUser));

    $data = array_map(
      fn($interrupt) => $interrupt->toApiArray(),
      $interrupts
    );

    return $this->successResponse(array_values($data));
  }

  /**
   * Lists all pending interrupts owned by the current user.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   JSON response with list of interrupts.
   */
  public function listUserInterrupts(): JsonResponse {
    $user_id = (int) $this->currentUser()->id();
    $interrupts = $this->interruptManager->getPendingInterruptsForUser($user_id);

    $data = array_map(
      fn($interrupt) => $interrupt->toApiArray(),
      $interrupts
    );

    return $this->successResponse($data);
  }

}
