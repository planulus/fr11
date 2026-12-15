<?php

declare(strict_types=1);

namespace Drupal\flowdrop_session\Serializer;

use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\flowdrop_pipeline\Service\PipelineLineageResolver;
use Drupal\flowdrop_session\Constants\MessageAnnotation;
use Drupal\flowdrop_session\Constants\MessageRole;
use Drupal\flowdrop_session\Constants\MessageStatus;
use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface;

/**
 * The session HTTP wire: a session row and a message row.
 *
 * The one producer of both shapes, for every door that publishes them (the
 * Playground API, the turn API, flowdrop_node_session). The shapes are the
 * fdnpm contract, pinned by the PLAY-2 and PLAY-4 registry rules:
 *
 * - Session row: exactly `id`, `workflowId`, `name`, `status`, `createdAt`,
 *   `updatedAt`, `metadata`, `executions`, `owner`, `thirdPartySettings`, in
 *   that order. `thirdPartySettings` is the settings other modules keep on the
 *   session, module by module (the Playground's `flowdrop_playground.created`
 *   mark among them); an empty object when there are none.
 *   `metadata` is the session's metadata without the keys the server keeps
 *   for itself (self::INTERNAL_METADATA_KEYS): a run's history cache, its
 *   input data, sealed tool bindings and the like are bookkeeping, not the
 *   caller's metadata, and never reach the wire.
 * - Message row: the base keys `id`, `sessionId`, `role`, `content`,
 *   `timestamp`, `status`, `sequenceNumber`, `nodeId`, `metadata`, `origin`
 *   always; `hierarchy`, `tags`, `display`, `toolArtifacts`,
 *   `parentMessageId`, `executionId`, `rootPipelineId`, `parentPipelineId`
 *   only when the row carries them. The row's `metadata` never carries the
 *   paused turn's parked artifacts or a trigger row's sealed tool binding.
 *
 * @internal This class is not part of the public API and may change without
 *   notice.
 */
final class SessionApiNormalizer {

  /**
   * Session metadata keys the server owns; withheld from the wire.
   *
   * Everything else in a session's metadata is the caller's (what it sent
   * when it created the session) and is published as it was stored.
   *
   * - `message_history`: the chat-input history cache (300 s, up to ten
   *   rows of conversation).
   * - `entity_context`: flowdrop_node_session's bound entity, which that
   *   module publishes itself, as a top-level key, after its own access
   *   check.
   * - `workflow_executor_input`, `workflow_executor_parent_context`: the
   *   input and depth bookkeeping of a session the workflow executor
   *   created.
   * - `tool_binding`: a sealed tool binding.
   * - `pending_interrupt_id`, `pending_interrupt_type`,
   *   `pending_execution_id`: pre-2.x interrupt bookkeeping, moved onto the
   *   pipeline by an update hook; withheld if a row still carries it.
   */
  public const array INTERNAL_METADATA_KEYS = [
    'message_history',
    'entity_context',
    'workflow_executor_input',
    'workflow_executor_parent_context',
    'tool_binding',
    'pending_interrupt_id',
    'pending_interrupt_type',
    'pending_execution_id',
  ];

  /**
   * The message metadata key of a trigger row's sealed tool binding.
   *
   * Withheld from the message row: the run path reads it back from the
   * stored row, no client does.
   */
  public const string MESSAGE_TOOL_BINDING_KEY = 'tool_binding';

