<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_workflow_executor\Unit\Plugin\FlowDropNodeProcessor;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\flowdrop\DTO\ExecutionContextDTO;
use Drupal\flowdrop\DTO\ParameterBag;
use Drupal\flowdrop_interrupt\Entity\FlowDropInterruptInterface;
use Drupal\flowdrop_interrupt\Enum\InterruptType;
use Drupal\flowdrop_interrupt\Exception\InterruptRequiredException;
use Drupal\flowdrop_interrupt\Message\LinkedInterruptMessage;
use Drupal\flowdrop_interrupt\Service\InterruptManagerInterface;
use Drupal\flowdrop_interrupt\Service\InterruptMessageBusInterface;
use Drupal\flowdrop_orchestration\DTO\ResolvedInterruptInterface;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface;
use Drupal\flowdrop_workflow\Service\WorkflowSchemaResolverInterface;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use Drupal\flowdrop_workflow_executor\DTO\WorkflowExecutionResult;
use Drupal\flowdrop_workflow_executor\Enum\WorkflowExecutionMode;
use Drupal\flowdrop_workflow_executor\Message\PipelineCompletionSentinelMessage;
use Drupal\flowdrop_workflow_executor\Plugin\FlowDropNodeProcessor\WorkflowNode;
use Drupal\flowdrop_workflow_executor\Service\WorkflowExecutionServiceInterface;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Prophecy\Prophecy\ObjectProphecy;

/**
 * Tests WorkflowNode's composition semantics: launch, mapping, and pausing.
 *
 * This node runs a nested workflow from inside a workflow, so the branches
 * under test are the ones that decide whether the nested run is launched at
 * all (idempotency reuse, execution mode), how the parent's named inputs are
 * mapped in and the sub's node-keyed outputs are mapped back out, and what
 * happens when the sub-workflow is missing, fails, or pauses mid-flight.
 *
 * @group flowdrop_workflow_executor
 */
#[Group('flowdrop_workflow_executor')]
#[CoversClass(WorkflowNode::class)]
class WorkflowNodeProcessTest extends UnitTestCase {

  use ProphecyTrait;

  /**
   * The execution service double.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\flowdrop_workflow_executor\Service\WorkflowExecutionServiceInterface>
   */
  private ObjectProphecy $executionService;

  /**
   * The schema resolver double.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\flowdrop_workflow\Service\WorkflowSchemaResolverInterface>
   */
  private ObjectProphecy $schemaResolver;

  /**
   * The interrupt message bus double.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\flowdrop_interrupt\Service\InterruptMessageBusInterface>
   */
  private ObjectProphecy $messageBus;

  /**
   * The interrupt manager double.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\flowdrop_interrupt\Service\InterruptManagerInterface>
   */
  private ObjectProphecy $interruptManager;

  /**
   * The workflow-storage double the entity type manager hands out.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\Core\Entity\EntityStorageInterface>
   */
  private ObjectProphecy $workflowStorage;

  /**
   * The pipeline-storage double the entity type manager hands out.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\Core\Entity\EntityStorageInterface>
   */
  private ObjectProphecy $pipelineStorage;

  /**
   * The entity type manager double.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\Core\Entity\EntityTypeManagerInterface>
   */
  private ObjectProphecy $entityTypeManager;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->executionService = $this->prophesize(WorkflowExecutionServiceInterface::class);
    $this->schemaResolver = $this->prophesize(WorkflowSchemaResolverInterface::class);
    $this->messageBus = $this->prophesize(InterruptMessageBusInterface::class);
    $this->interruptManager = $this->prophesize(InterruptManagerInterface::class);
    $this->interruptManager->getPendingInterruptsForPipeline(Argument::any())->willReturn([]);

    $this->workflowStorage = $this->prophesize(EntityStorageInterface::class);
    $this->workflowStorage->load(Argument::any())->willReturn(NULL);
    $this->pipelineStorage = $this->prophesize(EntityStorageInterface::class);
    $this->pipelineStorage->load(Argument::any())->willReturn(NULL);

