<?php

declare(strict_types=1);

namespace Drupal\flowdrop_pipeline\Constants;

use Drupal\flowdrop\DTO\LoopMap;
use Drupal\flowdrop_pipeline\Service\WorkflowStamp;

/**
 * Which execution-context keys the pipeline payload publishes.
 *
 * The execution context is the orchestrators' scratch space on the pipeline.
 * `execution_data.context` in the pipeline detail payload (RT-PIPE, PIPE-8)
 * serves only the keys listed in {@see self::PUBLISHED}; anything else that
 * is stored there is dropped from the wire. A key becomes public by being
 * added to that list, never by being written.
 *
 * Every key a service writes must be classified here — published or
 * internal. `PipelineExecutionContextPayloadTest` runs the real launch paths
 * and fails on any stored key that is in neither list, so a new writer cannot
 * leak (or silently vanish) without someone deciding which it is.
 *
 * Three published keys hold maps that callers can fill: `session`, its
 * pre-2.x spelling `playground`, and `stategraph_config`. Those are narrowed
 * one level further by
 * {@see self::PUBLISHED_NESTED}, so a caller's option cannot reach the wire
 * just by being nested under a published key. Every other published key's
 * value is served whole.
 *
 * Only the wire narrows. The stored context is never rewritten, and readers
 * inside the module (SessionContext, the sub-workflow node) keep reading
 * the stored values, `session.user_id` included.
 *
 * Another module's orchestrator publishes its own top-level keys through
 * `hook_flowdrop_pipeline_published_context_keys_alter()`, which receives
 * {@see self::PUBLISHED} (see flowdrop_pipeline.api.php). It cannot widen
 * the nested narrowing of `session`, `playground` and `stategraph_config`,
 * and it
 * cannot publish a key in {@see self::INTERNAL}.
 *
 * @internal
 */
final class ExecutionContextKeys {

  /**
   * Top-level keys served in `execution_data.context`.
   *
   * - `orchestrator_type`: WorkflowLauncher, StateGraphOrchestrator.
   * - `stategraph_config`: StateGraphOrchestrator (effective ExecutionConfig).
   *   Narrowed by {@see self::PUBLISHED_NESTED}.
   * - `session`: SessionExecutionService, StateGraphOrchestrator (the
   *   session the run belongs to). Narrowed by {@see self::PUBLISHED_NESTED}.
   * - `playground`: the same bag as stored by releases before 2.7.0. No
   *   longer written; listed so those pipelines are served as they were.
   *   Narrowed the same way. Dropped in 3.0.
   * - `execution_time_us`: every orchestrator, on completion, failure, pause
   *   and cancellation.
   * - `paused_reason`: {@see PausedReason::CONTEXT_KEY}, budget pauses.
   * - `rerun_of`: PipelineRerunService.
   * - `session_id`: no longer written; stamped at the top level by 0.6.0 up
   *   to 1.3.x (now `session.session_id`). Listed so pipelines stored by
   *   those releases are served as they were.
   */
  public const PUBLISHED = [
    'orchestrator_type',
    'stategraph_config',
    'session',
    'playground',
    'execution_time_us',
    PausedReason::CONTEXT_KEY,
    'rerun_of',
    'session_id',
  ];

  /**
   * The nested keys served under a published key whose value is a map.
   *
   * A key listed here is served only when its stored value is an array, and
   * then only with the nested keys listed for it, in stored order. A stored
   * value that is not an array, or that has none of the listed keys, is not
   * served at all: no writer stores either, so the only source is a caller's
   * unchecked option, which is what this narrowing closes.
   *
   * - `session` (and its pre-2.x spelling `playground`): the session the
   *   run belongs to — `session_id`,
   *   `message_id` and `sequence_number` are served as stored; `hierarchy`
   *   (the workflow → sub-workflow trail) is shape-checked, see
   *   {@see self::publishHierarchy()}. `user_id`, the session OWNER's uid,
   *   was withdrawn (#3592400): it was served to anyone who could view the
   *   pipeline. It stays in storage for the per-user memory scope; a
   *   consumer that needs the owner reads it from the session entity, which
   *   has its own access check. Any other nested key is dropped, because
   *   StateGraphOrchestrator copies a caller's `session` (or `playground`)
   *   option into the context unchecked.
   * - `stategraph_config`: the structural fields of the stamped
   *   ExecutionConfig, in the camelCase shape `ExecutionConfig::toArray()`
   *   has always stamped. `metadata` was withdrawn (#3592400): it is
   *   caller-supplied and open-ended (`$options['stategraph']['metadata']`)
   *   and nothing in this module sets it.
   */
  public const PUBLISHED_NESTED = [
    'session' => [
      'session_id',
      'message_id',
      'sequence_number',
      'hierarchy',
    ],
    'playground' => [
      'session_id',
      'message_id',
      'sequence_number',
      'hierarchy',
    ],
    'stategraph_config' => [
      'checkpointerType',
      'maxIterations',
      'threadId',
      'resumeFromCheckpoint',
      'debugMode',
      'createCheckpoints',
      'maxExecutionTime',
    ],
  ];

