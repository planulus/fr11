<?php

declare(strict_types=1);

namespace Drupal\flowdrop_session\Service;

use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\flowdrop_pipeline\Service\PipelineLineageResolver;
use Drupal\flowdrop_runtime\Service\Runtime\PipelineCancellationAnnouncer;
use Drupal\flowdrop_session\Constants\MessageRole;
use Drupal\flowdrop_session\Constants\MessageStatus;
use Drupal\flowdrop_session\Constants\Origin;
use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface;
use Drupal\flowdrop_session\Room\MessageDraft;
use Drupal\flowdrop_session\Room\MessageQuery;
use Drupal\flowdrop_session\Room\RoomCriteria;
use Drupal\flowdrop_session\Room\RoomReader;
use Drupal\flowdrop_session\Room\RoomReaderInterface;
use Drupal\flowdrop_session\Room\RoomRepository;
use Drupal\flowdrop_session\Room\RoomRepositoryInterface;
use Drupal\flowdrop_session\Room\RoomSpec;
use Drupal\flowdrop_session\Room\RoomWriter;
use Drupal\flowdrop_session\Room\RoomWriterInterface;
use Drupal\flowdrop_session\Serializer\SessionApiNormalizer;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * The session service, kept for 2.x as a facade over the session contracts.
 *
 * Every method delegates and is deprecated, naming its replacement:
 * - Session CRUD (createSession(), getSession(), getSessionsForWorkflow(),
 *   deleteSession()): RoomRepositoryInterface.
 * - The role verbs (addUserMessage(), addAssistantMessage(),
 *   addSystemMessage(), addLogMessage(), postMessage()):
 *   RoomWriterInterface::post() with a MessageDraft.
 * - The readers (getMessages(), getLatestMessages(), hasMessagesBefore(),
 *   getAssistantMessageIdsForExecution()): RoomReaderInterface::read() and
 *   count() with a MessageQuery.
 * - stopExecution(), resetSession(): SessionRunControlInterface.
 * - The artifact parking (stashPendingToolArtifacts(),
 *   takePendingToolArtifacts(), getToolArtifactsForMessage(),
 *   getExecutionCarrierMessage()): ToolArtifactParkingInterface.
 * - The wire (formatSessionForApi(), formatMessagesForApi(),
 *   formatMessageForApi()): SessionApiNormalizer.
 * - findChatInputNode(), hasChatInputNode(): the workflow interface's turn
 *   ports.
 * - getCurrentUserId(): the current_user service.
 *
 * The role verbs keep the policy they always had, at this door: a user row
 * is stamped with the acting user's name, origin is inferred from the old
 * metadata markers (Origin::infer()), a row carrying the interrupt marker is
 * pending, and `metadata.sequence_number` still pins the sequence number.
 *
 * @deprecated in flowdrop:2.7.0 and is removed from flowdrop:3.0.0. Use the
 *   session contracts named above; each method names its replacement.
 *
 * @see https://www.drupal.org/project/flowdrop/issues/3592465
 *
 * @internal This class is not part of the public API and may change without notice.
 */
class SessionService implements SessionServiceInterface {

  /**
   * Ceiling, in encoded bytes, on one message's parked tool-artifact list.
   *
   * @deprecated in flowdrop:2.7.0 and is removed from flowdrop:3.0.0. Use
   *   \Drupal\flowdrop_session\Service\ToolArtifactParking::MAX_BYTES.
   *
   * @see https://www.drupal.org/project/flowdrop/issues/3592465
   */
  public const MAX_PENDING_TOOL_ARTIFACT_BYTES = ToolArtifactParking::MAX_BYTES;

  /**
   * The text of every deprecation this facade raises, after the method name.
   */
  private const DEPRECATION = ' is deprecated in flowdrop:2.7.0 and is removed from flowdrop:3.0.0. Use %s. See https://www.drupal.org/project/flowdrop/issues/3592465';

  /**
   * The entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected EntityTypeManagerInterface $entityTypeManager;

  /**
   * The current user.
   *
   * @var \Drupal\Core\Session\AccountInterface
   */
  protected AccountInterface $currentUser;

  /**
   * The logger.
   *
   * @var \Psr\Log\LoggerInterface
   */
  protected LoggerInterface $logger;

  /**
   * The event dispatcher.
   *
   * @var \Symfony\Component\EventDispatcher\EventDispatcherInterface
   */
  protected EventDispatcherInterface $eventDispatcher;

  /**
   * The database connection.
   *
   * @var \Drupal\Core\Database\Connection
   */
  protected Connection $database;

