<?php

namespace Drupal\ai\OperationType\Chat;

use Drupal\Component\Serialization\Json;
use Drupal\ai\Dto\TokenUsageDto;
use Drupal\ai\Event\PostStreamingResponseEvent;
use Drupal\ai\Guardrail\Result\PassResult;
use Drupal\ai\Guardrail\StreamableGuardrailInterface;
use Drupal\ai\OperationType\Chat\Tools\ToolsFunctionOutput;
use Drupal\ai\Traits\OperationType\EventDispatcherTrait;
use Drupal\ai\Traits\OperationType\StreamChatMessageIteratorTrait;

/**
 * Streamed chat message iterator interface.
 */
abstract class StreamedChatMessageIterator implements StreamedChatMessageIteratorInterface {

  use EventDispatcherTrait;
  use StreamChatMessageIteratorTrait;

  /**
   * Hard ceiling for buffering unbalanced HTML before forcing a flush.
   *
   * The shouldFlush() method normally holds the buffer until all open HTML
   * tags are closed, so the HostnameFilter never re-serializes a partial
   * fragment. This
   * ceiling guarantees the buffer is still flushed if a tag never closes (e.g.
   * malformed model output), preventing unbounded memory growth. It is large
   * enough that any realistic single HTML element fits within it.
   */
  protected const MAX_HTML_BUFFER_SIZE = 102400;

  /**
   * The iterator.
   *
   * @var \Traversable
   */
  protected $iterator;

  /**
   * The messages.
   *
   * @var array
   *   The stream chat messages.
   */
  protected $messages = [];

  /**
   * The request thread id.
   *
   * @var string
   */
  protected $requestThreadId;

  /**
   * The finish reason.
   *
   * @var string|null
   */
  protected $finishReason = NULL;

  /**
   * The tool calls used.
   *
   * @var array
   */
  protected $toolCalls = [];

  /**
   * The callbacks to run after the stream is finished.
   *
   * @var callable[]
   */
  protected $callbacks = [];

  /**
   * The Chat Message once set.
   *
   * @var \Drupal\ai\OperationType\Chat\ChatMessage|null
   */
  protected $chatMessage = NULL;

  /**
   * Total token usage.
   *
   * @var int|null
   */
  protected $totalTokenUsage = NULL;

  /**
   * Input token usage.
   *
   * @var int|null
   */
  protected $inputTokenUsage = NULL;

  /**
   * Output token usage.
   *
   * @var int|null
   */
  protected $outputTokenUsage = NULL;

  /**
   * Reasoning token usage.
   *
   * @var int|null
   */
  protected $reasoningTokenUsage = NULL;

  /**
   * Cached (read) token usage.
   *
   * @var int|null
   */
  protected $cachedTokenUsage = NULL;

  /**
   * Cached write (creation) token usage.
   *
   * @var int|null
   */
  protected $cachedWriteTokenUsage = NULL;

  /**
   * Tool use token usage.
   *
   * @var int|null
   */
  protected $toolUseTokenUsage = NULL;

  /**
   * The created chat output after iteration.
   *
   * @var \Drupal\ai\OperationType\Chat\ChatOutput|null
   */
  protected $chatOutput = NULL;

  /**
   * The original input data sent to the provider.
   *
   * Could be a string, array, or other structured input.
   *
   * @var mixed
   */
  protected $input;

  /**
   * General metadata.
   *
   * @var array
   */
  protected array $metadata = [];

  /**
   * The machine name of the provider used for this stream.
   *
   * Example: "openai", "gemini", etc.
   *
   * @var string|null
   */
  protected ?string $providerId = NULL;

  /**
   * The model identifier used for the request.
   *
   * Example: "gpt-4", "gpt-3.5-turbo", "gemini-pro".
   *
   * @var string|null
   */
  protected ?string $modelId = NULL;

  /**
   * The configuration array passed to the provider.
   *
   * Contains provider-specific options like temperature,
   * max tokens, top_p, etc.
   *
   * @var array
   */
  protected array $providerConfiguration = [];

  /**
   * Tags associated with the stream.
   *
   * Used for categorization, debugging, or tracing events.
   *
   * @var array
   */
  protected array $tags = [];

