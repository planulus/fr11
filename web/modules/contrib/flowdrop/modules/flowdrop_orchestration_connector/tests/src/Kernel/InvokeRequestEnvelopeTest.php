<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_orchestration_connector\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\flowdrop_trigger\TriggerEvent;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the initial-data envelope for external invocations is flat.
 *
 * The connector used to build its own envelope keyed by node id, so the
 * payload arrived at data.{nodeId}.payload while the trigger's own
 * getOutputSchema() advertised data.payload. Every downstream expression
 * therefore had to embed the node id, and renaming the trigger node broke
 * them silently.
 *
 * spec-registry: OCX-1
 * spec-registry: OCX-4
 *
 * @group flowdrop
 */
#[Group('flowdrop')]
class InvokeRequestEnvelopeTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'orchestration',
    'flowdrop',
    'flowdrop_node_category',
    'flowdrop_node_type',
    'flowdrop_orchestration',
    'flowdrop_workflow',
    'flowdrop_job',
    'flowdrop_pipeline',
    'flowdrop_runtime',
    'flowdrop_trigger',
    'flowdrop_orchestration_connector',
  ];

  /**
   * Builds a workflow and an orchestration trigger config for it.
   *
   * @return array{0: \Drupal\flowdrop_workflow\WorkflowDefinitionInterface, 1: \Drupal\flowdrop_trigger\FlowDropTriggerConfigInterface}
   *   The workflow and its trigger configuration.
   */
  private function createFixture(string $pipelineMode = 'new'): array {
    /** @var \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow */
    $workflow = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_workflow')
      ->create([
        'id' => 'envelope_probe',
        'label' => 'Envelope probe',
        'nodes' => [],
        'edges' => [],
      ]);
    $workflow->save();

    /** @var \Drupal\flowdrop_trigger\FlowDropTriggerConfigInterface $config */
    $config = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_trigger_config')
      ->create([
        'id' => 'envelope_probe__orchestration_trigger_1',
        'label' => 'Envelope probe',
        'workflow_id' => 'envelope_probe',
        'node_id' => 'orchestration_trigger.1',
        'event_type' => 'orchestration.invoke',
        'orchestrator_settings' => [
          'type' => 'flowdrop_runtime:synchronous_pipeline',
          'pipeline_mode' => $pipelineMode,
        ],
      ]);
    $config->save();

    return [$workflow, $config];
  }

  /**
   * Tests the invocation reaches the trigger node's event input.
   *
   * The event is keyed to the firing trigger node, on its `event` input
   * (SCH-47, MAN-26), so the trigger's `data` output still carries the
   * payload at `data.payload`. Scalar routing keys, the poll-scoping
   * `source` marker among them, stay flat beside it. OCX-1's flat initial
   * data was withdrawn by OPEN-21.
   *
   * Covers spec-registry: SCH-47
   * Covers spec-registry: MAN-26
   */
  public function testInvocationIsDeliveredOnTheEventInput(): void {
    [$workflow, $config] = $this->createFixture();

    $triggerData = $this->container->get('plugin.manager.flowdrop_event_type')
      ->createInstance('orchestration.invoke')
      ->extractTriggerData(NULL, NULL, [
        'payload' => ['title' => 'Council approves new tram line'],
        'trigger_config_id' => 'envelope_probe__orchestration_trigger_1',
        'trigger_node_id' => 'orchestration_trigger.1',
      ]);

    $request = $this->container->get('flowdrop_trigger.request_builder')
      ->buildInvokeRequest($config, $workflow, 'orchestration.invoke', $triggerData);

    $initial = $request->getInitialData();

    $keyed = $initial['orchestration_trigger.1'] ?? NULL;
    $this->assertIsArray($keyed);
    $event = $keyed['event'] ?? NULL;
    $this->assertIsArray($event);
    $this->assertSame(['title' => 'Council approves new tram line'], $event['payload'] ?? NULL);
    $this->assertSame(['title' => 'Council approves new tram line'], TriggerEvent::fromInitialData($initial)['payload'] ?? NULL);
    $this->assertArrayNotHasKey('payload', $initial, 'Structured values travel once, in the event.');

    // Routing keys and the scoping marker stay flat.
    $this->assertSame('envelope_probe__orchestration_trigger_1', $initial['trigger_config_id']);
    $this->assertSame('orchestration_trigger.1', $initial['trigger_node_id']);
    $this->assertSame('orchestration', $initial['source']);
  }

  /**
   * Tests pipeline_mode is honoured rather than ignored.
   *
   * The connector used to hardcode "pipeline_{workflowId}_{invocationId}",
   * so a trigger configured as singleton or reuse silently got a new
   * pipeline on every invocation.
   */
  public function testPipelineModeIsHonoured(): void {
    [$workflow, $config] = $this->createFixture('singleton');

    $request = $this->container->get('flowdrop_trigger.request_builder')
      ->buildInvokeRequest($config, $workflow, 'orchestration.invoke', []);

    $this->assertSame(
      'singleton_envelope_probe__orchestration_trigger_1',
      $request->getPipelineId(),
    );
  }

  /**
   * Tests caller options are merged over the built ones, not instead of them.
   *
   * Note what is deliberately absent: the external-invocation marker. Options
   * configure the orchestrator and never reach the pipeline's input_data, so
   * the marker rides in the initial data instead -- see
   * InvokeToPollRoundTripTest for the assertion that actually binds it.
   */
  public function testCallerOptionsAreMerged(): void {
    [$workflow, $config] = $this->createFixture();

    $request = $this->container->get('flowdrop_trigger.request_builder')
      ->buildInvokeRequest($config, $workflow, 'orchestration.invoke', [], [
        'invocation_id' => 'orch_test',
      ]);

    $options = $request->getOptions();
    $this->assertSame('orch_test', $options['invocation_id']);
    // Built options survive the merge.
    $this->assertSame('envelope_probe__orchestration_trigger_1', $options['trigger_config_id']);
  }

}
