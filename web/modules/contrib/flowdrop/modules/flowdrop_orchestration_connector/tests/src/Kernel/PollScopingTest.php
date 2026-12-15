<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_orchestration_connector\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\flowdrop_orchestration_connector\EventSubscriber\PollEventSubscriber;
use Drupal\flowdrop_orchestration_connector\Service\InvokeTriggerService;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\orchestration\Event\PollEventTimestamp;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that polling only exposes externally invoked pipelines.
 *
 * The subscriber used to select on the presence of "trigger_config_id", which
 * cron, entity and form triggers also set -- so a poll served the output of
 * unrelated internal workflows to external platforms.
 *
 * spec-registry: OCX-3
 * spec-registry: OCX-8
 *
 * @group flowdrop
 */
#[Group('flowdrop')]
class PollScopingTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'options',
    'text',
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
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('flowdrop_pipeline');
    $this->installEntitySchema('flowdrop_job');
    $this->installConfig(['flowdrop_pipeline']);
  }

  /**
   * Creates a terminal pipeline with the given input data.
   *
   * @param string $workflowId
   *   The workflow id to stamp on the pipeline.
   * @param array<string, mixed> $inputData
   *   The pipeline's input data.
   * @param string $status
   *   The terminal status to persist.
   */
  private function createPipeline(string $workflowId, array $inputData, string $status): void {
    /** @var \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface $pipeline */
    $pipeline = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_pipeline')
      ->create([
        'label' => $workflowId,
        'bundle' => 'default',
        'workflow_id' => $workflowId,
        'status' => $status,
        'started' => 1000,
        'completed' => 2000,
      ]);
    // input_data / output_data are JSON-encoded on the way in; the setters own
    // that, so do not hand raw arrays to create().
    $pipeline->setInputData($inputData);
    $pipeline->setOutputData(['result' => 'sensitive internal value']);
    $pipeline->save();
  }

  /**
   * Fires a timestamp poll and returns the workflow ids it exposed.
   *
   * @return string[]
   *   Workflow ids present in the poll output.
   */
  private function poll(): array {
    $event = new PollEventTimestamp(PollEventSubscriber::POLL_NAME, 0);
    $this->container->get('event_dispatcher')
      ->dispatch($event, 'orchestration_poll.timestamp');

    $ids = [];
    foreach ($event->getOutput() as $item) {
      $this->assertIsArray($item);
      $data = $item['data'] ?? NULL;
      $this->assertIsArray($data);
      $workflowId = $data['workflow_id'] ?? NULL;
      $this->assertIsString($workflowId);
      $ids[] = $workflowId;
    }
    return $ids;
  }

  /**
   * Tests a cron-triggered pipeline is not exposed to external platforms.
   */
  public function testOnlyExternallyInvokedPipelinesAreExposed(): void {
    // Externally invoked: carries the positive marker.
    $this->createPipeline('orch_workflow', [
      'source' => InvokeTriggerService::SOURCE,
      'trigger_config_id' => 'orch_workflow__orchestration_trigger_1',
      'payload' => ['title' => 'external'],
    ], PipelineStatus::Completed->value);

    // Cron-triggered: also has trigger_config_id, but no marker. This is the
    // one that used to leak.
    $this->createPipeline('cron_workflow', [
      'trigger_config_id' => 'cron_workflow__entity_trigger_1',
    ], PipelineStatus::Completed->value);

    // Manually run: no trigger at all.
    $this->createPipeline('manual_workflow', [], PipelineStatus::Completed->value);

    $this->assertSame(['orch_workflow'], $this->poll());
  }

  /**
   * Tests every terminal status is reported, cancelled included.
   *
   * A caller polling for a run that was cancelled would otherwise wait
   * forever: the run reaches a terminal state that never appears.
   */
  public function testCancelledRunsAreReported(): void {
    foreach (PipelineStatus::terminalStatuses() as $status) {
      $this->createPipeline('terminal_' . $status, [
        'source' => InvokeTriggerService::SOURCE,
        'trigger_config_id' => 'terminal__orchestration_trigger_1',
      ], $status);
    }

    $exposed = $this->poll();
    sort($exposed);

    $this->assertSame([
      'terminal_cancelled',
      'terminal_completed',
      'terminal_failed',
    ], $exposed);
  }

  /**
   * Tests the payload is echoed back under input_data.
   *
   * Broken for as long as the connector nested initial data under the node
   * id: the subscriber reads $inputData['payload'], which only exists in the
   * flat envelope.
   */
  public function testPayloadIsEchoed(): void {
    $this->createPipeline('orch_workflow', [
      'source' => InvokeTriggerService::SOURCE,
      'trigger_config_id' => 'orch_workflow__orchestration_trigger_1',
      'payload' => ['title' => 'Council approves new tram line'],
    ], PipelineStatus::Completed->value);

    $event = new PollEventTimestamp(PollEventSubscriber::POLL_NAME, 0);
    $this->container->get('event_dispatcher')
      ->dispatch($event, 'orchestration_poll.timestamp');

    $output = $event->getOutput();
    $this->assertCount(1, $output);
    $first = $output[0] ?? NULL;
    $this->assertIsArray($first);
    $data = $first['data'] ?? NULL;
    $this->assertIsArray($data);
    $this->assertSame(
      ['title' => 'Council approves new tram line'],
      $data['input_data'] ?? NULL,
    );
  }

}