  /**
   * Message buffer.
   *
   * Because we need to be able to filter html and images for html reasons,
   * we will keep a buffer when a html/markdown starts with this, until its
   * finally finished, so that it can run on the full markup.
   *
   * @var string
   */
  protected string $buffer = '';

  /**
   * The max buffer size.
   *
   * We always try to buffer on a natural paragraph, but longer text or inject
   * attack can make it go for longer, so we need a max buffer for streaming.
   *
   * @var int
   */
  private int $maxBufferSize = 100;

  /**
   * The closing pattern we are looking for.
   *
   * @var string
   */
  protected $bufferClosingPattern = '';

  /**
   * Per-guardrail state for streaming guardrail evaluation.
   *
   * Each entry has the shape:
   *   'guardrail'    => StreamableGuardrailInterface
   *   'active'       => bool   (TRUE while buffering this guardrail's content)
   *   'buffer'       => string (text not passed on yet; while active, it begins
   *                     with the start match)
   *   'start_length' => int    (length of the start match, while active)
   *
   * @var array<int, array{guardrail: \Drupal\ai\Guardrail\StreamableGuardrailInterface, active: bool, buffer: string, start_length: int}>
   */
  protected array $streamingGuardrailStates = [];

  /**
   * The maximum number of characters a guardrail buffer may accumulate.
   *
   * When a guardrail's active buffer reaches this size the buffer is
   * force-evaluated even if the stop regex has not yet matched. This prevents
   * unbounded memory growth caused by a misconfigured or never-matching stop
   * regex when the LLM produces a very long response.
   *
   * Default is 8192 characters (~2000 tokens). Callers may lower or raise
   * this value via setMaxGuardrailBufferSize().
   *
   * @var int
   */
  protected int $maxGuardrailBufferSize = 8192;

  /**
   * Constructor.
   */
  public function __construct(\Traversable $iterator) {
    $this->iterator = $iterator;
  }

  /**
   * Sets the original input sent to the provider.
   *
   * @todo Add to constructor in 2.0.0.
   *
   * @param mixed $input
   *   The input data for this request.
   */
  public function setInput($input): void {
    $this->input = $input;
  }

  /**
   * Gets the original input sent to the provider.
   *
   * @return mixed
   *   The input data.
   */
  public function getInput() {
    return $this->input;
  }

  /**
   * Sets the provider machine name.
   *
   * @todo Add to constructor in 2.0.0.
   *
   * @param string $providerId
   *   The provider identifier.
   */
  public function setProviderId(string $providerId): void {
    $this->providerId = $providerId;
  }

  /**
   * Gets the provider machine name.
   *
   * @return string|null
   *   The provider identifier, or NULL if not set.
   */
  public function getProviderId(): ?string {
    return $this->providerId;
  }

  /**
   * Sets the model identifier.
   *
   * @todo Add to constructor in 2.0.0.
   *
   * @param string $modelId
   *   The model ID.
   */
  public function setModelId(string $modelId): void {
    $this->modelId = $modelId;
  }

  /**
   * Gets the model identifier.
   *
   * @return string|null
   *   The model ID, or NULL if not set.
   */
  public function getModelId(): ?string {
    return $this->modelId;
  }

  /**
   * Set the metadata.
   *
   * @todo Add to constructor in 2.0.0.
   *
   * @param array $metadata
   *   An associative array of metadata.
   */
  public function setMetadata(array $metadata): void {
    $this->metadata = $metadata;
  }

  /**
   * Get the metadata.
   *
   * @return array
   *   An associative array of metadata.
   */
  public function getMetadata(): array {
    return $this->metadata;
  }

  /**
   * Sets the provider configuration.
   *
   * @todo Add to constructor in 2.0.0.
   *
   * @param array $configuration
   *   Provider-specific configuration options.
   */
  public function setProviderConfiguration(array $configuration): void {
    $this->providerConfiguration = $configuration;
  }

  /**
   * Gets the provider configuration.
   *
   * @return array
   *   Provider configuration array.
   */
  public function getProviderConfiguration(): array {
    return $this->providerConfiguration;
  }

