<?php

declare(strict_types=1);

namespace Drupal\flowdrop_session\Service;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Queue\QueueFactory;
use Drupal\Core\Session\AccountInterface;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface;
use Drupal\flowdrop_session\Constants\MessageRole;
use Drupal\flowdrop_session\Constants\MessageStatus;
use Drupal\flowdrop_session\Constants\SessionStatus;
use Drupal\flowdrop_session\DTO\TurnOptions;
use Drupal\flowdrop_session\DTO\TurnResult;
use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface;
use Drupal\flowdrop_session\Exception\ConcurrentTurnException;
use Drupal\flowdrop_session\Exception\InvalidTurnInputException;
use Drupal\flowdrop_session\Event\SessionTurnResultsEvent;
use Drupal\flowdrop_session\Exception\MissingWorkflowException;
use Drupal\flowdrop_session\Exception\TurnContentRequiredException;
use Drupal\flowdrop_session\Exception\TurnMessageRefusedException;
use Drupal\flowdrop_session\Room\MessageDraft;
use Drupal\flowdrop_session\Room\MessageQuery;
use Drupal\flowdrop_session\Room\RoomReader;
use Drupal\flowdrop_session\Room\RoomReaderInterface;
use Drupal\flowdrop_session\Room\RoomWriterInterface;
use Drupal\flowdrop_session\Turn\InterfaceTurnBindingResolver;
use Drupal\flowdrop_session\Turn\TurnBindingResolverInterface;
use Drupal\flowdrop_workflow\Utility\WorkflowInputChecker;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * Default implementation of the chat-turn verb.
 *
 * Composition only: the room writer appends the user message, then the turn
 * is scheduled — deferred-sync after the HTTP response, or the session
 * message queue, per the session's execution mode.
 * The execution half is typed as MessageProcessorInterface so it stays
 * swappable when the self-sufficient chat_input (Concept 3) shrinks the
 * turn to post + trigger.
 *
 * @internal
 */
class SessionTurnService implements SessionTurnServiceInterface {

  /**
   * Reads the turn's replies.
   */
  protected readonly RoomReaderInterface $roomReader;

  /**
   * Reads the replies' tool artifacts.
   */
  protected readonly ToolArtifactParkingInterface $toolArtifactParking;

  /**
   * Says whether a turn's message has somewhere to go.
   */
  protected readonly TurnBindingResolverInterface $bindingResolver;

  /**
   * Constructs a new SessionTurnService.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\flowdrop_session\Room\RoomWriterInterface $roomWriter
   *   Posts the user message.
   * @param \Drupal\flowdrop_session\Service\MessageProcessorInterface $messageProcessor
   *   The execution half — processes a posted message (wait path only;
   *   async paths reach it via the scheduler / queue worker).
   * @param \Drupal\flowdrop_session\Service\DeferredSchedulerInterface $deferredScheduler
   *   The deferred (post-response) scheduler.
   * @param \Drupal\Core\Queue\QueueFactory $queueFactory
   *   The queue factory, for sessions in async execution mode.
   * @param \Psr\Log\LoggerInterface $logger
   *   The flowdrop_session logger channel.
   * @param \Drupal\flowdrop_session\Room\RoomReaderInterface|null $roomReader
   *   Reads the turn's replies (optional; defaults to the entity-backed
   *   reader).
   * @param \Drupal\flowdrop_session\Service\ToolArtifactParkingInterface|null $toolArtifactParking
   *   Reads the replies' tool artifacts (optional; defaults to the built-in
   *   parking).
   * @param \Drupal\Core\Session\AccountInterface|null $currentUser
   *   The acting user, whose name the user message carries (optional;
   *   without it the row carries no name).
   * @param \Symfony\Component\EventDispatcher\EventDispatcherInterface|null $eventDispatcher
   *   Where a waited turn reads its declared outputs from (the run's
   *   SessionTurnResultsEvent); optional, without it TurnResult::outputs
   *   stays empty.
   * @param \Drupal\flowdrop_session\Turn\TurnBindingResolverInterface|null $bindingResolver
   *   Says whether a turn's message has somewhere to go (optional; defaults
   *   to the interface `turn` reader).
   */
  public function __construct(
    protected readonly EntityTypeManagerInterface $entityTypeManager,
    protected readonly RoomWriterInterface $roomWriter,
    protected readonly MessageProcessorInterface $messageProcessor,
    protected readonly DeferredSchedulerInterface $deferredScheduler,
    protected readonly QueueFactory $queueFactory,
    protected readonly LoggerInterface $logger,
    ?RoomReaderInterface $roomReader = NULL,
    ?ToolArtifactParkingInterface $toolArtifactParking = NULL,
    protected readonly ?AccountInterface $currentUser = NULL,
    protected readonly ?EventDispatcherInterface $eventDispatcher = NULL,
    ?TurnBindingResolverInterface $bindingResolver = NULL,
  ) {
    $this->roomReader = $roomReader ?? new RoomReader($entityTypeManager);
    $this->bindingResolver = $bindingResolver ?? new InterfaceTurnBindingResolver($logger);
    $this->toolArtifactParking = $toolArtifactParking ?? new ToolArtifactParking($this->roomReader, $logger);
  }