    $this->entityTypeManager = $this->prophesize(EntityTypeManagerInterface::class);
    $this->entityTypeManager->getStorage('flowdrop_workflow')
      ->willReturn($this->workflowStorage->reveal());
    $this->entityTypeManager->getStorage('flowdrop_pipeline')
      ->willReturn($this->pipelineStorage->reveal());
  }

  /**
   * Builds the node under test.
   *
   * @param array<string, mixed> $definition
   *   The derivative plugin definition.
   * @param bool $withInterruptModule
   *   Whether the optional flowdrop_interrupt services are injected.
   * @param \Drupal\Core\Config\ConfigFactoryInterface|null $configFactory
   *   The config factory, for the session-sharing site default.
   */
  private function makeNode(array $definition = ['workflow_id' => 'sub_flow'], bool $withInterruptModule = TRUE, ?ConfigFactoryInterface $configFactory = NULL): WorkflowNode {
    return new WorkflowNode(
      [],
      'flowdrop_workflow:sub_flow',
      $definition,
      $this->entityTypeManager->reveal(),
      $this->executionService->reveal(),
      $this->schemaResolver->reveal(),
      $withInterruptModule ? $this->interruptManager->reveal() : NULL,
      $withInterruptModule ? $this->messageBus->reveal() : NULL,
      $configFactory,
    );
  }

  /**
   * Registers a target sub-workflow on the workflow storage double.
   *
   * @param array<int, mixed> $inputPorts
   *   The workflow's declared input ports. Deliberately loose: one case feeds
   *   a malformed entry to prove the port loop skips it.
   * @param array<string, mixed>|null $parameterSchema
   *   The workflow's declared parameter schema.
   * @param array<string, mixed>|null $outputSchema
   *   The workflow's declared output schema.
   *
   * @return \Prophecy\Prophecy\ObjectProphecy<\Drupal\flowdrop_workflow\WorkflowDefinitionInterface>
   *   The workflow double.
   */
  private function registerWorkflow(
    array $inputPorts = [],
    ?array $parameterSchema = NULL,
    ?array $outputSchema = NULL,
  ): ObjectProphecy {
    $workflow = $this->prophesize(WorkflowDefinitionInterface::class);
    $workflow->id()->willReturn('sub_flow');
    $workflow->getInputPorts()->willReturn($inputPorts);
    $workflow->getParameterSchema()->willReturn($parameterSchema);
    $workflow->getOutputSchema()->willReturn($outputSchema);
    $this->workflowStorage->load('sub_flow')->willReturn($workflow->reveal());
    return $workflow;
  }

  /**
   * Builds an execution context for the node.
   */
  private function executionContext(string $pipelineId = 'parent_pipe', string $nodeId = 'workflow.1'): ExecutionContextDTO {
    return ExecutionContextDTO::fromArray([
      'node_id' => $nodeId,
      'workflow_id' => 'parent_flow',
      'pipeline_id' => $pipelineId,
      'metadata' => ['node_id' => $nodeId],
    ]);
  }

  /**
   * A dispatched interrupt double whose uuid() answers.
   *
   * @return \Drupal\flowdrop_interrupt\Entity\FlowDropInterruptInterface
   *   The revealed interrupt.
   */
  private function dispatchedInterrupt(string $uuid): FlowDropInterruptInterface {
    $interrupt = $this->prophesize(FlowDropInterruptInterface::class);
    $interrupt->uuid()->willReturn($uuid);
    return $interrupt->reveal();
  }

  /**
   * A missing target workflow fails the node down the error-edge channel.
   *
   * The plugin definition names a workflow that no longer exists (deleted
   * after the derivative was cached). Composition cannot proceed, and the
   * failure must be a \RuntimeException so the runtime converts it into an
   * error Output rather than failing the whole run.
   *
   * Covers spec-registry: ERR-1 (node error semantics).
   */
  public function testProcessThrowsRuntimeExceptionWhenTargetWorkflowMissing(): void {
    $node = $this->makeNode();
    $this->executionService->execute(Argument::cetera())->shouldNotBeCalled();

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('WorkflowNode: target workflow not found for plugin flowdrop_workflow:sub_flow');
    $node->process(new ParameterBag([]));
  }

  /**
   * A definition carrying no workflow_id resolves to no workflow at all.
   *
   * Covers spec-registry: ERR-1 (node error semantics).
   */
  public function testProcessThrowsWhenDefinitionCarriesNoWorkflowId(): void {
    $node = $this->makeNode([]);

    $this->expectException(\RuntimeException::class);
    $node->process(new ParameterBag([]));
  }

  /**
   * The happy path: named inputs map in, node-keyed outputs map back out.
   *
   * Only the parameters matching the sub-workflow's declared input ports are
   * forwarded — an unrelated parameter present on the bag must not leak into
   * the nested run's initial data. On the way back, the sub's node-keyed
   * results are translated to its declared output-port names so the parent's
   * downstream nodes see the public contract, not the sub's internal ids.
   */
  public function testProcessMapsDeclaredInputsInAndDeclaredOutputsBack(): void {
    $this->registerWorkflow([
      ['name' => 'topic', 'node_id' => 'chat_input.1', 'port' => 'message'],
      ['name' => 'tone', 'node_id' => 'chat_input.2', 'port' => 'message'],
      // A malformed (non-array) port entry is skipped, not fatal.
      'not-a-port',
    ]);

    $this->schemaResolver
      ->resolveInputs(Argument::type(WorkflowDefinitionInterface::class), ['topic' => 'otters'])
      ->willReturn(['chat_input.1' => ['message' => 'otters']])
      ->shouldBeCalled();

    $this->executionService->execute(
      Argument::type(WorkflowDefinitionInterface::class),
      ['chat_input.1' => ['message' => 'otters']],
      WorkflowExecutionMode::Job,
      300,
      2000,
      Argument::type('array'),
      NULL,
    )->willReturn(WorkflowExecutionResult::success(
      sessionId: 'sess_1',
      outputs: ['text_output.3' => ['text' => 'done'], 'scalar_junk' => 'ignored'],
      pipelineId: 'sub_pipe',
    ))->shouldBeCalled();

    $this->schemaResolver
      ->extractOutputs(Argument::type(WorkflowDefinitionInterface::class), ['text_output.3' => ['text' => 'done']])
      ->willReturn(['result' => 'done'])
      ->shouldBeCalled();

    $node = $this->makeNode();
    // 'tone' is declared but absent from the bag; 'unrelated' is present but
    // undeclared. Neither may reach the nested run.
    $outputs = $node->process(new ParameterBag(['topic' => 'otters', 'unrelated' => 'nope']));

    $this->assertSame(['result' => 'done'], $outputs);
  }

  /**
   * A failed sub-workflow surfaces as a \RuntimeException naming the sub.
   *
   * Covers spec-registry: ERR-1 (node error semantics).
   */
  public function testProcessThrowsWhenSubWorkflowFails(): void {
    $this->registerWorkflow();
    $this->schemaResolver->resolveInputs(Argument::cetera())->willReturn([]);
    $this->executionService->execute(Argument::cetera())
      ->willReturn(WorkflowExecutionResult::failure('boom', 'sess_1'));

    $node = $this->makeNode();

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('Sub-workflow sub_flow failed: boom');
    $node->process(new ParameterBag([]));
  }

  /**
   * A sub-workflow that ran out of wait time is refused, not reported clean.
   *
   * The synchronous wait gives up after its timeout with a result that is
   * neither Failed nor Paused; delivering it as a completed run would hand
   * downstream nodes empty outputs as though the sub had finished.
   *
   * Covers spec-registry: ERR-1 (node error semantics).
   */
  public function testProcessThrowsWhenSubWorkflowDidNotComplete(): void {
    $this->registerWorkflow();
    $this->schemaResolver->resolveInputs(Argument::cetera())->willReturn([]);
    $this->schemaResolver->extractOutputs(Argument::cetera())->shouldNotBeCalled();
    $this->executionService->execute(Argument::cetera())
      ->willReturn(WorkflowExecutionResult::timeout('sess_1'));

    $node = $this->makeNode();

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('Sub-workflow sub_flow did not complete successfully (status: timeout)');
    $node->process(new ParameterBag([]));
  }

  /**
   * A sub-workflow that pauses mid-sync bubbles the pause up to the parent.
   *
   * The sub hit a human-in-the-loop interrupt. Rather than spin-polling to a
   * timeout or reporting success on stale outputs, the node raises a sentinel
   * on the sub-pipeline plus a WorkflowExecution interrupt linked to it, and
   * pauses the parent with the same machinery the async path uses.
   *
   * Covers spec-registry: INT-1 (pausing for a human).
   */
  public function testPausedSubWorkflowRaisesLinkedInterruptForTheSubPipeline(): void {
    $this->registerWorkflow();
    $this->schemaResolver->resolveInputs(Argument::cetera())->willReturn([]);
    $this->executionService->execute(Argument::cetera())
      ->willReturn(WorkflowExecutionResult::paused('sess_1', 'sub_pipe'));

    $this->messageBus->dispatch(
      Argument::that(static fn ($message): bool =>
        $message instanceof PipelineCompletionSentinelMessage
        && $message->subPipelineId === 'sub_pipe'),
      Argument::any(),
    )->willReturn($this->dispatchedInterrupt('sentinel-uuid'))->shouldBeCalledOnce();

    $linked = $this->dispatchedInterrupt('parent-uuid');
    $this->messageBus->dispatch(
      Argument::that(static fn ($message): bool =>
        $message instanceof LinkedInterruptMessage
        && $message->linkedInterruptId === 'sentinel-uuid'
        && $message->type === InterruptType::WorkflowExecution),
      Argument::any(),
    )->willReturn($linked)->shouldBeCalledOnce();

    $node = $this->makeNode();
    $node->setExecutionContext($this->executionContext());

    try {
      $node->process(new ParameterBag([]));
      $this->fail('Expected the paused sub-workflow to interrupt the parent.');
    }
    catch (InterruptRequiredException $exception) {
      $this->assertSame($linked, $exception->payload);
      $this->assertSame('Sub-workflow paused, awaiting completion', $exception->getMessage());
      $context = $exception->executionContext;
      $this->assertSame('sub_pipe', $context['sub_pipeline_id']);
      $this->assertSame('sess_1', $context['sub_session_id']);
      $this->assertSame('sub_flow', $context['target_workflow_id']);
      $this->assertSame('parent_flow', $context['workflow_id']);
      $this->assertSame('parent_pipe', $context['pipeline_id']);
    }
  }

  /**
   * Without flowdrop_interrupt there is nothing to pause the parent with.
   *
   * Silently continuing would report the sub's (absent) outputs as final.
   *
   * Covers spec-registry: ERR-1 (node error semantics).
   */
  public function testPausedSubWorkflowWithoutInterruptModuleThrows(): void {
    $this->registerWorkflow();
    $this->schemaResolver->resolveInputs(Argument::cetera())->willReturn([]);
    $this->executionService->execute(Argument::cetera())
      ->willReturn(WorkflowExecutionResult::paused('sess_1', 'sub_pipe'));

    $node = $this->makeNode(withInterruptModule: FALSE);

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('not available to bubble the pause up to the parent');
    $node->process(new ParameterBag([]));
  }

  /**
   * A pause with no sub-pipeline id has nothing for the sentinel to match on.
   *
   * Covers spec-registry: ERR-1 (node error semantics).
   */
  public function testPausedSubWorkflowWithoutPipelineIdThrows(): void {
    $this->registerWorkflow();
    $this->schemaResolver->resolveInputs(Argument::cetera())->willReturn([]);
    $this->executionService->execute(Argument::cetera())
      ->willReturn(WorkflowExecutionResult::paused('sess_1'));
    $this->messageBus->dispatch(Argument::cetera())->shouldNotBeCalled();

    $node = $this->makeNode();

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('Sub-workflow sub_flow paused but did not report its pipeline id.');
    $node->process(new ParameterBag([]));
  }

  /**
   * The parent's session, hierarchy and root are read off the parent pipeline.
   *
   * The sub-pipeline must share the parent's playground session (so the sub's
   * messages and HITL prompts land in the parent's stream) and must inherit
   * the parent's root, or the run tree is broken from the sub down.
   */
  public function testProcessPlumbsParentPipelineIdentityIntoTheChildContext(): void {
    $this->registerWorkflow();
    $this->schemaResolver->resolveInputs(Argument::cetera())->willReturn([]);
    $this->schemaResolver->extractOutputs(Argument::cetera())->willReturn([]);

    $parentPipeline = $this->prophesize(FlowDropPipelineInterface::class);
    $parentPipeline->getSessionId()->willReturn('parent_session');
    $parentPipeline->getExecutionContext()->willReturn([
      'playground' => ['hierarchy' => ['root', 'parent'], 'message_id' => 42],
    ]);
    $parentPipeline->getRootPipelineId()->willReturn('root_pipe');
    $this->pipelineStorage->load('parent_pipe')->willReturn($parentPipeline->reveal());

    $captured = NULL;
    $this->executionService->execute(
      Argument::cetera(),
    )->will(function (array $args) use (&$captured): WorkflowExecutionResult {
      $captured = $args[5];
      return WorkflowExecutionResult::success('sess_1');
    });

    $node = $this->makeNode();
    $node->setExecutionContext($this->executionContext());
    $node->process(new ParameterBag([]));

    $this->assertIsArray($captured);
    $this->assertSame('parent_pipe', $captured['parent_pipeline_id']);
    $this->assertSame('parent_session', $captured['session_id']);
    $this->assertSame(['root', 'parent'], $captured['hierarchy']);
    $this->assertSame('root_pipe', $captured['root_pipeline_id']);
    // The turn the child belongs to: the person's message the parent answers.
    $this->assertSame('42', $captured['message_id']);
    // No node config, no site setting: the child shares, as it always did.
    $this->assertTrue($captured['share_session']);
  }

  /**
   * Whether the child shares the parent's session: config, then site default.
   *
   * A wired or configured `shareSession` wins; a value the bag only defaulted
   * follows the site default, read at run time; a supplied non-boolean is
   * refused rather than guessed.
   *
   * Covers spec-registry: MAN-25.
   *
   * @param bool|null $siteDefault
   *   The stored site default, or NULL for no config factory at all.
   * @param array<string, mixed> $params
   *   The node's resolved parameters.
   * @param array<string, string> $sources
   *   The winning tier per parameter.
   * @param bool $expected
   *   The share flag handed to the execution service.
   */
  #[DataProvider('shareSessionCases')]
  public function testShareSessionFollowsConfigThenTheSiteDefault(?bool $siteDefault, array $params, array $sources, bool $expected): void {
    $this->registerWorkflow();
    $this->schemaResolver->resolveInputs(Argument::cetera())->willReturn([]);
    $this->schemaResolver->extractOutputs(Argument::cetera())->willReturn([]);

    $captured = NULL;
    $this->executionService->execute(Argument::cetera())
      ->will(function (array $args) use (&$captured): WorkflowExecutionResult {
        $captured = $args[5];
        return WorkflowExecutionResult::success('sess_1');
      });

    $node = $this->makeNode(configFactory: $siteDefault === NULL ? NULL : $this->getConfigFactoryStub([
      'flowdrop_workflow_executor.settings' => ['sub_workflow_share_session' => $siteDefault],
    ]));
    $node->setExecutionContext($this->executionContext());
    $node->process(new ParameterBag($params, [], $sources));

    $this->assertIsArray($captured);
    $this->assertSame($expected, $captured['share_session']);
  }

  /**
   * Cases for testShareSessionFollowsConfigThenTheSiteDefault().
   *
   * @return array<string, array{0: bool|null, 1: array<string, mixed>, 2: array<string, string>, 3: bool}>
   *   The cases.
   */
  public static function shareSessionCases(): array {
    return [
      'nothing anywhere shares' => [NULL, [], [], TRUE],
      'site default off' => [FALSE, [], [], FALSE],
      'a defaulted value follows the site' => [FALSE, ['shareSession' => TRUE], ['shareSession' => 'default'], FALSE],
      'configured off beats the site' => [TRUE, ['shareSession' => FALSE], ['shareSession' => 'config'], FALSE],
      'wired on beats the site' => [FALSE, ['shareSession' => TRUE], ['shareSession' => 'runtime'], TRUE],
      'unresolved NULL follows the site' => [FALSE, ['shareSession' => NULL], ['shareSession' => 'default'], FALSE],
    ];
  }

  /**
   * A supplied `shareSession` that is not a boolean is refused.
   */
  public function testShareSessionRefusesNonBooleanValues(): void {
    $this->registerWorkflow();
    $this->schemaResolver->resolveInputs(Argument::cetera())->willReturn([]);
    $this->executionService->execute(Argument::cetera())->shouldNotBeCalled();

    $node = $this->makeNode();
    $node->setExecutionContext($this->executionContext());
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('shareSession must be a boolean');
    $node->process(new ParameterBag(['shareSession' => 'yes'], [], ['shareSession' => 'config']));
  }

  /**
   * A parent with no stored root roots the sub at the parent itself.
   *
   * Defensive: a sub-pipeline must never inherit a NULL root, or the whole
   * subtree detaches from the run it belongs to.
   */
  public function testProcessFallsBackToTheParentIdWhenTheParentHasNoRoot(): void {
    $this->registerWorkflow();
    $this->schemaResolver->resolveInputs(Argument::cetera())->willReturn([]);
    $this->schemaResolver->extractOutputs(Argument::cetera())->willReturn([]);

    $parentPipeline = $this->prophesize(FlowDropPipelineInterface::class);
    $parentPipeline->getSessionId()->willReturn(NULL);
    $parentPipeline->getExecutionContext()->willReturn([]);
    $parentPipeline->getRootPipelineId()->willReturn(NULL);
    $this->pipelineStorage->load('parent_pipe')->willReturn($parentPipeline->reveal());

    $captured = NULL;
    $this->executionService->execute(Argument::cetera())
      ->will(function (array $args) use (&$captured): WorkflowExecutionResult {
        $captured = $args[5];
        return WorkflowExecutionResult::success('sess_1');
      });

    $node = $this->makeNode();
    $node->setExecutionContext($this->executionContext());
    $node->process(new ParameterBag([]));

    $this->assertIsArray($captured);
    $this->assertSame('parent_pipe', $captured['root_pipeline_id']);
    $this->assertArrayNotHasKey('session_id', $captured);
    $this->assertArrayNotHasKey('hierarchy', $captured);
  }

  /**
   * A parent context already carrying the identity keys is not re-derived.
   *
   * The caller-supplied chain wins, and no pipeline is loaded to second-guess
   * it — the recursion guard depends on the chain arriving intact.
   */
  public function testProcessKeepsAnAlreadyPopulatedParentContext(): void {
    $this->registerWorkflow();
    $this->schemaResolver->resolveInputs(Argument::cetera())->willReturn([]);
    $this->schemaResolver->extractOutputs(Argument::cetera())->willReturn([]);
    $this->pipelineStorage->load(Argument::any())->shouldNotBeCalled();

    $captured = NULL;
    $this->executionService->execute(Argument::cetera())
      ->will(function (array $args) use (&$captured): WorkflowExecutionResult {
        $captured = $args[5];
        return WorkflowExecutionResult::success('sess_1');
      });

    $node = $this->makeNode();
    $node->setExecutionContext($this->executionContext());
    $node->process(new ParameterBag([
      '__session_metadata' => [
        'workflow_executor_parent_context' => [
          'session_id' => 'given_session',
          'hierarchy' => ['a'],
          'parent_pipeline_id' => 'given_parent',
          'root_pipeline_id' => 'given_root',
          'message_id' => '7',
        ],
      ],
    ]));

    $this->assertIsArray($captured);
    $this->assertSame('given_session', $captured['session_id']);
    $this->assertSame('7', $captured['message_id']);
    $this->assertSame('given_parent', $captured['parent_pipeline_id']);
    $this->assertSame('given_root', $captured['root_pipeline_id']);
  }

  /**
   * Async mode dispatches the sub and pauses the parent on a sentinel.
   *
   * Async dispatch reports a session but no pipeline yet (the queue worker
   * creates it later), so the sentinel targets the session id — losing that
   * fallback would leave the parent waiting on a sentinel nothing resolves.
   */
  public function testAsyncModeDispatchesAndPausesOnSentinel(): void {
    $this->registerWorkflow();
    $this->schemaResolver->resolveInputs(Argument::cetera())->willReturn([]);

    $this->executionService->execute(
      Argument::type(WorkflowDefinitionInterface::class),
      Argument::type('array'),
      WorkflowExecutionMode::JobAsync,
      300,
      2000,
      Argument::type('array'),
      NULL,
    )->willReturn(WorkflowExecutionResult::pending('sess_async'))->shouldBeCalledOnce();

    $this->messageBus->dispatch(
      Argument::that(static fn ($message): bool =>
        $message instanceof PipelineCompletionSentinelMessage
        && $message->subPipelineId === 'sess_async'),
      Argument::any(),
    )->willReturn($this->dispatchedInterrupt('sentinel-uuid'))->shouldBeCalledOnce();

    $linked = $this->dispatchedInterrupt('parent-uuid');
    $this->messageBus->dispatch(
      Argument::that(static fn ($message): bool => $message instanceof LinkedInterruptMessage),
      Argument::any(),
    )->willReturn($linked)->shouldBeCalledOnce();

    $node = $this->makeNode();
    $node->setExecutionContext($this->executionContext());

    try {
      $node->process(new ParameterBag(['executionMode' => 'job_async']));
      $this->fail('Expected the async dispatch to interrupt the parent.');
    }
    catch (InterruptRequiredException $exception) {
      $this->assertSame($linked, $exception->payload);
      $this->assertSame('Sub-workflow dispatched, awaiting completion', $exception->getMessage());
      $this->assertSame('sess_async', $exception->executionContext['sub_pipeline_id']);
    }
  }

  /**
   * A queue retry reuses the pending dispatch instead of spawning a second.
   *
   * If the orchestrator had not yet persisted the previous attempt's
   * interrupt id, re-entering would otherwise start a duplicate sub-pipeline
   * — the composition equivalent of running the nested workflow twice.
   */
  public function testAsyncDispatchReusesAnAlreadyPendingInterruptForThisNode(): void {
    $this->registerWorkflow();
    $this->schemaResolver->resolveInputs(Argument::cetera())->willReturn([]);

    $unrelatedType = $this->prophesize(FlowDropInterruptInterface::class);
    $unrelatedType->getType()->willReturn(InterruptType::PipelineCompletion);
    $unrelatedType->getNodeId()->willReturn('workflow.1');

    $otherNode = $this->prophesize(FlowDropInterruptInterface::class);
    $otherNode->getType()->willReturn(InterruptType::WorkflowExecution);
    $otherNode->getNodeId()->willReturn('workflow.2');

    $mine = $this->prophesize(FlowDropInterruptInterface::class);
    $mine->getType()->willReturn(InterruptType::WorkflowExecution);
    $mine->getNodeId()->willReturn('workflow.1');

    $this->interruptManager->getPendingInterruptsForPipeline('parent_pipe')->willReturn([
      $unrelatedType->reveal(),
      $otherNode->reveal(),
      $mine->reveal(),
    ]);

    $this->executionService->execute(Argument::cetera())->shouldNotBeCalled();
    $this->messageBus->dispatch(Argument::cetera())->shouldNotBeCalled();

    $node = $this->makeNode();
    $node->setExecutionContext($this->executionContext());

    try {
      $node->process(new ParameterBag(['executionMode' => 'job_async']));
      $this->fail('Expected the pending dispatch to be re-propagated.');
    }
    catch (InterruptRequiredException $exception) {
      $this->assertSame($mine->reveal(), $exception->payload);
      $this->assertSame(
        'Sub-workflow dispatch already pending — reusing existing interrupt.',
        $exception->getMessage(),
      );
    }
  }

  /**
   * A failed async dispatch fails the node rather than pausing forever.
   *
   * Covers spec-registry: ERR-1 (node error semantics).
   */
  public function testAsyncDispatchFailureThrows(): void {
    $this->registerWorkflow();
    $this->schemaResolver->resolveInputs(Argument::cetera())->willReturn([]);
    $this->executionService->execute(Argument::cetera())
      ->willReturn(WorkflowExecutionResult::failure('queue down'));
    $this->messageBus->dispatch(Argument::cetera())->shouldNotBeCalled();

    $node = $this->makeNode();
    $node->setExecutionContext($this->executionContext());

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('Sub-workflow sub_flow async dispatch failed: queue down');
    $node->process(new ParameterBag(['executionMode' => 'job_async']));
  }

  /**
   * An async dispatch with no session id has no sentinel target.
   *
   * Covers spec-registry: ERR-1 (node error semantics).
   */
  public function testAsyncDispatchWithoutSessionIdThrows(): void {
    $this->registerWorkflow();
    $this->schemaResolver->resolveInputs(Argument::cetera())->willReturn([]);
    $this->executionService->execute(Argument::cetera())
      ->willReturn(WorkflowExecutionResult::pending(''));
    $this->messageBus->dispatch(Argument::cetera())->shouldNotBeCalled();

    $node = $this->makeNode();
    $node->setExecutionContext($this->executionContext());

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('Sub-workflow dispatch returned empty session ID.');
    $node->process(new ParameterBag(['executionMode' => 'job_async']));
  }

  /**
   * Async mode without the interrupt module takes the error edge.
   *
   * This used to fall back to the synchronous path, on the reasoning that no
   * pause primitive was available so the nested run may as well happen inline.
   * That is the fallback the sibling test below refuses for an unknown mode,
   * and for the same reason: async decides that the parent does NOT wait for
   * the child, so running the child inline and returning its outputs is a
   * different execution than the one requested — and it reports success, so
   * nobody finds out. A missing module is a deployment problem to fix, not a
   * mode to substitute. The paused-sync path already refused on these grounds.
   *
   * spec-registry: ERR-1
   */
  public function testAsyncModeWithoutTheInterruptModuleThrows(): void {
    $this->registerWorkflow();
    $this->schemaResolver->resolveInputs(Argument::cetera())->willReturn([]);
    $this->schemaResolver->extractOutputs(Argument::cetera())->willReturn(['ok' => TRUE]);

    $this->executionService->execute(Argument::cetera())->shouldNotBeCalled();

    $node = $this->makeNode(withInterruptModule: FALSE);

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessageMatches('/flowdrop_interrupt/');
    $node->process(new ParameterBag(['executionMode' => 'job_async']));
  }

  /**
   * A mode this node cannot support takes the error edge too.
   *
   * WorkflowExecutionMode is shared with WorkflowExecutor, which implements
   * `job_fire_forget`; WorkflowNode structurally cannot. A parent that never
   * learns the outcome has nothing to put in the sub-workflow's declared
   * output ports, and suppressing those ports needs a config-time decision
   * while `executionMode` is connectable — so it cannot be a value of this
   * property at all (see WorkflowNode::SUPPORTED_MODES).
   *
   * It is no longer published in the declared enum, so the resolver rejects it
   * first; this covers the paths that bypass the resolver and pins the same
   * outcome. It used to fall through to the synchronous branch and report
   * success for a run nobody dispatched.
   *
   * spec-registry: ERR-1
   */
  public function testUnsupportedExecutionModeThrowsRuntimeException(): void {
    $this->registerWorkflow();
    $this->schemaResolver->resolveInputs(Argument::cetera())->willReturn([]);
    $this->schemaResolver->extractOutputs(Argument::cetera())->willReturn([]);

    $this->executionService->execute(Argument::cetera())->shouldNotBeCalled();

    $node = $this->makeNode();

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessageMatches('/job_fire_forget/');
    $node->process(new ParameterBag(['executionMode' => 'job_fire_forget']));
  }

  /**
   * An unrecognised execution mode takes the error edge, not a silent default.
   *
   * This used to fall back to Job. The fallback was invisible in practice
   * because __execution_mode__ was undeclared and therefore always stripped
   * by ParameterResolver — but once declared, the fallback would have become
   * reachable and would silently run the sub-workflow synchronously for an
   * author who asked for async, reporting success. The mode decides whether
   * the parent waits, so it is not a value worth guessing at.
   *
   * ParameterResolver rejects an unknown value first, via the declared enum;
   * this covers the resolver-bypassing paths and pins the same outcome.
   *
   * spec-registry: ERR-1
   */
  public function testUnknownExecutionModeThrowsRuntimeException(): void {
    $this->registerWorkflow();
    $this->schemaResolver->resolveInputs(Argument::cetera())->willReturn([]);
    $this->schemaResolver->extractOutputs(Argument::cetera())->willReturn([]);

    $this->executionService->execute(Argument::cetera())->shouldNotBeCalled();

    $node = $this->makeNode();

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessageMatches('/not_a_mode/');
    $node->process(new ParameterBag(['executionMode' => 'not_a_mode']));
  }

  /**
   * The async mode is declared, so the resolver forwards it to the node.
   *
   * The regression guard for the gap this fixes: the reserved name has to
   * appear in getParameterSchema() or ParameterResolver strips it and
   * JobAsync becomes unreachable — which is exactly what happened between
   * c8cdc4c2 and this change. Asserting on the declaration is what makes the
   * six ParameterBag-injecting tests in this file mean something, since they
   * build a bag the resolver would otherwise never produce.
   */
  public function testExecutionModeIsDeclaredSoTheResolverForwardsIt(): void {
    $this->registerWorkflow();

    $schema = $this->makeNode()->getParameterSchema();

    $this->assertArrayHasKey('properties', $schema);
    $this->assertIsArray($schema['properties']);
    $this->assertArrayHasKey(
      'executionMode',
      $schema['properties'],
      'An undeclared executionMode is stripped by ParameterResolver, making JobAsync unreachable.',
    );

    $declared = $schema['properties']['executionMode'];
    $this->assertIsArray($declared);
    // enum, not oneOf: ParameterResolver's validator only enforces enum.
    $this->assertArrayHasKey('enum', $declared);
    // Exactly the modes this node can support. WorkflowExecutionMode is shared
    // with WorkflowExecutor, which implements `job_fire_forget`; offering it
    // here put a mode in the dropdown that ran the sub-workflow synchronously
    // and reported success. It is not a gap to close on this plugin — a
    // detached run has no outputs to deliver, so it needs its own derivative
    // rather than a value on a connectable property.
    $this->assertSame(
      ['job', 'job_async'],
      $declared['enum'],
      'The published modes must be exactly the modes this node implements.',
    );
    $this->assertArrayHasKey('default', $declared);
    $this->assertSame(WorkflowExecutionMode::Job->value, $declared['default']);
  }

  /**
   * Resume returns the sub's outputs translated to its declared port names.
   *
   * The cascade subscriber stores the sub-pipeline's node-keyed outputs on
   * the interrupt; downstream nodes must see the same public contract they
   * would have seen had the sub run synchronously to completion.
   */
  public function testResumeTranslatesCachedOutputsToDeclaredPorts(): void {
    $this->registerWorkflow();
    $this->schemaResolver
      ->extractOutputs(Argument::type(WorkflowDefinitionInterface::class), ['text_output.3' => ['text' => 'hi']])
      ->willReturn(['response' => 'hi'])
      ->shouldBeCalled();

    $interrupt = $this->prophesize(ResolvedInterruptInterface::class);
    $interrupt->getResponseData()->willReturn([
      'outputs' => ['text_output.3' => ['text' => 'hi'], 'junk' => 'skipped'],
    ]);

    $node = $this->makeNode();
    $this->assertSame(['response' => 'hi'], $node->resume($interrupt->reveal(), new ParameterBag([])));
  }

  /**
   * With no loadable workflow, resume passes the raw node-keyed outputs on.
   */
  public function testResumeFallsBackToRawOutputsWhenTheWorkflowIsGone(): void {
    $interrupt = $this->prophesize(ResolvedInterruptInterface::class);
    $interrupt->getResponseData()->willReturn(['outputs' => ['text_output.3' => ['text' => 'hi']]]);

    $node = $this->makeNode();
    $this->assertSame(
      ['text_output.3' => ['text' => 'hi']],
      $node->resume($interrupt->reveal(), new ParameterBag([])),
    );
  }

  /**
   * A cancelled or output-less sub resumes as an empty branch.
   *
   * Downstream gateways then see "no inputs from this branch" instead of a
   * fabricated result.
   *
   * Covers spec-registry: ORC-15 (resume with no payload).
   */
  public function testResumeReturnsEmptyForMissingOrNonArrayResponses(): void {
    $node = $this->makeNode();
    $params = new ParameterBag([]);

    $nonArray = $this->prophesize(ResolvedInterruptInterface::class);
    $nonArray->getResponseData()->willReturn('cancelled');
    $this->assertSame([], $node->resume($nonArray->reveal(), $params));

    $noOutputs = $this->prophesize(ResolvedInterruptInterface::class);
    $noOutputs->getResponseData()->willReturn(['status' => 'cancelled']);
    $this->assertSame([], $node->resume($noOutputs->reveal(), $params));

    $scalarOutputs = $this->prophesize(ResolvedInterruptInterface::class);
    $scalarOutputs->getResponseData()->willReturn(['outputs' => 'nope']);
    $this->assertSame([], $node->resume($scalarOutputs->reveal(), $params));
  }

  /**
   * The parameter schema is the sub-workflow's, plus the resume marker.
   *
   * `__interrupt_id__` must be declared or the runtime's parameter resolver
   * strips it on resume, and the node re-dispatches the sub-workflow instead
   * of returning its cached outputs.
   *
   * Covers spec-registry: INT-4 (the interrupt id port).
   */
  public function testParameterSchemaMirrorsTheSubWorkflowAndDeclaresTheResumeMarker(): void {
    $this->registerWorkflow(parameterSchema: [
      'type' => 'object',
      'properties' => [
        'topic' => ['type' => 'string'],
        // A malformed property entry is dropped by the structural pass.
        'broken' => 'not-an-array',
      ],
    ]);

    $schema = $this->makeNode()->getParameterSchema();

    $this->assertSame('object', $schema['type'] ?? NULL);
    $this->assertIsArray($schema['properties']);
    $this->assertSame(
      ['topic', '__interrupt_id__', 'executionMode', 'shareSession'],
      array_keys($schema['properties']),
    );
    // The share flag's declared default is the site default (TRUE with no
    // settings, as shipped), so a form shows what an unconfigured node does.
    $this->assertSame('boolean', $schema['properties']['shareSession']['type'] ?? NULL);
    $this->assertTrue($schema['properties']['shareSession']['default'] ?? NULL);
    $siteOff = $this->makeNode(configFactory: $this->getConfigFactoryStub([
      'flowdrop_workflow_executor.settings' => ['sub_workflow_share_session' => FALSE],
    ]))->getParameterSchema();
    $this->assertIsArray($siteOff['properties']);
    $this->assertFalse($siteOff['properties']['shareSession']['default'] ?? NULL);
    $this->assertSame([
      'type' => 'string',
      'description' => 'Internal: Interrupt ID for resume operations',
      'connectable' => FALSE,
      'configurable' => FALSE,
    ], $schema['properties']['__interrupt_id__']);
  }

  /**
   * A sub-workflow claiming the reserved name keeps its own port.
   *
   * These properties are the TARGET workflow's author-named input ports, and
   * reserved names are convention rather than enforcement, so an author can
   * declare one called `executionMode`. Injecting over it would silently
   * replace a port they wired, so the author's declaration wins and the
   * engine setting is simply unavailable on that node — the same precedence
   * SCH-32 applies to a plugin-declared `loop_back`.
   */
  public function testSubWorkflowDeclaringTheReservedNameKeepsItsOwnPort(): void {
    $this->registerWorkflow(parameterSchema: [
      'type' => 'object',
      'properties' => [
        'executionMode' => ['type' => 'string', 'title' => 'The author of this flow got here first'],
      ],
    ]);

    $schema = $this->makeNode()->getParameterSchema();
    $this->assertIsArray($schema['properties']);

    $declared = $schema['properties']['executionMode'];
    $this->assertIsArray($declared);
    $this->assertSame('The author of this flow got here first', $declared['title'] ?? NULL);
    $this->assertArrayNotHasKey('enum', $declared, 'The injected declaration must not overwrite the author port.');
  }

  /**
   * A sub-workflow claiming `shareSession` keeps its port; the site decides.
   *
   * The author's value is their data, never read as the share flag.
   */
  public function testClaimedShareSessionKeepsTheAuthorPortAndFollowsTheSite(): void {
    $this->registerWorkflow(parameterSchema: [
      'type' => 'object',
      'properties' => ['shareSession' => ['type' => 'string', 'title' => 'Mine']],
    ]);
    $this->schemaResolver->resolveInputs(Argument::cetera())->willReturn([]);
    $this->schemaResolver->extractOutputs(Argument::cetera())->willReturn([]);
    $captured = NULL;
    $this->executionService->execute(Argument::cetera())
      ->will(function (array $args) use (&$captured): WorkflowExecutionResult {
        $captured = $args[5];
        return WorkflowExecutionResult::success('sess_1');
      });

    $node = $this->makeNode(configFactory: $this->getConfigFactoryStub([
      'flowdrop_workflow_executor.settings' => ['sub_workflow_share_session' => FALSE],
    ]));
    $schema = $node->getParameterSchema();
    $this->assertIsArray($schema['properties']);
    $this->assertSame('Mine', $schema['properties']['shareSession']['title'] ?? NULL);

    $node->setExecutionContext($this->executionContext());
    $node->process(new ParameterBag(['shareSession' => 'not a flag'], [], ['shareSession' => 'config']));
    $this->assertIsArray($captured);
    $this->assertFalse($captured['share_session']);
  }

  /**
   * A claimed reserved name runs synchronously, never reinterpreting the value.
   *
   * When the author owns the name, whatever arrives under it is their data,
   * not a mode. Reading it as a mode would either misroute the run or throw
   * on a perfectly legal workflow, so the node reads no mode at all.
   */
  public function testClaimedReservedNameRunsSynchronouslyWithoutReadingTheValue(): void {
    $this->registerWorkflow(parameterSchema: [
      'type' => 'object',
      'properties' => ['executionMode' => ['type' => 'string']],
    ]);
    $this->schemaResolver->resolveInputs(Argument::cetera())->willReturn([]);
    $this->schemaResolver->extractOutputs(Argument::cetera())->willReturn([]);

    $this->executionService->execute(
      Argument::type(WorkflowDefinitionInterface::class),
      Argument::type('array'),
      WorkflowExecutionMode::Job,
      300,
      2000,
      Argument::type('array'),
      NULL,
    )->willReturn(WorkflowExecutionResult::success('sess_1'))->shouldBeCalledOnce();

    $node = $this->makeNode();
    // Arbitrary author data under the reserved name must not throw.
    $node->process(new ParameterBag(['executionMode' => 'whatever the author put here']));
  }

  /**
   * A workflow declaring no schema still declares both internal markers.
   *
   * Covers spec-registry: INT-4 (the interrupt id port).
   */
  public function testParameterSchemaWithoutSubWorkflowStillDeclaresTheMarker(): void {
    $schema = $this->makeNode()->getParameterSchema();

    $this->assertSame('object', $schema['type'] ?? NULL);
    $this->assertIsArray($schema['properties']);
    $this->assertSame(
      ['__interrupt_id__', 'executionMode', 'shareSession'],
      array_keys($schema['properties']),
    );
  }

  /**
   * The output schema is the sub-workflow's, or an empty object.
   */
  public function testOutputSchemaMirrorsTheSubWorkflow(): void {
    $declared = ['type' => 'object', 'properties' => ['response' => ['type' => 'string']]];
    $this->registerWorkflow(outputSchema: $declared);
    $this->assertSame($declared, $this->makeNode()->getOutputSchema());
  }

  /**
   * A stored `type` is brought up to SCH-34 on the way out.
   *
   * This node's output schema is the sub-workflow's, read from storage, so it
   * is the one schema in the tree no plugin author writes and no analyser can
   * see. A snapshot written before SCH-34 can therefore still carry a lane
   * name in `type`, and the normalization has to happen at the read.
   *
   * Each case pins one of the three answers, and the informal spellings are
   * the ones that must NOT be dropped: SchemaFragmentChecker::kind() reads a
   * stored `float` as numeric at the launch boundary, so deleting it here
   * would put the two readers back into disagreement.
   *
   * Covers spec-registry: SCH-34 (a stored `type` is brought to the seven
   * words) and spec-registry: SCH-35 (an unreadable one leaves the sink to
   * answer).
   */
  public function testOutputSchemaNormalizesStoredTypeVocabulary(): void {
    $this->registerWorkflow(outputSchema: [
      'type' => 'object',
      'properties' => [
        // A JSON Schema word: untouched.
        'kept' => ['type' => 'string', 'title' => 'Kept'],
        // An informal spelling: rewritten, never dropped.
        'informal' => ['type' => 'float'],
        'listish' => ['type' => 'LIST'],
        // A lane in the wrong key: moved to where a lane belongs.
        'lane' => ['type' => 'json'],
        // A lane, but the fragment already names one: the explicit wins.
        'explicit' => ['type' => 'messages', 'x-data-type' => 'array'],
        // Neither: removed, leaving SCH-35 to answer with the sink.
        'unknown' => ['type' => 'whatever'],
        // The array form, which is where a lane name survives an analyser.
        'union' => ['type' => ['string', 'null']],
        'unionLane' => ['type' => ['int', 'mixed']],
      ],
    ]);

    $schema = $this->makeNode()->getOutputSchema();
    $this->assertArrayHasKey('properties', $schema);
    $properties = $schema['properties'];
    $this->assertIsArray($properties);

    $this->assertSame(['type' => 'string', 'title' => 'Kept'], $properties['kept']);
    $this->assertSame(['type' => 'number'], $properties['informal']);
    $this->assertSame(['type' => 'array'], $properties['listish']);
    $this->assertSame(['x-data-type' => 'json'], $properties['lane']);
    $this->assertSame(['x-data-type' => 'array'], $properties['explicit']);
    $this->assertSame([], $properties['unknown']);
    $this->assertSame(['type' => ['string', 'null']], $properties['union']);
    $this->assertSame(
      ['type' => ['integer'], 'x-data-type' => 'mixed'],
      $properties['unionLane'],
    );
  }

  /**
   * A sub-workflow declaring no output schema yields an empty object.
   */
  public function testOutputSchemaFallsBackToAnEmptyObject(): void {
    $this->registerWorkflow();
    $this->assertSame(
      ['type' => 'object', 'properties' => []],
      $this->makeNode()->getOutputSchema(),
    );
  }

  /**
   * A missing sub-workflow yields an empty output object, not a crash.
   */
  public function testOutputSchemaWithoutSubWorkflowIsAnEmptyObject(): void {
    $this->assertSame(
      ['type' => 'object', 'properties' => []],
      $this->makeNode()->getOutputSchema(),
    );
  }

}
