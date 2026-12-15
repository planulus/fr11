<?php

declare(strict_types=1);

namespace Drupal\flowdrop_node_type\Plugin\PortShape;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\flowdrop_node_type\Attribute\PortShape;

/**
 * The conversation lane: a list of provider-shaped chat messages.
 *
 * `messages` was already a lane; what it never had was a declaration. Its row
 * shape was restated in prose in three places — the normalizer's rules, the
 * string-to-message adapter's, and the reasoner DTO's `fromArray()` — so the
 * three could disagree without anything noticing. This is the one place that
 * says what travels on the lane, and those three cite it.
 *
 * Presentation is deliberately absent: the shipped lane entry in the served
 * port configuration still declares the name, colour and category, and this
 * refines that entry rather than replacing it. A site may override either half
 * with a `flowdrop_port_shape` config entity of the same id.
 *
 * The two widenings are restated here even though the payload already ships
 * them by hand, because they are properties of the SHAPE — a reader asking
 * "what may a messages output enter" should find the answer at the
 * declaration. The union is by from/to pair, so restating them serves nothing
 * twice.
 *
 * @internal
 *   A shipped shape, like a shipped node processor: the CLASS is ours to
 *   restructure. The lane id `messages` and the schema it declares are what
 *   ports and sites depend on, and those are covered by the served payload and
 *   the config-schema rules, not by this annotation.
 */
#[PortShape(
  id: 'messages',
  label: new TranslatableMarkup('Messages'),
  description: 'A list of provider-shaped chat messages, in conversation order.',
  schema: [
    'type' => 'array',
    'title' => 'Messages',
    'description' => 'Provider-sendable conversation history: unique tool-call declarations each answered exactly once, no orphan tool results, never leading with a tool row.',
    'items' => [
      'type' => 'object',
      'required' => ['role'],
      'properties' => [
        'role' => [
          'type' => 'string',
          'enum' => ['user', 'assistant', 'system', 'tool'],
          'description' => 'Who produced the turn. An entry with no role is not a message and is dropped by the normalizer.',
        ],
        'content' => [
          'type' => 'string',
          'description' => 'The text of the turn. A non-scalar value (parts-style multimodal content) is JSON-encoded into the text rather than blanked; an unencodable one becomes an empty string.',
        ],
        'tool_calls' => [
          'type' => 'array',
          'description' => 'Tool calls this assistant turn declares. Each id must be answered by exactly one later tool result.',
          'items' => ['type' => 'object'],
        ],
        'tool_call_id' => [
          'type' => 'string',
          'description' => 'On a `tool` role only: the declared tool-call id this result answers. Carried on any other role it would name a pairing nothing can answer.',
        ],
      ],
    ],
  ],
  compatibility: [
    [
      'to' => 'array',
      'reason' => 'Message-list ports predate the lane and are typed `array`; an existing consumer must keep accepting a `messages` output without being rewired.',
    ],
    [
      'to' => 'json',
      'reason' => 'As for `array`, for the consumers typed `json`. The reverse is deliberately absent: a bare array or object carries no guarantee of message shape, and accepting it is the silent mistyping the lane exists to catch.',
    ],
  ],
)]
final class MessagesShape extends PortShapePluginBase {}