  /**
   * Sets tags for the stream.
   *
   * @todo Add to constructor in 2.0.0.
   *
   * @param array $tags
   *   An array of tags.
   */
  public function setTags(array $tags): void {
    $this->tags = $tags;
  }

  /**
   * Gets tags for the stream.
   *
   * @return array
   *   An array of tags.
   */
  public function getTags(): array {
    return $this->tags;
  }

  /**
   * {@inheritdoc}
   */
  public function getIterator(): \Generator {
    foreach ($this->doIterate() as $data) {
      // Yield each flushed chunk word-by-word so consumers see smooth
      // token-level output regardless of how the URL-safety buffer batches.
      // Empty chunks (still buffering) pass through unchanged.
      if ($data->getText() !== '') {
        foreach ($this->splitIntoWordTokens($data->getText()) as $token) {
          yield new StreamedChatMessage($data->getRole(), $token, [], $data->getTools(), $data->getRaw());
        }
      }
      else {
        yield $data;
      }
    }
    // Flush the URL-safety buffer at the end of the stream.
    if (!empty($this->buffer)) {
      $text_message = $this->flushInternal();
      $text_message = $this->processStreamingGuardrails($text_message);
      if (!empty($text_message)) {
        $message = new StreamedChatMessage('assistant', $text_message, []);
        $this->messages[] = $message;
        foreach ($this->splitIntoWordTokens($text_message) as $token) {
          yield new StreamedChatMessage('assistant', $token, []);
        }
      }
    }
    // Flush what the streaming guardrails still hold at end-of-stream.
    $text_message = $this->flushStreamingGuardrails();
    if ($text_message !== '') {
      $this->messages[] = new StreamedChatMessage('assistant', $text_message, []);
      foreach ($this->splitIntoWordTokens($text_message) as $token) {
        yield new StreamedChatMessage('assistant', $token, []);
      }
    }
    $this->reconstructChatOutput();
    $this->triggerEvent();

    foreach ($this->callbacks as $callback) {
      if (is_callable($callback)) {
        $return = $callback($this->chatMessage);
        // If the callback return a streamed chat message, we yield it.
        if ($return instanceof StreamedChatMessageIteratorInterface) {
          foreach ($return as $streamed_message) {
            yield $streamed_message;
          }
        }
      }
    }
  }

  /**
   * {@inheritdoc}
   */
  public function doIterate(): \Generator {
    // We keep this empty, so anyone extending from 1.2.0 can implement
    // their own logic.
    yield $this->createStreamedChatMessage(
      'assistant',
      'Please implement the doIterate method in your provider.',
      [],
    );
  }

  /**
   * Trigger the event on streaming finished.
   */
  public function triggerEvent(): void {
    // Dispatch the event.
    $event = new PostStreamingResponseEvent(
      requestThreadId: $this->requestThreadId ?? '',
      providerId: $this->providerId ?? '',
      operationType: $this->operationType ?? '',
      configuration: $this->configuration ?? [],
      input: $this->input ?? '',
      modelId: $this->modelId ?? '',
      output: $this->chatOutput,
      tags: $this->tags ?? [],
      debugData: $this->debugData ?? [],
      metadata: $this->metadata ?? []
    );

    $this->getEventDispatcher()->dispatch($event, PostStreamingResponseEvent::EVENT_NAME);
  }

  /**
   * {@inheritdoc}
   */
  public function setRequestThreadId(string $request_thread_id): void {
    $this->requestThreadId = $request_thread_id;
  }

  /**
   * {@inheritdoc}
   */
  public function getRequestThreadId(): string {
    return $this->requestThreadId;
  }

  /**
   * {@inheritdoc}
   */
  public function createStreamedChatMessage(
    string $role,
    string $message,
    array $metadata,
    ?array $tools = NULL,
    ?array $raw = NULL,
  ): StreamedChatMessageInterface {
    // Check if we need to buffer the output (URL-safety buffer).
    $this->buffer .= $message;
    // Return empty chunk if the URL-safety buffer has not flushed yet.
    if (!$this->shouldFlush()) {
      $msg = new StreamedChatMessage($role, '', $metadata, $tools, $raw);
      $this->messages[] = $msg;
      return $msg;
    }
    $text_message = $this->flushInternal();
    // Run the flushed text through any registered streaming guardrails.
    $text_message = $this->processStreamingGuardrails($text_message);
    $msg = new StreamedChatMessage($role, $text_message, $metadata, $tools, $raw);
    $this->messages[] = $msg;
    return $msg;
  }