  /**
   * Resolves pipeline lineage (root / parent) for message execution ids.
   */
  protected PipelineLineageResolver $lineageResolver;

  /**
   * Announces out-of-band pipeline cancellations.
   */
  protected PipelineCancellationAnnouncer $cancellationAnnouncer;

  /**
   * The room repository.
   */
  protected RoomRepositoryInterface $roomRepository;

  /**
   * The room writer.
   */
  protected RoomWriterInterface $roomWriter;

  /**
   * The room reader.
   */
  protected RoomReaderInterface $roomReader;

  /**
   * Stop and reset.
   */
  protected SessionRunControlInterface $runControl;

  /**
   * The tool-artifact parking.
   */
  protected ToolArtifactParkingInterface $toolArtifactParking;

  /**
   * The session wire.
   */
  protected SessionApiNormalizer $normalizer;

  /**
   * Constructs a new SessionService.
   *
   * The first seven arguments are the ones the class always took, so a
   * subclass that calls this constructor keeps working; the contracts it
   * delegates to are built from them when not injected.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entity_type_manager
   *   The entity type manager.
   * @param \Drupal\Core\Session\AccountInterface $current_user
   *   The current user.
   * @param \Drupal\Core\Logger\LoggerChannelFactoryInterface $logger_factory
   *   The logger factory.
   * @param \Symfony\Component\EventDispatcher\EventDispatcherInterface $event_dispatcher
   *   The event dispatcher.
   * @param \Drupal\Core\Database\Connection $database
   *   The database connection.
   * @param \Drupal\flowdrop_pipeline\Service\PipelineLineageResolver $lineage_resolver
   *   Resolves pipeline lineage for message execution ids.
   * @param \Drupal\flowdrop_runtime\Service\Runtime\PipelineCancellationAnnouncer $cancellation_announcer
   *   Announces out-of-band pipeline cancellations.
   * @param \Drupal\flowdrop_session\Room\RoomRepositoryInterface|null $room_repository
   *   The room repository.
   * @param \Drupal\flowdrop_session\Room\RoomWriterInterface|null $room_writer
   *   The room writer.
   * @param \Drupal\flowdrop_session\Room\RoomReaderInterface|null $room_reader
   *   The room reader.
   * @param \Drupal\flowdrop_session\Service\SessionRunControlInterface|null $run_control
   *   Stop and reset.
   * @param \Drupal\flowdrop_session\Service\ToolArtifactParkingInterface|null $tool_artifact_parking
   *   The tool-artifact parking.
   * @param \Drupal\flowdrop_session\Serializer\SessionApiNormalizer|null $normalizer
   *   The session wire.
   */
  public function __construct(
    EntityTypeManagerInterface $entity_type_manager,
    AccountInterface $current_user,
    LoggerChannelFactoryInterface $logger_factory,
    EventDispatcherInterface $event_dispatcher,
    Connection $database,
    PipelineLineageResolver $lineage_resolver,
    PipelineCancellationAnnouncer $cancellation_announcer,
    ?RoomRepositoryInterface $room_repository = NULL,
    ?RoomWriterInterface $room_writer = NULL,
    ?RoomReaderInterface $room_reader = NULL,
    ?SessionRunControlInterface $run_control = NULL,
    ?ToolArtifactParkingInterface $tool_artifact_parking = NULL,
    ?SessionApiNormalizer $normalizer = NULL,
  ) {
    $this->entityTypeManager = $entity_type_manager;
    $this->currentUser = $current_user;
    $this->logger = $logger_factory->get('flowdrop_session');
    $this->eventDispatcher = $event_dispatcher;
    $this->database = $database;
    $this->lineageResolver = $lineage_resolver;
    $this->cancellationAnnouncer = $cancellation_announcer;
    $this->roomRepository = $room_repository ?? new RoomRepository($entity_type_manager, $this->logger);
    $this->roomWriter = $room_writer ?? new RoomWriter($entity_type_manager, $database);
    $this->roomReader = $room_reader ?? new RoomReader($entity_type_manager);
    $this->runControl = $run_control ?? new SessionRunControl($entity_type_manager, $event_dispatcher, $cancellation_announcer, $this->logger);
    $this->toolArtifactParking = $tool_artifact_parking ?? new ToolArtifactParking($this->roomReader, $this->logger);
    $this->normalizer = $normalizer ?? new SessionApiNormalizer($entity_type_manager, $database, $lineage_resolver);
  }

