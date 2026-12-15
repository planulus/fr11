<?php

declare(strict_types=1);

namespace Drupal\flowdrop_runtime\Exception;

/**
 * Thrown when the direct-sync engine refuses a workflow at launch.
 *
 * {@see \Drupal\flowdrop_runtime\Service\Orchestrator\SynchronousOrchestrator}
 * walks the compiled execution order exactly once and never re-enters a
 * node (spec-registry ORC-7), so a compiled graph carrying a `loop_back`
 * edge would otherwise run the loop body once and report success — an
 * inert loop that silently drops the workflow author's intent. Per
 * INT-15's refuse-don't-degrade principle (spec-registry OPEN-13), this
 * engine refuses such a workflow at launch instead: before any node
 * executes, never after.
 *
 * A distinct type (rather than the generic
 * {@see \Drupal\flowdrop_runtime\Exception\OrchestrationException}) so API
 * boundaries can place a typed catch ahead of their backstop
 * `catch (\Exception)` and answer 422, the same conduct VAL-LAUNCH refusals
 * get, instead of letting it fall through as a 500 (spec-registry API-1/
 * API-7).
 *
 * @internal
 *   This class is not part of the public API and may change without notice.
 */
class LoopbackWorkflowException extends OrchestrationException {}