  /**
   * {@inheritdoc}
   */
  public function executeTurn(string $sessionId, string $content, TurnOptions $options = new TurnOptions()): TurnResult {
    $session = $this->entityTypeManager
      ->getStorage('flowdrop_session')
      ->load($sessionId);
    if (!$session instanceof FlowDropSessionInterface) {
      throw new \InvalidArgumentException(sprintf('Session %s does not exist.', $sessionId));
    }
    $workflow = $session->getWorkflow();
    if ($workflow === NULL) {
      throw new MissingWorkflowException($sessionId);
    }

    // The author's input manifest means the same thing at every door: check
    // the turn's inputs with the launch endpoint's checker, before anything
    // is persisted, so an undeclared name is refused rather than smuggled
    // into the run as node-keyed initial data.
    if ($options->inputs !== []) {
      $refusal = WorkflowInputChecker::check($workflow, $options->inputs);
      if ($refusal !== NULL) {
        throw new InvalidTurnInputException($refusal);
      }
    }

    // A workflow whose chat binding has no `message` input takes no message
    // (a form-only workflow, or one nobody set a chat up for): refuse it
    // rather than drop it, before anything is persisted. The same binding
    // answers the reverse: a workflow that takes a message needs one when
    // the turn carries no inputs either. A workflow that takes no message
    // and declares no inputs (a run-only one) runs on an empty turn.
    $takesMessage = $this->bindingResolver->resolve($session, $workflow)->hasMessage();
    if ($content !== '' && !$takesMessage) {
      throw new TurnMessageRefusedException((string) $workflow->id());
    }
    if ($content === '' && $options->inputs === [] && $takesMessage) {
      throw new TurnContentRequiredException();
    }

    // A turn is a serialized unit: refuse a second one while the session
    // is RUNNING. AWAITING_INPUT deliberately passes — the next user
    // message is the resume and starts a new turn.
    if ($session->getStatus() === SessionStatus::Running->value) {
      throw new ConcurrentTurnException((string) $session->id());
    }

    $metadata = $options->inputs === [] ? [] : ['inputs' => $options->inputs];
    // This door knows the user: the row carries their name for display.
    if ($this->currentUser !== NULL) {
      $metadata['userName'] = $this->currentUser->getDisplayName();
    }
    // Posted completed: the row itself needs no processing; the run's
    // status is stamped on it as the turn proceeds.
    $message = $this->roomWriter->post(
      $session,
      MessageDraft::user($content)->status(MessageStatus::Completed)->meta($metadata),
    );

    if ($options->wait) {
      // Inline processing, same entry the deferred/queue paths use.
      // Failures propagate to the caller; they are not folded into the
      // result (the failed SessionTurnResultsEvent announced them).
      // onJobCompleted is honored on this path only — async/queued turns
      // (below) have no caller left by the time the workflow actually
      // runs, so they cannot invoke it.
      // The declared outputs ride the run's results event; listen for this
      // turn's own top-level stop while it runs.
      $outputs = [];
      $listener = static function (SessionTurnResultsEvent $event) use (&$outputs, $message): void {
        if (!$event->nested && $event->turnId === (string) $message->id()) {
          $outputs = $event->outputs;
        }
      };
      $this->eventDispatcher?->addListener(SessionTurnResultsEvent::NAME, $listener);
      try {
        $this->messageProcessor->processMessage($message, $options->getOnJobCompleted());
      }
      finally {
        $this->eventDispatcher?->removeListener(SessionTurnResultsEvent::NAME, $listener);
      }
      return $this->buildWaitResult($session, $message, $outputs);
    }

    if ($session->getExecutionMode() === 'async') {
      // Queue path: PENDING marks the message as not yet processed for the
      // queue worker. Item shape mirrors the flowdrop_session_message
      // worker's expectations (SessionMessageWorker).
      $message->setStatus(MessageStatus::Pending->value)->save();
      $this->queueFactory->get('flowdrop_session_message')->createItem([
        'message_id' => $message->id(),
        'session_id' => $message->getSessionId(),
        'sequence_number' => $message->getSequenceNumber(),
      ]);
      $this->logger->info('Queued turn @message for session @session', [
        '@message' => $message->id(),
        '@session' => $session->id(),
      ]);
      return new TurnResult((string) $session->id(), (string) $message->id(), NULL, TurnResult::STATUS_QUEUED);
    }

    // Deferred-sync path: flip the session RUNNING now (triggers frontend
    // polling / gates the next turn) and process after the HTTP response.
    $session->setStatus(SessionStatus::Running->value)->save();
    $this->deferredScheduler->schedule($message);
    return new TurnResult((string) $session->id(), (string) $message->id(), NULL, TurnResult::STATUS_RUNNING);
  }