  /**
   * Raises the deprecation of a facade method.
   *
   * @param string $method
   *   The method, as __METHOD__.
   * @param string $replacement
   *   What to use instead.
   */
  private static function deprecated(string $method, string $replacement): void {
    @trigger_error($method . '()' . sprintf(self::DEPRECATION, $replacement), E_USER_DEPRECATED);
  }

  /**
   * Creates a new session for a workflow.
   *
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow entity.
   * @param string|null $name
   *   Optional session name. If not provided or if it matches the "Session N"
   *   pattern (which may be stale from frontend), the workflow label is used.
   * @param array<string, mixed> $metadata
   *   Optional metadata for the session.
   *
   * @return \Drupal\flowdrop_session\Entity\FlowDropSessionInterface
   *   The created session entity.
   *
   * @throws \Drupal\Core\Entity\EntityStorageException
   *   If the entity cannot be saved.
   *
   * @deprecated in flowdrop:2.7.0 and is removed from flowdrop:3.0.0. Use
   *   \Drupal\flowdrop_session\Room\RoomRepositoryInterface::create().
   *
   * @see https://www.drupal.org/project/flowdrop/issues/3592465
   */
  public function createSession(
    WorkflowDefinitionInterface $workflow,
    ?string $name = NULL,
    array $metadata = [],
  ): FlowDropSessionInterface {
    self::deprecated(__METHOD__, 'RoomRepositoryInterface::create()');
    // A stale "Session N" placeholder from the frontend means "no name".
    $name = $name === NULL || preg_match('/^Session \d+$/', $name) === 1 ? NULL : $name;
    return $this->roomRepository->create(
      RoomSpec::forWorkflow($workflow)
        ->named($name)
        ->ownedBy((int) $this->currentUser->id())
        ->meta($metadata),
    );
  }

  /**
   * Gets sessions for a workflow.
   *
   * @param string $workflow_id
   *   The workflow ID.
   * @param int|null $user_id
   *   Optional user ID to filter by owner.
   * @param int $limit
   *   Maximum number of sessions to return.
   * @param int $offset
   *   Number of sessions to skip.
   *
   * @return array<\Drupal\flowdrop_session\Entity\FlowDropSessionInterface>
   *   Array of session entities.
   *
   * @deprecated in flowdrop:2.7.0 and is removed from flowdrop:3.0.0. Use
   *   \Drupal\flowdrop_session\Room\RoomRepositoryInterface::find().
   *
   * @see https://www.drupal.org/project/flowdrop/issues/3592465
   */
  public function getSessionsForWorkflow(
    string $workflow_id,
    ?int $user_id = NULL,
    int $limit = 20,
    int $offset = 0,
  ): array {
    self::deprecated(__METHOD__, 'RoomRepositoryInterface::find()');
    return $this->roomRepository->find(
      RoomCriteria::forWorkflow($workflow_id)
        ->ownedBy($user_id)
        ->range(max(1, min($limit, RoomCriteria::MAX_LIMIT)), max(0, $offset)),
    );
  }

  /**
   * Gets a session by ID.
   *
   * @param int $session_id
   *   The session ID.
   *
   * @return \Drupal\flowdrop_session\Entity\FlowDropSessionInterface|null
   *   The session entity or NULL if not found.
   *
   * @deprecated in flowdrop:2.7.0 and is removed from flowdrop:3.0.0. Use
   *   \Drupal\flowdrop_session\Room\RoomRepositoryInterface::load().
   *
   * @see https://www.drupal.org/project/flowdrop/issues/3592465
   */
  public function getSession(int $session_id): ?FlowDropSessionInterface {
    self::deprecated(__METHOD__, 'RoomRepositoryInterface::load()');
    return $this->roomRepository->load($session_id);
  }

  /**
   * Checks if a workflow has a chat input node.
   *
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow entity.
   *
   * @return bool
   *   TRUE if the workflow has a chat input node, FALSE otherwise.
   *
   * @deprecated in flowdrop:2.7.0 and is removed from flowdrop:3.0.0. Read the
   *   workflow interface's turn ports instead: a `message` port means the
   *   workflow takes a chat message.
   *
   * @see https://www.drupal.org/project/flowdrop/issues/3592465
   */
  public function hasChatInputNode(WorkflowDefinitionInterface $workflow): bool {
    self::deprecated(__METHOD__, "the workflow interface's turn ports");
    return LegacyChatInputLocator::find($workflow, $this->logger) !== NULL;
  }

