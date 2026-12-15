<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_orchestration_connector\Kernel;

use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\flowdrop_orchestration\Service\Orchestrator\OrchestratorHelperInterface;
use Drupal\flowdrop_orchestration_connector\EventSubscriber\PollEventSubscriber;
use Drupal\flowdrop_orchestration_connector\Service\InvokeTriggerService;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_trigger\FlowDropTriggerConfigInterface;
use Drupal\orchestration\Event\PollEventId;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Joins invoke to poll: a real invocation must come back out of a real poll.
 *
 * Everything either side of this seam was pinned and the seam itself was not.
 * PollScopingTest hand-builds pipelines with the marker already present, so it
 * proves the subscriber filters correctly but never that anything stamps the
 * marker. InvokeRequestEnvelopeTest asserted the marker on the orchestration
 * *options*, which are orchestrator configuration and never reach input_data
 * -- the copy poll scoping reads. Between the two, the only thing that made
 * polling work was two independent string literals happening to agree, and
 * they could have drifted apart with no test failing and no error at runtime:
 * a poll would simply have returned nothing, forever.
 *
 * So these tests run InvokeTriggerService::invoke() for real, all the way to a
 * persisted pipeline entity, and then fire the poll the external platform
 * fires.
 *
 * spec-registry: OCX-2
 * spec-registry: OCX-3
 *
 * @group flowdrop
 */
