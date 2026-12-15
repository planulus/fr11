<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Kernel;

use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_workflow_executor\Exception\WorkflowLaunchValidationException;

/**
 * An edge into a canvas-hidden input port is refused at launch, not ignored.
 *
 * `connectable` says a parameter is an input port; `exposed_by_default` says
 * the port ships hidden on the canvas until an author reveals it per
 * workflow. Where the output side let canvas visibility silently delete
 * values, the input side is gated: ParameterResolver would drop an edge value
 * bound for a not-exposed port (a runtime value cannot override the author's
 * config there), but that path is unreachable because WorkflowLauncher
 * validates first and rule R7 refuses the launch outright.
 *
 * This is the contract worth pinning, because 368cb47c flipped 29
 * already-connectable params to canvas-hidden. Workflows saved before it
 * carry no instance `exposed: true` override — the port was exposed by
 * default when they were drawn — so on upgrade their edges become invalid.
 * They stop at the launch boundary with a message naming the port, rather
 * than running on quietly with the configured default in place of the wired
 * value. Loud and recoverable is the correct failure mode here; the guard
 * exists so it stays that way.
 *
 * Covers spec-registry: VAL-LAUNCH (full validator re-runs at launch).
 *
 * @group flowdrop_runtime
 */
class CanvasHiddenInputPortTest extends WorkflowExecutionTestBase {

  /**
   * A text_input whose configured value feeds the wire.
   *
   * Its `text` output is exposed, so only the *target* port's exposure is
   * under test.
   *
   * @param string $id
   *   The node id.
   * @param string $value
   *   The configured text to emit.
   *
   * @return array<string, mixed>
   *   The node definition.
   */
  private function textInputNode(string $id, string $value): array {
    return $this->node($id, 'text_input', ['defaultValue' => $value], [
      'name' => 'Text Input',
    ]);
  }

  /**
   * R7 refuses a launch whose edge lands on a canvas-hidden port.
   */
  public function testEdgeIntoCanvasHiddenPortIsRefusedAtLaunch(): void {
    // `logger.level` ships connectable + `exposed_by_default: false`. It is
    // one of the ports the alpha10 sweep made connectable-but-hidden for the
    // first time, so it stays hidden by design — unlike the 29 already-
    // connectable ports update_10005 re-exposes. The fixture stores no
    // instance `ports` override, so the port is hidden for this node.
    $workflow = $this->createStateGraphWorkflow('hidden_input_port', [
      $this->textInputNode('src', 'notice'),
      $this->loggerNode('sink', 'logged it'),
    ], [
      $this->edge('src', 'text', 'sink', 'level'),
    ]);

    $this->expectException(WorkflowLaunchValidationException::class);
    $this->expectExceptionMessage('R7_EDGE_TARGET_NOT_EXPOSED');
    $this->launchAndWait($workflow);
  }

  /**
   * Revealing the port per instance makes the same wiring launch and deliver.
   *
   * The editor writes this override whenever an author wires a hidden port,
   * so newly drawn workflows are coherent — and it is the one-line repair for
   * a pre-368cb47c workflow that R7 now refuses.
   */
  public function testRevealedPortAcceptsTheWiredValue(): void {
    $sink = $this->loggerNode('sink', 'logged it');
    $sinkData = is_array($sink['data'] ?? NULL) ? $sink['data'] : [];
    $sinkConfig = is_array($sinkData['config'] ?? NULL) ? $sinkData['config'] : [];
    $ports = is_array($sinkConfig['ports'] ?? NULL) ? $sinkConfig['ports'] : [];
    $inputs = is_array($ports['inputs'] ?? NULL) ? $ports['inputs'] : [];
    $inputs[] = ['id' => 'level', 'exposed' => TRUE];
    $ports['inputs'] = $inputs;
    // The `level` OUTPUT echo also ships canvas-hidden; reveal it so the
    // delivered value is observable in job output (hidden ports deliver no
    // data).
    $outputs = is_array($ports['outputs'] ?? NULL) ? $ports['outputs'] : [];
    $outputs[] = ['id' => 'level', 'exposed' => TRUE];
    $ports['outputs'] = $outputs;
    $sinkConfig['ports'] = $ports;
    $sinkData['config'] = $sinkConfig;
    $sink['data'] = $sinkData;

    $workflow = $this->createStateGraphWorkflow('revealed_input_port', [
      $this->textInputNode('src', 'notice'),
      $sink,
    ], [
      $this->edge('src', 'text', 'sink', 'level'),
    ]);

    $result = $this->launchAndWait($workflow);
    $pipeline = $this->loadPipeline($result->pipelineId);
    $this->assertSame(PipelineStatus::Completed->value, $result->status, $this->jobTrail($pipeline));

    $this->assertSame('notice', $this->jobOutputForNode($pipeline, 'sink')['level'] ?? NULL,
      'A revealed port must take the wired value over the configured default.');
  }

  /**
   * A re-exposed port (update_10005) is wireable with no instance override.
   *
   * `repeat.value` is one of the 29 the sweep hid and this release restores.
   * Wiring it must simply work — no R7 refusal, no reveal step — which is the
   * behaviour every pre-alpha10 workflow was drawn against.
   */
  public function testReExposedPortIsWireableWithoutAnOverride(): void {
    $workflow = $this->createStateGraphWorkflow('reexposed_input_port', [
      $this->textInputNode('src', 'WIRED'),
      $this->repeatNode('sink', 'CONFIG', 2),
    ], [
      $this->edge('src', 'text', 'sink', 'value'),
    ]);

    $result = $this->launchAndWait($workflow);
    $pipeline = $this->loadPipeline($result->pipelineId);
    $this->assertSame(PipelineStatus::Completed->value, $result->status, $this->jobTrail($pipeline));

    $this->assertSame(['WIRED', 'WIRED'], $this->jobOutputForNode($pipeline, 'sink')['items'] ?? NULL,
      'A restored port must be wireable and deliver without any reveal step.');
  }

}