  /**
   * {@inheritdoc}
   *
   * @deprecated in flowdrop:2.7.0 and is removed from flowdrop:3.0.0. Use the
   *   current_user service.
   *
   * @see https://www.drupal.org/project/flowdrop/issues/3592465
   */
  public function getCurrentUserId(): string {
    self::deprecated(__METHOD__, 'the current_user service');
    return (string) $this->currentUser->id();
  }

  /**
   * Deletes a session and all its messages.
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionInterface $session
   *   The session to delete.
   *
   * @throws \Drupal\Core\Entity\EntityStorageException
   *   If deletion fails.
   *
   * @deprecated in flowdrop:2.7.0 and is removed from flowdrop:3.0.0. Use
   *   \Drupal\flowdrop_session\Room\RoomRepositoryInterface::delete().
   *
   * @see https://www.drupal.org/project/flowdrop/issues/3592465
   */
  public function deleteSession(FlowDropSessionInterface $session): void {
    self::deprecated(__METHOD__, 'RoomRepositoryInterface::delete()');
    $this->roomRepository->delete($session);
  }

  /**
   * Gets messages for a session.
   *
   * - Forward (default, or $after_sequence): the oldest page, or the page
   *   immediately newer than $after_sequence.
   * - Latest ($latest = TRUE): the newest $limit messages.
   * - Backward ($before_sequence): the $limit messages with the highest
   *   sequence numbers strictly below $before_sequence; wins over $latest.
   * $after_sequence is applied as a lower bound in every mode. The result is
   * always ascending by sequence_number.
   *
   * @param int $session_id
   *   The session ID.
   * @param int|null $after_sequence
   *   Only messages with sequence_number strictly greater than this value.
   * @param int $limit
   *   Maximum number of messages to return.
   * @param int|null $before_sequence
   *   Only messages with sequence_number strictly less than this value,
   *   taking the highest such numbers.
   * @param bool $latest
   *   When TRUE (and no $before_sequence), return the newest $limit
   *   messages.
   *
   * @return array<\Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface>
   *   Array of message entities, ascending by sequence_number.
   *
   * @deprecated in flowdrop:2.7.0 and is removed from flowdrop:3.0.0. Use
   *   \Drupal\flowdrop_session\Room\RoomReaderInterface::read() with a
   *   MessageQuery.
   *
   * @see https://www.drupal.org/project/flowdrop/issues/3592465
   */
  public function getMessages(
    int $session_id,
    ?int $after_sequence = NULL,
    int $limit = 100,
    ?int $before_sequence = NULL,
    bool $latest = FALSE,
  ): array {
    self::deprecated(__METHOD__, 'RoomReaderInterface::read()');
    $room = $this->roomRepository->load($session_id);
    if ($room === NULL) {
      return [];
    }
    $limit = max(1, min($limit, MessageQuery::MAX_LIMIT));
    $query = match (TRUE) {
      $before_sequence !== NULL => MessageQuery::page($limit, $before_sequence),
      $latest => MessageQuery::latest($limit),
      default => MessageQuery::earliest($limit),
    };
    if ($after_sequence !== NULL) {
      $query = $query->above($after_sequence);
    }
    return $this->roomReader->read($room, $query);
  }

  /**
   * Gets the newest $limit messages of a session, ascending by sequence.
   *
   * @param int $session_id
   *   The session ID.
   * @param int $limit
   *   Maximum number of messages to return.
   *
   * @return array<\Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface>
   *   The newest messages, ascending by sequence_number.
   *
   * @deprecated in flowdrop:2.7.0 and is removed from flowdrop:3.0.0. Use
   *   \Drupal\flowdrop_session\Room\RoomReaderInterface::read() with
   *   MessageQuery::latest().
   *
   * @see https://www.drupal.org/project/flowdrop/issues/3592465
   */
  public function getLatestMessages(int $session_id, int $limit = 100): array {
    self::deprecated(__METHOD__, 'RoomReaderInterface::read() with MessageQuery::latest()');
    $room = $this->roomRepository->load($session_id);
    if ($room === NULL) {
      return [];
    }
    return $this->roomReader->read($room, MessageQuery::latest(max(1, min($limit, MessageQuery::MAX_LIMIT))));
  }

