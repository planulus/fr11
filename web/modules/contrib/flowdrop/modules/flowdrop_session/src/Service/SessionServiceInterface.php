<?php

declare(strict_types=1);

namespace Drupal\flowdrop_session\Service;

use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;

/**
 * Interface for the session service.
 *
 * @deprecated in flowdrop:2.7.0 and is removed from flowdrop:3.0.0. Use the
 *   session contracts: \Drupal\flowdrop_session\Room\RoomRepositoryInterface,
 *   \Drupal\flowdrop_session\Room\RoomWriterInterface,
 *   \Drupal\flowdrop_session\Room\RoomReaderInterface and
 *   \Drupal\flowdrop_session\Service\ToolArtifactParkingInterface. Each
 *   method of SessionService names its replacement.
 *
 * @see https://www.drupal.org/project/flowdrop/issues/3592465
 *
 * @internal
 */
interface SessionServiceInterface {

  /**
   * Adds a log message to the session.
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionInterface $session
   *   The session entity.
   * @param string $content
   *   The log message content.
   * @param string|null $node_id
   *   The node ID this log relates to.
   * @param string $level
   *   The log level (info, warning, error, debug).
   * @param array<string, mixed> $metadata
   *   Optional additional metadata.
   * @param string|null $executionId
   *   Optional execution ID to link the log message to a pipeline run.
   *
   * @return \Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface
   *   The created message entity.
   *
   * @throws \Drupal\Core\Entity\EntityStorageException
   *   If the entity cannot be saved.
   */
  public function addLogMessage(
    FlowDropSessionInterface $session,
    string $content,
    ?string $node_id = NULL,
    string $level = 'info',
    array $metadata = [],
    ?string $executionId = NULL,
  ): FlowDropSessionMessageInterface;

  /**
   * Adds a system message to the session.
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionInterface $session
   *   The session entity.
   * @param string $content
   *   The message content.
   * @param array<string, mixed> $metadata
   *   Optional metadata.
   * @param string|null $executionId
   *   Optional execution ID to link the message to a pipeline run.
   *
   * @return \Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface
   *   The created message entity.
   *
   * @throws \Drupal\Core\Entity\EntityStorageException
   *   If the entity cannot be saved.
   */
  public function addSystemMessage(
    FlowDropSessionInterface $session,
    string $content,
    array $metadata = [],
    ?string $executionId = NULL,
  ): FlowDropSessionMessageInterface;

  /**
   * Adds an assistant message to the session.
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionInterface $session
   *   The session entity.
   * @param string $content
   *   The message content.
   * @param string|null $node_id
   *   The node ID this message relates to.
   * @param array<string, mixed> $metadata
   *   Optional metadata.
   *
   * @return \Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface
   *   The created message entity.
   *
   * @throws \Drupal\Core\Entity\EntityStorageException
   *   If the entity cannot be saved.
   */
  public function addAssistantMessage(
    FlowDropSessionInterface $session,
    string $content,
    ?string $node_id = NULL,
    array $metadata = [],
  ): FlowDropSessionMessageInterface;

  /**
   * Returns sessions for a given workflow.
   *
   * @param string $workflow_id
   *   The workflow entity ID.
   * @param int|null $user_id
   *   Optional user ID to filter by owner.
   * @param int $limit
   *   Maximum number of sessions to return.
   * @param int $offset
   *   Number of sessions to skip.
   *
   * @return array<\Drupal\flowdrop_session\Entity\FlowDropSessionInterface>
   *   Array of session entities sorted by created DESC.
   */
  public function getSessionsForWorkflow(
    string $workflow_id,
    ?int $user_id = NULL,
    int $limit = 20,
    int $offset = 0,
  ): array;

  /**
   * Checks whether a workflow contains a chat input node.
   *
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow entity.
   *
   * @return bool
   *   TRUE if the workflow has a chat input node, FALSE otherwise.
   */
  public function hasChatInputNode(WorkflowDefinitionInterface $workflow): bool;

  /**
   * Gets the acting user's ID.
   *
   * @return string
   *   The current user ID, as a string.
   */
  public function getCurrentUserId(): string;

  /**
   * Parks a run's tool artifacts on a message until a real target exists.
   *
   * For a run that produced artifacts but stopped (HITL pause/interrupt)
   * before writing back an assistant message: the collector is in-memory
   * and the resume runs in a later request, so they must become durable
   * here or be lost. Appended to whatever is already parked.
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface $carrier
   *   The turn's trigger message (see self::getExecutionCarrierMessage()).
   * @param array<int, array{type: string, payload: array<string, mixed>, tool_call_id?: string}> $artifacts
   *   The artifacts to park. An empty list is a no-op.
   */
  public function stashPendingToolArtifacts(FlowDropSessionMessageInterface $carrier, array $artifacts): void;

  /**
   * Returns and clears the artifacts parked on a message.
   *
   * Destructive, like the collector's own drain: whoever takes them owns
   * persisting them onto a real message.
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface $carrier
   *   The turn's trigger message (see self::getExecutionCarrierMessage()).
   *
   * @return array<int, array{type: string, payload: array<string, mixed>, tool_call_id?: string}>
   *   The parked artifacts, or an empty array when none were parked.
   */
  public function takePendingToolArtifacts(FlowDropSessionMessageInterface $carrier): array;

  /**
   * Loads the message that carries an execution's parked artifacts.
   *
   * The turn's trigger message: the first (lowest sequence) message stamped
   * with the execution id. A caller that already holds that message must
   * use its own instance instead — a second instance of the same row would
   * lose the metadata write as soon as the first one is saved again.
   *
   * @param string $sessionId
   *   The session entity id.
   * @param string $executionId
   *   The pipeline (execution) id.
   *
   * @return \Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface|null
   *   The carrier message, or NULL when the execution stamped none.
   */
  public function getExecutionCarrierMessage(string $sessionId, string $executionId): ?FlowDropSessionMessageInterface;

}