  /**
   * Constructs a SessionApiNormalizer.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\Core\Database\Connection $database
   *   The database connection.
   * @param \Drupal\flowdrop_pipeline\Service\PipelineLineageResolver $lineageResolver
   *   Resolves pipeline lineage (root / parent) for message execution ids.
   */
  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly Connection $database,
    private readonly PipelineLineageResolver $lineageResolver,
  ) {}

  /**
   * Normalizes a session for the wire.
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionInterface $session
   *   The session.
   *
   * @return array<string, mixed>
   *   The session row.
   */
  public function normalizeSession(FlowDropSessionInterface $session): array {
    $owner = $session->getOwner();
    $created = $session->get('created')->value;

    return [
      'id' => $session->uuid(),
      'workflowId' => $session->getWorkflowId(),
      'name' => $session->getDisplayLabel(),
      'status' => $session->getStatus(),
      'createdAt' => date('c', is_numeric($created) ? (int) $created : 0),
      'updatedAt' => date('c', (int) $session->getChangedTime()),
      'metadata' => self::publicMetadata($session->getMetadata()),
      'executions' => $this->executionsFor($session),
      'owner' => $owner !== NULL ? [
        'id' => $owner->id(),
        'name' => $owner->getDisplayName(),
      ] : NULL,
      'thirdPartySettings' => $this->thirdPartySettingsFor($session),
    ];
  }

  /**
   * The settings other modules keep on a session, for the wire.
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionInterface $session
   *   The session.
   *
   * @return \stdClass|array<string, array<string, mixed>>
   *   Keys per module; an empty object (`{}` in JSON, never `[]`) when none.
   */
  private function thirdPartySettingsFor(FlowDropSessionInterface $session): \stdClass|array {
    $stored = $session->get('third_party_settings')->value;
    $settings = [];
    if (is_array($stored)) {
      foreach ($stored as $module => $keys) {
        if (is_array($keys) && $keys !== []) {
          foreach ($keys as $key => $value) {
            $settings[(string) $module][(string) $key] = $value;
          }
        }
      }
    }
    return $settings === [] ? new \stdClass() : $settings;
  }

  /**
   * A session's metadata without the server's own keys.
   *
   * @param array<string, mixed> $metadata
   *   The stored metadata.
   *
   * @return array<string, mixed>
   *   The metadata the wire publishes.
   */
  public static function publicMetadata(array $metadata): array {
    return array_diff_key($metadata, array_flip(self::INTERNAL_METADATA_KEYS));
  }

  /**
   * Normalizes a list of messages, resolving lineage in one batch.
   *
   * Prefer this over looping normalizeMessage(): pipeline lineage (root /
   * parent) is resolved in one query per session rather than per message.
   *
   * @param array<int, \Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface> $messages
   *   The messages (typically one session's page).
   *
   * @return list<array<string, mixed>>
   *   The message rows, in input order.
   */
  public function normalizeMessages(array $messages): array {
    if ($messages === []) {
      return [];
    }

    // Group execution ids by session so each resolver lookup is
    // session-scoped (guards an external execution_id from colliding with an
    // unrelated pipeline id).
    $idsBySession = [];
    foreach ($messages as $message) {
      $executionId = $message->getExecutionId();
      $sessionId = $message->getSessionId();
      if ($executionId === NULL || $sessionId === 0) {
        continue;
      }
      $idsBySession[$sessionId][] = $executionId;
    }

    // Pipeline ids are globally unique, so merging per-session maps is safe.
    $lineage = [];
    foreach ($idsBySession as $sessionId => $executionIds) {
      $lineage += $this->lineageResolver->resolveForSession($executionIds, $sessionId);
    }

    $data = [];
    foreach ($messages as $message) {
      $data[] = $this->normalizeMessage($message, $lineage);
    }
    return $data;
  }

  /**
   * Normalizes one message.
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionMessageInterface $message
   *   The message.
   * @param array<string, array{root: string, parent: string|null}> $lineage
   *   Pre-resolved lineage keyed by pipeline id, from normalizeMessages().
   *   When the message's execution id is in it, `rootPipelineId` and
   *   `parentPipelineId` are added. Empty skips lineage.
   *
   * @return array<string, mixed>
   *   The message row.
   */
  public function normalizeMessage(FlowDropSessionMessageInterface $message, array $lineage = []): array {
    $metadata = self::normaliseNodeTypeKey($message->getMessageMetadata());

    // Lift server-emitted annotations (hierarchy/tags/display) from metadata
    // to top-level wire fields per the @flowdrop/flowdrop 1.13.0 contract.
    // Malformed shapes are dropped silently so a bad emitter cannot break the
    // response for the rest of the conversation.
    $hierarchy = self::extractHierarchy($metadata);
    $tags = self::extractTags($metadata);
    $display = self::extractDisplay($metadata);
    $toolArtifacts = ToolArtifacts::clean($metadata[MessageAnnotation::METADATA_KEY_TOOL_ARTIFACTS] ?? NULL);
    unset(
      $metadata[MessageAnnotation::METADATA_KEY_HIERARCHY],
      $metadata[MessageAnnotation::METADATA_KEY_TAGS],
      $metadata[MessageAnnotation::METADATA_KEY_DISPLAY],
      $metadata[MessageAnnotation::METADATA_KEY_TOOL_ARTIFACTS],
      // Internal bookkeeping for a paused turn, never a wire field.
      $metadata[MessageAnnotation::METADATA_KEY_PENDING_TOOL_ARTIFACTS],
      // A trigger row's sealed tool binding: read back by the run path only.
      $metadata[self::MESSAGE_TOOL_BINDING_KEY],
    );

    $data = [
      'id' => $message->uuid(),
      'sessionId' => $message->getSession()?->uuid(),
      'role' => $message->getRole(),
      'content' => $message->getContent(),
      'timestamp' => date('c', $message->getTimestamp()),
      'status' => $message->getStatus(),
      'sequenceNumber' => $message->getSequenceNumber(),
      'nodeId' => $message->getNodeId(),
      'metadata' => $metadata,
      // Which component posted the row (Origin). Always present; appended
      // after the original base keys so their order is unchanged.
      'origin' => $message->getOrigin()->value,
    ];

    if ($hierarchy !== NULL) {
      $data['hierarchy'] = $hierarchy;
    }
    if ($tags !== NULL) {
      $data['tags'] = $tags;
    }
    if ($display !== NULL) {
      $data['display'] = $display;
    }
    if ($toolArtifacts !== NULL) {
      $data['toolArtifacts'] = $toolArtifacts;
    }

    $parentMessageId = $message->getParentMessageId();
    if ($parentMessageId !== NULL) {
      $parentMessage = $this->entityTypeManager->getStorage('flowdrop_session_message')->load($parentMessageId);
      if ($parentMessage instanceof FlowDropSessionMessageInterface) {
        $data['parentMessageId'] = $parentMessage->uuid();
      }
    }

    $executionId = $message->getExecutionId();
    if ($executionId !== NULL) {
      $data['executionId'] = $executionId;
      // Root/parent pipeline of the run that produced this message. Resolved
      // via the pipeline (not stored on the message); absent when the
      // execution_id is not a pipeline in this session.
      if (isset($lineage[$executionId])) {
        $data['rootPipelineId'] = $lineage[$executionId]['root'];
        $data['parentPipelineId'] = $lineage[$executionId]['parent'];
      }
    }

    return $data;
  }

  /**
   * Derives the ordered execution list for a session from its user messages.
   *
   * User messages that have an execution_id carry the pipeline run's status
   * (completed or failed) after execution finishes. This lets the frontend
   * show correct "Run #N completed/failed" separators when loading historical
   * sessions without any extra storage.
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionInterface $session
   *   The session entity.
   *
   * @return list<array{id: string, startedAt: string, status: string}>
   *   Executions in chronological order, each with id, startedAt, and status.
   */
  private function executionsFor(FlowDropSessionInterface $session): array {
    $sessionId = $session->id();
    if ($sessionId === NULL) {
      return [];
    }

    $rows = $this->database->select('flowdrop_session_message', 'm')
      ->fields('m', ['execution_id', 'timestamp', 'status'])
      ->condition('m.session_id', (int) $sessionId)
      ->condition('m.role', MessageRole::USER)
      ->isNotNull('m.execution_id')
      ->orderBy('m.id', 'ASC')
      ->execute()
      ?->fetchAll() ?? [];

    $executions = [];
    foreach ($rows as $row) {
      if (!$row instanceof \stdClass || !is_scalar($row->execution_id)) {
        continue;
      }
      $status = match ($row->status) {
        MessageStatus::Completed->value => 'completed',
        MessageStatus::Failed->value => 'failed',
        default => 'running',
      };
      $executions[] = [
        'id' => (string) $row->execution_id,
        'startedAt' => date('c', is_numeric($row->timestamp) ? (int) $row->timestamp : 0),
        'status' => $status,
      ];
    }

    return $executions;
  }

  /**
   * Normalises the node-type key of persisted message metadata.
   *
   * The node-type entity ID is written as `node_type_id`, the one spelling that
   * concept has anywhere in the system. Messages persisted before 2.x carry the
   * same value under the ambiguous `node_type` (the spelling that elsewhere
   * meant a node's *visual* type), so it is read as a fallback and re-emitted
   * under the new name — the API surface stays uniform for old conversations
   * without touching a single stored row. The new key wins when both are
   * present.
   *
   * @param array<string, mixed> $metadata
   *   The decoded message metadata.
   *
   * @return array<string, mixed>
   *   The metadata with a single, canonical node-type key.
   */
  private static function normaliseNodeTypeKey(array $metadata): array {
    if (!array_key_exists('node_type', $metadata)) {
      return $metadata;
    }

    if (!array_key_exists('node_type_id', $metadata)) {
      $metadata['node_type_id'] = $metadata['node_type'];
    }
    unset($metadata['node_type']);

    return $metadata;
  }

  /**
   * Extracts a validated hierarchy list from message metadata.
   *
   * @param array<string, mixed> $metadata
   *   The decoded message metadata.
   *
   * @return array<int, array{id: string, label: string, icon?: string}>|null
   *   The cleaned hierarchy items, or NULL if no valid items were present.
   */
  private static function extractHierarchy(array $metadata): ?array {
    $raw = $metadata[MessageAnnotation::METADATA_KEY_HIERARCHY] ?? NULL;
    if (!is_array($raw) || $raw === []) {
      return NULL;
    }

    $cleaned = [];
    foreach ($raw as $item) {
      if (!is_array($item)) {
        continue;
      }
      $id = $item['id'] ?? NULL;
      $label = $item['label'] ?? NULL;
      if (!is_string($id) || $id === '' || !is_string($label) || $label === '') {
        continue;
      }
      $entry = ['id' => $id, 'label' => $label];
      $icon = $item['icon'] ?? NULL;
      if (is_string($icon) && $icon !== '') {
        $entry['icon'] = $icon;
      }
      $cleaned[] = $entry;
    }

    return $cleaned !== [] ? $cleaned : NULL;
  }

  /**
   * Extracts a validated tag list from message metadata.
   *
   * @param array<string, mixed> $metadata
   *   The decoded message metadata.
   *
   * @return array<int, array{id: string, label: string, icon?: string, color?: string, variant?: string, type?: string}>|null
   *   The cleaned tags, or NULL if no valid tags were present.
   */
  private static function extractTags(array $metadata): ?array {
    $raw = $metadata[MessageAnnotation::METADATA_KEY_TAGS] ?? NULL;
    if (!is_array($raw) || $raw === []) {
      return NULL;
    }

    $cleaned = [];
    foreach ($raw as $item) {
      if (!is_array($item)) {
        continue;
      }
      $id = $item['id'] ?? NULL;
      $label = $item['label'] ?? NULL;
      if (!is_string($id) || $id === '' || !is_string($label) || $label === '') {
        continue;
      }
      $entry = ['id' => $id, 'label' => $label];

      $icon = $item['icon'] ?? NULL;
      if (is_string($icon) && $icon !== '') {
        $entry['icon'] = $icon;
      }

      $color = $item['color'] ?? NULL;
      if (is_string($color) && in_array($color, MessageAnnotation::COLORS, TRUE)) {
        $entry['color'] = $color;
      }

      $variant = $item['variant'] ?? NULL;
      if (is_string($variant) && in_array($variant, MessageAnnotation::VARIANTS, TRUE)) {
        $entry['variant'] = $variant;
      }

      $type = $item['type'] ?? NULL;
      if (is_string($type) && $type !== '') {
        $entry['type'] = $type;
      }

      $cleaned[] = $entry;
    }

    return $cleaned !== [] ? $cleaned : NULL;
  }

  /**
   * Extracts a validated display hint from message metadata.
   *
   * @param array<string, mixed> $metadata
   *   The decoded message metadata.
   *
   * @return string|null
   *   The display value, or NULL if absent or not in the allowed enum.
   */
  private static function extractDisplay(array $metadata): ?string {
    $display = $metadata[MessageAnnotation::METADATA_KEY_DISPLAY] ?? NULL;
    if (is_string($display) && in_array($display, MessageAnnotation::DISPLAYS, TRUE)) {
      return $display;
    }
    return NULL;
  }

}