  /**
   * Checks whether any message exists below a given sequence number.
   *
   * @param int $session_id
   *   The session ID.
   * @param int $sequence
   *   The exclusive upper bound.
   *
   * @return bool
   *   TRUE when at least one older message exists.
   *
   * @deprecated in flowdrop:2.7.0 and is removed from flowdrop:3.0.0. Use
   *   \Drupal\flowdrop_session\Room\RoomReaderInterface::count() with
   *   MessageQuery::page(1, $sequence).
   *
   * @see https://www.drupal.org/project/flowdrop/issues/3592465
   */
  public function hasMessagesBefore(int $session_id, int $sequence): bool {
    self::deprecated(__METHOD__, 'RoomReaderInterface::count() with MessageQuery::page(1, $sequence)');
    $room = $this->roomRepository->load($session_id);
    return $room !== NULL && $this->roomReader->count($room, MessageQuery::page(1, $sequence)) > 0;
  }

  /**
   * Adds a user message to the session.
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionInterface $session
   *   The session entity.
   * @param string $content
   *   The message content.
   * @param array<string, mixed> $metadata
   *   Optional metadata.
   *
   * @return \Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface
   *   The created message entity.
   *
   * @throws \Drupal\Core\Entity\EntityStorageException
   *   If the entity cannot be saved.
   *
   * @deprecated in flowdrop:2.7.0 and is removed from flowdrop:3.0.0. Use
   *   \Drupal\flowdrop_session\Room\RoomWriterInterface::post() with
   *   MessageDraft::user(), and put the user's name in its metadata.
   *
   * @see https://www.drupal.org/project/flowdrop/issues/3592465
   */
  public function addUserMessage(
    FlowDropSessionInterface $session,
    string $content,
    array $metadata = [],
  ): FlowDropSessionMessageInterface {
    self::deprecated(__METHOD__, 'RoomWriterInterface::post() with MessageDraft::user()');
    return $this->createMessage($session, MessageRole::USER, $content, NULL, $metadata);
  }

  /**
   * Adds an assistant message to the session.
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionInterface $session
   *   The session entity.
   * @param string $content
   *   The message content.
   * @param string|null $node_id
   *   Optional node ID that generated this message.
   * @param array<string, mixed> $metadata
   *   Optional metadata.
   *
   * @return \Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface
   *   The created message entity.
   *
   * @throws \Drupal\Core\Entity\EntityStorageException
   *   If the entity cannot be saved.
   *
   * @deprecated in flowdrop:2.7.0 and is removed from flowdrop:3.0.0. Use
   *   \Drupal\flowdrop_session\Room\RoomWriterInterface::post() with
   *   MessageDraft::assistant().
   *
   * @see https://www.drupal.org/project/flowdrop/issues/3592465
   */
  public function addAssistantMessage(
    FlowDropSessionInterface $session,
    string $content,
    ?string $node_id = NULL,
    array $metadata = [],
  ): FlowDropSessionMessageInterface {
    self::deprecated(__METHOD__, 'RoomWriterInterface::post() with MessageDraft::assistant()');
    return $this->createMessage($session, MessageRole::ASSISTANT, $content, $node_id, $metadata);
  }

  /**
   * Adds a system message to the session.
   *
   * A row whose metadata carries the legacy `type = interrupt_request`
   * marker is still written pending with origin interrupt.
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
   *
   * @deprecated in flowdrop:2.7.0 and is removed from flowdrop:3.0.0. Use
   *   \Drupal\flowdrop_session\Room\RoomWriterInterface::post() with
   *   MessageDraft::system().
   *
   * @see https://www.drupal.org/project/flowdrop/issues/3592465
   */
  public function addSystemMessage(
    FlowDropSessionInterface $session,
    string $content,
    array $metadata = [],
    ?string $executionId = NULL,
  ): FlowDropSessionMessageInterface {
    self::deprecated(__METHOD__, 'RoomWriterInterface::post() with MessageDraft::system()');
    return $this->writeLegacy($session, $this->legacyDraft(MessageRole::SYSTEM, $content, NULL, $metadata, $executionId), $metadata);
  }

  /**
   * Adds a log message to the session.
   *
   * `$level` is written as `metadata.level`.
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
   *   Optional execution ID to link the message to a pipeline run.
   *
   * @return \Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface
   *   The created message entity.
   *
   * @throws \Drupal\Core\Entity\EntityStorageException
   *   If the entity cannot be saved.
   *
   * @deprecated in flowdrop:2.7.0 and is removed from flowdrop:3.0.0. Use
   *   \Drupal\flowdrop_session\Room\RoomWriterInterface::post() with
   *   MessageDraft::log().
   *
   * @see https://www.drupal.org/project/flowdrop/issues/3592465
   */
  public function addLogMessage(
    FlowDropSessionInterface $session,
    string $content,
    ?string $node_id = NULL,
    string $level = 'info',
    array $metadata = [],
    ?string $executionId = NULL,
  ): FlowDropSessionMessageInterface {
    self::deprecated(__METHOD__, 'RoomWriterInterface::post() with MessageDraft::log()');
    $metadata['level'] = $level;
    return $this->writeLegacy($session, $this->legacyDraft(MessageRole::LOG, $content, $node_id, $metadata, $executionId), $metadata);
  }