  /**
   * Builds the final result for a waited turn.
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionInterface $session
   *   The session (mutated in place by the execution service).
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface $message
   *   The user message (execution id stamped during processing).
   * @param array<string, mixed> $outputs
   *   The declared outputs of the turn's completed stop.
   *
   * @return \Drupal\flowdrop_session\DTO\TurnResult
   *   The result with the stop status and assistant write-backs.
   */
  protected function buildWaitResult(
    FlowDropSessionInterface $session,
    FlowDropSessionMessageInterface $message,
    array $outputs = [],
  ): TurnResult {
    // The execution service transitions the session on its own loaded
    // instance; re-read persisted state rather than this method's copy.
    $fresh = $this->entityTypeManager
      ->getStorage('flowdrop_session')
      ->loadUnchanged((string) $session->id());
    if ($fresh instanceof FlowDropSessionInterface) {
      $session = $fresh;
    }
    $pipelineId = $message->getExecutionId();

    // The turn ends at any pipeline stop; the status says why.
    $status = match (TRUE) {
      $session->getStatus() === SessionStatus::AwaitingInput->value => TurnResult::STATUS_AWAITING_INPUT,
      $this->pipelineIsPaused($pipelineId) => TurnResult::STATUS_PAUSED,
      $message->getStatus() === MessageStatus::Failed->value => TurnResult::STATUS_FAILED,
      default => TurnResult::STATUS_COMPLETED,
    };

    $assistantMessageIds = [];
    if ($pipelineId !== NULL) {
      $replies = $this->roomReader->read(
        $session,
        MessageQuery::latest(MessageQuery::MAX_LIMIT)->roles(MessageRole::ASSISTANT)->execution($pipelineId),
      );
      $assistantMessageIds = array_map(static fn (FlowDropSessionMessageInterface $row): string => (string) $row->id(), $replies);
    }

    $finalAssistantMessageId = NULL;
    $finalAssistantMessage = NULL;
    $artifacts = [];
    if ($assistantMessageIds !== []) {
      $messageStorage = $this->entityTypeManager->getStorage('flowdrop_session_message');
      $finalAssistantMessageId = $assistantMessageIds[array_key_last($assistantMessageIds)];
      $finalMessage = $messageStorage->load($finalAssistantMessageId);
      if ($finalMessage instanceof FlowDropSessionMessageInterface) {
        $finalAssistantMessage = $finalMessage->getContent();
      }

      // Aggregate artifacts across every assistant message the turn wrote
      // back, rather than assuming they landed on any one of them — a
      // reload-safe read off persisted metadata, proving the write-back
      // path actually persisted what it collected.
      foreach ($assistantMessageIds as $assistantMessageId) {
        $assistantMessage = $assistantMessageId === $finalAssistantMessageId
          ? $finalMessage
          : $messageStorage->load($assistantMessageId);
        if ($assistantMessage instanceof FlowDropSessionMessageInterface) {
          array_push($artifacts, ...$this->toolArtifactParking->forMessage($assistantMessage));
        }
      }
    }

    return new TurnResult(
      (string) $session->id(),
      (string) $message->id(),
      $pipelineId,
      $status,
      $assistantMessageIds,
      $finalAssistantMessageId,
      $finalAssistantMessage,
      $artifacts,
      $status === TurnResult::STATUS_COMPLETED ? $outputs : [],
    );
  }

  /**
   * Checks whether the turn's pipeline stopped in a paused state.
   *
   * @param string|null $pipelineId
   *   The pipeline id, if one was created.
   *
   * @return bool
   *   TRUE when the pipeline exists and is paused (e.g. budget pause).
   */
  protected function pipelineIsPaused(?string $pipelineId): bool {
    if ($pipelineId === NULL || $pipelineId === '') {
      return FALSE;
    }
    $pipeline = $this->entityTypeManager
      ->getStorage('flowdrop_pipeline')
      ->load($pipelineId);
    return $pipeline instanceof FlowDropPipelineInterface
      && $pipeline->getStatus() === PipelineStatus::Paused->value;
  }

}