  /**
   * {@inheritdoc}
   */
  public function getStreamChatMessages(): array {
    return $this->messages;
  }

  /**
   * {@inheritdoc}
   */
  public function addCallback(callable $callback): void {
    $this->callbacks[] = $callback;
  }

  /**
   * {@inheritdoc}
   */
  public function setStreamChatMessages(array $messages): void {
    $this->messages = $messages;
  }

  /**
   * {@inheritdoc}
   */
  public function reconstructChatOutput(): ChatOutput {
    // Create a ChatMessage out of it all.
    $role = '';
    $message_text = '';
    $raw = [];
    foreach ($this->messages as $message) {
      // The role only needs to be set once, so we check if it's empty.
      if (!empty($message->getRole()) && empty($role)) {
        $role = $message->getRole();
      }
      // Just accumulate the text.
      if (!empty($message->getText())) {
        $message_text .= $message->getText();
      }
      // We assume that we can combine, any external provider can override this
      // if needed.
      if (!empty($message->getRaw())) {
        $raw = array_merge($raw, $message->getRaw());
      }

      // Set the total usage, if it exists.
      $this->setTokenUsageFromChunk($message);
    }

    $message = new ChatMessage($role, $message_text);
    $message->setTools($this->assembleToolCalls());

    // Set the chat message.
    $this->chatMessage = $message;

    $output = new ChatOutput($message, $raw, []);
    // Set the token usage on the output.
    $output = $this->setTokenUsageOnChatOutput($output);

    $this->chatOutput = $output;
    return $output;
  }

  /**
   * {@inheritdoc}
   */
  public function getTools(): array {
    return $this->assembleToolCalls();
  }

  /**
   * Assembled the tools calls used - OpenAI style, can be overriden.
   *
   * @return array
   *   The tool calls used.
   */
  private function assembleToolCalls(): array {
    $tools = [];
    $key = 0;
    $current_tool = NULL;
    foreach ($this->messages as $message) {
      if ($message->getTools()) {
        foreach ($message->getTools() as $tool) {
          $array_tool = $tool->toArray();
          // If it has a new id, it means its a new tool call.
          if (!empty($array_tool['id'])) {
            // If the current tool is not empty, we need to save it.
            if (!empty($current_tool)) {
              $arguments = Json::decode($current_tool['function']['arguments']);
              $output = new ToolsFunctionOutput(NULL, $current_tool['id'], $arguments);
              $output->setName($current_tool['function']['name']);
              $tools[$key] = $output;
              $key++;
            }
            // Reset the current tool.
            $current_tool = $array_tool;
          }
          else {
            // Otherwise we just add to the argument of the current tool.
            $current_tool['function']['arguments'] .= $array_tool['function']['arguments'] ?? '';
          }
        }
      }
    }
    // Save the last tool if it exists.
    if (!empty($current_tool)) {
      $arguments = Json::decode($current_tool['function']['arguments']);
      $output = new ToolsFunctionOutput(NULL, $current_tool['id'], $arguments);
      $output->setName($current_tool['function']['name']);
      $tools[$key] = $output;
    }

    return $tools;
  }

