<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_workflow_executor\Unit\Service;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Core\Queue\QueueFactory;
use Drupal\Core\Queue\QueueInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop_orchestration\Plugin\Orchestrator\OrchestratorPluginInterface;
use Drupal\flowdrop_orchestration\Service\Orchestrator\OrchestratorHelperInterface;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface;
use Drupal\flowdrop_pipeline\Service\JobGenerationService;
use Drupal\flowdrop_runtime\Service\Storage\PipelineStorageInterface;
use Drupal\flowdrop_runtime\Service\Storage\PipelineStorageRegistryInterface;
use Drupal\flowdrop\DTO\ValidationError;
use Drupal\flowdrop\DTO\ValidationResult;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use Drupal\flowdrop_workflow\Service\WorkflowSchemaResolverInterface;
use Drupal\flowdrop_workflow\Service\WorkflowValidatorInterface;
use Drupal\flowdrop_workflow_executor\DTO\LaunchOptions;
use Drupal\flowdrop_workflow_executor\Exception\InvalidLaunchInputException;
use Drupal\flowdrop_workflow_executor\Exception\WorkflowLaunchException;
use Drupal\flowdrop_workflow_executor\Exception\WorkflowLaunchValidationException;
use Drupal\flowdrop_workflow_executor\Service\DeferredPipelineProcessor;
use Drupal\flowdrop_workflow_executor\Service\WorkflowLauncher;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;

/**
 * Tests the launch dispatch paths, in particular LaunchOptions::wait.
 *
 * @group flowdrop_workflow_executor
 */
#[Group('flowdrop_workflow_executor')]
#[CoversClass(WorkflowLauncher::class)]
class WorkflowLauncherTest extends UnitTestCase {

  /**
   * The schema resolver mock.
   */
  protected WorkflowSchemaResolverInterface&MockObject $schemaResolver;

  /**
   * The job generation service mock.
   */
  protected JobGenerationService&MockObject $jobGenerationService;

  /**
   * The orchestrator helper mock.
   */
  protected OrchestratorHelperInterface&MockObject $orchestratorHelper;

  /**
   * The pipeline storage registry mock.
   */
  protected PipelineStorageRegistryInterface&MockObject $pipelineStorageRegistry;

  /**
   * The deferred pipeline processor mock.
   */
  protected DeferredPipelineProcessor&MockObject $deferredPipelineProcessor;

  /**
   * The queue factory mock.
   */
  protected QueueFactory&MockObject $queueFactory;

  /**
   * The queue mock.
   */
  protected QueueInterface&MockObject $queue;

  /**
   * The pipeline storage mock.
   */
  protected PipelineStorageInterface&MockObject $pipelineStorage;

  /**
   * The workflow validator mock.
   */
  protected WorkflowValidatorInterface&MockObject $validator;

  /**
   * The launcher under test.
   */
  protected WorkflowLauncher $launcher;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->schemaResolver = $this->createMock(WorkflowSchemaResolverInterface::class);
    $this->jobGenerationService = $this->createMock(JobGenerationService::class);
    $this->orchestratorHelper = $this->createMock(OrchestratorHelperInterface::class);
    $this->pipelineStorageRegistry = $this->createMock(PipelineStorageRegistryInterface::class);
    $this->deferredPipelineProcessor = $this->createMock(DeferredPipelineProcessor::class);
    $this->queueFactory = $this->createMock(QueueFactory::class);
    $this->queue = $this->createMock(QueueInterface::class);
    $this->pipelineStorage = $this->createMock(PipelineStorageInterface::class);
    $this->validator = $this->createMock(WorkflowValidatorInterface::class);

    $this->queueFactory->method('get')->willReturn($this->queue);
    $this->pipelineStorageRegistry->method('getStorage')->willReturn($this->pipelineStorage);
    $this->pipelineStorageRegistry->method('getBundleForOrchestrator')->willReturn('default');
    $this->schemaResolver->method('resolveInputs')->willReturn([]);
    // Definitions validate cleanly unless a test overrides this.
    $this->validator->method('validate')->willReturn(ValidationResult::success());

