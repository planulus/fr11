<?php

declare(strict_types=1);

namespace Drupal\flowdrop\DTO\Reason;

/**
 * Repairs tool-call ↔ tool-result pairing in a replayed conversation.
 *
 * A graph-authored agent normally keeps the conversation well-formed by
 * topology (a node appends the assistant turn, another appends the tool
 * result). But a turn that ERRORS mid-loop can persist an assistant tool_calls
 * turn whose tool never ran, and a retried turn can leave a duplicate tool
 * result. Either makes a provider reject the whole request — "an assistant
 * message with tool_calls must be followed by tool messages responding to each
 * tool_call_id" — which then wedges every future turn on the thread (the broken
 * history replays unchanged each time).
 *
 * This is provider-neutral (it operates on {@see ReasonMessage} values, not any
 * backend's message classes), so every reasoning consumer gets the same repair
 * without re-implementing it. It:
 *  - inserts a SYNTHESIZED "interrupted" tool result right after a dangling
 *    tool_call (requested but never answered) so the history is valid AND the
 *    model sees the call didn't complete — it can retry or re-plan instead of
 *    silently re-issuing the same doomed call. The wording is outcome-agnostic:
 *    a turn can crash after a mutating tool half-ran, so it never claims the
 *    tool "did not run";
 *  - drops an orphan tool result (no matching call to attach to);
 *  - drops a duplicate tool result (same id seen again);
 *  - drops a re-declared tool_call id (the FIRST declaration owns the
 *    pairing — a double-persisted turn must not leave a declaration that can
 *    never be answered);
 *  - drops an id-less tool_call (it can't be paired) and an assistant turn left
 *    with neither prose nor a usable call.
 *
 * What the repair guarantees: every kept declaration is unique and answered
 * exactly once, no orphan or duplicate results survive, and every SYNTHETIC
 * result sits immediately after its declaring turn. What it deliberately does
 * NOT do: move a pre-existing REAL result. A result displaced from its call
 * (say, by an interleaved user turn) stays displaced, and providers that
 * require results immediately after the declaring turn reject that shape —
 * the shipped producers' append discipline keeps results adjacent, so this
 * only arises on arbitrary caller-built lists.
 *
 * @api
 */
final class ToolPairing {

  /**
   * Repairs pairing so every tool_call_id pairs up exactly once.
   *
   * Idempotent: healing an already-healed conversation returns it unchanged
   * (every dangling call has been answered in place, every orphan/duplicate
   * result is already gone), so a caller that mutates the list after healing
   * may simply heal again rather than reasoning about what its edit broke.
   *
   * @param array<int, \Drupal\flowdrop\DTO\Reason\ReasonMessage> $messages
   *   The replayed conversation.
   *
   * @return array<int, \Drupal\flowdrop\DTO\Reason\ReasonMessage>
   *   The conversation with tool pairing repaired.
   */
  public static function heal(array $messages): array {
    return self::repair($messages)->getMessages();
  }

  /**
   * Repairs pairing and reports how many entries the repair dropped.
   *
   * Same repair as {@see self::heal()} — this is the full-fidelity entry
   * point, heal() is the shorthand for callers that only want the messages.
   * A caller reporting an observability counter must use this rather than
   * re-deriving the count from the same input, since a second implementation
   * of the drop rules drifts from these ones.
   *
   * @param array<int, \Drupal\flowdrop\DTO\Reason\ReasonMessage> $messages
   *   The replayed conversation.
   *
   * @return \Drupal\flowdrop\DTO\Reason\ToolPairingResult
   *   The repaired conversation plus the drop count.
   */
  public static function repair(array $messages): ToolPairingResult {
    // First pass: which ids did an assistant turn request, and which did a tool
    // turn answer? An id requested but never answered is "dangling".
    $declared = [];
    $resulted = [];
    foreach ($messages as $message) {
      if ($message->getRole() === 'assistant') {
        foreach ($message->getToolCalls() as $call) {
          $rawId = $call['tool_call_id'] ?? NULL;
          if (is_scalar($rawId) && !empty($rawId)) {
            $declared[(string) $rawId] = TRUE;
          }
        }
      }
      elseif ($message->getRole() === 'tool' && $message->getToolCallId() !== NULL) {
        $resulted[$message->getToolCallId()] = TRUE;
      }
    }
    $dangling = array_diff_key($declared, $resulted);

    // Second pass: rebuild. Keep every well-formed call, drop calls with no
    // usable id, answer dangling calls with a synthetic result, and drop orphan
    // / duplicate tool results.
    $answered = [];
    $seenDeclarations = [];
    $out = [];
    $dropped = 0;
    foreach ($messages as $message) {
      if ($message->getRole() === 'assistant' && $message->getToolCalls() !== []) {
        // Keep only calls carrying a usable id (an id-less call can't be paired
        // and a provider would reject it), and only the FIRST declaration of
        // that id: a provider requires each tool_call_id declared once and
        // answered once, so a re-declared id (a double-persisted turn) would
        // sit unanswered forever — the first pass sees the id as answered as
        // a whole, and the single result may not follow two declarations.
        $kept = [];
        $keptIds = [];
        foreach ($message->getToolCalls() as $call) {
          $rawId = $call['tool_call_id'] ?? NULL;
          if (!is_scalar($rawId) || empty($rawId)) {
            $dropped++;
            continue;
          }
          $id = (string) $rawId;
          if (isset($seenDeclarations[$id])) {
            $dropped++;
            continue;
          }
          $seenDeclarations[$id] = TRUE;
          $kept[] = $call;
          $keptIds[] = $id;
        }
        // A turn with neither prose nor a usable call carries nothing.
        if ($kept === [] && trim($message->getContent()) === '') {
          $dropped++;
          continue;
        }
        $out[] = new ReasonMessage('assistant', $message->getContent(), $kept);
        // Immediately answer any of this turn's calls that were never answered
        // downstream, so the tool_use block is closed in place.
        foreach ($keptIds as $index => $id) {
          if (isset($dangling[$id]) && !isset($answered[$id])) {
            $name = $kept[$index]['name'] ?? '';
            $out[] = new ReasonMessage(
              'tool',
              self::interruptedToolResult(is_scalar($name) ? (string) $name : ''),
              [],
              $id,
            );
            $answered[$id] = TRUE;
          }
        }
        continue;
      }
      if ($message->getRole() === 'tool') {
        $id = $message->getToolCallId();
        // Drop orphans (no matching call) and duplicates (already answered).
        if ($id === NULL || !isset($declared[$id]) || isset($answered[$id])) {
          $dropped++;
          continue;
        }
        $answered[$id] = TRUE;
      }
      $out[] = $message;
    }
    return new ToolPairingResult($out, $dropped);
  }

  /**
   * The synthetic result that closes a tool call interrupted before returning.
   *
   * Outcome-agnostic by design: a turn can crash after a mutating tool already
   * half-ran, so it must not claim the tool "did not run" — only that the
   * result never came back.
   *
   * @param string $name
   *   The interrupted tool's name, if known.
   *
   * @return string
   *   The synthetic tool-result content.
   */
  private static function interruptedToolResult(string $name): string {
    $label = $name !== '' ? sprintf('`%s`', $name) : 'the tool';
    return sprintf(
      'The previous call to %s was interrupted before returning a result; its outcome is unknown. Do not assume it succeeded — confirm the current state or retry if needed.',
      $label,
    );
  }

}
