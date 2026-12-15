<?php

/**
 * @file
 * Hooks and extension points provided by the FlowDrop Pipeline module.
 */

declare(strict_types=1);

/**
 * @addtogroup hooks
 * @{
 */

/**
 * Alters which execution-context keys the pipeline payload serves.
 *
 * `execution_data.context` in the pipeline detail payload
 * (`GET /api/flowdrop/pipeline/{id}`) is an allow-list (spec-registry
 * PIPE-8): a key an orchestrator writes into the pipeline's execution context
 * is served only when it is listed. FlowDrop's own keys are
 * \Drupal\flowdrop_pipeline\Constants\ExecutionContextKeys::PUBLISHED. A
 * module whose orchestrator writes a key that pollers should see adds it
 * here; anything not listed stays in storage and off the wire.
 *
 * Two limits hold whatever this hook returns: `playground` and
 * `stategraph_config` are still narrowed to the nested keys in
 * ExecutionContextKeys::PUBLISHED_NESTED, and a key in
 * ExecutionContextKeys::INTERNAL (an engine internal such as `loop_map`) is
 * never served. Only publish what any user allowed to view the pipeline may
 * read: the payload is served to all of them.
 *
 * @param list<string> $keys
 *   The top-level keys served, initially ExecutionContextKeys::PUBLISHED.
 *
 * @see \Drupal\flowdrop_pipeline\Constants\ExecutionContextKeys
 */
function hook_flowdrop_pipeline_published_context_keys_alter(array &$keys): void {
  // Serve the run summary that this module's orchestrator writes.
  $keys[] = 'mymodule_run_summary';
}

/**
 * @} End of "addtogroup hooks".
 */
