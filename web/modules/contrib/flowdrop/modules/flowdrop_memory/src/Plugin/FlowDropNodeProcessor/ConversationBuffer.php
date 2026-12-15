<?php

declare(strict_types=1);

namespace Drupal\flowdrop_memory\Plugin\FlowDropNodeProcessor;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\flowdrop\Attribute\FlowDropNodeProcessor;
use Drupal\flowdrop\DTO\ParameterBagInterface;
use Drupal\flowdrop\Exception\InvalidNodeConfigurationException;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\AbstractFlowDropNodeProcessor;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\ExecutionContextAwareInterface;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\HasSideEffectsInterface;
use Drupal\flowdrop_memory\Service\MemoryManager;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Conversation buffer node processor.
 *
 * Appends one or more messages to a stored conversation history list and writes
 * it back. Scope ID is auto-resolved from the execution context.
 *
 * The read-modify-write is serialized per storage scope by Drupal's `lock`
 * service, so two concurrent appends to the SAME buffer (parallel branches, an
 * async orchestrator racing a scheduler re-fire) queue instead of overwriting
 * each other's turns. What is guaranteed and what is not:
 * - Guaranteed: while the lock is held, no other request in this site's lock
 *   backend runs the get()/set() sequence for that `scope:scope_id:key`.
 * - NOT guaranteed: atomicity in the storage sense. The backend has no
 *   compare-and-swap, and an append that cannot take the lock within the
 *   bounded wait proceeds anyway (logged at `warning`) rather than dropping the
 *   caller's turn — losing a message is worse than a rare interleave. A writer
 *   that bypasses this node entirely is likewise unaffected by the lock.
 *
 * Each message is normalized to the Message-DTO array shape
 * `{role, content, metadata, timestamp}` (matching
 * \Drupal\flowdrop_orchestration\DTO\Snapshot\Message::toArray()), so a buffer
 * round-trips with the native runtime. Agent-loop conversations are supported:
 * an assistant turn's `tool_calls` and a `tool`-role turn's `tool_call_id`
 * (accepted at the top level or under `metadata`) are preserved under
 * `metadata` — a provider replaying the history sees paired tool_use and
 * tool_result turns instead of the stripped `{role, content}` it used to keep.
 *
 * What the `messages` OUTPUT emits is that stored row plus the same two keys
 * lifted back to the top level, which is where the `messages` lane declares
 * them and the only place `ReasonMessage::fromArray()` looks — see
 * {@see self::laneRows()}. Storage keeps the nested spelling; only the port
 * is lane-shaped.
 *
 * Two ways to append:
 * - the `role` + `content` inputs (a single simple message), or
 * - the `message` input: a full message object or an array of them. When
 *   `message` is connected, `role`/`content` are ignored.
 *
 * Covers the LangChain ConversationBufferMemory and
 * ConversationBufferWindowMemory patterns in one node. Set max_messages > 0 to
 * enable a sliding window; the oldest messages are discarded first, but the
 * window never splits a `tool_use` from its `tool_result` (it cuts on a user
 * turn at/after the boundary, or keeps the buffer whole if none exists).
 *
 * Agent-loop resilience (spec-registry: MEM-1, MEM-2, MEM-3, MEM-10, MEM-11,
 * MEM-12):
 * - Appending a `tool`-role message whose `tool_call_id` already exists in the
 *   buffer is a no-op — a scheduler re-fire or a loopback resume must not
 *   duplicate a tool turn (a provider rejects the whole buffer on a repeated
 *   id). The same guard applies to an `assistant` message whose `tool_calls`
 *   ids are already all present in the buffer. Both drops are logged at
 *   debug; the returned `count` reflects the deduped buffer.
 * - The one exception: when the entry already holding that id is a SYNTHETIC
 *   healed placeholder (`metadata.healed === TRUE`), the arriving real result
 *   REPLACES it in place — same position, healed marker gone. Without that, a
 *   heal would permanently shadow the tool's actual answer.
 * - Appending a `user`-role message first HEALS any open tail: if the buffer
 *   holds an assistant `tool_calls` turn with unanswered ids (a provider blip
 *   mid-loop), a synthetic `tool`-role result is inserted DIRECTLY AFTER the
 *   declaring assistant turn (content `'Tool call was interrupted; no
 *   result.'`, metadata `healed: true`) so the buffer stays provider-sendable
 *   — a provider requires the results to be adjacent to their call, which
 *   appending at the buffer end does not give for a mid-buffer dangle.
 *   Healing runs ONLY at this user-turn boundary — a `tool`/`assistant` append
 *   never triggers it.
 * - Every tool_call_id read accepts BOTH spellings a provider may use inside a
 *   `tool_calls` entry: `tool_call_id` (this node's own shape) and the
 *   OpenAI-flat `id`. Reading only the former made dedupe and healing silently
 *   blind to a buffer written from a raw provider payload.
 * - Because those drops are silent, the graph cannot otherwise see that a
 *   write changed nothing: `count` is a snapshot of the buffer, so two
 *   identical passes both report the same number. `appended_any` (plus
 *   `appended`, the count) is the delta — TRUE when at least one incoming
 *   message was added as a NEW entry, after the dedupe and after an
 *   intentional empty-content drop. A placeholder replacement counts as
 *   neither: it changes a message rather than adding one.
 *
 * @see \Drupal\flowdrop_memory\Plugin\FlowDropNodeProcessor\MemoryDelete
 *
 * @internal
 */
#[FlowDropNodeProcessor(
  id: 'conversation_buffer',
  label: new TranslatableMarkup('Conversation Buffer'),
  description: 'Append a message to the conversation buffer. Scope ID is automatically derived from the execution context.',
  version: '1.1.0',
)]
class ConversationBuffer extends AbstractFlowDropNodeProcessor implements ExecutionContextAwareInterface, HasSideEffectsInterface {
  use ScopeResolutionTrait;

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $configuration
   *   A configuration array containing information about the plugin instance.
   * @param string $plugin_id
   *   The plugin ID for the plugin instance.
   * @param mixed $plugin_definition
   *   The plugin implementation definition.
   * @param \Drupal\flowdrop_memory\Service\MemoryManager $memoryManager
   *   The memory manager service.
   * @param \Psr\Log\LoggerInterface $logger
   *   The flowdrop_memory logger channel, for the debug-only dedupe log.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   The datetime.time service, source of message timestamps.
   * @param \Drupal\Core\Lock\LockBackendInterface $lock
   *   The lock backend serializing the per-scope read-modify-write.
   */
  public function __construct(
    array $configuration,
    string $plugin_id,
    mixed $plugin_definition,
    protected MemoryManager $memoryManager,
    protected LoggerInterface $logger,
    protected TimeInterface $time,
    protected LockBackendInterface $lock,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   *
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The service container.
   * @param array<string, mixed> $configuration
   *   A configuration array containing information about the plugin instance.
   * @param string $plugin_id
   *   The plugin ID for the plugin instance.
   * @param mixed $plugin_definition
   *   The plugin implementation definition.
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('flowdrop_memory.manager'),
      $container->get('logger.channel.flowdrop_memory'),
      $container->get('datetime.time'),
      $container->get('lock'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function process(ParameterBagInterface $params): array {
    $scope = $params->getString('scope', 'session');
    $key = $params->getString('key', 'chat_history');
    $maxMessages = $params->getInt('max_messages', 0);
    $backend = $params->getString('backend', 'static');

    $resolvedScopeId = $this->resolveScopeId($scope);
    if ($resolvedScopeId === NULL) {
      // A refused identity scope (`user` or `session` — see
      // ScopeResolutionTrait) must neither read another identity's buffer
      // nor append this turn to a shared one: answer with an empty buffer.
      $this->logScopeRefusal($this->logger, $scope, 'buffer append');
      return [
        'messages'          => [],
        'count'             => 0,
        'appended'          => 0,
        'appended_any'      => FALSE,
        'key'               => $key,
        'scope'             => $scope,
        'resolved_scope_id' => '',
      ];
    }

    // Serialize the get()/set() sequence per storage scope so two concurrent
    // appends to the same buffer cannot each read the pre-append list and
    // write back a version missing the other's turn.
    $lockName = self::bufferLockName($scope, $resolvedScopeId, $key);
    $held = $this->acquireBufferLock($lockName);
    try {
      $result = $this->appendMessages($params, $scope, $resolvedScopeId, $key, $backend, $maxMessages);
    }
    finally {
      if ($held) {
        $this->lock->release($lockName);
      }
    }

    return [
      'messages'          => self::laneRows($result['messages']),
      'count'             => count($result['messages']),
      'appended'          => $result['appended'],
      'appended_any'      => $result['appended'] > 0,
      'key'               => $key,
      'scope'             => $scope,
      'resolved_scope_id' => $resolvedScopeId,
    ];
  }

  /**
   * The lock name serializing appends to one stored buffer.
   *
   * Keyed on the resolved storage scope, which is exactly what
   * `MemoryManager` addresses — two nodes writing the same
   * scope/scope_id/key contend, everything else runs in parallel. Over-long
   * names are hashed by the lock backend itself.
   *
   * @param string $scope
   *   The memory scope.
   * @param string $resolvedScopeId
   *   The resolved scope ID.
   * @param string $key
   *   The memory key.
   *
   * @return string
   *   The lock name.
   */
  private static function bufferLockName(string $scope, string $resolvedScopeId, string $key): string {
    return 'flowdrop_memory_buffer:' . $scope . ':' . $resolvedScopeId . ':' . $key;
  }

  /**
   * Acquires the buffer lock, waiting briefly for a live holder.
   *
   * Never fatal: an append that still cannot take the lock after the bounded
   * wait proceeds unsynchronized and says so at `warning`. Dropping the
   * caller's turn (or throwing into error-edge routing) would trade a rare
   * interleave for a guaranteed lost message.
   *
   * @param string $lockName
   *   The lock name.
   *
   * @return bool
   *   TRUE when the lock is held and must be released by the caller.
   */
  private function acquireBufferLock(string $lockName): bool {
    if ($this->lock->acquire($lockName, 30)) {
      return TRUE;
    }
    $this->lock->wait($lockName, 5);
    if ($this->lock->acquire($lockName, 30)) {
      return TRUE;
    }

    $this->logger->warning('Appending to the conversation buffer @lock without the serialization lock: it stayed held for the whole wait. A concurrent append may be lost.', ['@lock' => $lockName]);
    return FALSE;
  }

  /**
   * Reads the stored buffer, applies this call's appends, and writes it back.
   *
   * Runs under the buffer lock (see {@see self::acquireBufferLock()}).
   *
   * @param \Drupal\flowdrop\DTO\ParameterBagInterface $params
   *   The resolved node parameters.
   * @param string $scope
   *   The memory scope.
   * @param string $resolvedScopeId
   *   The resolved scope ID.
   * @param string $key
   *   The memory key.
   * @param string $backend
   *   The storage backend id.
   * @param int $maxMessages
   *   The sliding-window size; 0 means unlimited.
   *
   * @return array{messages: array<int, array<string, mixed>>, appended: int}
   *   The buffer as written back, and how many incoming messages were added
   *   to it as new entries — the number that survived the MEM-1 dedupe, an
   *   intentional empty-content drop, and the MEM-10 placeholder swap (which
   *   replaces an existing message rather than adding one, so it does not
   *   count). Deliberately a count of appends and not a size delta: the
   *   sliding window can evict as many older messages as this call added.
   */
  private function appendMessages(ParameterBagInterface $params, string $scope, string $resolvedScopeId, string $key, string $backend, int $maxMessages): array {
    $stored = $this->memoryManager->get($scope, $resolvedScopeId, $key, [], $backend);
    $messages = [];
    if (is_array($stored)) {
      foreach ($stored as $item) {
        if (is_array($item)) {
          $messages[] = self::stringKeyed($item);
        }
      }
    }

    $answeredToolCallIds = self::collectAnsweredToolCallIds($messages);
    $declaredToolCallIds = self::collectDeclaredToolCallIds($messages);
    $appended = 0;

    foreach ($this->incomingMessages($params) as $raw) {
      $normalized = $this->normalizeMessage($raw);
      // A NULL result is an intentional drop (empty content, no tool call).
      if ($normalized === NULL) {
        continue;
      }

      // A real result for an id a synthetic placeholder is currently holding
      // takes that placeholder's slot — checked BEFORE the dedupe guard, which
      // would otherwise drop it and leave the heal in place forever.
      if ($this->replaceHealedPlaceholder($messages, $normalized)) {
        continue;
      }

      if ($this->isDuplicateAppend($normalized, $answeredToolCallIds, $declaredToolCallIds)) {
        continue;
      }

      // Heal an open tool-call tail ONLY at a user-turn boundary — a tool or
      // assistant append never triggers it (the loop is still mid-turn).
      // Healing inserts mid-buffer, so the id sets are recomputed rather than
      // extended from a tail offset.
      if ($normalized['role'] === 'user') {
        $messages = $this->healOpenTail($messages);
        $answeredToolCallIds = self::collectAnsweredToolCallIds($messages);
        $declaredToolCallIds = self::collectDeclaredToolCallIds($messages);
      }

      $messages[] = $normalized;
      $appended++;
      self::recordIds($normalized, $answeredToolCallIds, $declaredToolCallIds);
    }

    $messages = self::applyWindow($messages, $maxMessages);

    $this->memoryManager->set($scope, $resolvedScopeId, $key, $messages, NULL, $backend);

    return ['messages' => $messages, 'appended' => $appended];
  }

  /**
   * Projects the stored buffer onto the `messages` lane shape.
   *
   * Storage nests `tool_calls` / `tool_call_id` under `metadata` — the MEM-1
   * dedupe guard, the MEM-10 placeholder swap and the healed tail all read
   * them there, and that nesting is the persisted format the memory upgrade
   * path knows. The lane declares both at the TOP level
   * ({@see \Drupal\flowdrop_node_type\Plugin\PortShape\MessagesShape}), and
   * {@see \Drupal\flowdrop\DTO\Reason\ReasonMessage::fromArray()} reads
   * nowhere else, so a `messages` output wired straight into `reason` handed
   * it assistant turns declaring no calls and tool results answering no id —
   * silently, since a row with neither key is well-formed to everything
   * downstream.
   *
   * The lift is additive and happens only here, at the port: `metadata` and
   * `timestamp` travel unchanged, so a consumer reading either spelling keeps
   * working, and what is written back to memory is untouched.
   *
   * Each key is surfaced only on the role the lane permits it on — a
   * `tool_call_id` on a user turn would reach a provider as a pairing nothing
   * declared. Anything gated out is still readable under `metadata`.
   *
   * @param array<int, array<string, mixed>> $messages
   *   The buffer as stored.
   *
   * @return array<int, array<string, mixed>>
   *   The same buffer, lane-conformant.
   */
  private static function laneRows(array $messages): array {
    return array_map(static function (array $message): array {
      $metadata = is_array($message['metadata'] ?? NULL) ? $message['metadata'] : [];

      if (($message['role'] ?? NULL) === 'assistant'
        && isset($metadata['tool_calls'])
        && is_array($metadata['tool_calls'])
        && $metadata['tool_calls'] !== []
      ) {
        $message['tool_calls'] = array_values($metadata['tool_calls']);
      }

      if (($message['role'] ?? NULL) === 'tool') {
        $id = $metadata['tool_call_id'] ?? NULL;
        if (is_scalar($id) && $id !== '') {
          $message['tool_call_id'] = (string) $id;
        }
      }

      return $message;
    }, $messages);
  }

  /**
   * Swaps a synthetic healed result for the real one that finally arrived.
   *
   * `healOpenTail()` closes a dangling call with a placeholder so the buffer
   * stays provider-sendable; that placeholder marks the id answered, so the
   * MEM-1 dedupe guard would drop the tool's actual result when it lands one
   * turn later — permanently. Replacing in place keeps position (and therefore
   * adjacency to the declaring assistant turn) while dropping the `healed`
   * marker along with the placeholder text.
   *
   * Only a placeholder is ever replaced: a real result is never overwritten by
   * a second one, so a re-fire after the swap is still deduped.
   *
   * @param array<int, array<string, mixed>> $messages
   *   The buffer, modified in place.
   * @param array<string, mixed> $normalized
   *   The normalized incoming message.
   *
   * @return bool
   *   TRUE when the message was consumed as a replacement.
   */
  private function replaceHealedPlaceholder(array &$messages, array $normalized): bool {
    if (($normalized['role'] ?? NULL) !== 'tool') {
      return FALSE;
    }
    $metadata = is_array($normalized['metadata'] ?? NULL) ? $normalized['metadata'] : [];
    $incomingId = $metadata['tool_call_id'] ?? NULL;
    if (!is_scalar($incomingId) || $incomingId === '') {
      return FALSE;
    }
    // The replacement itself must not carry the marker forward.
    if (!empty($metadata['healed'])) {
      return FALSE;
    }
    $incomingId = (string) $incomingId;

    foreach ($messages as $index => $message) {
      if (($message['role'] ?? NULL) !== 'tool') {
        continue;
      }
      $stored = is_array($message['metadata'] ?? NULL) ? $message['metadata'] : [];
      if (empty($stored['healed'])) {
        continue;
      }
      $storedId = $stored['tool_call_id'] ?? NULL;
      if (!is_scalar($storedId) || (string) $storedId !== $incomingId) {
        continue;
      }

      $messages[$index] = $normalized;
      $this->logger->debug('Replaced the synthetic healed result for tool_call_id @id with the real tool result.', ['@id' => $incomingId]);
      return TRUE;
    }

    return FALSE;
  }

  /**
   * Resolves the raw messages to append from the node's inputs.
   *
   * The `message` input (a single message object or a list of them) takes
   * precedence; when it is absent the simple `role` + `content` inputs form one
   * message. A `message` provided as a JSON string is decoded.
   *
   * @param \Drupal\flowdrop\DTO\ParameterBagInterface $params
   *   The resolved node parameters.
   *
   * @return array<int, array<string, mixed>>
   *   A list of raw (un-normalized) message arrays.
   */
  private function incomingMessages(ParameterBagInterface $params): array {
    $message = $params->get('message');
    if (self::hasMessageInput($message)) {
      if (is_string($message)) {
        $decoded = json_decode($message, TRUE);
        $message = is_array($decoded) ? $decoded : NULL;
      }
      if (!is_array($message)) {
        return [];
      }
      // A single message object carries a 'role'; otherwise treat a list as a
      // batch of messages and ignore any non-array elements.
      if (array_key_exists('role', $message)) {
        return [self::stringKeyed($message)];
      }
      if (array_is_list($message)) {
        return array_values(array_map([self::class, 'stringKeyed'], array_filter($message, 'is_array')));
      }
      return [];
    }

    return [
      [
        'role'    => $params->getString('role'),
        'content' => $params->get('content'),
      ],
    ];
  }

  /**
   * Re-keys a raw message row with string keys.
   *
   * Storage and the `message` input are trust boundaries — a decoded row is
   * `array<mixed, mixed>` to PHPStan. Casting the keys is a no-op for the
   * JSON-object rows the buffer actually stores.
   *
   * @param array<mixed, mixed> $row
   *   A raw message row.
   *
   * @return array<string, mixed>
   *   The same row with string keys.
   */
  private static function stringKeyed(array $row): array {
    $result = [];
    foreach ($row as $key => $value) {
      $result[(string) $key] = $value;
    }
    return $result;
  }

  /**
   * Whether a usable `message` input value is present.
   *
   * @param mixed $message
   *   The raw `message` input.
   *
   * @return bool
   *   TRUE when the value is a non-empty array or string.
   */
  private static function hasMessageInput(mixed $message): bool {
    if (is_array($message)) {
      return $message !== [];
    }
    return is_string($message) && $message !== '';
  }

  /**
   * Normalizes one raw message into the Message-DTO array shape.
   *
   * Provider-flat `tool_calls` / `tool_call_id` (or the same under `metadata`)
   * are lifted into `metadata`; any other non-reserved top-level key is also
   * preserved under `metadata`.
   *
   * @param array<string, mixed> $raw
   *   A raw message array.
   *
   * @return array<string, mixed>|null
   *   The normalized `{role, content, metadata, timestamp}` message, or NULL if
   *   it should be dropped (empty content that is not a silent tool call).
   *
   * @throws \Drupal\flowdrop\Exception\InvalidNodeConfigurationException
   *   When the message has no role, or a `tool` turn lacks a `tool_call_id` —
   *   providers reject such a history, so fail here, not at the provider.
   */
  private function normalizeMessage(array $raw): ?array {
    $role = $raw['role'] ?? NULL;
    if (!is_string($role) || $role === '') {
      throw new InvalidNodeConfigurationException('Each conversation message requires a non-empty "role".');
    }

    $metadata = (isset($raw['metadata']) && is_array($raw['metadata'])) ? $raw['metadata'] : [];

    $toolCalls = $raw['tool_calls'] ?? $metadata['tool_calls'] ?? NULL;
    if ($toolCalls !== NULL) {
      $metadata['tool_calls'] = $toolCalls;
    }
    $toolCallId = $raw['tool_call_id'] ?? $metadata['tool_call_id'] ?? NULL;
    if ($toolCallId !== NULL) {
      $metadata['tool_call_id'] = $toolCallId;
    }

    // Preserve any other non-reserved top-level keys under metadata.
    $reserved = ['role', 'content', 'timestamp', 'metadata', 'tool_calls', 'tool_call_id'];
    foreach ($raw as $name => $value) {
      if (!in_array($name, $reserved, TRUE)) {
        $metadata[$name] = $value;
      }
    }

    if ($role === 'tool' && empty($metadata['tool_call_id'])) {
      throw new InvalidNodeConfigurationException('A "tool" role message requires a "tool_call_id".');
    }

    $content = $raw['content'] ?? '';

    // Empty-content rules: an assistant turn that only calls tools is kept
    // (models call tools silently); any other empty message is dropped.
    // Content can never be NULL here — it defaults to '' above.
    $isEmpty = $content === '';
    if ($isEmpty && !($role === 'assistant' && !empty($metadata['tool_calls']))) {
      return NULL;
    }

    return [
      'role'      => $role,
      'content'   => $content,
      'metadata'  => $metadata,
      'timestamp' => $raw['timestamp'] ?? $this->time->getCurrentTime(),
    ];
  }

  /**
   * Tool_call_ids already answered by a `tool`-role message in the buffer.
   *
   * @param array<int, array<string, mixed>> $messages
   *   The message buffer (list-indexed).
   *
   * @return array<string, bool>
   *   A set (id => TRUE) of answered tool_call_ids.
   */
  private static function collectAnsweredToolCallIds(array $messages): array {
    $ids = [];
    foreach ($messages as $message) {
      if (($message['role'] ?? NULL) === 'tool') {
        $metadata = is_array($message['metadata'] ?? NULL) ? $message['metadata'] : [];
        $id = $metadata['tool_call_id'] ?? NULL;
        if (is_scalar($id) && $id !== '') {
          $ids[(string) $id] = TRUE;
        }
      }
    }
    return $ids;
  }

  /**
   * Tool_call_ids already declared by an `assistant` message's `tool_calls`.
   *
   * @param array<int, array<string, mixed>> $messages
   *   The message buffer (list-indexed).
   *
   * @return array<string, bool>
   *   A set (id => TRUE) of declared tool_call_ids.
   */
  private static function collectDeclaredToolCallIds(array $messages): array {
    $ids = [];
    foreach ($messages as $message) {
      if (($message['role'] ?? NULL) === 'assistant') {
        foreach (self::declaredIdsOf($message) as $id) {
          $ids[$id] = TRUE;
        }
      }
    }
    return $ids;
  }

  /**
   * The tool_call_ids one assistant message's `tool_calls` declares.
   *
   * The single read site for a call's id, so both accepted spellings —
   * `tool_call_id` (the shape this node normalizes to) and the provider-flat
   * `id` an OpenAI-shaped payload carries — are honoured everywhere dedupe and
   * healing look. Reading only the first made both blind to a buffer written
   * straight from a provider response.
   *
   * @param array<string, mixed> $message
   *   A message row (normalized or as stored).
   *
   * @return array<int, string>
   *   The declared ids, in declaration order, empties skipped.
   */
  private static function declaredIdsOf(array $message): array {
    $metadata = is_array($message['metadata'] ?? NULL) ? $message['metadata'] : [];
    $calls = is_array($metadata['tool_calls'] ?? NULL) ? $metadata['tool_calls'] : [];

    $ids = [];
    foreach ($calls as $call) {
      if (!is_array($call)) {
        continue;
      }
      $id = $call['tool_call_id'] ?? $call['id'] ?? NULL;
      if (is_scalar($id) && $id !== '') {
        $ids[] = (string) $id;
      }
    }
    return $ids;
  }

  /**
   * Records the tool_call_ids a just-appended message contributes.
   *
   * Keeps the running `$answeredToolCallIds`/`$declaredToolCallIds` sets
   * current within a single process() call, so a batch of several incoming
   * messages (the `message` input accepts a list) dedupes/heals against
   * itself too, not only against what was already stored.
   *
   * @param array<string, mixed> $message
   *   A normalized message.
   * @param array<string, bool> $answeredToolCallIds
   *   The running set of answered tool_call_ids, updated in place.
   * @param array<string, bool> $declaredToolCallIds
   *   The running set of declared tool_call_ids, updated in place.
   */
  private static function recordIds(array $message, array &$answeredToolCallIds, array &$declaredToolCallIds): void {
    $metadata = is_array($message['metadata'] ?? NULL) ? $message['metadata'] : [];

    if (($message['role'] ?? NULL) === 'tool') {
      $id = $metadata['tool_call_id'] ?? NULL;
      if (is_scalar($id) && $id !== '') {
        $answeredToolCallIds[(string) $id] = TRUE;
      }
    }

    if (($message['role'] ?? NULL) === 'assistant') {
      foreach (self::declaredIdsOf($message) as $id) {
        $declaredToolCallIds[$id] = TRUE;
      }
    }
  }

  /**
   * Whether appending $normalized would duplicate a turn already in scope.
   *
   * A `tool` turn duplicates when its `tool_call_id` was already answered; an
   * `assistant` turn duplicates when EVERY id in its `tool_calls` is already
   * declared (a partial-overlap turn is treated as new — only an exact re-fire
   * of a fully-known turn is dropped). Any drop is logged at debug.
   *
   * @param array<string, mixed> $normalized
   *   The normalized message about to be appended.
   * @param array<string, bool> $answeredToolCallIds
   *   The running set of answered tool_call_ids.
   * @param array<string, bool> $declaredToolCallIds
   *   The running set of declared tool_call_ids.
   *
   * @return bool
   *   TRUE if the message should be dropped as a duplicate.
   */
  private function isDuplicateAppend(array $normalized, array $answeredToolCallIds, array $declaredToolCallIds): bool {
    $metadata = is_array($normalized['metadata'] ?? NULL) ? $normalized['metadata'] : [];

    if ($normalized['role'] === 'tool') {
      $id = $metadata['tool_call_id'] ?? NULL;
      if (is_scalar($id) && $id !== '' && isset($answeredToolCallIds[(string) $id])) {
        $this->logger->debug('Dropped duplicate tool result for tool_call_id @id: already present in the conversation buffer.', ['@id' => (string) $id]);
        return TRUE;
      }
      return FALSE;
    }

    if ($normalized['role'] === 'assistant') {
      $ids = self::declaredIdsOf($normalized);
      if ($ids !== [] && array_diff($ids, array_keys($declaredToolCallIds)) === []) {
        $this->logger->debug('Dropped duplicate assistant tool_calls turn: ids already present in the conversation buffer (@ids).', ['@ids' => implode(',', $ids)]);
        return TRUE;
      }
    }

    return FALSE;
  }

  /**
   * Heals dangling tool calls before a `user` turn is appended.
   *
   * If the buffer carries an `assistant` `tool_calls` turn with ids not yet
   * answered by a `tool`-role message, a synthetic result is inserted for each
   * dangling id so the buffer stays provider-sendable (a provider rejects an
   * assistant tool_calls turn with no matching tool result).
   *
   * The synthetics go DIRECTLY AFTER their declaring assistant turn, not at
   * the buffer end: a provider requires the results to follow the call
   * immediately, so an end-append only happened to work while the dangle was
   * the last turn. A mid-buffer dangle (the loop crashed, the conversation
   * carried on) produced a history the provider still rejected.
   *
   * `ToolPairing::repair()` does this same insertion for the reasoning path,
   * but over `ReasonMessage` values — which carry no `metadata` and no
   * `timestamp`. Round-tripping buffer rows through it would drop exactly the
   * fields this buffer promises to preserve, so the rule is re-stated here
   * rather than reused; the two differ deliberately in synthetic content
   * (MEM-3 pins this node's wording and its `healed` marker).
   *
   * @param array<int, array<string, mixed>> $messages
   *   The message buffer (list-indexed) before the user turn is appended.
   *
   * @return array<int, array<string, mixed>>
   *   The buffer with any dangling tool call answered in place.
   */
  private function healOpenTail(array $messages): array {
    $declared = self::collectDeclaredToolCallIds($messages);
    $answered = self::collectAnsweredToolCallIds($messages);
    $dangling = array_diff_key($declared, $answered);
    if ($dangling === []) {
      return $messages;
    }

    $healed = [];
    $out = [];
    foreach ($messages as $message) {
      $out[] = $message;
      if (($message['role'] ?? NULL) !== 'assistant') {
        continue;
      }
      foreach (self::declaredIdsOf($message) as $id) {
        if (!isset($dangling[$id]) || isset($healed[$id])) {
          continue;
        }
        $out[] = [
          'role' => 'tool',
          'content' => 'Tool call was interrupted; no result.',
          'metadata' => ['tool_call_id' => $id, 'healed' => TRUE],
          'timestamp' => $this->time->getCurrentTime(),
        ];
        $healed[$id] = TRUE;
      }
    }

    return $out;
  }

  /**
   * Applies the sliding window without splitting a tool_use/tool_result pair.
   *
   * A tool-free buffer trims with a plain tail slice (unchanged behavior).
   * Once any message carries tool metadata, the cut moves to the first
   * `user` turn at or after the naive boundary; if there is no such turn,
   * the whole buffer is kept rather than orphan a tool_use or tool_result.
   *
   * @param array<int, array<string, mixed>> $messages
   *   The full (list-indexed) message buffer.
   * @param int $maxMessages
   *   The window size; 0 or negative means unlimited.
   *
   * @return array<int, array<string, mixed>>
   *   The windowed buffer.
   */
  private static function applyWindow(array $messages, int $maxMessages): array {
    if ($maxMessages <= 0 || count($messages) <= $maxMessages) {
      return $messages;
    }

    if (!self::hasToolMetadata($messages)) {
      return array_slice($messages, -$maxMessages);
    }

    $naiveStart = count($messages) - $maxMessages;
    for ($i = $naiveStart; $i < count($messages); $i++) {
      if (($messages[$i]['role'] ?? NULL) === 'user') {
        return array_slice($messages, $i);
      }
    }

    // No user boundary past the cut point — keep the buffer whole.
    return $messages;
  }

  /**
   * Whether any message in the buffer carries tool-calling metadata.
   *
   * @param array<int, array<string, mixed>> $messages
   *   The message buffer.
   *
   * @return bool
   *   TRUE if any message is a tool turn or carries tool_calls/tool_call_id.
   */
  private static function hasToolMetadata(array $messages): bool {
    foreach ($messages as $message) {
      if (($message['role'] ?? NULL) === 'tool') {
        return TRUE;
      }
      $metadata = $message['metadata'] ?? [];
      if (is_array($metadata) && (!empty($metadata['tool_calls']) || !empty($metadata['tool_call_id']))) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * {@inheritdoc}
   */
  public function getParameterSchema(): array {
    return [
      'type' => 'object',
      'properties' => [
        'scope' => [
          'type'        => 'string',
          'title'       => 'Scope',
          'description' => 'The memory scope.',
          'enum'        => ['global', 'workflow', 'pipeline', 'execution', 'session', 'user'],
          'default'     => 'session',
        ],
        'key' => [
          'type'        => 'string',
          'title'       => 'Key',
          'description' => 'Memory key for the conversation buffer.',
          'default'     => 'chat_history',
        ],
        'message' => [
          'x-data-type'        => 'mixed',
          'title'       => 'Message(s)',
          'description' => 'A full message object {role, content, tool_calls?, tool_call_id?, metadata?} or an array of them. When provided, the role/content inputs are ignored. tool_calls/tool_call_id may be given at the top level or under metadata.',
        ],
        'role' => [
          'type'        => 'string',
          'title'       => 'Role',
          'description' => 'The message role. Ignored when the message input is connected.',
          'enum'        => ['user', 'assistant', 'system', 'tool'],
        ],
        'content' => [
          'x-data-type'        => 'mixed',
          'title'       => 'Content',
          'description' => 'The message content. Ignored when the message input is connected.',
        ],
        'max_messages' => [
          'type'        => 'integer',
          'title'       => 'Max Messages',
          'description' => 'Sliding window size. 0 means unlimited (buffer memory).',
          'default'     => 0,
          'minimum'     => 0,
        ],
        'backend' => [
          'type'        => 'string',
          'title'       => 'Memory Backend',
          'description' => 'The storage backend to use.',
          'enum'        => ['static', 'cached', 'entity'],
          'default'     => 'static',
        ],
      ],
      // role/content are conditionally required (only when no message input);
      // enforced in process(), not declared schema-level.
      'required' => ['backend'],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getOutputSchema(): array {
    return [
      'type' => 'object',
      'properties' => [
        'messages' => [
          'type'        => 'array',
          'description' => 'Full conversation buffer as [{role, content, tool_calls?, tool_call_id?, metadata, timestamp}] — lane-shaped, with metadata/timestamp carried alongside.',
          // A list of chat messages, not an arbitrary array — the semantic
          // type lets this port wire straight into a `messages`-typed input
          // (conversation_normalize, message_assemble). It stays one-way
          // compatible with `array`/`json`, so existing consumers keep their
          // wiring.
          'x-data-type' => 'messages',
        ],
        'count' => [
          'type'        => 'integer',
          'description' => 'Number of messages currently in the buffer.',
          // Diagnostic, like `appended` below: the shipped node type hides it,
          // so the form-time suggestion must say so too or regenerating the
          // node type from this plugin seeds it exposed and drifts from
          // config/install.
          'x-exposed-by-default' => FALSE,
        ],
        'appended_any' => [
          'type'        => 'boolean',
          'description' => 'TRUE when this append added at least one NEW message, after id-dedupe. The delta `count` cannot report: wire this to a gateway to branch on whether the write changed anything.',
        ],
        'appended' => [
          'type'        => 'integer',
          'description' => 'How many incoming messages were added as new entries — a count of appends, not a size delta (the sliding window may have evicted as many).',
          'x-exposed-by-default' => FALSE,
        ],
        'key' => [
          'type'        => 'string',
          'description' => 'The key used to store the buffer.',
        ],
        'scope' => [
          'type'        => 'string',
          'description' => 'The scope used.',
        ],
        'resolved_scope_id' => [
          'type'        => 'string',
          'description' => 'The scope ID that was actually used (after auto-resolution).',
        ],
      ],
    ];
  }

}