  /**
   * Set the token usage from each chunk.
   *
   * @param \Drupal\ai\OperationType\Chat\StreamedChatMessageInterface $message
   *   The streamed chat message to set the token usage on.
   */
  protected function setTokenUsageFromChunk(StreamedChatMessageInterface $message): void {
    if ($message->getTotalTokenUsage() !== NULL) {
      $this->totalTokenUsage = $message->getTotalTokenUsage();
    }
    if ($message->getInputTokenUsage() !== NULL) {
      $this->inputTokenUsage = $message->getInputTokenUsage();
    }
    if ($message->getOutputTokenUsage() !== NULL) {
      $this->outputTokenUsage = $message->getOutputTokenUsage();
    }
    if ($message->getReasoningTokenUsage() !== NULL) {
      $this->reasoningTokenUsage = $message->getReasoningTokenUsage();
    }
    if ($message->getCachedTokenUsage() !== NULL) {
      $this->cachedTokenUsage = $message->getCachedTokenUsage();
    }
    if ($message->getCachedWriteTokenUsage() !== NULL) {
      $this->cachedWriteTokenUsage = $message->getCachedWriteTokenUsage();
    }
    if ($message->getToolUseTokenUsage() !== NULL) {
      $this->toolUseTokenUsage = $message->getToolUseTokenUsage();
    }
  }

  /**
   * Set the token usage on the chat output.
   *
   * @param \Drupal\ai\OperationType\Chat\ChatOutput $output
   *   The chat output to set the token usage on.
   *
   * @return \Drupal\ai\OperationType\Chat\ChatOutput
   *   The chat output with the token usage set.
   */
  protected function setTokenUsageOnChatOutput(ChatOutput $output): ChatOutput {
    $output->setTokenUsage(new TokenUsageDto(
      total: $this->totalTokenUsage,
      input: $this->inputTokenUsage,
      output: $this->outputTokenUsage,
      reasoning: $this->reasoningTokenUsage,
      cached: $this->cachedTokenUsage,
      cachedWrite: $this->cachedWriteTokenUsage,
      toolUse: $this->toolUseTokenUsage,
    ));
    return $output;
  }

  /**
   * {@inheritdoc}
   */
  public function setFinishReason(string $finished_reason): void {
    $this->finishReason = $finished_reason;
  }

  /**
   * {@inheritdoc}
   */
  public function getFinishReason(): ?string {
    return $this->finishReason;
  }

  /**
   * {@inheritdoc}
   */
  public function getMaxBufferSize(): int {
    return $this->maxBufferSize;
  }

  /**
   * {@inheritDoc}
   */
  public function setMaxBufferSize(int $size): void {
    $this->maxBufferSize = $size;
  }

  /**
   * {@inheritdoc}
   */
  public function getMaxGuardrailBufferSize(): int {
    return $this->maxGuardrailBufferSize;
  }

  /**
   * {@inheritdoc}
   */
  public function setMaxGuardrailBufferSize(int $size): void {
    $this->maxGuardrailBufferSize = $size;
  }

