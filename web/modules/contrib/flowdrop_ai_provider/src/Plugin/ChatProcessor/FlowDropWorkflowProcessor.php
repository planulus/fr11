<?php

declare(strict_types=1);

namespace Drupal\flowdrop_ai_provider\Plugin\ChatProcessor;

use Drupal\ai\Attribute\ChatProcessor;
use Drupal\ai\Base\ChatProcessorBase;
use Drupal\ai\OperationType\Chat\ChatMessage;
use Drupal\ai\OperationType\Chat\ChatOutput;
use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\TempStore\PrivateTempStoreFactory;
use Drupal\flowdrop_interrupt\Service\InterruptManagerInterface;
use Drupal\flowdrop_session\Constants\SessionStatus;
use Drupal\flowdrop_session\DTO\TurnOptions;
use Drupal\flowdrop_session\DTO\TurnResult;
use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface;
use Drupal\flowdrop_session\Exception\ConcurrentTurnException;
use Drupal\flowdrop_session\Room\MessageQuery;
use Drupal\flowdrop_session\Room\RoomReaderInterface;
use Drupal\flowdrop_session\Room\RoomRepositoryInterface;
use Drupal\flowdrop_session\Room\RoomSpec;
use Drupal\flowdrop_session\Service\SessionTurnServiceInterface;
use Drupal\flowdrop_workflow\FlowDropWorkflowInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * ChatProcessor that triggers a FlowDrop workflow.
 *
 * Executes a configured FlowDrop workflow by mapping the chatbot thread to a
 * FlowDrop session and processing the user's message through it as a chat
 * turn. When "Remember conversation" is enabled the session is reused across
 * messages of the same thread, so the workflow's Chat Input node receives the
 * conversation history. Supports human-in-the-loop interrupts by persisting
 * the thread-to-session mapping in PrivateTempStore.
 */
#[ChatProcessor(
  id: 'flowdrop_workflow',
  label: new TranslatableMarkup('FlowDrop Workflow'),
  description: new TranslatableMarkup('Triggers a FlowDrop workflow and returns its output as a chat response.'),
)]
final class FlowDropWorkflowProcessor extends ChatProcessorBase implements ContainerFactoryPluginInterface {

  use StringTranslationTrait;

  /**
   * The private temp store collection holding thread-to-session mappings.
   */
  protected const TEMP_STORE_COLLECTION = 'flowdrop_chat_sessions';

