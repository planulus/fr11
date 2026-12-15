<?php

declare(strict_types=1);

namespace Drupal\flowdrop\Constants;

/**
 * Key names of the camelCase transport edge — the editor's wire format.
 *
 * This bag covers exactly the keys {@see \Drupal\flowdrop\DTO\JsApi\Edge}
 * reads and writes, i.e. the edge shape stored in a workflow's `edges` list
 * and exchanged with the editor.
 *
 * It deliberately does NOT cover the snake_case job-metadata edge record: that
 * is a different domain with different key names, owned solely by {@see
 * \Drupal\flowdrop\DTO\ExecutionEdge}. Constants for `is_trigger`,
 * `is_loopback`, `branch_name` and `edge_id` used to live here with no reader,
 * next to the camelCase handle keys — which made `EdgeKeys::SOURCE_HANDLE` look
 * like the right way to write a job-metadata handle, while in fact it silently
 * produced a key nothing reads. One bag per domain removes the trap.
 *
 * @api
 */
final class EdgeKeys {

  public const SOURCE_HANDLE = 'sourceHandle';
  public const TARGET_HANDLE = 'targetHandle';
  public const SOURCE = 'source';
  public const TARGET = 'target';

}
