<?php

declare(strict_types=1);

namespace Drupal\flowdrop_node_type\Plugin\PortShape;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\flowdrop_node_type\Attribute\PortShape;

/**
 * The failure lane worn by every node's reserved `error` output.
 *
 * The port was already correct in every other respect — it declares
 * `type: object`, ships hidden, sorts last, and the orchestrator routes on it —
 * and its four fields lived in an English sentence inside a description string.
 * Nothing can validate against a sentence, autocomplete from it, or notice when
 * the producer drifts from it. The sentence still says what the port is FOR;
 * the fields are declared here.
 *
 * Declared in code rather than as config because the producer is in code: the
 * resolver injects the port and the orchestrator builds the payload, so the
 * shape has to arrive with them or the port declares a lane nothing serves. It
 * also means no install step — a site upgrading gets the lane because it got
 * the class.
 *
 * `complex` rather than a category of its own: it is an object with a known
 * shape, which is what that category already means.
 *
 * @internal
 *   A shipped shape, like a shipped node processor: the CLASS is ours to
 *   restructure. The lane id `error` and the schema it declares are what the
 *   reserved error port and its consumers depend on, and those are covered by
 *   the served payload and the config-schema rules, not by this annotation.
 */
#[PortShape(
  id: 'error',
  label: new TranslatableMarkup('Error'),
  description: 'A node failure: what went wrong, where, and whether retrying could help.',
  schema: [
    'type' => 'object',
    'title' => 'Error',
    'required' => ['message', 'node_id'],
    'properties' => [
      'message' => [
        'type' => 'string',
        'description' => 'The failure, in one human-readable sentence.',
      ],
      'code' => [
        'type' => 'string',
        'description' => 'A stable machine-readable code where the failing path publishes one; absent otherwise.',
      ],
      'node_id' => [
        'type' => 'string',
        'description' => 'The id of the node instance that failed.',
      ],
      'retryable' => [
        'type' => 'boolean',
        'description' => 'Whether the same input could succeed on a later attempt (a timeout, a rate limit) as opposed to never (a malformed config).',
      ],
    ],
  ],
  // Red, and red is RESERVED for this lane alone. `file` and `file[]` used to
  // share it, which meant a failed run and a PDF were the same colour on the
  // canvas; they moved to teal so that a red handle means exactly one thing.
  // Do not hand this hue to a data lane.
  color: 'var(--fd-node-red)',
  category: 'complex',
)]
final class ErrorShape extends PortShapePluginBase {}