  /**
   * Creates a message entity from the role verbs' arguments.
   *
   * Kept with its signature for subclasses that override it: addUserMessage()
   * and addAssistantMessage() still go through it.
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionInterface $session
   *   The session entity.
   * @param string $role
   *   The message role.
   * @param string $content
   *   The message content.
   * @param string|null $node_id
   *   Optional node ID.
   * @param array<string, mixed> $metadata
   *   Optional metadata.
   *
   * @return \Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface
   *   The created message entity.
   *
   * @throws \Drupal\Core\Entity\EntityStorageException
   *   If the entity cannot be saved.
   * @throws \InvalidArgumentException
   *   If the role is not a known one.
   *
   * @deprecated in flowdrop:2.7.0 and is removed from flowdrop:3.0.0. Use
   *   \Drupal\flowdrop_session\Room\RoomWriterInterface::post().
   *
   * @see https://www.drupal.org/project/flowdrop/issues/3592465
   */
  protected function createMessage(
    FlowDropSessionInterface $session,
    string $role,
    string $content,
    ?string $node_id = NULL,
    array $metadata = [],
  ): FlowDropSessionMessageInterface {
    return $this->writeLegacy($session, $this->legacyDraft($role, $content, $node_id, $metadata, NULL), $metadata);
  }

  /**
   * Builds the draft the role verbs mean.
   *
   * - a user row gets the acting user's display name as `metadata.userName`
   *   unless the caller set one;
   * - origin is Origin::infer() of role and metadata, so the legacy markers
   *   keep classifying the row;
   * - a row carrying the interrupt marker is pending, as it always was.
   *
   * @param string $role
   *   The message role.
   * @param string $content
   *   The message content.
   * @param string|null $nodeId
   *   Optional node ID.
   * @param array<string, mixed> $metadata
   *   Optional metadata.
   * @param string|null $executionId
   *   Optional execution ID.
   *
   * @return \Drupal\flowdrop_session\Room\MessageDraft
   *   The draft.
   */
  private function legacyDraft(string $role, string $content, ?string $nodeId, array $metadata, ?string $executionId): MessageDraft {
    unset($metadata['sequence_number']);

    if ($role === MessageRole::USER && !isset($metadata['userName'])) {
      $metadata['userName'] = $this->currentUser->getDisplayName();
    }

    $origin = Origin::infer($role, $metadata);
    $draft = MessageDraft::forRole($role, $content)
      ->from($origin)
      ->node($nodeId)
      ->execution($executionId)
      ->meta($metadata);
    if ($origin === Origin::Interrupt) {
      // The interrupt question waits for the person to answer it.
      $draft = $draft->status(MessageStatus::Pending);
    }
    return $draft;
  }

  /**
   * Posts a legacy draft, honouring a pinned `metadata.sequence_number`.
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionInterface $session
   *   The session.
   * @param \Drupal\flowdrop_session\Room\MessageDraft $draft
   *   The draft.
   * @param array<string, mixed> $metadata
   *   The metadata the role verb received.
   *
   * @return \Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface
   *   The saved message.
   */
  private function writeLegacy(FlowDropSessionInterface $session, MessageDraft $draft, array $metadata): FlowDropSessionMessageInterface {
    $pinned = $metadata['sequence_number'] ?? NULL;
    if (is_numeric($pinned) && $this->roomWriter instanceof RoomWriter) {
      return $this->roomWriter->postAtSequence($session, $draft, (int) $pinned);
    }
    return $this->roomWriter->post($session, $draft);
  }

  /**
   * Appends a message to the session conversation, status completed.
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionInterface $session
   *   The session entity.
   * @param string $content
   *   The message content.
   * @param string $role
   *   The message role (defaults to USER).
   * @param array<string, mixed> $metadata
   *   Optional metadata to attach to the message.
   *
   * @return \Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface
   *   The created message entity.
   *
   * @throws \Drupal\Core\Entity\EntityStorageException
   *   If the entity cannot be saved.
   * @throws \InvalidArgumentException
   *   If the role is not a known one.
   *
   * @deprecated in flowdrop:2.7.0 and is removed from flowdrop:3.0.0. Use
   *   \Drupal\flowdrop_session\Room\RoomWriterInterface::post() with a
   *   MessageDraft and ->status(MessageStatus::Completed).
   *
   * @see https://www.drupal.org/project/flowdrop/issues/3592465
   */
  public function postMessage(
    FlowDropSessionInterface $session,
    string $content,
    string $role = MessageRole::USER,
    array $metadata = [],
  ): FlowDropSessionMessageInterface {
    self::deprecated(__METHOD__, 'RoomWriterInterface::post()');
    $draft = $this->legacyDraft($role, $content, NULL, $metadata, NULL)
      ->status(MessageStatus::Completed);
    return $this->writeLegacy($session, $draft, $metadata);
  }

