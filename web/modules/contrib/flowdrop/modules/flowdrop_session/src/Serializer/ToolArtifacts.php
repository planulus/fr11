<?php

declare(strict_types=1);

namespace Drupal\flowdrop_session\Serializer;

/**
 * Validates a tool-artifact list read back from message metadata.
 *
 * Shared by the wire (SessionApiNormalizer lifts `toolArtifacts`) and by the
 * parking (a taken list goes back into circulation), so a hand-edited
 * metadata blob cannot put a malformed entry anywhere.
 *
 * @internal This class is not part of the public API and may change without
 *   notice.
 */
final class ToolArtifacts {

  /**
   * Keeps the well-formed entries of a raw artifact list.
   *
   * An entry is kept when it has a non-empty string `type` and an array
   * `payload`; a non-empty string `tool_call_id` is kept with it. Everything
   * else is dropped silently.
   *
   * @param mixed $raw
   *   The raw list, as decoded from metadata.
   *
   * @return array<int, array{type: string, payload: array<string, mixed>, tool_call_id?: string}>|null
   *   The clean entries, or NULL when none were valid.
   */
  public static function clean(mixed $raw): ?array {
    if (!is_array($raw) || $raw === []) {
      return NULL;
    }

    $cleaned = [];
    foreach ($raw as $item) {
      if (!is_array($item)) {
        continue;
      }
      $type = $item['type'] ?? NULL;
      $payload = $item['payload'] ?? NULL;
      if (!is_string($type) || $type === '' || !is_array($payload)) {
        continue;
      }
      $stringKeyedPayload = [];
      foreach ($payload as $payloadKey => $payloadValue) {
        $stringKeyedPayload[(string) $payloadKey] = $payloadValue;
      }
      $entry = ['type' => $type, 'payload' => $stringKeyedPayload];
      $toolCallId = $item['tool_call_id'] ?? NULL;
      if (is_string($toolCallId) && $toolCallId !== '') {
        $entry['tool_call_id'] = $toolCallId;
      }
      $cleaned[] = $entry;
    }

    return $cleaned !== [] ? $cleaned : NULL;
  }

}
