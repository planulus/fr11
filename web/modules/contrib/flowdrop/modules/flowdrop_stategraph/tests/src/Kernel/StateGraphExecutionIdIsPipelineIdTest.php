<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_stategraph\Kernel;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\flowdrop_orchestration\DTO\Orchestrator\OrchestrationRequest;
use Drupal\flowdrop_pipeline\Controller\PipelineApiController;
use Drupal\flowdrop_runtime\Service\Orchestrator\SynchronousPipelineOrchestrator;
use Drupal\flowdrop_stategraph\Service\StateGraphOrchestrator;

/**
 * The execution id a run reports is the pipeline entity id, nothing else.
 *
 * The frontend follows a run by polling `GET /api/flowdrop/pipeline/{id}`
 * with the execution id it was handed. That only works if the execution id
 * IS the pipeline entity id — so both pipeline-backed engines overwrite the
 * caller-supplied pipeline id on the request with the id of the pipeline they
 * actually created. A synthetic execution id (the request's own
 * `pipeline_{workflow}_{time}_{rand}`, a uuid, a thread id) would make every
 * poll a 404 and freeze the canvas at "idle".
 *
 * The companion half of that contract — the payload's `node_statuses` being
 * keyed by the canvas node ids — is pinned by PIPE-4 and re-asserted here on
 * the same response so the two cannot drift apart.
 *
 * @group flowdrop_stategraph
 */
#[Group('flowdrop_stategraph')]
#[RunTestsInSeparateProcesses]
class StateGraphExecutionIdIsPipelineIdTest extends WorkflowExecutionTestBase {

  use UserCreationTrait;

  /**
   * StateGraph reports the pipeline entity id, not the request's own id.
   *
   * Covers spec-registry: SG-15 (StateGraph execution id = the pipeline
   * entity id, the value the frontend polls the pipeline API with).
   */
  public function testStateGraphExecutionIdIsThePipelineEntityId(): void {
    $workflow = $this->createStateGraphWorkflow('sg15_stategraph', [
      $this->loggerNode('dndnode_0', 'first'),
      $this->loggerNode('dndnode_1', 'second'),
    ], [
      $this->edge('dndnode_0', 'trigger', 'dndnode_1', 'trigger'),
    ]);

    // A deliberately unusable execution id on the request: if it survived to
    // the response, polling would 404.
    $request = new OrchestrationRequest(
      workflowId: (string) $workflow->id(),
      pipelineId: 'pipeline_sg15_not_an_entity_id',
      workflow: [
        'id' => $workflow->id(),
        'label' => $workflow->getLabel(),
        'nodes' => $workflow->getNodes(),
        'edges' => $workflow->getEdges(),
        'metadata' => $workflow->getMetadata(),
      ],
      initialData: [],
      options: [],
    );

    $orchestrator = $this->container->get('flowdrop_stategraph.orchestrator');
    $this->assertInstanceOf(StateGraphOrchestrator::class, $orchestrator);
    $response = $orchestrator->orchestrate($request);

    $pipelineIdValue = $response->getMetadata()['pipeline_id'];
    $this->assertIsScalar($pipelineIdValue);
    $pipelineId = (string) $pipelineIdValue;
    $this->assertNotSame('pipeline_sg15_not_an_entity_id', $response->getExecutionId());
    $this->assertSame($pipelineId, $response->getExecutionId());

    // The thread id is a different value and must not be mistaken for it.
    $this->assertNotSame($response->getMetadata()['thread_id'], $response->getExecutionId());

    // The reported id really does load the pipeline the run used.
    $pipeline = $this->loadPipeline($response->getExecutionId());
    $this->assertSame($pipelineId, (string) $pipeline->id());

    // And it really is pollable: the frontend's endpoint answers for it, with
    // the canvas node ids as its node_statuses keys.
    $data = $this->poll($response->getExecutionId());
    $this->assertIsScalar($data['id']);
    $this->assertSame($pipelineId, (string) $data['id']);
    $nodeStatuses = $data['node_statuses'];
    $this->assertIsArray($nodeStatuses);
    $keys = array_keys($nodeStatuses);
    sort($keys);
    $this->assertSame(['dndnode_0', 'dndnode_1'], $keys);
  }

  /**
   * The sync pipeline engine reports the pipeline entity id too.
   *
   * Covers spec-registry: SG-15 (the same execution-id identity holds for the
   * sync pipeline engine, which shares the polling contract).
   */
  public function testSyncPipelineExecutionIdIsThePipelineEntityId(): void {
    $workflow = $this->createWorkflow('sg15_sync', [
      $this->loggerNode('dndnode_0', 'first'),
    ], []);

    $request = new OrchestrationRequest(
      workflowId: (string) $workflow->id(),
      pipelineId: 'pipeline_sg15_sync_not_an_entity_id',
      workflow: [
        'id' => $workflow->id(),
        'label' => $workflow->getLabel(),
        'nodes' => $workflow->getNodes(),
        'edges' => $workflow->getEdges(),
        'metadata' => $workflow->getMetadata(),
      ],
      initialData: [],
      options: [],
    );

    $orchestrator = $this->container->get('flowdrop_runtime.synchronous_pipeline_orchestrator');
    $this->assertInstanceOf(SynchronousPipelineOrchestrator::class, $orchestrator);
    $response = $orchestrator->orchestrate($request);

    $pipelineIdValue = $response->getMetadata()['pipeline_id'];
    $this->assertIsScalar($pipelineIdValue);
    $pipelineId = (string) $pipelineIdValue;
    $this->assertSame($pipelineId, $response->getExecutionId());
    $this->assertSame($pipelineId, (string) $this->loadPipeline($response->getExecutionId())->id());
  }

  /**
   * Reads the polling payload the editor fetches.
   *
   * @param string $pipelineId
   *   The pipeline id to poll with.
   *
   * @return array<string, mixed>
   *   The decoded `data` section.
   */
  protected function poll(string $pipelineId): array {
    // Burn uid 1 (it bypasses access), then read as a user with the real
    // permission, like the editor does.
    $this->createUser();
    $this->setCurrentUser($this->createUser(['view any flowdrop_pipeline']));

    $controller = $this->container->get('class_resolver')
      ->getInstanceFromDefinition(PipelineApiController::class);
    $this->assertInstanceOf(PipelineApiController::class, $controller);

    $response = $controller->getPipeline($pipelineId);
    $this->assertSame(200, $response->getStatusCode());
    $payload = json_decode((string) $response->getContent(), TRUE);
    $this->assertIsArray($payload);
    $this->assertTrue($payload['success']);
    $this->assertIsArray($payload['data']);

    $data = [];
    foreach ($payload['data'] as $key => $value) {
      $data[(string) $key] = $value;
    }
    return $data;
  }

}
