<?php

declare(strict_types=1);

namespace Drupal\flowdrop_chat\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Flood\FloodInterface;
use Drupal\flowdrop\Controller\Api\ApiErrorCode;
use Drupal\flowdrop\Controller\Api\ApiResponseTrait;
use Drupal\flowdrop\Exception\RefusalCodeInterface;
use Drupal\flowdrop_chat\Exception\ChatTurnInvalidResultsException;
use Drupal\flowdrop_chat\Exception\ChatTurnNotFoundException;
use Drupal\flowdrop_chat\Service\ChatServiceInterface;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * API Controller for FlowDrop Chat operations.
 *
 * Provides RESTful endpoints for AI-assisted workflow building chat.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
final class ChatApiController extends ControllerBase {

  use ApiResponseTrait;

  /**
   * The chat service.
   *
   * @var \Drupal\flowdrop_chat\Service\ChatServiceInterface
   */
  protected ChatServiceInterface $chatService;

  /**
   * The flood control service.
   *
   * @var \Drupal\Core\Flood\FloodInterface
   */
  protected FloodInterface $flood;

  /**
   * Maximum chat messages per user per minute.
   */
  private const FLOOD_THRESHOLD = 60;

  /**
   * Flood window in seconds.
   */
  private const FLOOD_WINDOW = 60;

  /**
   * Maximum tool-result continuations per user per minute.
   *
   * A turn's continuations are not user messages (D9): they are not counted
   * against the message threshold, and this higher bound only guards the
   * door against a runaway loop.
   */
  private const TOOL_RESULTS_FLOOD_THRESHOLD = 600;

  /**
   * Maximum tools a panel may offer on one turn.
   */
  private const MAX_TOOLS = 64;

  /**
   * Maximum serialized size of the tool catalogue, in bytes.
   */
  private const MAX_TOOLS_BYTES = 262_144;

  /**
   * Maximum size of one tool result's content, in bytes.
   */
  private const MAX_RESULT_BYTES = 262_144;