  /**
   * Stops the execution of a session.
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionInterface $session
   *   The session entity.
   *
   * @throws \RuntimeException
   *   If no execution is running.
   *
   * @deprecated in flowdrop:2.7.0 and is removed from flowdrop:3.0.0. Use
   *   \Drupal\flowdrop_session\Service\SessionRunControlInterface::stop().
   *
   * @see https://www.drupal.org/project/flowdrop/issues/3592465
   */
  public function stopExecution(FlowDropSessionInterface $session): void {
    self::deprecated(__METHOD__, 'SessionRunControlInterface::stop()');
    $this->runControl->stop($session);
  }

  /**
   * Resets a session to idle state, recovering from stuck states.
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionInterface $session
   *   The session entity to reset.
   *
   * @return int
   *   The number of messages that were reset/cancelled.
   *
   * @deprecated in flowdrop:2.7.0 and is removed from flowdrop:3.0.0. Use
   *   \Drupal\flowdrop_session\Service\SessionRunControlInterface::reset().
   *
   * @see https://www.drupal.org/project/flowdrop/issues/3592465
   */
  public function resetSession(FlowDropSessionInterface $session): int {
    self::deprecated(__METHOD__, 'SessionRunControlInterface::reset()');
    return $this->runControl->reset($session);
  }

  /**
   * Collects the assistant message ids written back during an execution.
   *
   * @param string $sessionId
   *   The session entity id.
   * @param string $executionId
   *   The pipeline (execution) id stamped on the write-backs.
   *
   * @return array<int, string>
   *   Assistant message ids in conversation order.
   *
   * @deprecated in flowdrop:2.7.0 and is removed from flowdrop:3.0.0. Use
   *   \Drupal\flowdrop_session\Room\RoomReaderInterface::read() with
   *   MessageQuery::latest($n)->roles(MessageRole::ASSISTANT)
   *   ->execution($executionId).
   *
   * @see https://www.drupal.org/project/flowdrop/issues/3592465
   */
  public function getAssistantMessageIdsForExecution(string $sessionId, string $executionId): array {
    self::deprecated(__METHOD__, 'RoomReaderInterface::read() with MessageQuery::latest()->roles()->execution()');
    $room = $sessionId !== '' ? $this->roomRepository->load($sessionId) : NULL;
    if ($room === NULL) {
      return [];
    }
    $rows = $this->roomReader->read(
      $room,
      MessageQuery::latest(MessageQuery::MAX_LIMIT)->roles(MessageRole::ASSISTANT)->execution($executionId),
    );
    return array_map(static fn (FlowDropSessionMessageInterface $row): string => (string) $row->id(), $rows);
  }

  /**
   * Finds the first ChatInput node in a workflow.
   *
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow entity.
   *
   * @return array<string, mixed>|null
   *   The ChatInput node array or NULL if not found.
   *
   * @deprecated in flowdrop:2.7.0 and is removed from flowdrop:3.0.0. Read the
   *   workflow interface's turn ports instead: the `message` port names the
   *   node that receives the user's message.
   *
   * @see https://www.drupal.org/project/flowdrop/issues/3592465
   */
  public function findChatInputNode(WorkflowDefinitionInterface $workflow): ?array {
    self::deprecated(__METHOD__, "the workflow interface's turn ports");
    return LegacyChatInputLocator::find($workflow, $this->logger);
  }

  /**
   * Formats a session entity for API response.
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionInterface $session
   *   The session entity.
   *
   * @return array<string, mixed>
   *   Formatted session data.
   *
   * @deprecated in flowdrop:2.7.0 and is removed from flowdrop:3.0.0. Use
   *   \Drupal\flowdrop_session\Serializer\SessionApiNormalizer::normalizeSession().
   *
   * @see https://www.drupal.org/project/flowdrop/issues/3592465
   */
  public function formatSessionForApi(FlowDropSessionInterface $session): array {
    self::deprecated(__METHOD__, 'SessionApiNormalizer::normalizeSession()');
    return $this->normalizer->normalizeSession($session);
  }