#[Group('flowdrop')]
#[RunTestsInSeparateProcesses]
class InvokeToPollRoundTripTest extends WorkflowExecutionTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'orchestration',
    'flowdrop_trigger',
    'flowdrop_orchestration_connector',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['flowdrop_orchestration_connector']);
  }

  /**
   * Builds a workflow fronted by an orchestration trigger, plus its config.
   *
   * @param string $id
   *   The workflow entity id, also the trigger config id's prefix.
   * @param string $orchestratorType
   *   The orchestrator the trigger config asks for.
   *
   * @return \Drupal\flowdrop_trigger\FlowDropTriggerConfigInterface
   *   The trigger configuration for the saved workflow.
   */
  private function createInvokableWorkflow(string $id, string $orchestratorType): FlowDropTriggerConfigInterface {
    $this->createWorkflow($id, [
      $this->node('invoke_trigger', 'orchestration_trigger', [
        'event_type' => InvokeTriggerService::EVENT_TYPE,
        'variant' => 'start',
      ], [
        'name' => 'Orchestration Trigger',
        'category' => 'inputs',
        'type' => 'terminal',
      ]),
      $this->loggerNode('sink', 'invoked'),
    ], []);

    /** @var \Drupal\flowdrop_trigger\FlowDropTriggerConfigInterface $config */
    $config = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_trigger_config')
      ->create([
        'id' => $id . '__invoke_trigger',
        'label' => 'Round trip: ' . $id,
        'workflow_id' => $id,
        'node_id' => 'invoke_trigger',
        'event_type' => InvokeTriggerService::EVENT_TYPE,
        'orchestrator_settings' => [
          'type' => $orchestratorType,
          'pipeline_mode' => 'new',
        ],
      ]);
    $config->save();

    return $config;
  }

  /**
   * Invokes the trigger and returns the execution result.
   *
   * @param \Drupal\flowdrop_trigger\FlowDropTriggerConfigInterface $config
   *   The trigger configuration to invoke.
   * @param array<string, mixed> $payload
   *   The payload an external platform would send.
   *
   * @return array<string, mixed>
   *   The execution result.
   */
  private function invoke(FlowDropTriggerConfigInterface $config, array $payload): array {
    /** @var \Drupal\flowdrop_orchestration_connector\Service\InvokeTriggerService $service */
    $service = $this->container->get('flowdrop_orchestration_connector.invoke_trigger_service');
    return $service->invoke($config, $payload);
  }

  /**
   * Fires an id poll from the beginning and returns its items.
   *
   * @return array<int, array<string, mixed>>
   *   The poll output items.
   */
  private function pollById(): array {
    $event = new PollEventId(PollEventSubscriber::POLL_NAME, '');
    $this->container->get('event_dispatcher')
      ->dispatch($event, 'orchestration_poll.id');

    $items = [];
    foreach ($event->getOutput() as $item) {
      $this->assertIsArray($item);
      $row = [];
      foreach ($item as $key => $value) {
        $row[(string) $key] = $value;
      }
      $items[] = $row;
    }
    return $items;
  }

  /**
   * Tests an invoked run is stamped in input_data and comes back out of poll.
   *
   * The whole seam in one assertion chain: invoke persists a pipeline, the
   * pipeline's input_data carries the marker, and the poll -- which selects on
   * exactly that -- returns the run under the same id invoke handed back as
   * execution_id.
   */
  public function testInvokedRunIsStampedAndPolled(): void {
    $config = $this->createInvokableWorkflow(
      'round_trip',
      OrchestratorHelperInterface::SYNCHRONOUS_PIPELINE,
    );

    $result = $this->invoke($config, ['title' => 'Council approves new tram line']);

    $rawExecutionId = $result['execution_id'] ?? NULL;
    $this->assertIsScalar($rawExecutionId);
    $executionId = (string) $rawExecutionId;
    $this->assertNotSame('', $executionId);

    // The marker landed in input_data -- not merely in the options.
    $pipeline = $this->loadPipeline($executionId);
    $this->assertSame(
      InvokeTriggerService::SOURCE,
      $pipeline->getInputData()['source'] ?? NULL,
      'The invoked run carries the marker poll scoping selects on.',
    );
    $this->assertContains($pipeline->getStatus(), PipelineStatus::terminalStatuses(), $this->jobTrail($pipeline));

    // And the poll an external platform fires actually returns it.
    $items = $this->pollById();
    $this->assertCount(1, $items);
    $this->assertSame($executionId, $items[0]['id']);
    $data = $this->assertArrayPathArray($items[0], 'data');
    $pipelineId = $data['pipeline_id'] ?? NULL;
    $this->assertIsScalar($pipelineId);
    $this->assertSame($executionId, (string) $pipelineId);
    $this->assertSame('round_trip', $data['workflow_id']);
    $this->assertSame(
      ['title' => 'Council approves new tram line'],
      $data['input_data'],
    );
  }

  /**
   * Tests the marker the plugin writes is the one the subscriber matches.
   *
   * A direct guard on the two ends of the seam, independent of orchestration:
   * if these ever stop being the same string, polling returns nothing forever
   * and no error is raised anywhere.
   */
  public function testExtractedMarkerMatchesTheScopingConstant(): void {
    $triggerData = $this->container->get('plugin.manager.flowdrop_event_type')
      ->createInstance(InvokeTriggerService::EVENT_TYPE)
      ->extractTriggerData(NULL, NULL, []);

    $this->assertSame(InvokeTriggerService::SOURCE, $triggerData['source']);
  }

  /**
   * Tests a trigger asking for the unpollable engine is still pollable.
   *
   * The in-memory synchronous engine persists no pipeline entity, so its runs
   * can never appear in a poll -- an external caller would wait for a result
   * that is never published. The connector refuses it and runs the entity-
   * backed engine instead, which is only meaningful if the resulting run is
   * genuinely visible to a poll. So assert that, not the log line.
   */
  public function testUnpollableEngineFallsBackToPollableRun(): void {
    $config = $this->createInvokableWorkflow(
      'engine_fallback',
      OrchestratorHelperInterface::SYNCHRONOUS,
    );

    $result = $this->invoke($config, ['title' => 'fallback']);
    $rawExecutionId = $result['execution_id'] ?? NULL;
    $this->assertIsScalar($rawExecutionId);
    $executionId = (string) $rawExecutionId;

    $pipeline = $this->loadPipeline($executionId);
    $this->assertSame(InvokeTriggerService::SOURCE, $pipeline->getInputData()['source'] ?? NULL);

    $items = $this->pollById();
    $this->assertCount(1, $items);
    $pipelineId = $this->assertArrayPath($items[0], 'data.pipeline_id');
    $this->assertIsScalar($pipelineId);
    $this->assertSame($executionId, (string) $pipelineId);
  }

}