  /**
   * {@inheritdoc}
   */
  public function addStreamingGuardrail(StreamableGuardrailInterface $guardrail): void {
    $this->streamingGuardrailStates[] = [
      'guardrail' => $guardrail,
      'active' => FALSE,
      'buffer' => '',
      'start_length' => 0,
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getStreamingGuardrails(): array {
    return array_column($this->streamingGuardrailStates, 'guardrail');
  }

  /**
   * Passes a flushed text chunk through all registered streaming guardrails.
   *
   * Each guardrail independently manages its own start/stop state. Guardrails
   * are applied in registration order; each guardrail sees the output of the
   * previous one.
   *
   * @param string $text
   *   The text chunk to process.
   *
   * @return string
   *   The (possibly suppressed or rewritten) text to yield to the consumer.
   *
   * @see ::applyStreamingGuardrail()
   */
  protected function processStreamingGuardrails(string $text): string {
    foreach ($this->streamingGuardrailStates as &$state) {
      $text = $this->applyStreamingGuardrail($state, $text);
    }
    unset($state);

    return $text;
  }

  /**
   * Flushes the text the streaming guardrails hold when the stream has ended.
   *
   * An active guardrail evaluates its buffer, as no stop match can follow.
   * Other text was only held back because a start match could follow. The text
   * of each guardrail still passes through the guardrails after it.
   *
   * @return string
   *   The text to yield to the consumer.
   */
  private function flushStreamingGuardrails(): string {
    $text = '';
    foreach ($this->streamingGuardrailStates as &$state) {
      $text = $this->applyStreamingGuardrail($state, $text);
      if ($state['active'] && $state['buffer'] !== '') {
        $text .= $this->evaluateStreamingGuardrail($state, strlen($state['buffer']));
      }
      $text .= $state['buffer'];
      $state['buffer'] = '';
      $state['active'] = FALSE;
    }
    unset($state);

    return $text;
  }

  /**
   * Passes text through one streaming guardrail.
   *
   * Before the guardrail activates, incoming text is appended to the buffer
   * but only content up to the last sentence boundary (period or newline) is
   * passed on. The tail is held back so that start patterns split across chunk
   * boundaries are still detected reliably.
   *
   * Once the start regex matches, the text before the match is passed on and
   * everything from the match on is suppressed until the stop regex matches
   * (or the stream ends). Only the text up to the end of the stop match is
   * evaluated; the rest is processed again, as it can hold another start match.
   * If the buffer grows beyond $maxGuardrailBufferSize it is force-evaluated to
   * prevent unbounded memory growth.
   *
   * @param array $state
   *   The guardrail state, passed by reference.
   * @param string $text
   *   The text to process.
   *
   * @return string
   *   The text to pass on.
   */
  private function applyStreamingGuardrail(array &$state, string $text): string {
    /** @var \Drupal\ai\Guardrail\StreamableGuardrailInterface $guardrail */
    $guardrail = $state['guardrail'];
    // The buffer holds all content that has not been passed on yet. Nothing in
    // it has been shown to the user.
    $state['buffer'] .= $text;
    $output = '';
    $activated = FALSE;

    while ($state['buffer'] !== '') {
      if (!$state['active']) {
        $start_regex = $guardrail->getStartRegex();
        // An empty start regex means the guardrail is active from the very
        // first token the model outputs.
        $start = ['', 0];
        if ($start_regex !== '') {
          if (!preg_match($start_regex, $state['buffer'], $matches, PREG_OFFSET_CAPTURE)) {
            return $output . $this->releaseTextWithoutStart($state);
          }
          $start = $matches[0];
        }
        $output .= substr($state['buffer'], 0, $start[1]);
        $state['buffer'] = substr($state['buffer'], $start[1]);
        $state['start_length'] = strlen($start[0]);
        $state['active'] = TRUE;
        $activated = TRUE;
      }

      $end = $this->findStreamingGuardrailStop($guardrail->getStopRegex(), $state);
      if ($end === NULL) {
        // The stop match can still follow in the next text, so content that
        // was just found is never force-evaluated right away.
        if ($activated || strlen($state['buffer']) < $this->maxGuardrailBufferSize) {
          return $output;
        }
        $end = strlen($state['buffer']);
      }
      // The replacement is not processed again, only what follows it.
      $output .= $this->evaluateStreamingGuardrail($state, $end);
    }

    return $output;
  }

  /**
   * Finds where the suppressed content of an active guardrail ends.
   *
   * @param string $stop_regex
   *   The stop regex of the guardrail.
   * @param array $state
   *   The guardrail state.
   *
   * @return int|null
   *   The offset after the stop match, or NULL if there is none yet.
   */
  private function findStreamingGuardrailStop(string $stop_regex, array $state): ?int {
    if ($stop_regex === '' || !preg_match_all($stop_regex, $state['buffer'], $matches, PREG_OFFSET_CAPTURE)) {
      return NULL;
    }
    foreach ($matches[0] as [$match, $offset]) {
      $end = $offset + strlen($match);
      // A match within the start match does not end the content, such as "```"
      // for a guardrail that starts at "```secret". A match of the whole start
      // match does, as the guardrail then looks for a single pattern.
      if ($end > $state['start_length'] || ($offset === 0 && $end > 0 && $end === $state['start_length'])) {
        return $end;
      }
    }
    return NULL;
  }

  /**
   * Evaluates the buffer of an active guardrail and deactivates it.
   *
   * The guardrail reactivates once the start regex matches again.
   *
   * @param array $state
   *   The guardrail state, passed by reference. Keeps the rest of the buffer.
   * @param int $length
   *   The length of the text to evaluate.
   *
   * @return string
   *   The text to pass on instead.
   */
  private function evaluateStreamingGuardrail(array &$state, int $length): string {
    $buffered = substr($state['buffer'], 0, $length);
    $state['buffer'] = substr($state['buffer'], $length);
    $state['active'] = FALSE;
    $result = $state['guardrail']->processStreamedBuffer($buffered);
    return ($result instanceof PassResult) ? $buffered : $result->getMessage();
  }

  /**
   * Releases the part of an inactive guardrail's buffer that is safe to stream.
   *
   * @param array $state
   *   The guardrail state, passed by reference. Keeps the rest of the buffer.
   *
   * @return string
   *   The text to pass on.
   */
  private function releaseTextWithoutStart(array &$state): string {
    // We cannot safely stream the entire buffer because the start pattern might
    // begin in this chunk and complete in the next one (e.g. a word split
    // mid-chunk). Instead, find the last sentence boundary (period or newline)
    // in the buffer. Everything up to that boundary is safe to stream because
    // no sentence-spanning pattern can start after a completed sentence. The
    // tail after the boundary is kept in the buffer and re-evaluated when the
    // next chunk arrives. Without a boundary, everything is held.
    $boundary = max(
      ($p = strrpos($state['buffer'], '.')) !== FALSE ? $p : -1,
      ($p = strrpos($state['buffer'], "\n")) !== FALSE ? $p : -1,
    );
    $text = substr($state['buffer'], 0, $boundary + 1);
    $state['buffer'] = substr($state['buffer'], $boundary + 1);

    // If the buffer has grown beyond maxGuardrailBufferSize without a sentence
    // boundary or start regex match, the content is clearly safe to stream.
    // Flush it all to the user and start fresh.
    if (strlen($state['buffer']) > $this->maxGuardrailBufferSize) {
      $text .= $state['buffer'];
      $state['buffer'] = '';
    }
    return $text;
  }

  /**
   * Splits text into word-level tokens for smooth consumer output.
   *
   * Each token is either a word (including trailing whitespace) or a run of
   * whitespace-only characters, preserving the original text exactly so that
   * concatenating all tokens reproduces the input.
   *
   * @param string $text
   *   The text to split.
   *
   * @return string[]
   *   Ordered array of tokens.
   */
  private function splitIntoWordTokens(string $text): array {
    preg_match_all('/[\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}]|\S+\s*|\s+/u', $text, $matches);
    return $matches[0];
  }

  /**
   * Flushes buffer and sanitizes content.
   *
   * @return string
   *   Sanitized HTML output.
   */
  private function flushInternal(): string {
    $raw = $this->buffer;
    $this->buffer = '';

    $service = $this->getHostnameFilterService();

    // A structured output stream carries partial JSON in each flush, which
    // the HTML round trip would mangle; JSON mode keeps the structure. An
    // explicit jsonMode on the caller's DTO wins. Scoped via snapshot/restore
    // because the filter service is a request-wide singleton.
    if ($this->input instanceof ChatInput
      && $this->input->getChatStructuredJsonSchema() !== []
      && ($this->input->getHostnameFilter()?->jsonMode) === NULL) {
      $snapshot = $service->snapshotSettings();
      // Plain text mode would skip the HTML checks that JSON mode keeps, so
      // it only stays on when the caller asked for it.
      $service->setPlainTextMode($this->input->getHostnameFilter()?->plainTextMode === TRUE);
      $service->setJsonMode(TRUE);
      try {
        return $service->filterText($raw);
      }
      finally {
        $service->restoreSettings($snapshot);
      }
    }

    return $service->filterText($raw);
  }

  /**
   * Determines whether buffer is safe to flush.
   *
   * @return bool
   *   TRUE if buffer should flush.
   */
  private function shouldFlush(): bool {
    // If a URL is being built, hold the buffer until it's complete, so we can
    // check the full url for safety.
    if (preg_match('/"(?:http|\/\/:|\/)[^"]*$/', $this->buffer) || preg_match('/\((?:http|\/\/:|\/)[^)]*$/', $this->buffer)) {
      return FALSE;
    }

    // Likewise hold the buffer while it ends inside Markdown link syntax: after
    // a "]", inside an unclosed "](destination" or on a "[label]: destination"
    // line. Flushing there would split the destination (e.g. "javas" and
    // "cript:") across two filter passes, so neither pass sees the full URL,
    // yet the consumer renders the joined text as a link.
    if (preg_match('/\][ \t]*(?:\([^)\n]*|:[^\n]*)?\z/', $this->buffer)
      && strlen($this->buffer) < self::MAX_HTML_BUFFER_SIZE) {
      return FALSE;
    }

    // Never flush while the buffer contains an incomplete or unbalanced HTML
    // structure. flushInternal() runs the buffer through the HostnameFilter,
    // which parses the text as an HTML fragment and re-serializes it. When a
    // partial fragment is parsed (e.g. an open "<strong>" or "<p>" whose
    // closing tag has not streamed yet), the HTML5 parser auto-closes the open
    // tags and drops orphaned closing tags, corrupting the markup. Holding the
    // buffer until every open tag is closed guarantees the filter only ever
    // sees balanced HTML. Any remainder is flushed at end-of-stream, where the
    // full message is always balanced. A hard ceiling still forces a flush if a
    // tag never closes, preventing unbounded buffer growth.
    //
    // This is skipped while a streaming guardrail is registered: guardrails do
    // their own start/stop buffering on the post-filter chunks emitted here, so
    // holding the buffer across their markers would merge content across a
    // guardrail boundary and change what the guardrail evaluates. Guardrail
    // payloads are plain text in practice, so they do not need HTML balancing.
    if (empty($this->streamingGuardrailStates)
      && $this->bufferHasUnclosedHtml()
      && strlen($this->buffer) < self::MAX_HTML_BUFFER_SIZE) {
      return FALSE;
    }

    // Paragraph or block boundary.
    if (str_contains($this->buffer, "\n")) {
      return TRUE;
    }

    // It reached max buffer size.
    if (strlen($this->buffer) >= $this->maxBufferSize) {
      return TRUE;
    }

    return FALSE;
  }

  /**
   * Determines whether the buffer holds an incomplete/unbalanced HTML fragment.
   *
   * The buffer is considered unsafe to flush when either:
   * - it ends inside an unclosed tag delimiter (a "<" with no matching ">"), or
   * - one or more non-void elements have been opened but not yet closed.
   *
   * Void elements (e.g. <br>, <img>) and explicitly self-closed tags are not
   * counted as open.
   *
   * @return bool
   *   TRUE if the buffer should keep accumulating, FALSE if it is balanced.
   */
  private function bufferHasUnclosedHtml(): bool {
    // If there are no tags at all, the buffer is plain text and safe to flush.
    if (!str_contains($this->buffer, '<')) {
      return FALSE;
    }

    // Trailing, unfinished tag delimiter, e.g. '...<a href="htt'.
    $last_lt = strrpos($this->buffer, '<');
    $last_gt = strrpos($this->buffer, '>');
    if ($last_lt !== FALSE && ($last_gt === FALSE || $last_lt > $last_gt)) {
      return TRUE;
    }

    // Track opened/closed elements to detect unbalanced inline/block tags.
    if (!preg_match_all('/<(\/?)([a-zA-Z][a-zA-Z0-9]*)\b[^>]*?(\/?)>/', $this->buffer, $matches, PREG_SET_ORDER)) {
      return FALSE;
    }

    // HTML void elements never need a closing tag.
    static $void_elements = [
      'area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link',
      'meta', 'param', 'source', 'track', 'wbr',
    ];

    $stack = [];
    foreach ($matches as $match) {
      $is_closing = $match[1] === '/';
      $name = strtolower($match[2]);
      $is_self_closing = $match[3] === '/';

      if (in_array($name, $void_elements, TRUE) || $is_self_closing) {
        continue;
      }

      if ($is_closing) {
        // Pop the nearest matching open tag, if any.
        for ($i = count($stack) - 1; $i >= 0; $i--) {
          if ($stack[$i] === $name) {
            array_splice($stack, $i);
            break;
          }
        }
      }
      else {
        $stack[] = $name;
      }
    }

    return !empty($stack);
  }

}