    $this->launcher = new WorkflowLauncher(
      $this->schemaResolver,
      $this->jobGenerationService,
      $this->orchestratorHelper,
      $this->pipelineStorageRegistry,
      $this->deferredPipelineProcessor,
      $this->queueFactory,
      $this->validator,
      $this->createMock(LoggerInterface::class),
    );
  }

  /**
   * Builds a workflow mock declaring the given orchestrator type.
   */
  protected function mockWorkflow(string $orchestratorType): WorkflowDefinitionInterface {
    $workflow = $this->createMock(WorkflowDefinitionInterface::class);
    $workflow->method('id')->willReturn('wf_test');
    $workflow->method('getInputPorts')->willReturn([]);
    $workflow->method('getMetadata')->willReturn([
      'orchestrator_settings' => ['type' => $orchestratorType],
    ]);
    return $workflow;
  }

  /**
   * Wires the orchestrator helper to return a plugin for the given type.
   *
   * Mirrors OrchestratorPluginManager, which namespaces plugin ids as
   * `<provider>:<id>` during discovery — getPluginId() returns the
   * namespaced form, and the launcher must use it verbatim (re-prepending
   * the provider once doubled the namespace and broke dispatch routing).
   */
  protected function mockOrchestratorPlugin(string $namespacedType): void {
    $plugin = $this->createMock(OrchestratorPluginInterface::class);
    $plugin->method('getPluginId')->willReturn($namespacedType);
    $this->orchestratorHelper->method('getInstanceFromSettings')->willReturn($plugin);
  }

  /**
   * Builds the pipeline mock the storage create() returns.
   */
  protected function mockCreatedPipeline(string $status = PipelineStatus::Pending->value): FlowDropPipelineRuntimeInterface&MockObject {
    $pipeline = $this->createMock(FlowDropPipelineRuntimeInterface::class);
    $pipeline->method('id')->willReturn(42);
    $pipeline->method('getStatus')->willReturn($status);
    $this->pipelineStorage->method('create')->willReturn($pipeline);
    return $pipeline;
  }

  /**
   * Default (no wait): non-async launches defer and return PENDING.
   */
  public function testNonAsyncLaunchDefersByDefault(): void {
    $this->mockOrchestratorPlugin(OrchestratorHelperInterface::STATEGRAPH);
    $pipeline = $this->mockCreatedPipeline();

    $this->deferredPipelineProcessor->expects($this->once())
      ->method('schedule')
      ->with($pipeline);
    $this->deferredPipelineProcessor->expects($this->never())
      ->method('executeNow');
    $this->queue->expects($this->never())->method('createItem');

    $result = $this->launcher->launch($this->mockWorkflow(OrchestratorHelperInterface::STATEGRAPH));

    $this->assertFalse($result->queued);
    $this->assertSame('42', $result->pipelineId);
    $this->assertSame(PipelineStatus::Pending->value, $result->status);
  }

  /**
   * With wait, non-async launches execute inline and return final status.
   */
  public function testWaitExecutesInlineAndReturnsFinalStatus(): void {
    $this->mockOrchestratorPlugin(OrchestratorHelperInterface::STATEGRAPH);
    $pipeline = $this->mockCreatedPipeline();

    $this->deferredPipelineProcessor->expects($this->once())
      ->method('executeNow')
      ->with($pipeline);
    $this->deferredPipelineProcessor->expects($this->never())
      ->method('schedule');

    // After inline execution the launcher reloads for the final status.
    $completed = $this->createMock(FlowDropPipelineRuntimeInterface::class);
    $completed->method('id')->willReturn(42);
    $completed->method('getStatus')->willReturn(PipelineStatus::Completed->value);
    $this->pipelineStorage->expects($this->once())
      ->method('load')
      ->with(42)
      ->willReturn($completed);

    $result = $this->launcher->launch(
      $this->mockWorkflow(OrchestratorHelperInterface::STATEGRAPH),
      [],
      new LaunchOptions(wait: TRUE),
    );

    $this->assertFalse($result->queued);
    $this->assertSame(PipelineStatus::Completed->value, $result->status);
  }

  /**
   * With wait + async orchestrator: refused loudly, never silently ignored.
   *
   * Contract (decided 2026-07): an option named `wait` must either
   * be honored or refused with an exception the caller sees. The previous
   * behavior — queue anyway and drop a server-side log notice — returned
   * `status: running` with idle jobs to a caller that asked to wait, which
   * every first integration tripped over. `wait` still never overrides the
   * author's declared orchestrator; the caller is told to drop `wait` or
   * the author to declare a synchronous orchestrator.
   *
   * Covers spec-registry: MAN-19 (wait on async refused pre-pipeline).
   */
  public function testWaitOnAsyncOrchestratorIsRefused(): void {
    $this->mockOrchestratorPlugin(OrchestratorHelperInterface::ASYNCHRONOUS);

    // Refusal must happen before any pipeline work: nothing queued, nothing
    // executed, nothing persisted as started.
    $this->queue->expects($this->never())->method('createItem');
    $this->deferredPipelineProcessor->expects($this->never())->method('executeNow');
    $this->deferredPipelineProcessor->expects($this->never())->method('schedule');

    $this->expectException(WorkflowLaunchException::class);
    $this->expectExceptionMessageMatches('/wait/i');

    $this->launcher->launch(
      $this->mockWorkflow(OrchestratorHelperInterface::ASYNCHRONOUS),
      [],
      new LaunchOptions(wait: TRUE),
    );
  }

  /**
   * The unknown-input error names the inputs the workflow accepts.
   *
   * The launch-input surface is declared, not discoverable, so the error is
   * the only place a caller learns what would have been accepted. "Unknown
   * input(s): nmae" without the accepted list forces the caller to
   * reverse-engineer the manifest.
   *
   * Covers spec-registry: MAN-15 (error lists known inputs).
   */
  public function testUnknownInputErrorListsDeclaredInputs(): void {
    $this->mockOrchestratorPlugin(OrchestratorHelperInterface::ASYNCHRONOUS);
    // Not mockWorkflow(): that helper pre-stubs getInputPorts([]) and the
    // first configured stub wins, so declare the ports on a fresh mock.
    $workflow = $this->createMock(WorkflowDefinitionInterface::class);
    $workflow->method('id')->willReturn('wf_test');
    $workflow->method('getMetadata')->willReturn([
      'orchestrator_settings' => ['type' => OrchestratorHelperInterface::ASYNCHRONOUS],
    ]);
    $workflow->method('getInputPorts')->willReturn([
      ['name' => 'name', 'type' => 'string'],
      ['name' => 'message', 'type' => 'string'],
    ]);

    $this->expectException(InvalidLaunchInputException::class);
    // The message must carry both the offender and the accepted set.
    $this->expectExceptionMessageMatches('/nmae/');
    $this->expectExceptionMessageMatches('/name.*message|message.*name/');

    $this->launcher->launch($workflow, ['nmae' => 'typo'], new LaunchOptions());
  }

  /**
   * An omitted input whose manifest entry says `required` is refused.
   *
   * ⚠ Reachable in this test only because the entry is written directly. The
   * authoring form never writes `required` onto an exposure entry and the
   * port_exposure config schema does not define the key, so via the UI every
   * declared input is effectively optional at launch — a documented product
   * gap. This test pins that the stage itself works, so a fix to the
   * authoring side lands on a checked check.
   *
   * Covers spec-registry: MAN-15 (missing-required stage refuses).
   */
  public function testOmittedRequiredInputIsRefused(): void {
    $this->mockOrchestratorPlugin(OrchestratorHelperInterface::ASYNCHRONOUS);
    $workflow = $this->createMock(WorkflowDefinitionInterface::class);
    $workflow->method('id')->willReturn('wf_test');
    $workflow->method('getMetadata')->willReturn([
      'orchestrator_settings' => ['type' => OrchestratorHelperInterface::ASYNCHRONOUS],
    ]);
    $workflow->method('getInputPorts')->willReturn([
      ['name' => 'message', 'type' => 'string', 'required' => TRUE],
    ]);

    $this->pipelineStorage->expects($this->never())->method('create');

    $this->expectException(InvalidLaunchInputException::class);
    $this->expectExceptionMessageMatches('/Missing required input\(s\).*message/');

    $this->launcher->launch($workflow, [], new LaunchOptions());
  }

  /**
   * A name only the snapshot's `required` list names is still enforced.
   *
   * OPEN-16: the published snapshot's `required` IS the contract. Before
   * this ruling the checker only ever consulted the manifest entry
   * (`NodePort::fromArray($port)->required`); this pins that a snapshot
   * built from an author's "Required" checkbox is now enforced at the
   * launch door too, not just an entry hand-written with the flag.
   *
   * Covers spec-registry: MAN-15 (snapshot `required` enforced at launch,
   * per the OPEN-16 ruling).
   */
  public function testMissingInputRequiredOnlyBySnapshotIsRefused(): void {
    $this->mockOrchestratorPlugin(OrchestratorHelperInterface::ASYNCHRONOUS);
    // Not mockWorkflowWithSchema(): that helper wraps the fragments as
    // ['type' => 'object', 'properties' => $fragments] with no top-level
    // 'required', so build it directly with one that names the port —
    // mirroring what WorkflowSchemaBuilder now emits when the author flags
    // an exposed input required.
    $workflow = $this->createMock(WorkflowDefinitionInterface::class);
    $workflow->method('id')->willReturn('wf_test');
    $workflow->method('getMetadata')->willReturn([
      'orchestrator_settings' => ['type' => OrchestratorHelperInterface::ASYNCHRONOUS],
    ]);
    $workflow->method('getInputPorts')->willReturn([
      ['name' => 'message', 'type' => 'string'],
    ]);
    $workflow->method('getParameterSchema')->willReturn([
      'type' => 'object',
      'properties' => ['message' => ['type' => 'string']],
      'required' => ['message'],
    ]);

    $this->pipelineStorage->expects($this->never())->method('create');

    $this->expectException(InvalidLaunchInputException::class);
    $this->expectExceptionMessageMatches('/Missing required input\(s\).*message/');

    $this->launcher->launch($workflow, [], new LaunchOptions());
  }

  /**
   * The checker short-circuits: unknown keys are reported before missing ones.
   *
   * The stages are ordered (unknown → missing required → per-value) and only
   * the first failing one speaks. A caller who both typoed a name and omitted
   * a required input must be told about the typo, because fixing it is what
   * makes the second message meaningful.
   *
   * Covers spec-registry: MAN-15 (stage order / short-circuit).
   */
  public function testUnknownKeyIsReportedBeforeMissingRequired(): void {
    $this->mockOrchestratorPlugin(OrchestratorHelperInterface::ASYNCHRONOUS);
    $workflow = $this->createMock(WorkflowDefinitionInterface::class);
    $workflow->method('id')->willReturn('wf_test');
    $workflow->method('getMetadata')->willReturn([
      'orchestrator_settings' => ['type' => OrchestratorHelperInterface::ASYNCHRONOUS],
    ]);
    $workflow->method('getInputPorts')->willReturn([
      ['name' => 'message', 'type' => 'string', 'required' => TRUE],
    ]);

    try {
      $this->launcher->launch($workflow, ['mesage' => 'typo'], new LaunchOptions());
      $this->fail('Expected InvalidLaunchInputException.');
    }
    catch (InvalidLaunchInputException $e) {
      $this->assertStringContainsString('Unknown input(s)', $e->getMessage());
      $this->assertStringContainsString('Known inputs: message.', $e->getMessage());
      $this->assertStringNotContainsString('Missing required', $e->getMessage());
    }
  }

  /**
   * Node-keyed initialData is refused at the public launch boundary.
   *
   * The schema resolver's node-keyed pass-through is an internal contract
   * (the session path builds chat_input initialData with it); it must not
   * be reachable through the launch API. The launcher guards it by
   * refusing every key that is not a declared input name — pin that, so
   * the guard can't erode into an accidental backdoor onto arbitrary
   * node ports.
   *
   * Covers spec-registry: MAN-12 (launch boundary refuses node keys).
   */
  public function testNodeKeyedInputIsRefusedAtTheLaunchBoundary(): void {
    $this->mockOrchestratorPlugin(OrchestratorHelperInterface::ASYNCHRONOUS);
    $workflow = $this->createMock(WorkflowDefinitionInterface::class);
    $workflow->method('id')->willReturn('wf_test');
    $workflow->method('getMetadata')->willReturn([
      'orchestrator_settings' => ['type' => OrchestratorHelperInterface::ASYNCHRONOUS],
    ]);
    $workflow->method('getInputPorts')->willReturn([
      ['name' => 'message', 'type' => 'string'],
    ]);

    // Refusal happens before input resolution or any pipeline work.
    $this->queue->expects($this->never())->method('createItem');
    $this->pipelineStorage->expects($this->never())->method('create');

    $this->expectException(InvalidLaunchInputException::class);
    $this->expectExceptionMessageMatches('/chat_input\.1/');

    $this->launcher->launch(
      $workflow,
      ['chat_input.1' => ['message' => 'injected']],
      new LaunchOptions(),
    );
  }

  /**
   * Builds a workflow mock with declared inputs and a snapshot fragment set.
   *
   * @param array<int, array<string, mixed>> $inputPorts
   *   The declared input port entries.
   * @param array<string, array<string, mixed>>|null $fragments
   *   Snapshot properties keyed by exposed name, or NULL for no snapshot.
   */
  protected function mockWorkflowWithSchema(array $inputPorts, ?array $fragments): WorkflowDefinitionInterface {
    $workflow = $this->createMock(WorkflowDefinitionInterface::class);
    $workflow->method('id')->willReturn('wf_test');
    $workflow->method('getMetadata')->willReturn([
      'orchestrator_settings' => ['type' => OrchestratorHelperInterface::ASYNCHRONOUS],
    ]);
    $workflow->method('getInputPorts')->willReturn($inputPorts);
    $workflow->method('getParameterSchema')->willReturn(
      $fragments === NULL ? NULL : ['type' => 'object', 'properties' => $fragments],
    );
    return $workflow;
  }

  /**
   * A value violating its snapshot fragment's type is refused pre-pipeline.
   *
   * The interface has promised since f6ad0901 that "type mismatches raise
   * InvalidLaunchInputException"; this pins the implementation honoring it.
   * The error names the port, the expected type, and the got-type so the
   * caller can fix the payload without spelunking the workflow.
   *
   * Covers spec-registry: MAN-16 (snapshot type check, no coercion).
   */
  public function testTypeMismatchedInputValueIsRefused(): void {
    $this->mockOrchestratorPlugin(OrchestratorHelperInterface::ASYNCHRONOUS);
    $workflow = $this->mockWorkflowWithSchema(
      [['name' => 'count', 'type' => 'integer']],
      ['count' => ['type' => 'integer']],
    );

    $this->queue->expects($this->never())->method('createItem');
    $this->pipelineStorage->expects($this->never())->method('create');

    $this->expectException(InvalidLaunchInputException::class);
    $this->expectExceptionMessageMatches('/count: expected integer, got string/');

    $this->launcher->launch($workflow, ['count' => 'five'], new LaunchOptions());
  }

  /**
   * A value outside its snapshot fragment's enum is refused pre-pipeline.
   *
   * Covers spec-registry: MAN-16 (snapshot enum check).
   */
  public function testEnumViolatingInputValueIsRefused(): void {
    $this->mockOrchestratorPlugin(OrchestratorHelperInterface::ASYNCHRONOUS);
    $workflow = $this->mockWorkflowWithSchema(
      [['name' => 'direction', 'type' => 'string']],
      ['direction' => ['type' => 'string', 'enum' => ['asc', 'desc']]],
    );

    $this->pipelineStorage->expects($this->never())->method('create');

    $this->expectException(InvalidLaunchInputException::class);
    // Names the offender and the allowed set.
    $this->expectExceptionMessageMatches('/direction/');
    $this->expectExceptionMessageMatches('/asc.*desc/');

    $this->launcher->launch($workflow, ['direction' => 'up'], new LaunchOptions());
  }

  /**
   * A value satisfying its fragment launches; no false refusal.
   *
   * Covers spec-registry: MAN-16 (satisfying value launches).
   */
  public function testFragmentSatisfyingInputValueLaunches(): void {
    $this->mockOrchestratorPlugin(OrchestratorHelperInterface::ASYNCHRONOUS);
    $workflow = $this->mockWorkflowWithSchema(
      [['name' => 'count', 'type' => 'integer']],
      ['count' => ['type' => 'integer']],
    );
    $this->mockCreatedPipeline();

    $result = $this->launcher->launch($workflow, ['count' => 5], new LaunchOptions());

    $this->assertTrue($result->queued);
  }

  /**
   * An unconstrained port accepts a structured value at the launch boundary.
   *
   * Regression: `mixed` had no arm in `SchemaFragmentChecker::kind()`, so it
   * was checked as `string` (`is_scalar()`) and an array was refused with
   * "expected mixed, got array" before a pipeline existed. An unconstrained
   * port is exactly where a caller passes a map — a per-run variables bag, an
   * arbitrary payload — so this closed the launch door on the type whose whole
   * purpose is to leave it open, while `ParameterResolver` accepted the same
   * value once the run was under way.
   *
   * An unconstrained port now says so by declaring NO `type` and carrying its
   * lane in `x-data-type` (SCH-34/SCH-37), which `checkValue()` reads as "no
   * shape constraint declared" and skips. Same permissive answer, reached
   * without a word that was never a JSON Schema type. The legacy spelling
   * that stored snapshots still hold is covered by
   * covered by SchemaFragmentCheckerTest instead.
   *
   * Covers spec-registry: MAN-16 (an unconstrained port waives the type
   * check), SCH-40 (the boundary is unmoved by the retyping).
   */
  public function testMixedPortAcceptsStructuredInputValue(): void {
    $this->mockOrchestratorPlugin(OrchestratorHelperInterface::ASYNCHRONOUS);
    $workflow = $this->mockWorkflowWithSchema(
      [['name' => 'variables']],
      ['variables' => ['x-data-type' => 'mixed']],
    );
    $this->mockCreatedPipeline();

    $result = $this->launcher->launch(
      $workflow,
      ['variables' => ['live_state' => '{"a":1}']],
      new LaunchOptions(),
    );

    $this->assertTrue($result->queued);
  }

  /**
   * ⚠ Known gap: every snapshot key except type/enum is declared, not enforced.
   *
   * The published contract may carry `maxLength`, `pattern`, `minimum`,
   * nested `properties`, `required` — and the launch boundary checks none of
   * them. A caller violating all three still launches. This pins today's
   * declared-not-enforced behaviour so the gap is visible in the suite rather
   * than only in the registry; change it together with the enforcement, not
   * before it.
   *
   * Covers spec-registry: MAN-16 (only type/enum are enforced).
   */
  public function testDeclaredButUnenforcedConstraintsStillLaunch(): void {
    $this->mockOrchestratorPlugin(OrchestratorHelperInterface::ASYNCHRONOUS);
    $workflow = $this->mockWorkflowWithSchema(
      [['name' => 'code', 'type' => 'string']],
      [
        'code' => [
          'type' => 'string',
          'minLength' => 8,
          'maxLength' => 3,
          'pattern' => '^\d+$',
          'minimum' => 5,
        ],
      ],
    );
    $this->mockCreatedPipeline();

    $result = $this->launcher->launch($workflow, ['code' => 'abcdef'], new LaunchOptions());

    $this->assertTrue(
      $result->queued,
      'maxLength/minLength/pattern/minimum are published contract with no launch-time validator behind them.',
    );
  }

  /**
   * Two per-value violations aggregate into a single refusal naming both.
   *
   * The value stage does not short-circuit the way the earlier stages do: a
   * caller fixing one field at a time would otherwise need one round trip per
   * bad value.
   *
   * Covers spec-registry: MAN-16 (per-value violations aggregated).
   */
  public function testMultipleValueViolationsAggregateIntoOneMessage(): void {
    $this->mockOrchestratorPlugin(OrchestratorHelperInterface::ASYNCHRONOUS);
    $workflow = $this->mockWorkflowWithSchema(
      [
        ['name' => 'count', 'type' => 'integer'],
        ['name' => 'direction', 'type' => 'string'],
      ],
      [
        'count' => ['type' => 'integer'],
        'direction' => ['type' => 'string', 'enum' => ['asc', 'desc']],
      ],
    );

    $this->pipelineStorage->expects($this->never())->method('create');

    try {
      $this->launcher->launch(
        $workflow,
        ['count' => 'five', 'direction' => 'up'],
        new LaunchOptions(),
      );
      $this->fail('Expected InvalidLaunchInputException.');
    }
    catch (InvalidLaunchInputException $e) {
      $this->assertStringContainsString('count: expected integer, got string', $e->getMessage());
      $this->assertStringContainsString('direction: not one of the allowed values', $e->getMessage());
      $this->assertStringContainsString('; ', $e->getMessage());
    }
  }

  /**
   * Without a snapshot, value checking is skipped — never a false refusal.
   *
   * Workflows saved before snapshots existed (or config-imported without
   * one) carry parameter_schema = NULL; name/requiredness validation still
   * applies, but values pass through to downstream execution validation.
   *
   * Covers spec-registry: MAN-16 (missing fragment skips check).
   */
  public function testMissingSnapshotSkipsValueValidation(): void {
    $this->mockOrchestratorPlugin(OrchestratorHelperInterface::ASYNCHRONOUS);
    $workflow = $this->mockWorkflowWithSchema(
      [['name' => 'count', 'type' => 'integer']],
      NULL,
    );
    $this->mockCreatedPipeline();

    $result = $this->launcher->launch($workflow, ['count' => 'five'], new LaunchOptions());

    $this->assertTrue($result->queued);
  }

  /**
   * An invalid definition is rejected before any pipeline work happens.
   *
   * Covers spec-registry: VAL-LAUNCH (validator re-runs at launch).
   */
  public function testInvalidDefinitionIsRejectedBeforeLaunch(): void {
    $failure = ValidationResult::failure([
      new ValidationError(
        'node.n1',
        'Edge targets a non-exposed input port.',
        WorkflowValidatorInterface::CODE_EDGE_TARGET_NOT_EXPOSED,
      ),
    ]);
    $validator = $this->createMock(WorkflowValidatorInterface::class);
    $validator->expects($this->once())
      ->method('validate')
      ->willReturn($failure);

    // The refusal is logged as a warning (a caller error, not a server fault).
    $logger = $this->createMock(LoggerInterface::class);
    $logger->expects($this->once())->method('warning');

    $launcher = new WorkflowLauncher(
      $this->schemaResolver,
      $this->jobGenerationService,
      $this->orchestratorHelper,
      $this->pipelineStorageRegistry,
      $this->deferredPipelineProcessor,
      $this->queueFactory,
      $validator,
      $logger,
    );

    // Validation fails fast: no jobs, no dispatch, no pipeline creation.
    $this->jobGenerationService->expects($this->never())->method('generateJobs');
    $this->pipelineStorage->expects($this->never())->method('create');
    $this->deferredPipelineProcessor->expects($this->never())->method('schedule');
    $this->queue->expects($this->never())->method('createItem');

    try {
      $launcher->launch($this->mockWorkflow(OrchestratorHelperInterface::STATEGRAPH));
      $this->fail('Expected WorkflowLaunchValidationException.');
    }
    catch (WorkflowLaunchValidationException $e) {
      // The result rides along so the HTTP boundary can render per-error
      // detail (codes + locators) without re-running the validator.
      $this->assertSame($failure, $e->getResult());
      $this->assertStringContainsString(
        WorkflowValidatorInterface::CODE_EDGE_TARGET_NOT_EXPOSED,
        $e->getMessage(),
      );
    }
  }

  /**
   * A stored workflow with an unrecognised `edgeType` still launches and runs.
   *
   * This is the regression test for the defect commit 7f9f8e36 introduced:
   * R14 (CODE_EDGE_TYPE_UNKNOWN) is a save-time-only refusal — a workflow
   * already stored with a bad `data.edgeType` must still load, compile and
   * run, because the read/compile path
   * ({@see \Drupal\flowdrop\Utility\EdgePortClassifier::edgeType()}) tolerates
   * it unconditionally. validateDefinition() re-runs the full rule set on
   * every launch (see its own docblock), so an R14-only failure must be
   * dropped via {@see WorkflowValidatorInterface::SAVE_ONLY_CODES} before the
   * launcher decides whether to refuse — not thrown as a 422.
   *
   * Covers spec-registry: R14, EDGE-5 (OPEN-17 — save-time refusal does not
   * reach launch).
   */
  public function testStoredWorkflowWithUnrecognisedEdgeTypeLaunchesAndRuns(): void {
    $this->mockOrchestratorPlugin(OrchestratorHelperInterface::STATEGRAPH);
    $pipeline = $this->mockCreatedPipeline();

    $r14Only = ValidationResult::failure([
      new ValidationError(
        'edge.0',
        'Edge at position 0 declares edgeType "loopbak", which is not a recognised edge type.',
        WorkflowValidatorInterface::CODE_EDGE_TYPE_UNKNOWN,
      ),
    ]);
    $this->validator = $this->createMock(WorkflowValidatorInterface::class);
    $this->validator->expects($this->once())
      ->method('validate')
      ->willReturn($r14Only);

    $logger = $this->createMock(LoggerInterface::class);
    // An R14-only failure is not a launch refusal, so nothing is logged as
    // a warning for it.
    $logger->expects($this->never())->method('warning');

    $launcher = new WorkflowLauncher(
      $this->schemaResolver,
      $this->jobGenerationService,
      $this->orchestratorHelper,
      $this->pipelineStorageRegistry,
      $this->deferredPipelineProcessor,
      $this->queueFactory,
      $this->validator,
      $logger,
    );

    $this->deferredPipelineProcessor->expects($this->once())
      ->method('schedule')
      ->with($pipeline);

    $result = $launcher->launch($this->mockWorkflow(OrchestratorHelperInterface::STATEGRAPH));

    $this->assertSame('42', $result->pipelineId);
    $this->assertSame(PipelineStatus::Pending->value, $result->status);
  }

}