  /**
   * Formats a list of message entities for API response.
   *
   * @param array<int, \Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface> $messages
   *   The message entities (typically one session's page).
   *
   * @return array<int, array<string, mixed>>
   *   Formatted message data, in input order.
   *
   * @deprecated in flowdrop:2.7.0 and is removed from flowdrop:3.0.0. Use
   *   \Drupal\flowdrop_session\Serializer\SessionApiNormalizer::normalizeMessages().
   *
   * @see https://www.drupal.org/project/flowdrop/issues/3592465
   */
  public function formatMessagesForApi(array $messages): array {
    self::deprecated(__METHOD__, 'SessionApiNormalizer::normalizeMessages()');
    return $this->normalizer->normalizeMessages($messages);
  }

  /**
   * Formats a message entity for API response.
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface $message
   *   The message entity.
   * @param array<string, array{root: string, parent: string|null}> $lineage
   *   Optional pre-resolved lineage map keyed by pipeline id.
   *
   * @return array<string, mixed>
   *   Formatted message data.
   *
   * @deprecated in flowdrop:2.7.0 and is removed from flowdrop:3.0.0. Use
   *   \Drupal\flowdrop_session\Serializer\SessionApiNormalizer::normalizeMessage().
   *
   * @see https://www.drupal.org/project/flowdrop/issues/3592465
   */
  public function formatMessageForApi(FlowDropSessionMessageInterface $message, array $lineage = []): array {
    self::deprecated(__METHOD__, 'SessionApiNormalizer::normalizeMessage()');
    return $this->normalizer->normalizeMessage($message, $lineage);
  }

  /**
   * The validated tool artifacts carried on a message's metadata, if any.
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface $message
   *   The message entity.
   *
   * @return array<int, array{type: string, payload: array<string, mixed>, tool_call_id?: string}>
   *   The message's validated artifacts, or an empty array when none.
   *
   * @deprecated in flowdrop:2.7.0 and is removed from flowdrop:3.0.0. Use
   *   \Drupal\flowdrop_session\Service\ToolArtifactParkingInterface::forMessage().
   *
   * @see https://www.drupal.org/project/flowdrop/issues/3592465
   */
  public function getToolArtifactsForMessage(FlowDropSessionMessageInterface $message): array {
    self::deprecated(__METHOD__, 'ToolArtifactParkingInterface::forMessage()');
    return $this->toolArtifactParking->forMessage($message);
  }

  /**
   * {@inheritdoc}
   *
   * @deprecated in flowdrop:2.7.0 and is removed from flowdrop:3.0.0. Use
   *   \Drupal\flowdrop_session\Service\ToolArtifactParkingInterface::stash().
   *
   * @see https://www.drupal.org/project/flowdrop/issues/3592465
   */
  public function stashPendingToolArtifacts(FlowDropSessionMessageInterface $carrier, array $artifacts): void {
    self::deprecated(__METHOD__, 'ToolArtifactParkingInterface::stash()');
    $this->toolArtifactParking->stash($carrier, $artifacts);
  }

  /**
   * {@inheritdoc}
   *
   * @deprecated in flowdrop:2.7.0 and is removed from flowdrop:3.0.0. Use
   *   \Drupal\flowdrop_session\Service\ToolArtifactParkingInterface::take().
   *
   * @see https://www.drupal.org/project/flowdrop/issues/3592465
   */
  public function takePendingToolArtifacts(FlowDropSessionMessageInterface $carrier): array {
    self::deprecated(__METHOD__, 'ToolArtifactParkingInterface::take()');
    return $this->toolArtifactParking->take($carrier);
  }

  /**
   * {@inheritdoc}
   *
   * @deprecated in flowdrop:2.7.0 and is removed from flowdrop:3.0.0. Use
   *   \Drupal\flowdrop_session\Service\ToolArtifactParkingInterface::carrier().
   *
   * @see https://www.drupal.org/project/flowdrop/issues/3592465
   */
  public function getExecutionCarrierMessage(string $sessionId, string $executionId): ?FlowDropSessionMessageInterface {
    self::deprecated(__METHOD__, 'ToolArtifactParkingInterface::carrier()');
    if ($sessionId === '' || $executionId === '') {
      return NULL;
    }
    $room = $this->roomRepository->load($sessionId);
    return $room !== NULL ? $this->toolArtifactParking->carrier($room, $executionId) : NULL;
  }

}