  /**
   * Top-level keys that are written but deliberately never served.
   *
   * - `loop_map`: {@see LoopMap::CONTEXT_KEY}, the loop-extent snapshot (every
   *   loop's node membership, SG-17). Meaningless outside the orchestrator;
   *   withdrawn before it was ever released.
   * - `workflow_stamp`: {@see WorkflowStamp::CONTEXT_KEY}, the workflow version
   *   a session run started on and a fingerprint per node. Served through the
   *   session runs endpoint and the Assistant's run tools, not the pipeline
   *   API.
   * - `continuation_queued`: {@see self::CONTINUATION_QUEUED}, set by the
   *   asynchronous orchestrator while a budget-paused run's continuation is
   *   in the queue.
   */
  public const INTERNAL = [
    LoopMap::CONTEXT_KEY,
    WorkflowStamp::CONTEXT_KEY,
    self::CONTINUATION_QUEUED,
  ];

  /**
   * Set while a worker chunk's budget pause has its continuation queued.
   *
   * The interrupt resolver reads it on a paused run to tell a run the queue
   * will pick up from one nothing will: the declared orchestrator cannot say,
   * because only some launch paths stamp one. Cleared when the next chunk
   * starts.
   */
  public const CONTINUATION_QUEUED = 'continuation_queued';

  /**
   * Reduces a stored execution context to what is served.
   *
   * @param array<string, mixed> $context
   *   The stored execution context.
   * @param list<string>|null $published
   *   The top-level keys to serve: {@see self::PUBLISHED} as altered by
   *   `hook_flowdrop_pipeline_published_context_keys_alter()`, or NULL for
   *   {@see self::PUBLISHED} itself. A key in {@see self::INTERNAL} is never
   *   served, whatever this lists.
   *
   * @return array<string, mixed>
   *   The context as served: published keys only, in stored order, with the
   *   keys in {@see self::PUBLISHED_NESTED} narrowed to their nested lists.
   */
  public static function publish(array $context, ?array $published = NULL): array {
    $published ??= self::PUBLISHED;
    $served = [];
    foreach ($context as $key => $value) {
      if (!in_array($key, $published, TRUE) || in_array($key, self::INTERNAL, TRUE)) {
        continue;
      }
      if (isset(self::PUBLISHED_NESTED[$key])) {
        if (!is_array($value)) {
          continue;
        }
        $value = array_intersect_key($value, array_flip(self::PUBLISHED_NESTED[$key]));
        if (($key === 'session' || $key === 'playground') && array_key_exists('hierarchy', $value)) {
          $hierarchy = self::publishHierarchy($value['hierarchy']);
          if ($hierarchy === []) {
            unset($value['hierarchy']);
          }
          else {
            $value['hierarchy'] = $hierarchy;
          }
        }
        if ($value === []) {
          continue;
        }
      }
      $served[$key] = $value;
    }
    return $served;
  }

  /**
   * Shape-checks `session.hierarchy` (or `playground.hierarchy`) for the wire.
   *
   * The trail is built server-side as a list of `{id, label, icon?}`, but the
   * StateGraph path stores a caller's session option unchecked, so it is
   * served by the same rule SessionContext applies when it reads it: list
   * items with a non-empty string `id` and `label`, plus `icon` when that is
   * a non-empty string; any other item or field is dropped.
   *
   * @param mixed $hierarchy
   *   The stored `session.hierarchy` (or `playground.hierarchy`) value.
   *
   * @return list<array{id: string, label: string, icon?: string}>
   *   The well-formed items, in stored order; empty when there are none.
   */
  private static function publishHierarchy(mixed $hierarchy): array {
    if (!is_array($hierarchy)) {
      return [];
    }
    $served = [];
    foreach ($hierarchy as $item) {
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
      $served[] = $entry;
    }
    return $served;
  }

}