  /**
   * Constructs a ChatApiController object.
   *
   * @param \Drupal\flowdrop_chat\Service\ChatServiceInterface $chat_service
   *   The chat service.
   * @param \Drupal\Core\Flood\FloodInterface $flood
   *   The flood control service.
   */
  public function __construct(
    ChatServiceInterface $chat_service,
    FloodInterface $flood,
  ) {
    $this->chatService = $chat_service;
    $this->flood = $flood;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('flowdrop_chat.chat_service'),
      $container->get('flood'),
    );
  }

  /**
   * Sends a chat message and returns the LLM response.
   *
   * @param string $workflow_id
   *   The workflow ID.
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request object.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   JSON response with the LLM response.
   */
  public function sendMessage(string $workflow_id, Request $request): JsonResponse {
    $access = $this->checkWorkflowAccess($workflow_id, 'update');
    if ($access instanceof JsonResponse) {
      return $access;
    }

    $floodId = 'flowdrop_chat.send_message';
    $userId = (string) $this->currentUser()->id();
    if (!$this->flood->isAllowed($floodId, self::FLOOD_THRESHOLD, self::FLOOD_WINDOW, $userId)) {
      return $this->errorResponse('Too many requests. Please wait before sending another message.', Response::HTTP_TOO_MANY_REQUESTS, ApiErrorCode::RATE_LIMITED);
    }

    try {
      $data = $this->decodeJsonRequest($request);

      if (!isset($data['message']) || !is_string($data['message']) || trim($data['message']) === '') {
        return $this->errorResponse('Message is required and must be a non-empty string', Response::HTTP_BAD_REQUEST, ApiErrorCode::VALIDATION_FAILED);
      }

      if (strlen($data['message']) > 10000) {
        return $this->errorResponse('Message exceeds maximum allowed length of 10000 characters', Response::HTTP_BAD_REQUEST, ApiErrorCode::VALIDATION_FAILED);
      }

      $message = $data['message'];
      $workflowState = $data['workflowState'] ?? NULL;
      if (!is_array($workflowState) && !is_string($workflowState)) {
        $workflowState = NULL;
      }

      if (is_string($workflowState) && strlen($workflowState) > 500_000) {
        return $this->errorResponse('workflowState exceeds maximum allowed size', Response::HTTP_BAD_REQUEST, ApiErrorCode::VALIDATION_FAILED);
      }

      if (is_array($workflowState)) {
        $stateNodes = $workflowState['nodes'] ?? [];
        $stateEdges = $workflowState['edges'] ?? [];
        $nodeCount = is_countable($stateNodes) ? count($stateNodes) : 0;
        $edgeCount = is_countable($stateEdges) ? count($stateEdges) : 0;
        if ($nodeCount > 500 || $edgeCount > 1000) {
          return $this->errorResponse('workflowState exceeds complexity limits (max 500 nodes, 1000 edges)', Response::HTTP_BAD_REQUEST, ApiErrorCode::VALIDATION_FAILED);
        }
      }

      // A panel that sends its tool catalogue opens a tool-calling turn; one
      // that does not gets the legacy text reply. Cap the catalogue before
      // it reaches the reasoner.
      $tools = $data['tools'] ?? NULL;
      if ($tools !== NULL && !is_array($tools)) {
        return $this->errorResponse('tools must be an array of tool definitions', Response::HTTP_BAD_REQUEST, ApiErrorCode::VALIDATION_FAILED);
      }
      if (is_array($tools)) {
        if (count($tools) > self::MAX_TOOLS) {
          return $this->errorResponse(sprintf('tools exceeds the maximum of %d entries', self::MAX_TOOLS), Response::HTTP_BAD_REQUEST, ApiErrorCode::VALIDATION_FAILED);
        }
        $encoded = json_encode($tools);
        if ($encoded === FALSE || strlen($encoded) > self::MAX_TOOLS_BYTES) {
          return $this->errorResponse('tools exceeds the maximum allowed size', Response::HTTP_BAD_REQUEST, ApiErrorCode::VALIDATION_FAILED);
        }
      }

      // A run the user attached: named to the model, never trusted for access.
      $attachedRunId = $data['attachedRunId'] ?? NULL;
      if (is_int($attachedRunId)) {
        $attachedRunId = (string) $attachedRunId;
      }
      if ($attachedRunId !== NULL && (!is_string($attachedRunId) || !preg_match('/^[0-9]{1,18}$/', $attachedRunId))) {
        return $this->errorResponse('attachedRunId must be the numeric id of a run', Response::HTTP_BAD_REQUEST, ApiErrorCode::VALIDATION_FAILED);
      }

      $this->flood->register($floodId, self::FLOOD_WINDOW, $userId);

      $result = is_array($tools) && $tools !== []
        ? $this->chatService->startTurn($workflow_id, $message, $workflowState, $tools, $attachedRunId)
        : $this->chatService->chat($workflow_id, $message, $workflowState);

      $this->getLogger('flowdrop_chat')->info('Chat message sent for workflow @wid by user @uid.', [
        '@wid' => $workflow_id,
        '@uid' => $userId,
      ]);

      return $this->successResponse($result);

    }
    catch (HttpExceptionInterface $e) {
      // The shared decoder signals a malformed body by throwing. Without this
      // arm the generic \Exception backstop below would report a client error
      // as a 500, because BadRequestHttpException is an \Exception too.
      $code = $e instanceof RefusalCodeInterface ? $e->getErrorCode() : NULL;
      return $this->errorResponse($e->getMessage(), Response::HTTP_BAD_REQUEST, $code);
    }
    catch (\Exception $e) {
      $this->getLogger('flowdrop_chat')->error('Error processing chat message: @message', [
        '@message' => $e->getMessage(),
      ]);

      return $this->errorResponse('Failed to process chat message', Response::HTTP_INTERNAL_SERVER_ERROR, ApiErrorCode::INTERNAL_ERROR);
    }
  }

  /**
   * Continues a tool-calling turn with the browser's tool results.
   *
   * @param string $workflow_id
   *   The workflow ID.
   * @param string $turn_id
   *   The open turn.
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request: `{results: [{toolCallId, content, isError?}]}`.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   The next turn response: more tool calls, or the final text.
   */
  public function toolResults(string $workflow_id, string $turn_id, Request $request): JsonResponse {
    $access = $this->checkWorkflowAccess($workflow_id, 'update');
    if ($access instanceof JsonResponse) {
      return $access;
    }

    $floodId = 'flowdrop_chat.tool_results';
    $userId = (string) $this->currentUser()->id();
    if (!$this->flood->isAllowed($floodId, self::TOOL_RESULTS_FLOOD_THRESHOLD, self::FLOOD_WINDOW, $userId)) {
      return $this->errorResponse('Too many requests. Please wait before continuing.', Response::HTTP_TOO_MANY_REQUESTS, ApiErrorCode::RATE_LIMITED);
    }

    try {
      $data = $this->decodeJsonRequest($request);

      $results = $data['results'] ?? NULL;
      if (!is_array($results) || $results === []) {
        return $this->errorResponse('results is required and must be a non-empty array', Response::HTTP_BAD_REQUEST, ApiErrorCode::VALIDATION_FAILED);
      }
      if (count($results) > self::MAX_TOOLS) {
        return $this->errorResponse(sprintf('results exceeds the maximum of %d entries', self::MAX_TOOLS), Response::HTTP_BAD_REQUEST, ApiErrorCode::VALIDATION_FAILED);
      }
      $clean = [];
      foreach ($results as $result) {
        if (!is_array($result) || !is_string($result['toolCallId'] ?? NULL) || !is_string($result['content'] ?? NULL)) {
          return $this->errorResponse('Each result must carry a string toolCallId and a string content', Response::HTTP_BAD_REQUEST, ApiErrorCode::VALIDATION_FAILED);
        }
        if (strlen($result['content']) > self::MAX_RESULT_BYTES) {
          return $this->errorResponse('A tool result exceeds the maximum allowed size', Response::HTTP_BAD_REQUEST, ApiErrorCode::VALIDATION_FAILED);
        }
        $clean[] = [
          'toolCallId' => $result['toolCallId'],
          'content' => $result['content'],
          'isError' => ($result['isError'] ?? FALSE) === TRUE,
        ];
      }

      $this->flood->register($floodId, self::FLOOD_WINDOW, $userId);

      $result = $this->chatService->continueTurn($workflow_id, $turn_id, $clean);

      return $this->successResponse($result);
    }
    catch (ChatTurnNotFoundException $e) {
      return $this->errorResponse($e->getMessage(), Response::HTTP_NOT_FOUND, ApiErrorCode::NOT_FOUND);
    }
    catch (ChatTurnInvalidResultsException $e) {
      return $this->errorResponse($e->getMessage(), Response::HTTP_BAD_REQUEST, ApiErrorCode::VALIDATION_FAILED);
    }
    catch (HttpExceptionInterface $e) {
      $code = $e instanceof RefusalCodeInterface ? $e->getErrorCode() : NULL;
      return $this->errorResponse($e->getMessage(), Response::HTTP_BAD_REQUEST, $code);
    }
    catch (\Exception $e) {
      $this->getLogger('flowdrop_chat')->error('Error continuing chat turn: @message', [
        '@message' => $e->getMessage(),
      ]);

      return $this->errorResponse('Failed to continue chat turn', Response::HTTP_INTERNAL_SERVER_ERROR, ApiErrorCode::INTERNAL_ERROR);
    }
  }

  /**
   * Gets the chat history for a workflow.
   *
   * @param string $workflow_id
   *   The workflow ID.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   JSON response with chat history.
   */
  public function getHistory(string $workflow_id): JsonResponse {
    $access = $this->checkWorkflowAccess($workflow_id, 'view');
    if ($access instanceof JsonResponse) {
      return $access;
    }

    try {
      $history = $this->chatService->getHistory($workflow_id);

      return $this->successResponse($history);

    }
    catch (\Exception $e) {
      $this->getLogger('flowdrop_chat')->error('Error getting chat history: @message', [
        '@message' => $e->getMessage(),
      ]);

      return $this->errorResponse('Failed to get chat history', Response::HTTP_INTERNAL_SERVER_ERROR, ApiErrorCode::INTERNAL_ERROR);
    }
  }

  /**
   * Clears the chat history for a workflow.
   *
   * @param string $workflow_id
   *   The workflow ID.
   *
   * @return \Symfony\Component\HttpFoundation\Response
   *   204 No Content response.
   */
  public function clearHistory(string $workflow_id): Response {
    $access = $this->checkWorkflowAccess($workflow_id, 'update');
    if ($access instanceof JsonResponse) {
      return $access;
    }

    try {
      $this->chatService->clearHistory($workflow_id);

      $this->getLogger('flowdrop_chat')->info('Chat history cleared for workflow @wid by user @uid.', [
        '@wid' => $workflow_id,
        '@uid' => $this->currentUser()->id(),
      ]);

      return new Response('', Response::HTTP_NO_CONTENT);

    }
    catch (\Exception $e) {
      $this->getLogger('flowdrop_chat')->error('Error clearing chat history: @message', [
        '@message' => $e->getMessage(),
      ]);

      return new JsonResponse([
        'success' => FALSE,
        'error' => 'Failed to clear chat history',
        'error_code' => ApiErrorCode::INTERNAL_ERROR,
      ], Response::HTTP_INTERNAL_SERVER_ERROR);
    }
  }

  /**
   * Loads a workflow entity and checks access.
   *
   * @param string $workflow_id
   *   The workflow entity ID.
   * @param string $operation
   *   The access operation to check ('view', 'update', etc.).
   *
   * @return \Drupal\flowdrop_workflow\WorkflowDefinitionInterface|\Symfony\Component\HttpFoundation\JsonResponse
   *   The workflow entity on success, or a JSON error response on failure.
   */
  protected function checkWorkflowAccess(string $workflow_id, string $operation): WorkflowDefinitionInterface|JsonResponse {
    $workflow = $this->entityTypeManager()
      ->getStorage('flowdrop_workflow')
      ->load($workflow_id);

    if (!$workflow instanceof WorkflowDefinitionInterface) {
      return $this->errorResponse('Workflow not found', Response::HTTP_NOT_FOUND, ApiErrorCode::NOT_FOUND);
    }

    if (!$workflow->access($operation, $this->currentUser())) {
      return $this->errorResponse('Access denied', Response::HTTP_FORBIDDEN, ApiErrorCode::ACCESS_DENIED);
    }

    return $workflow;
  }

}
