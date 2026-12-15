<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_pipeline\Kernel;

use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\Tests\flowdrop_session\Traits\DeclaresChatTurnPortsTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\flowdrop\DTO\LoopMap;
use Drupal\flowdrop_orchestration\DTO\Orchestrator\OrchestrationRequest;
use Drupal\flowdrop_orchestration\Service\Orchestrator\OrchestratorHelperInterface;
use Drupal\flowdrop_pipeline\Constants\ExecutionContextKeys;
use Drupal\flowdrop_pipeline\Constants\PausedReason;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_pipeline\Controller\PipelineApiController;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface;
use Drupal\flowdrop_pipeline\Service\PipelineRerunService;
use Drupal\flowdrop_session\Constants\SessionStatus;
use Drupal\flowdrop_session\DTO\TurnOptions;
use Drupal\flowdrop_session\Entity\FlowDropSession;
use Drupal\flowdrop_trigger\FlowDropTriggerConfigInterface;
use Drupal\flowdrop_workflow_executor\DTO\LaunchOptions;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The served execution context is an allow-list, and every key is classified.
 *
 * `execution_data.context` used to be published verbatim from the pipeline's
 * execution context, so any key an orchestrator parked there became part of
 * a consumer-facing payload the moment it was written — the contract was
 * decided by an implementation detail rather than chosen. `loop_map` (SG-17)
 * is the case that made this visible.
 *
 * The payload now serves only {@see ExecutionContextKeys::PUBLISHED}. That
 * alone would turn a new key's leak into a new key's silent disappearance,
 * so the launch paths are run for real here and every key they store must be
 * classified as published or internal: a new writer fails this test until
 * someone decides which it is.
 *
 * `session` (and its pre-2.7.0 spelling `playground`) and
 * `stategraph_config` are narrowed one level further
 * ({@see ExecutionContextKeys::PUBLISHED_NESTED}): the session owner's uid
 * and caller-supplied extras stay in storage but are not served (#3592400).
 *
 * Covers spec-registry: PIPE-8 (the served context is an allow-list, nested
 * for `session`/`playground` and `stategraph_config`; engine internals are
 * not part of the polling contract)
 *
 * @group flowdrop_pipeline
 */
#[Group('flowdrop_pipeline')]
#[RunTestsInSeparateProcesses]
class PipelineExecutionContextPayloadTest extends WorkflowExecutionTestBase {

  use DeclaresChatTurnPortsTrait;

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['flowdrop_trigger'];

  /**
   * The controller under test, built the way the router builds it.
   */
  protected PipelineApiController $controller;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    // Burn uid 1 (it bypasses access), then run as a user allowed to read
    // pipelines so the controller's access gate passes like it does live.
    $this->createUser();
    $this->setCurrentUser($this->createUser(['view any flowdrop_pipeline']));

    $controller = $this->container->get('class_resolver')
      ->getInstanceFromDefinition(PipelineApiController::class);
    $this->assertInstanceOf(PipelineApiController::class, $controller);
    $this->controller = $controller;
  }

  /**
   * The loop-extent snapshot is stored on the pipeline but never published.
   */
  public function testTheLoopMapSnapshotIsNotServed(): void {
    $workflow = $this->createStateGraphWorkflow('context_payload', [
      $this->loggerNode('dndnode_0', 'first'),
      $this->loggerNode('dndnode_1', 'second'),
    ], [
      $this->edge('dndnode_0', 'message', 'dndnode_1', 'message'),
    ]);

    $result = $this->launchAndWait($workflow);

    // The snapshot really is on the entity — otherwise this test would pass
    // for the wrong reason, on a run that never wrote one.
    $stored = $this->loadPipeline($result->pipelineId)->getExecutionContext();
    $this->assertArrayHasKey(LoopMap::CONTEXT_KEY, $stored,
      'Job generation must snapshot the loop map onto the pipeline (SG-17).');

    $context = $this->servedContext($result->pipelineId);
    $this->assertArrayNotHasKey(LoopMap::CONTEXT_KEY, $context,
      'loop_map is an orchestrator internal and must not reach the polling contract.');
  }

  /**
   * Exactly the published keys are served, in stored order.
   *
   * An internal key and a key nobody classified are both dropped; every flat
   * published key survives with its value untouched, and the two narrowed
   * keys keep their listed nested keys and lose an unlisted one.
   */
  public function testTheServedContextIsTheAllowList(): void {
    $workflow = $this->createStateGraphWorkflow('context_allow_list', [
      $this->loggerNode('sink', 'ran'),
    ], []);
    $pipelineId = $this->launchAndWait($workflow)->pipelineId;

    $published = [];
    $stored = ['unclassified_probe' => 'secret']
      + [LoopMap::CONTEXT_KEY => ['bodies' => []]];
    foreach (ExecutionContextKeys::PUBLISHED as $i => $key) {
      $nested = ExecutionContextKeys::PUBLISHED_NESTED[$key] ?? NULL;
      if ($nested === NULL) {
        $published[$key] = ['probe' => $i];
        $stored[$key] = $published[$key];
        continue;
      }
      $published[$key] = [$nested[0] => $i];
      $stored[$key] = $published[$key] + ['unlisted_probe' => 'secret'];
    }

    $pipeline = $this->loadPipeline($pipelineId);
    $pipeline->setExecutionContext($stored);
    $pipeline->save();

    $this->assertSame($published, $this->servedContext($pipelineId),
      'Only allow-listed keys are served, in stored order; nested lists narrow playground and stategraph_config.');
  }

  /**
   * Another module can publish its own key, but not an engine internal.
   *
   * The allow-list is the default; a third-party orchestrator whose key
   * pollers should see lists it through
   * hook_flowdrop_pipeline_published_context_keys_alter(). The hook cannot
   * publish a key in ExecutionContextKeys::INTERNAL, and an unlisted key is
   * still dropped.
   */
  public function testAnotherModuleCanPublishItsOwnKey(): void {
    $workflow = $this->createStateGraphWorkflow('context_hook', [
      $this->loggerNode('sink', 'ran'),
    ], []);
    $pipelineId = $this->launchAndWait($workflow)->pipelineId;

    $pipeline = $this->loadPipeline($pipelineId);
    $pipeline->setExecutionContext([
      'acme_orchestrator' => ['round' => 3],
      LoopMap::CONTEXT_KEY => ['bodies' => []],
      'unclassified_probe' => 'secret',
      'rerun_of' => '7',
    ]);
    $pipeline->save();

    $this->assertSame(['rerun_of' => '7'], $this->servedContext($pipelineId),
      'Without the hook, a third-party key is dropped like any unlisted key.');

    $this->container->get('module_installer')->install(['flowdrop_pipeline_context_keys_test']);
    $controller = $this->container->get('class_resolver')
      ->getInstanceFromDefinition(PipelineApiController::class);
    $this->assertInstanceOf(PipelineApiController::class, $controller);
    $this->controller = $controller;

    $this->assertSame(
      ['acme_orchestrator' => ['round' => 3], 'rerun_of' => '7'],
      $this->servedContext($pipelineId),
      'A key a module publishes is served; loop_map stays internal even when a hook lists it.',
    );
  }

  /**
   * The withdrawn nested keys are stored as before but no longer served.
   *
   * A session turn stamps the session owner's uid as `session.user_id`
   * (the per-user memory scope reads it from storage); a direct StateGraph
   * orchestration copies the caller's session option unchecked (passed here
   * under the pre-2.7.0 name `playground`, stored under `session`) and
   * stamps the caller's `stategraph.metadata` into `stategraph_config`. All
   * three must still be on the entity — otherwise the test would pass for
   * the wrong reason — and none may reach the polling contract (#3592400).
   */
  public function testWithdrawnNestedKeysAreStoredButNotServed(): void {
    // A session turn owned by a real user.
    $chat = $this->createStateGraphWorkflow('ctx_withdrawn_session', [
      $this->node('chat_input.1', 'chat_input', [], ['name' => 'Chat Input', 'category' => 'input']),
      $this->node('chat_output.1', 'chat_output', [], ['name' => 'Chat Output', 'category' => 'output']),
    ], [
      $this->edge('chat_input.1', 'message', 'chat_output.1', 'message'),
    ]);
    $this->declareChatTurn($chat);
    $ownerId = (int) $this->createUser()->id();
    $session = FlowDropSession::create([
      'workflow_id' => $chat->id(),
      'name' => 'Withdrawn keys fixture',
      'status' => SessionStatus::Idle->value,
      'uid' => $ownerId,
      'metadata' => '{}',
    ]);
    $session->save();
    $turn = $this->container->get('flowdrop_session.turn_service')
      ->executeTurn((string) $session->id(), 'Hello', new TurnOptions(wait: TRUE));
    $this->assertNotNull($turn->pipelineId, 'The session turn must have created a pipeline.');
    $turnPipelineId = (string) $turn->pipelineId;

    $turnContext = $this->loadPipeline($turnPipelineId)->getExecutionContext();
    $this->assertArrayNotHasKey('playground', $turnContext, 'The pre-2.7.0 key is no longer written.');
    $storedPlayground = $turnContext['session'] ?? NULL;
    $this->assertIsArray($storedPlayground);
    $this->assertSame((string) $ownerId, $storedPlayground['user_id'] ?? NULL,
      'The session turn must still store the owner uid: the user memory scope reads it.');

    $servedPlayground = $this->assertArrayPathArray($this->servedContext($turnPipelineId), 'session');
    $this->assertArrayNotHasKey('user_id', $servedPlayground,
      'The session owner uid must not be served to everyone who can view the pipeline.');
    $this->assertSame(
      array_diff_key($storedPlayground, ['user_id' => TRUE]),
      $servedPlayground,
      'Every other playground key the session turn stores is served as stored.');
    $this->assertSame(['session_id', 'message_id', 'sequence_number', 'hierarchy'], array_keys($servedPlayground));

    // A direct StateGraph orchestration with caller-supplied extras.
    $direct = $this->createStateGraphWorkflow('ctx_withdrawn_direct', $this->chainNodes(), $this->chainEdges());
    $response = $this->container->get('flowdrop_stategraph.orchestrator')->orchestrate(new OrchestrationRequest(
      workflowId: (string) $direct->id(),
      pipelineId: '',
      workflow: $this->container->get('flowdrop_trigger.request_builder')->workflowToArray($direct),
      initialData: [],
      options: [
        'playground' => [
          'session_id' => '1',
          'message_id' => '1',
          'sequence_number' => 1,
          'injected' => ['api_key' => 'caller-secret'],
        ],
        'stategraph' => [
          'checkpointerType' => 'memory',
          'maxIterations' => 20,
          'metadata' => ['tenant' => 'caller-secret'],
        ],
      ],
    ));
    $directPipelineId = $response->getExecutionId();

    $stored = $this->loadPipeline($directPipelineId)->getExecutionContext();
    $this->assertArrayNotHasKey('playground', $stored, 'A legacy `playground` option is stored under `session`.');
    $this->assertIsArray($stored['session'] ?? NULL);
    $this->assertArrayHasKey('injected', $stored['session'],
      'The caller session option is stored unchecked; only the wire narrows.');
    $this->assertIsArray($stored['stategraph_config'] ?? NULL);
    $this->assertSame(['tenant' => 'caller-secret'], $stored['stategraph_config']['metadata'] ?? NULL,
      'The caller metadata must be in the stamped config, or this test proves nothing.');

    $served = $this->servedContext($directPipelineId);
    $this->assertSame(['session_id' => '1', 'message_id' => '1', 'sequence_number' => 1],
      $this->assertArrayPathArray($served, 'session'));
    $servedConfig = $this->assertArrayPathArray($served, 'stategraph_config');
    $this->assertArrayNotHasKey('metadata', $servedConfig,
      'Caller-supplied stategraph metadata must not be served.');
    $this->assertSame(array_diff_key($stored['stategraph_config'], ['metadata' => TRUE]), $servedConfig,
      'The structural ExecutionConfig fields are served as stamped.');
    $this->assertStringNotContainsString('caller-secret', (string) json_encode($served));
  }

  /**
   * Every key the real launch paths store is classified; none is unlisted.
   *
   * Runs each path that writes the execution context — the launcher on the
   * synchronous-pipeline and StateGraph engines, a HITL pause, a budget
   * pause, a session turn, a direct StateGraph orchestration carrying
   * playground metadata, form/entity/cron trigger launches and a re-run —
   * and asserts every stored key is in PUBLISHED or INTERNAL. It then
   * asserts every listed key (bar the legacy `session_id`, which no current
   * code writes) was actually seen, so the lists cannot carry dead entries
   * that would hide a renamed writer.
   */
  public function testEveryKeyTheLaunchPathsWriteIsClassified(): void {
    $observed = [];

    // Launcher, synchronous pipeline engine.
    $sync = $this->createWorkflow('ctx_sync', $this->chainNodes(), $this->chainEdges(), [
      'type' => OrchestratorHelperInterface::SYNCHRONOUS_PIPELINE,
    ]);
    $syncResult = $this->launchAndWait($sync);
    $this->assertSame(PipelineStatus::Completed->value, $syncResult->status);
    $observed['launcher: synchronous pipeline'] = $syncResult->pipelineId;

    // Launcher, StateGraph engine.
    $stateGraph = $this->createStateGraphWorkflow('ctx_stategraph', $this->chainNodes(), $this->chainEdges());
    $stateGraphResult = $this->launchAndWait($stateGraph);
    $this->assertSame(PipelineStatus::Completed->value, $stateGraphResult->status);
    $observed['launcher: stategraph'] = $stateGraphResult->pipelineId;

    // A HITL (confirmation) pause.
    $hitl = $this->createStateGraphWorkflow('ctx_hitl', [
      $this->loggerNode('src', 'ready'),
      $this->confirmationNode('confirm', 'Proceed?'),
      $this->loggerNode('body', 'approved'),
    ], [
      $this->edge('src', 'message', 'confirm', 'message'),
      $this->edge('confirm', 'True', 'body', 'trigger'),
    ]);
    $observed['stategraph: HITL pause'] = $this->launchAndWait($hitl)->pipelineId;

    // Budget pauses on both engines (a sub-ms time budget is always breached).
    $budgetStateGraph = $this->createStateGraphWorkflow('ctx_budget_sg', $this->chainNodes(), $this->chainEdges(), [
      'timeout' => 0.0001,
    ]);
    $budgetResult = $this->launchAndWait($budgetStateGraph);
    $this->assertSame(PipelineStatus::Paused->value, $budgetResult->status);
    $observed['stategraph: budget pause'] = $budgetResult->pipelineId;

    $budgetSync = $this->createWorkflow('ctx_budget_sync', $this->chainNodes(), $this->chainEdges(), [
      'type' => OrchestratorHelperInterface::SYNCHRONOUS_PIPELINE,
      'timeout' => 0.0001,
    ]);
    $observed['synchronous pipeline: budget pause'] = $this->launchAndWait($budgetSync)->pipelineId;

    // An asynchronous run the worker's chunk pauses on its iteration budget
    // (50), which queues the continuation and records that it did.
    $nodes = [];
    $edges = [];
    for ($i = 1; $i <= 52; $i++) {
      $nodes[] = $this->loggerNode('n' . $i, 'step ' . $i);
      if ($i > 1) {
        $edges[] = $this->edge('n' . ($i - 1), 'trigger', 'n' . $i, 'trigger');
      }
    }
    $chunked = $this->createWorkflow('ctx_budget_async', $nodes, $edges, [
      'type' => OrchestratorHelperInterface::ASYNCHRONOUS,
    ]);
    $chunkedResult = $this->container->get('flowdrop_workflow_executor.launcher')
      ->launch($chunked, [], new LaunchOptions());
    $this->container->get('flowdrop_runtime.asynchronous_orchestrator')
      ->executePipeline($this->loadPipeline($chunkedResult->pipelineId));
    $this->assertSame(PipelineStatus::Paused->value, $this->loadPipeline($chunkedResult->pipelineId)->getStatus());
    $observed['asynchronous: worker budget pause'] = $chunkedResult->pipelineId;

    // A session turn (SessionExecutionService pre-creates the pipeline).
    $chat = $this->createStateGraphWorkflow('ctx_session', [
      $this->node('chat_input.1', 'chat_input', [], ['name' => 'Chat Input', 'category' => 'input']),
      $this->node('chat_output.1', 'chat_output', [], ['name' => 'Chat Output', 'category' => 'output']),
    ], [
      $this->edge('chat_input.1', 'message', 'chat_output.1', 'message'),
    ]);
    $this->declareChatTurn($chat);
    $session = FlowDropSession::create([
      'workflow_id' => $chat->id(),
      'name' => 'Context fixture',
      'status' => SessionStatus::Idle->value,
      'uid' => (int) $this->createUser()->id(),
      'metadata' => '{}',
    ]);
    $session->save();
    $turn = $this->container->get('flowdrop_session.turn_service')
      ->executeTurn((string) $session->id(), 'Hello', new TurnOptions(wait: TRUE));
    $this->assertNotNull($turn->pipelineId, 'The session turn must have created a pipeline.');
    $observed['session turn'] = (string) $turn->pipelineId;

    // StateGraph orchestrate() creating its own pipeline with session
    // metadata (buildPipelineExecutionContext()), passed under the
    // pre-2.7.0 option name: it is stored under `session`.
    $direct = $this->createStateGraphWorkflow('ctx_direct_sg', $this->chainNodes(), $this->chainEdges());
    $response = $this->container->get('flowdrop_stategraph.orchestrator')->orchestrate(new OrchestrationRequest(
      workflowId: (string) $direct->id(),
      pipelineId: '',
      workflow: $this->container->get('flowdrop_trigger.request_builder')->workflowToArray($direct),
      initialData: [],
      options: [
        'playground' => ['session_id' => '1', 'message_id' => '1', 'sequence_number' => 1],
        'stategraph' => ['checkpointerType' => 'memory', 'maxIterations' => 20],
      ],
    ));
    $observed['stategraph: orchestrate() with playground'] = $response->getExecutionId();

    // Trigger launches, one per entry point and engine.
    $observed['trigger: form, synchronous pipeline'] = $this->runTrigger('form', OrchestratorHelperInterface::SYNCHRONOUS_PIPELINE);
    $observed['trigger: entity, stategraph'] = $this->runTrigger('entity', OrchestratorHelperInterface::STATEGRAPH);
    $observed['trigger: cron, asynchronous'] = $this->runTrigger('cron', OrchestratorHelperInterface::ASYNCHRONOUS);

    // A re-run of a terminal pipeline.
    $source = $this->loadPipeline($syncResult->pipelineId);
    $this->assertInstanceOf(FlowDropPipelineInterface::class, $source);
    $rerun = $this->container->get(PipelineRerunService::class)->createRerun($source);
    $observed['re-run'] = (string) $rerun->id();

    $classified = array_merge(ExecutionContextKeys::PUBLISHED, ExecutionContextKeys::INTERNAL);
    $seen = [];
    foreach ($observed as $path => $pipelineId) {
      $keys = array_keys($this->loadPipeline($pipelineId)->getExecutionContext());
      foreach ($keys as $key) {
        $this->assertContains($key, $classified, sprintf(
          'The %s path stores execution-context key "%s", which is in neither ExecutionContextKeys::PUBLISHED nor ::INTERNAL. Decide whether consumers may see it and list it there.',
          $path,
          $key,
        ));
        $seen[$key] = TRUE;
      }
    }

    $this->assertSame(PausedReason::TIME_BUDGET,
      $this->loadPipeline($budgetResult->pipelineId)->getExecutionContext()[PausedReason::CONTEXT_KEY] ?? NULL,
      'The budget-pause path must actually have stamped a paused reason.');

    // `session_id` (0.6.0–1.3.x) and `playground` (before 2.7.0) are legacy
    // spellings no path writes any more; they are listed only so stored
    // pipelines are served as they were.
    foreach (array_diff($classified, ['session_id', 'playground']) as $key) {
      $this->assertArrayHasKey($key, $seen, sprintf(
        'No launch path wrote "%s". Either a path is missing from this test or the key is no longer written and its list entry is stale.',
        $key,
      ));
    }
  }

  /**
   * Fires a trigger through TriggerExecutor and returns the pipeline it made.
   *
   * @param string $kind
   *   One of form, entity, cron.
   * @param string $orchestratorType
   *   The orchestrator the trigger config selects.
   *
   * @return string
   *   The created pipeline id.
   */
  private function runTrigger(string $kind, string $orchestratorType): string {
    $id = 'ctx_trigger_' . $kind;
    $workflow = $this->createWorkflow($id, $this->chainNodes(), $this->chainEdges());
    $eventType = match ($kind) {
      'form' => 'form.submit',
      'entity' => 'entity.insert',
      default => 'cron.run',
    };

    $settings = ['type' => $orchestratorType];
    if ($orchestratorType === OrchestratorHelperInterface::STATEGRAPH) {
      $settings['stategraph'] = [
        'checkpointer_type' => 'memory',
        'max_iterations' => 20,
      ];
    }
    $config = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_trigger_config')
      ->create([
        'id' => $id . '__trigger_1',
        'label' => $id,
        'workflow_id' => $id,
        'node_id' => 'trigger.1',
        'event_type' => $eventType,
        'orchestrator_settings' => $settings,
      ]);
    $this->assertInstanceOf(FlowDropTriggerConfigInterface::class, $config);
    $config->save();

    $executor = $this->container->get('flowdrop_trigger.executor');
    match ($kind) {
      'form' => $executor->executeFormTrigger($config, $eventType, 'user_login_form', ['values' => ['name' => 'someone']], []),
      'entity' => $executor->executeTrigger($config, $eventType, $this->createUser(), ['name' => 'someone'], NULL),
      default => $executor->executeCronTrigger($config, $eventType, [], []),
    };

    // TriggerExecutor swallows failures, so prove the launch happened.
    $ids = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_pipeline')
      ->getQuery()
      ->accessCheck(FALSE)
      ->condition('workflow_id', $id)
      ->execute();
    $this->assertCount(1, $ids, sprintf('The %s trigger must have created exactly one pipeline.', $kind));
    return (string) reset($ids);
  }

  /**
   * Two chained logger nodes: two waves, so budgets have something to stop.
   *
   * @return array<int, array<string, mixed>>
   *   The nodes.
   */
  private function chainNodes(): array {
    return [
      $this->loggerNode('first', 'one'),
      $this->loggerNode('second', 'two'),
    ];
  }

  /**
   * The edge joining chainNodes().
   *
   * @return array<int, array<string, mixed>>
   *   The edges.
   */
  private function chainEdges(): array {
    return [$this->edge('first', 'message', 'second', 'message')];
  }

  /**
   * Fetches a pipeline through the controller and returns the served context.
   *
   * @return array<mixed>
   *   `data.execution_data.context`.
   */
  private function servedContext(string $pipelineId): array {
    $response = $this->controller->getPipeline($pipelineId);
    $this->assertSame(200, $response->getStatusCode());
    $payload = $this->getJsonArray($response);
    $data = $this->assertArrayPathArray($payload, 'data');
    $executionData = $this->assertArrayPathArray($data, 'execution_data');
    $this->assertArrayHasKey('context', $executionData,
      'The context key itself stays: only unlisted keys are removed from it.');
    return $this->assertArrayPathArray($executionData, 'context');
  }

}