  /**
   * Constructs a FlowDropWorkflowProcessor object.
   *
   * @param array<string, mixed> $configuration
   *   A configuration array containing information about the plugin instance.
   * @param string $plugin_id
   *   The plugin_id for the plugin instance.
   * @param mixed $plugin_definition
   *   The plugin implementation definition.
   * @param \Drupal\flowdrop_session\Room\RoomRepositoryInterface $roomRepository
   *   The session (room) repository.
   * @param \Drupal\flowdrop_session\Room\RoomReaderInterface $roomReader
   *   The session message reader.
   * @param \Drupal\flowdrop_session\Service\SessionTurnServiceInterface $sessionTurnService
   *   The chat-turn service.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\Core\TempStore\PrivateTempStoreFactory $tempStoreFactory
   *   The private temp store factory.
   * @param \Drupal\flowdrop_interrupt\Service\InterruptManagerInterface $interruptManager
   *   The interrupt manager service.
   * @param \Drupal\Component\Uuid\UuidInterface $uuid
   *   The UUID generator.
   */
  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    protected readonly RoomRepositoryInterface $roomRepository,
    protected readonly RoomReaderInterface $roomReader,
    protected readonly SessionTurnServiceInterface $sessionTurnService,
    protected readonly EntityTypeManagerInterface $entityTypeManager,
    protected readonly PrivateTempStoreFactory $tempStoreFactory,
    protected readonly InterruptManagerInterface $interruptManager,
    protected readonly UuidInterface $uuid,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get(RoomRepositoryInterface::class),
      $container->get(RoomReaderInterface::class),
      $container->get('flowdrop_session.turn_service'),
      $container->get('entity_type.manager'),
      $container->get('tempstore.private'),
      $container->get('flowdrop_interrupt.manager'),
      $container->get('uuid'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function defaultConfiguration(): array {
    return [
      'workflow_id' => '',
      'remember_conversation' => TRUE,
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function buildConfigurationForm(array $form, FormStateInterface $form_state): array {
    $workflowStorage = $this->entityTypeManager->getStorage('flowdrop_workflow');
    $workflows = $workflowStorage->loadMultiple();

    $options = [];
    foreach ($workflows as $workflow) {
      assert($workflow instanceof FlowDropWorkflowInterface);
      $options[$workflow->id()] = $workflow->label();
    }

    $form['workflow_id'] = [
      '#type' => 'select',
      '#title' => $this->t('FlowDrop Workflow'),
      '#description' => $this->t('Select the FlowDrop workflow to execute when a chat message is received.'),
      '#options' => $options,
      '#default_value' => $this->configuration['workflow_id'],
      '#required' => TRUE,
      '#empty_option' => $this->t('- Select a Workflow -'),
    ];

    $form['remember_conversation'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Remember conversation'),
      '#description' => $this->t('Reuse one FlowDrop session per chat thread so the workflow receives the conversation history on its Chat Input node. Disable for stateless, one-shot workflows.'),
      '#default_value' => $this->configuration['remember_conversation'],
    ];

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitConfigurationForm(array &$form, FormStateInterface $form_state): void {
    $this->configuration['workflow_id'] = $form_state->getValue('workflow_id');
    $this->configuration['remember_conversation'] = (bool) $form_state->getValue('remember_conversation');
  }

  /**
   * {@inheritdoc}
   */
  public function doExecute(): ChatOutput {
    $input = $this->getInput();
    if (!$input) {
      throw new \InvalidArgumentException('Input must be set before execution.');
    }

    $workflowId = $this->configuration['workflow_id'] ?? '';
    if (empty($workflowId)) {
      throw new \InvalidArgumentException('A FlowDrop workflow must be configured.');
    }

    $workflow = $this->entityTypeManager->getStorage('flowdrop_workflow')->load($workflowId);
    if (!$workflow instanceof FlowDropWorkflowInterface) {
      throw new \InvalidArgumentException("FlowDrop workflow '{$workflowId}' not found.");
    }

    $threadId = $this->getThreadId();
    $userMessageText = $this->extractUserMessage();
    $session = $this->loadSessionForThread($threadId);

    // A pending interrupt is always resumed on its own session, regardless of
    // the memory setting — the interrupt IS the conversation state.
    if ($session !== NULL && $session->getStatus() === SessionStatus::AwaitingInput->value) {
      // The SessionInterruptResolvedSubscriber event subscriber handles
      // everything: resuming the paused pipeline, re-executing the interrupted
      // job, creating assistant messages, and updating session status.
      $this->resolvePendingInterrupt($session, $userMessageText);
      $session = $this->reloadSession($session);
      return $this->finishTurn($session, NULL, $threadId);
    }

    $remember = !empty($this->configuration['remember_conversation']);
    if ($session === NULL || !$remember) {
      // The model-facing history window is owned by the workflow's Session
      // History node, not by this processor.
      $session = $this->roomRepository->create(
        RoomSpec::forWorkflow($workflow)->named('ChatProcessor: ' . $workflow->label()),
      );
      $this->storeSessionId($threadId, (int) $session->id());
    }

    try {
      // The turn verb posts the user message and runs the workflow inline.
      // History injection into the chat_input node happens automatically
      // from the session's stored messages.
      $result = $this->sessionTurnService->executeTurn(
        (string) $session->id(),
        $userMessageText,
        new TurnOptions(wait: TRUE),
      );
    }
    catch (ConcurrentTurnException) {
      return new ChatOutput(
        new ChatMessage('assistant', 'The workflow is still processing your previous message. Please try again in a moment.'),
        [],
        ['session_id' => $session->id()],
      );
    }

    $session = $this->reloadSession($session);
    return $this->finishTurn($session, $result, $threadId);
  }

  /**
   * {@inheritdoc}
   */
  public function getThreadId(): string {
    // An explicitly set thread id (sent by the client) wins.
    if ($this->threadId) {
      return $this->threadId;
    }
    // One-shot mode: an ephemeral thread per request is enough.
    if (empty($this->configuration['remember_conversation'])) {
      return $this->threadId = $this->uuid->generate();
    }
    // Memory mode: persist the current thread per user so a page reload
    // resolves the same thread (and thus the same FlowDrop session).
    $store = $this->tempStoreFactory->get(self::TEMP_STORE_COLLECTION);
    $threadId = $store->get($this->currentThreadKey());
    if (!is_string($threadId) || $threadId === '') {
      $threadId = $this->uuid->generate();
      $store->set($this->currentThreadKey(), $threadId);
    }
    return $this->threadId = $threadId;
  }

  /**
   * {@inheritdoc}
   */
  public function resetThread($thread_id): string {
    $store = $this->tempStoreFactory->get(self::TEMP_STORE_COLLECTION);
    if ($thread_id !== '') {
      $store->delete('thread_' . $thread_id);
    }
    $newThreadId = $this->uuid->generate();
    if (!empty($this->configuration['remember_conversation'])) {
      $store->set($this->currentThreadKey(), $newThreadId);
    }
    return $newThreadId;
  }

  /**
   * Gets the temp store key holding the user's current thread id.
   *
   * @return string
   *   The key, scoped per configured workflow.
   */
  protected function currentThreadKey(): string {
    return 'current_thread_' . ($this->configuration['workflow_id'] ?? '');
  }

  /**
   * {@inheritdoc}
   */
  public function getMessageHistory(): array {
    if (empty($this->configuration['remember_conversation']) || !$this->threadId) {
      return [];
    }
    $session = $this->loadSessionForThread($this->threadId);
    if ($session === NULL || $session->id() === NULL) {
      return [];
    }

    // Query end-anchored so long sessions surface the newest exchanges, and
    // filter roles in the query so log/system rows don't eat the budget.
    // This only feeds the chatbot's on-reload rendering — the model-facing
    // window is the Session History node's job.
    // Fixed 50-message render cap on purpose; make it configurable if anyone
    // asks to see more on reload.
    $storage = $this->entityTypeManager->getStorage('flowdrop_session_message');
    $ids = $storage->getQuery()
      ->condition('session_id', (int) $session->id())
      ->condition('role', ['user', 'assistant'], 'IN')
      ->sort('sequence_number', 'DESC')
      ->range(0, 50)
      ->accessCheck(FALSE)
      ->execute();

    $history = [];
    foreach (array_reverse($storage->loadMultiple($ids)) as $message) {
      if (!$message instanceof FlowDropSessionMessageInterface) {
        continue;
      }
      $content = $message->getContent();
      if ($content === '') {
        continue;
      }
      $history[] = [
        'role' => $message->getRole(),
        'message' => $content,
        'timestamp' => $message->getTimestamp(),
      ];
    }
    return $history;
  }

  /**
   * Builds the response for a finished turn and maintains the thread mapping.
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionInterface|null $session
   *   The reloaded session.
   * @param \Drupal\flowdrop_session\DTO\TurnResult|null $result
   *   The turn result, or NULL on the interrupt-resume path (which has no
   *   turn handle).
   * @param string $threadId
   *   The chat thread id.
   *
   * @return \Drupal\ai\OperationType\Chat\ChatOutput
   *   The chat output.
   */
  protected function finishTurn(?FlowDropSessionInterface $session, ?TurnResult $result, string $threadId): ChatOutput {
    // If the workflow hit (another) interrupt, keep the mapping so the next
    // message resumes it, and return the interrupt question.
    if ($session !== NULL && $session->getStatus() === SessionStatus::AwaitingInput->value) {
      return $this->buildInterruptResponse($session);
    }

    // One-shot mode: drop the finished session so the next message starts
    // fresh.
    if (empty($this->configuration['remember_conversation'])) {
      $this->tempStoreFactory->get(self::TEMP_STORE_COLLECTION)->delete('thread_' . $threadId);
    }

    if ($result !== NULL && $result->status === TurnResult::STATUS_FAILED) {
      return new ChatOutput(
        new ChatMessage('assistant', 'Workflow execution failed.'),
        [],
        ['session_id' => $session?->id()],
      );
    }

    if ($result !== NULL && $result->assistantMessageIds !== []) {
      return $this->buildChatOutputFromTurn($session, $result);
    }

    return $this->buildChatOutputFromSession($session);
  }

  /**
   * Builds a ChatOutput from the assistant messages written during a turn.
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionInterface|null $session
   *   The session entity.
   * @param \Drupal\flowdrop_session\DTO\TurnResult $result
   *   The turn result carrying the assistant message ids.
   *
   * @return \Drupal\ai\OperationType\Chat\ChatOutput
   *   The chat output.
   */
  protected function buildChatOutputFromTurn(?FlowDropSessionInterface $session, TurnResult $result): ChatOutput {
    $storage = $this->entityTypeManager->getStorage('flowdrop_session_message');
    $texts = [];
    foreach ($storage->loadMultiple($result->assistantMessageIds) as $message) {
      if ($message instanceof FlowDropSessionMessageInterface && $message->getContent() !== '') {
        $texts[] = $message->getContent();
      }
    }

    if ($texts === []) {
      return $this->buildChatOutputFromSession($session);
    }

    return new ChatOutput(
      new ChatMessage('assistant', implode("\n\n", $texts)),
      [],
      ['session_id' => $session?->id()],
    );
  }

  /**
   * Extracts the latest user message text from the chat input.
   *
   * @return string
   *   The user's message text.
   */
  protected function extractUserMessage(): string {
    $input = $this->getInput();
    if (!$input) {
      return '';
    }

    $messages = $input->getMessages();
    $userText = '';

    foreach ($messages as $message) {
      if ($message instanceof ChatMessage && $message->getRole() === 'user') {
        $userText = $message->getText();
      }
    }

    return $userText;
  }

  /**
   * Loads the FlowDrop session mapped to the given chat thread.
   *
   * @param string $threadId
   *   The chat thread id.
   *
   * @return \Drupal\flowdrop_session\Entity\FlowDropSessionInterface|null
   *   The session entity, or NULL if none exists.
   */
  protected function loadSessionForThread(string $threadId): ?FlowDropSessionInterface {
    $store = $this->tempStoreFactory->get(self::TEMP_STORE_COLLECTION);
    $sessionId = $store->get('thread_' . $threadId);

    if ($sessionId === NULL) {
      return NULL;
    }

    $session = $this->entityTypeManager
      ->getStorage('flowdrop_session')
      ->load($sessionId);

    if (!$session instanceof FlowDropSessionInterface) {
      // Stored session no longer exists, clean up.
      $store->delete('thread_' . $threadId);
      return NULL;
    }

    return $session;
  }

  /**
   * Stores the session ID in private temp store for later retrieval.
   *
   * @param string $threadId
   *   The chat thread id.
   * @param int $sessionId
   *   The session entity ID.
   */
  protected function storeSessionId(string $threadId, int $sessionId): void {
    $store = $this->tempStoreFactory->get(self::TEMP_STORE_COLLECTION);
    $store->set('thread_' . $threadId, $sessionId);
  }

  /**
   * Reloads a session entity to get updated status.
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionInterface|null $session
   *   The session entity.
   *
   * @return \Drupal\flowdrop_session\Entity\FlowDropSessionInterface|null
   *   The reloaded session entity.
   */
  protected function reloadSession(?FlowDropSessionInterface $session): ?FlowDropSessionInterface {
    if ($session === NULL || $session->id() === NULL) {
      return NULL;
    }

    $storage = $this->entityTypeManager->getStorage('flowdrop_session');
    $storage->resetCache([(int) $session->id()]);
    $reloaded = $storage->load($session->id());

    return $reloaded instanceof FlowDropSessionInterface ? $reloaded : NULL;
  }

  /**
   * Resolves a pending interrupt using the user's chat message.
   *
   * For confirmation interrupts, interprets common affirmative/negative
   * patterns. For text/choice interrupts, passes the raw user text.
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionInterface $session
   *   The session with a pending interrupt.
   * @param string $userMessage
   *   The user's response text.
   */
  protected function resolvePendingInterrupt(FlowDropSessionInterface $session, string $userMessage): void {
    $metadata = $session->getMetadata();
    $interruptId = $metadata['pending_interrupt_id'] ?? NULL;
    $interruptType = $metadata['pending_interrupt_type'] ?? NULL;

    if ($interruptId === NULL) {
      return;
    }

    $responseValue = match ($interruptType) {
      'confirmation' => $this->interpretConfirmation($userMessage),
      default => $userMessage,
    };

    // resolveInterrupt() dispatches InterruptResolvedEvent, which is handled
    // by SessionInterruptResolvedSubscriber. That subscriber resumes the paused
    // pipeline, creates assistant messages, and updates the session status.
    $this->interruptManager->resolveInterrupt($interruptId, $responseValue);
  }

  /**
   * Interprets a user's chat message as a confirmation response.
   *
   * @param string $message
   *   The user's message text.
   *
   * @return string
   *   "true" for affirmative, "false" for negative.
   */
  protected function interpretConfirmation(string $message): string {
    $normalized = strtolower(trim($message));
    $affirmative = ['yes', 'y', 'yeah', 'yep', 'sure', 'ok', 'okay', 'confirm', 'true', '1', 'si', 'ja'];

    foreach ($affirmative as $word) {
      if ($normalized === $word || str_starts_with($normalized, $word . ' ')) {
        return 'true';
      }
    }

    return 'false';
  }

  /**
   * Builds a ChatOutput from the interrupt message for the user.
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionInterface $session
   *   The session in AWAITING_INPUT state.
   *
   * @return \Drupal\ai\OperationType\Chat\ChatOutput
   *   The chat output containing the interrupt question.
   */
  protected function buildInterruptResponse(FlowDropSessionInterface $session): ChatOutput {
    $sessionId = $session->id();
    if ($sessionId === NULL) {
      return new ChatOutput(
        new ChatMessage('assistant', 'Workflow requires input but session is unavailable.'),
        [],
        [],
      );
    }

    // Find the newest system message with interrupt metadata.
    $messages = $this->roomReader->read($session, MessageQuery::latest(100));
    $interruptMessage = NULL;

    foreach ($messages as $message) {
      if (!$message instanceof FlowDropSessionMessageInterface) {
        continue;
      }
      $msgMetadata = $message->getMessageMetadata();
      if (($msgMetadata['type'] ?? '') === 'interrupt_request') {
        $interruptMessage = $message;
      }
    }

    if ($interruptMessage !== NULL) {
      $content = $interruptMessage->getContent();
      $msgMetadata = $interruptMessage->getMessageMetadata();
      $interruptType = $msgMetadata['interrupt_type'] ?? 'unknown';

      // Build a user-friendly response based on interrupt type.
      $responseText = $content;
      if ($interruptType === 'confirmation') {
        $confirmLabel = $msgMetadata['confirm_label'] ?? 'Yes';
        $cancelLabel = $msgMetadata['cancel_label'] ?? 'No';
        $responseText .= "\n\nPlease reply **{$confirmLabel}** or **{$cancelLabel}**.";
      }

      return new ChatOutput(
        new ChatMessage('assistant', $responseText),
        [],
        ['session_id' => $sessionId, 'interrupt' => TRUE],
      );
    }

    return new ChatOutput(
      new ChatMessage('assistant', 'The workflow is waiting for your input.'),
      [],
      ['session_id' => $sessionId, 'interrupt' => TRUE],
    );
  }

  /**
   * Builds a ChatOutput from assistant messages in the session.
   *
   * Fallback used when there is no turn handle (interrupt-resume path):
   * returns the last assistant message stored on the session.
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionInterface|null $session
   *   The session entity.
   *
   * @return \Drupal\ai\OperationType\Chat\ChatOutput
   *   The chat output.
   */
  protected function buildChatOutputFromSession(?FlowDropSessionInterface $session): ChatOutput {
    if ($session === NULL || $session->id() === NULL) {
      return new ChatOutput(
        new ChatMessage('assistant', 'Workflow execution failed: no session.'),
        [],
        [],
      );
    }

    $sessionId = $session->id();

    // Load the newest assistant messages from the session.
    $messages = $this->roomReader->read($session, MessageQuery::latest(100)->roles('assistant'));
    $responseTexts = [];

    foreach ($messages as $message) {
      if (!$message instanceof FlowDropSessionMessageInterface) {
        continue;
      }
      if ($message->getRole() === 'assistant') {
        $content = $message->getContent();
        if ($content !== '') {
          $responseTexts[] = $content;
        }
      }
    }

    if (empty($responseTexts)) {
      return new ChatOutput(
        new ChatMessage('assistant', 'Workflow completed with no output.'),
        [],
        ['session_id' => $sessionId],
      );
    }

    // Use only the last assistant message to avoid repeating earlier
    // responses.
    $responseText = end($responseTexts);

    return new ChatOutput(
      new ChatMessage('assistant', $responseText),
      [],
      ['session_id' => $sessionId],
    );
  }

}
