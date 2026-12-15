<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_stategraph\Kernel;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\Tests\flowdrop_stategraph\Kernel\Fixtures\CountingToolGraphFlattener;
use Drupal\flowdrop\Constants\ReservedName;
use Drupal\flowdrop\DTO\Tool\ToolPlan;
use Drupal\flowdrop_orchestration\DTO\Orchestrator\OrchestrationRequest;
use Drupal\flowdrop_orchestration\Service\Orchestrator\OrchestratorHelperInterface;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_runtime\DTO\Compiler\DependencyGraph;
use Drupal\flowdrop_runtime\Exception\OrchestrationException;
use Drupal\flowdrop_stategraph\Service\StateGraphOrchestrator;
use Drupal\flowdrop_workflow\DTO\WorkflowDTO;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use Drupal\flowdrop_workflow_executor\Exception\WorkflowLaunchException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Pins the Job-mode tool plan: decided once at launch, validated at launch.
 *
 * Until now the StateGraph path re-flattened every consumer's tool wiring per
 * job (per ReAct iteration, for Reason AND ToolInvoke) and never ran the
 * wiring checks the synchronous compiler ran — a tool edge into a node that
 * cannot take tools ran with the tools silently ignored.
 *
 * @group flowdrop_stategraph
 */
#[Group('flowdrop_stategraph')]
#[RunTestsInSeparateProcesses]
class StateGraphToolPlanTest extends WorkflowExecutionTestBase {

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    // Wrap the real flattener so the test can count how often leaf resolution
    // ran for a whole run.
    $real = $container->getDefinition('flowdrop_runtime.tool_graph_flattener');
    $container->setDefinition('flowdrop_runtime.tool_graph_flattener.real', $real);
    $container->register('flowdrop_runtime.tool_graph_flattener', CountingToolGraphFlattener::class)
      ->addArgument(new Reference('flowdrop_runtime.tool_graph_flattener.real'))
      ->setPublic(TRUE);
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    CountingToolGraphFlattener::$flattenCalls = 0;
    // The ToolCaller reference processor ships without a node type entity;
    // create one for the fixture (same shape as WorkflowAsToolTest).
    $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_node_type')
      ->create([
        'id' => 'tool_caller',
        'label' => 'Tool Caller',
        'category' => 'tools',
        'enabled' => TRUE,
        'parameters' => [
          'tool' => ['configurable' => FALSE, 'connectable' => TRUE, 'required' => FALSE],
          'tool_name' => ['configurable' => TRUE, 'connectable' => TRUE, 'required' => FALSE],
          'arguments' => ['configurable' => TRUE, 'connectable' => TRUE, 'required' => FALSE],
        ],
        'outputs' => [
          'available_tools' => ['exposed' => TRUE],
          'called' => ['exposed' => TRUE],
          'success' => ['exposed' => TRUE],
          'result' => ['exposed' => TRUE],
          'error' => ['exposed' => TRUE],
        ],
        'executor_plugin' => 'flowdrop_node_processor:tool_caller',
      ])->save();
  }

  /**
   * A calculator node labelled so its tool name is predictable.
   *
   * @param string $id
   *   The node id (also the model-facing tool name).
   *
   * @return array<string, mixed>
   *   The node array.
   */
  private function calculatorTool(string $id): array {
    $node = $this->node($id, 'calculator', ['operation' => 'add', 'precision' => 2], ['name' => 'Calculator']);
    $data = is_array($node['data'] ?? NULL) ? $node['data'] : [];
    $data['label'] = $id;
    $node['data'] = $data;
    return $node;
  }

  /**
   * ToolCaller with two calculator tools wired through a ToolBox.
   */
  private function twoToolWorkflow(string $id): WorkflowDefinitionInterface {
    return $this->createStateGraphWorkflow($id, [
      $this->node('caller', 'tool_caller', [
        'tool_name' => 'add_a',
        'arguments' => ['values' => [2, 3]],
      ], ['name' => 'Tool Caller']),
      $this->node('box', 'toolbox', [], ['name' => 'Tool Box']),
      $this->calculatorTool('add_a'),
      $this->calculatorTool('add_b'),
    ], [
      $this->edge('add_a', 'result', 'box', 'tool'),
      $this->edge('add_b', 'result', 'box', 'tool'),
      $this->edge('box', 'tool', 'caller', 'tool'),
    ]);
  }

  /**
   * The plan is stamped at launch, flattened once, and hydrated per job.
   *
   * Covers spec-registry: RT-TOOL-12 (one plan per run, persisted, hydrated
   * from the pipeline rather than re-derived per job).
   */
  public function testPlanIsStampedOnceAndHydratedFromIt(): void {
    $workflow = $this->twoToolWorkflow('two_tools');

    // How much flattening ONE plan build costs for this graph (one leaf
    // resolution per tool-edge target: the box and the caller). The run must
    // cost exactly that — a single build at launch and nothing per job.
    $graphData = $this->container->get('flowdrop_node_type.metadata_resolver')
      ->enrichWorkflow($workflow->getGraphData());
    $graph = DependencyGraph::fromWorkflow(WorkflowDTO::fromArray($graphData));
    CountingToolGraphFlattener::$flattenCalls = 0;
    $this->container->get('flowdrop_runtime.tool_plan_builder')->build($graph);
    $perBuild = CountingToolGraphFlattener::$flattenCalls;
    $this->assertGreaterThan(0, $perBuild);
    CountingToolGraphFlattener::$flattenCalls = 0;

    $result = $this->launchAndWait($workflow);
    $pipeline = $this->loadPipeline($result->pipelineId);
    $this->assertSame(PipelineStatus::Completed->value, $result->status, $this->jobTrail($pipeline));

    // The persisted plan names exactly the consumer and its flattened leaves,
    // with edge provenance. The box has no entry — it forwards.
    $stored = $pipeline->getToolPlan();
    $this->assertNotNull($stored, 'The launch stamped a plan on the pipeline.');
    $plan = ToolPlan::fromArray($stored);
    $this->assertSame(['caller'], $plan->consumerIds());
    $this->assertSame(
      ['add_a', 'add_b'],
      array_map(static fn ($ref): string => $ref->invokerId(), $plan->getRefs('caller')),
    );
    $this->assertSame([['bound_by' => ToolPlan::BOUND_BY_EDGES]], $plan->getProvenance('caller'));

    // The consumer saw both tools and the call went through.
    $output = $this->jobOutputForNode($pipeline, 'caller');
    $names = [];
    foreach (is_array($output['available_tools'] ?? NULL) ? $output['available_tools'] : [] as $tool) {
      $names[] = is_array($tool) && is_string($tool['name'] ?? NULL) ? $tool['name'] : '';
    }
    sort($names);
    $this->assertSame(['add_a', 'add_b'], $names);
    $this->assertTrue($output['success'] ?? FALSE, json_encode($output) ?: '');

    // Flattening ran for exactly ONE plan build — at launch — and never
    // again while the jobs executed.
    $this->assertSame($perBuild, CountingToolGraphFlattener::$flattenCalls,
      'Leaf resolution must run once per pipeline, not once per job.');
  }

  /**
   * A consumer runs only once the nodes feeding its tools' inputs have run.
   *
   * Graph: feeder (text_input) -> log_tool.message, log_tool -> caller.tool.
   * No authored edge ties feeder to caller, so before the readiness rule the
   * caller could start first and its tool call found no message. Now the
   * caller's job depends on feeder and the tool ran with the wired value —
   * never the model-supplied one.
   *
   * Covers spec-registry: RT-TOOL-13 (tool readiness in Job mode: the
   * consumer job depends on every node feeding a wired tool input).
   */
  public function testConsumerWaitsForItsToolsWiredInputs(): void {
    $logTool = $this->node('log_tool', 'logger', [
      'level' => 'info',
      ReservedName::REQUIRES_CONFIRMATION => FALSE,
    ], ['name' => 'Logger']);
    $data = is_array($logTool['data'] ?? NULL) ? $logTool['data'] : [];
    $data['label'] = 'log_tool';
    $logTool['data'] = $data;

    $workflow = $this->createStateGraphWorkflow('readiness', [
      $this->node('caller', 'tool_caller', [
        'tool_name' => 'log_tool',
        'arguments' => ['message' => 'model-supplied'],
      ], ['name' => 'Tool Caller']),
      $this->node('feeder', 'text_input', ['defaultValue' => 'ground truth'], ['name' => 'Text Input']),
      $logTool,
    ], [
      $this->edge('feeder', 'text', 'log_tool', 'message'),
      $this->edge('log_tool', 'logged', 'caller', 'tool'),
    ]);

    $result = $this->launchAndWait($workflow);
    $pipeline = $this->loadPipeline($result->pipelineId);
    $this->assertSame(PipelineStatus::Completed->value, $result->status, $this->jobTrail($pipeline));

    $callerJob = NULL;
    foreach ($pipeline->getJobs() as $job) {
      if ($job->getNodeId() === 'caller') {
        $callerJob = $job;
      }
    }
    $this->assertNotNull($callerJob);
    $dependencyNodeIds = array_map(static fn ($job) => $job->getNodeId(), $callerJob->getDependentJobs());
    $this->assertContains('feeder', $dependencyNodeIds, 'The consumer waits for the node feeding its tool.');

    $toolJobs = array_values(array_filter(
      $pipeline->getJobs(),
      static fn ($job) => $job->getNodeId() === 'log_tool',
    ));
    $this->assertCount(1, $toolJobs);
    $this->assertSame('ground truth', $toolJobs[0]->getInputData()['message'] ?? NULL);
    $output = $this->jobOutputForNode($pipeline, 'caller');
    $this->assertTrue($output['success'] ?? FALSE, json_encode($output) ?: '');
  }

  /**
   * A tool edge into a node that cannot take tools is refused at launch.
   *
   * Before the plan this ran and silently ignored the tools (the Job-mode
   * path never ran the consumer check). Now it is refused before any
   * pipeline exists — no orphan run.
   *
   * Covers spec-registry: RT-TOOL-12 (non-consumer target refused at launch).
   */
  public function testToolEdgeIntoNonConsumerIsRefusedAtLaunch(): void {
    $workflow = $this->createStateGraphWorkflow('non_consumer', [
      $this->loggerNode('log', 'hello'),
      $this->calculatorTool('add_a'),
    ], [
      $this->edge('add_a', 'result', 'log', 'tool'),
    ]);

    try {
      $this->launchAndWait($workflow);
      $this->fail('Expected the launch to be refused.');
    }
    catch (WorkflowLaunchException $e) {
      $this->assertStringContainsString('neither consumes tools', $e->getMessage());
    }

    $pipelines = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_pipeline')
      ->getQuery()->accessCheck(FALSE)->count()->execute();
    $this->assertSame(0, (int) $pipelines, 'A refused launch leaves no orphan pipeline.');
  }

  /**
   * A run refused before its jobs exist keeps its StateGraph stamp.
   *
   * The orchestrate() entry point creates the pipeline itself, and the stamp
   * saying how the run was started (`orchestrator_type`, `stategraph_config`
   * with the resolved thread id) is written with that insert — not by a
   * later save the refusal would skip, since the failure path records the
   * failure on a reloaded copy. The tool plan, by contrast, is written with
   * the jobs, so a run refused at wiring has none (#3592449).
   *
   * Covers spec-registry: SG-13 (the stamp is on the pipeline's insert).
   */
  public function testOrchestrateRefusalKeepsTheInsertStamp(): void {
    $workflow = $this->createStateGraphWorkflow('non_consumer_orchestrate', [
      $this->loggerNode('log', 'hello'),
      $this->calculatorTool('add_a'),
    ], [
      $this->edge('add_a', 'result', 'log', 'tool'),
    ]);

    try {
      $this->container->get('flowdrop_stategraph.orchestrator')->orchestrate(new OrchestrationRequest(
        workflowId: (string) $workflow->id(),
        pipelineId: '',
        workflow: [
          'id' => $workflow->id(),
          'label' => $workflow->getLabel(),
          'nodes' => $workflow->getNodes(),
          'edges' => $workflow->getEdges(),
          'metadata' => $workflow->getMetadata(),
        ],
        initialData: [],
        options: [
          'stategraph' => [
            'checkpointerType' => 'memory',
            'threadId' => 'refused_thread',
          ],
        ],
      ));
      $this->fail('Expected orchestrate() to refuse the tool wiring.');
    }
    catch (OrchestrationException $e) {
      $this->assertStringContainsString('neither consumes tools', $e->getMessage());
    }

    $storage = $this->container->get('entity_type.manager')->getStorage('flowdrop_pipeline');
    $ids = $storage->getQuery()->accessCheck(FALSE)->condition('workflow_id', 'non_consumer_orchestrate')->execute();
    $this->assertCount(1, $ids, 'orchestrate() inserted the pipeline before the refusal.');
    $pipeline = $this->loadPipeline((string) reset($ids));
    $this->assertSame(PipelineStatus::Failed->value, $pipeline->getStatus());

    $context = $pipeline->getExecutionContext();
    $this->assertSame(OrchestratorHelperInterface::STATEGRAPH, $context[StateGraphOrchestrator::CONTEXT_ORCHESTRATOR_TYPE] ?? NULL,
      'The failed run still says which engine started it.');
    $config = $context[StateGraphOrchestrator::CONTEXT_STATEGRAPH_CONFIG] ?? NULL;
    $this->assertIsArray($config, 'The failed run still carries the config it was started with.');
    $this->assertSame('refused_thread', $config['threadId'] ?? NULL);
    $this->assertNull($pipeline->getToolPlan(), 'The tool plan is written with the jobs; a run refused before them has none.');
    $this->assertSame([], $pipeline->getJobs(), 'Refused before any job was generated.');
  }

  /**
   * Two leaves in one consumer's set that share a name are refused at launch.
   *
   * Covers spec-registry: CMP-9 (tool-name collision refused, Job mode too).
   */
  public function testDuplicateLeafNamesAreRefusedAtLaunch(): void {
    $workflow = $this->createStateGraphWorkflow('dupe_names', [
      $this->node('caller', 'tool_caller', ['tool_name' => 'add'], ['name' => 'Tool Caller']),
      $this->calculatorTool('add'),
      $this->calculatorTool('Add'),
    ], [
      $this->edge('add', 'result', 'caller', 'tool'),
      $this->edge('Add', 'result', 'caller', 'tool'),
    ]);

    $this->expectException(WorkflowLaunchException::class);
    $this->expectExceptionMessage('resolve to "add"');
    $this->launchAndWait($workflow);
  }

}
