<?php

declare(strict_types=1);

namespace Drupal\flowdrop_workflow\Service;

use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;

/**
 * Translates between a workflow's interface and its internal node graph.
 *
 * Reads the workflow's input_ports / output_ports exposure maps to:
 * - resolveInputs(): map named inputs onto node-keyed initialData;
 * - extractOutputs(): pick declared outputs out of a completed orchestration's
 *   result set, shaped per output_ports.
 *
 * Both methods preserve backward compatibility with callers that already pass
 * node-keyed data — node-keyed entries are passed through unchanged. That
 * pass-through is an internal contract for trusted callers (e.g. the session
 * path building chat_input initialData); it is not part of the launch API —
 * WorkflowLauncher refuses undeclared input keys before this resolver runs.
 * Declared names always win: a node id that collides with a declared input
 * name never hijacks the entry.
 *
 * @api
 */
interface WorkflowSchemaResolverInterface {

  /**
   * Resolves named workflow inputs to node-keyed initialData.
   *
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow whose exposure map is consulted.
   * @param array<string, mixed> $namedInputs
   *   Caller-supplied named inputs, e.g. ['message' => 'hello'].
   * @param bool $strict
   *   When TRUE, an input key that is neither a declared input name nor a
   *   node-keyed pass-through entry throws instead of being dropped. Lenient
   *   mode (default) logs a warning and drops it — for callers that mix
   *   named inputs with data the manifest doesn't describe.
   *
   * @return array<string, array<string, mixed>>
   *   The initialData mapping, e.g. ['chat_input.1' => ['message' => 'hello']].
   *
   * @throws \InvalidArgumentException
   *   In strict mode, when an input key is not resolvable.
   */
  public function resolveInputs(
    WorkflowDefinitionInterface $workflow,
    array $namedInputs,
    bool $strict = FALSE,
  ): array;

  /**
   * Extracts declared outputs from a completed orchestration result set.
   *
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow whose exposure map is consulted.
   * @param array<string, array<string, mixed>> $results
   *   Node-keyed results from a completed execution, e.g.
   *   ['chat_output.1' => ['text' => '...']].
   *
   * @return array<string, mixed>
   *   The named outputs, e.g. ['response' => '...']. Empty when no output_ports
   *   are declared.
   */
  public function extractOutputs(
    WorkflowDefinitionInterface $workflow,
    array $results,
  ): array;

}
