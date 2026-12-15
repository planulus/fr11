<?php

declare(strict_types=1);

namespace Drupal\flowdrop_workflow_executor\Service;

use Drupal\Core\Queue\QueueFactory;
use Drupal\Core\Session\AccountInterface;
use Drupal\flowdrop\DTO\Tool\ToolPlanBinding;
use Drupal\flowdrop_orchestration\Service\Orchestrator\OrchestratorHelperInterface;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface;
use Drupal\flowdrop_pipeline\Service\FailureRecorder;
use Drupal\flowdrop_pipeline\Service\FailureRecorderInterface;
use Drupal\flowdrop_node_type\Service\NodeMetadataResolver;
use Drupal\flowdrop_pipeline\Service\JobGenerationService;
use Drupal\flowdrop_runtime\DTO\Compiler\DependencyGraph;
use Drupal\flowdrop_runtime\Exception\ToolWiringException;
use Drupal\flowdrop_runtime\Service\Tool\ToolPlanBuilderInterface;
use Drupal\flowdrop_workflow_executor\Exception\ToolBindingRefusedException;
use Drupal\flowdrop_workflow\DTO\WorkflowDTO;
use Drupal\flowdrop_runtime\Service\Storage\PipelineStorageRegistryInterface;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use Drupal\flowdrop_workflow\Service\WorkflowSchemaResolverInterface;
use Drupal\flowdrop_workflow\Service\WorkflowValidatorInterface;
use Drupal\flowdrop_workflow\Utility\WorkflowInputChecker;
use Drupal\flowdrop_workflow_executor\DTO\FireRequest;
use Drupal\flowdrop_workflow_executor\DTO\LaunchOptions;
use Drupal\flowdrop_workflow_executor\DTO\LaunchResult;
use Drupal\flowdrop_workflow_executor\Exception\InvalidLaunchInputException;
use Drupal\flowdrop_workflow_executor\Exception\WorkflowLaunchException;
use Drupal\flowdrop_workflow_executor\Exception\WorkflowLaunchValidationException;
use Psr\Log\LoggerInterface;

/**
 * Default implementation of {@see WorkflowLauncherInterface}.
 *
 * The contract on the interface is the BC commitment. This class is free
 * to change.
 *
 * @internal
 */
final class WorkflowLauncher implements WorkflowLauncherInterface, FiredRunLauncherInterface {

  /**
   * Queue used to dispatch async-orchestrator runs to a worker.
   */
  private const PIPELINE_EXECUTION_QUEUE = 'flowdrop_runtime_pipeline_execution';

  /**
   * Records a pipeline failure so the status change survives a refused save.
   */
  private readonly FailureRecorderInterface $failureRecorder;

  public function __construct(
    private readonly WorkflowSchemaResolverInterface $schemaResolver,
    private readonly JobGenerationService $jobGenerationService,
    private readonly OrchestratorHelperInterface $orchestratorHelper,
    private readonly PipelineStorageRegistryInterface $pipelineStorageRegistry,
    private readonly DeferredPipelineProcessor $deferredPipelineProcessor,
    private readonly QueueFactory $queueFactory,
    private readonly WorkflowValidatorInterface $validator,
    private readonly LoggerInterface $logger,
    private readonly ?ToolPlanBuilderInterface $toolPlanBuilder = NULL,
    private readonly ?NodeMetadataResolver $nodeMetadataResolver = NULL,
    private readonly ?ToolBindingAuthorizerInterface $toolBindingAuthorizer = NULL,
    ?FailureRecorderInterface $failureRecorder = NULL,
    private readonly ?AccountInterface $currentUser = NULL,
  ) {
    $this->failureRecorder = $failureRecorder ?? new FailureRecorder($logger);
  }

  /**
   * {@inheritdoc}
   */
  public function launch(
    WorkflowDefinitionInterface $workflow,
    array $inputs = [],
    ?LaunchOptions $options = NULL,
  ): LaunchResult {
    $options ??= new LaunchOptions();

    $this->validateDefinition($workflow);
    $this->validateInputs($workflow, $inputs);
    // Strict: validateInputs() already refused every undeclared key, so a
    // resolver throw here means the two contracts drifted — fail loudly.
    $initialData = $this->schemaResolver->resolveInputs($workflow, $inputs, strict: TRUE);

    [$orchestratorType, $bundle] = $this->resolveOrchestratorAndBundle($workflow);

    return $this->run($workflow, $initialData, $orchestratorType, $bundle, $options->wait, $options->sessionId, $options->toolBinding, [
      'started_by' => [
        'kind' => 'call',
        'uid' => (int) ($this->currentUser?->id() ?? 0),
      ],
    ]);
  }

  /**
   * {@inheritdoc}
   */
  public function fire(WorkflowDefinitionInterface $workflow, FireRequest $request): LaunchResult {
    $this->validateDefinition($workflow);

    [$orchestratorType, $bundle] = $this->resolveOrchestrator(['type' => $request->orchestratorType]);

    // A firing runs where the trigger asked for it: inline, in the request
    // that fired it, unless the orchestrator is the queue. That is what the
    // direct orchestrate() door did, and what presave and form-validate
    // events need.
    $wait = $orchestratorType !== OrchestratorHelperInterface::ASYNCHRONOUS;

    return $this->run($workflow, $request->initialData, $orchestratorType, $bundle, $wait, NULL, NULL, [
      'started_by' => $request->startedBy,
    ] + $request->pipelineSettings);
  }

  /**
   * Creates, generates and dispatches a run: what both doors share.
   *
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow.
   * @param array<string, mixed> $initialData
   *   The run's node-keyed initial data.
   * @param string $orchestratorType
   *   The namespaced orchestrator type.
   * @param string $bundle
   *   The pipeline bundle.
   * @param bool $wait
   *   Run inline and return the final status.
   * @param string|null $sessionId
   *   The session the run belongs to.
   * @param \Drupal\flowdrop\DTO\Tool\ToolPlanBinding|null $toolBinding
   *   A caller's tool binding.
   * @param array<string, mixed> $pipelineValues
   *   Extra pipeline values: `started_by`, and scheduling settings.
   *
   * @return \Drupal\flowdrop_workflow_executor\DTO\LaunchResult
   *   The run's handle.
   */
  private function run(WorkflowDefinitionInterface $workflow, array $initialData, string $orchestratorType, string $bundle, bool $wait, ?string $sessionId, ?ToolPlanBinding $toolBinding, array $pipelineValues): LaunchResult {
    // `wait` is honored or refused, never silently ignored. It also never
    // overrides the author's declared orchestrator: async means the queue is
    // the durability choice, so an inline wait cannot be satisfied. Refuse
    // before any pipeline work — nothing persisted, nothing queued.
    $isAsync = $orchestratorType === OrchestratorHelperInterface::ASYNCHRONOUS;
    if ($wait && $isAsync) {
      throw new WorkflowLaunchException(
        'Cannot wait on workflow ' . (string) $workflow->id()
        . ': it declares the asynchronous orchestrator. Drop the wait option,'
        . ' or declare a synchronous orchestrator on the workflow.',
      );
    }

    // Decide every consumer's tool set BEFORE the pipeline exists, so a
    // wiring refusal (a tool edge into a node that cannot take tools, a
    // passthrough cycle, duplicate leaf names) leaves no orphan pipeline
    // behind — the same door an invalid input goes through. The plan is
    // stamped on the pipeline right after creation and before job generation,
    // so every executor (queue worker, deferred run, interrupt resume) reads
    // the set this run was launched with.
    $toolPlan = $this->buildToolPlan($workflow, $toolBinding);

    $pipeline = $this->createPipeline($workflow, $bundle, $initialData, $sessionId, $orchestratorType, $toolPlan, $pipelineValues);

    try {
      $this->jobGenerationService->generateJobs($pipeline);
    }
    catch (\Throwable $e) {
      $this->logger->error('Job generation failed for launched pipeline @id: @message', [
        '@id' => $pipeline->id(),
        '@message' => $e->getMessage(),
      ]);
      throw new WorkflowLaunchException(
        'Failed to generate jobs for launched workflow.',
        0,
        $e,
      );
    }

    // Two dispatch paths. Async (queue worker) is durable: work survives this
    // process. Otherwise (sync/stategraph) the pipeline runs in this PHP
    // process — after response flush via DeferredPipelineProcessor, or inline
    // when the caller opted into `wait`. The choice of path follows the
    // workflow author's declared orchestrator; the public API does not let
    // the caller override it (wait+async was refused above).
    $queued = $this->dispatch($pipeline, $isAsync, $wait);

    if (!$queued && $wait) {
      // The run executed inline; reload so the result carries the final
      // status. Execution failures landed on the pipeline, not as
      // exceptions — same contract as the deferred path.
      // The pipeline was saved by dispatch, so it has an id.
      $fresh = $this->pipelineStorageRegistry->getStorage($bundle)->load((string) $pipeline->id());
      if ($fresh instanceof FlowDropPipelineRuntimeInterface) {
        $pipeline = $fresh;
      }

      // The run has returned, so the pipeline cannot still be pending or
      // running: that state means the run failed AND recording the failure
      // failed too (#3592447). A 'running' result here would be a run no
      // worker or cron will ever advance, so record and report the truth.
      if (in_array($pipeline->getStatus(), [PipelineStatus::Pending->value, PipelineStatus::Running->value], TRUE)) {
        $this->logger->error('Pipeline @pipeline is still @status after an inline run of workflow @workflow; its failure was not recorded. Marking it failed.', [
          '@pipeline' => (string) $pipeline->id(),
          '@status' => $pipeline->getStatus(),
          '@workflow' => (string) $workflow->id(),
        ]);
        $this->failureRecorder->markFailed(
          $pipeline,
          fn () => $this->pipelineStorageRegistry->getStorage($bundle)->save($pipeline),
          'The run failed and its failure could not be recorded; see the watchdog log for the original error.',
        );
      }
    }

    $this->logger->info('Launched workflow @workflow as pipeline @pipeline (orchestrator: @orch, queued: @queued, waited: @waited)', [
      '@workflow' => (string) $workflow->id(),
      '@pipeline' => (string) $pipeline->id(),
      '@orch' => $orchestratorType,
      '@queued' => $queued ? 'true' : 'false',
      '@waited' => (!$queued && $wait) ? 'true' : 'false',
    ]);

    return new LaunchResult(
      pipelineId: (string) $pipeline->id(),
      status: $pipeline->getStatus(),
      queued: $queued,
    );
  }

  /**
   * Validates the workflow definition's structural integrity before launch.
   *
   * The save and import paths run the shared {@see WorkflowValidatorInterface}
   * choke-point, but a definition can reach storage without it — a workflow
   * created before a rule existed, written through the entity API directly, or
   * applied via config import. Re-running the validator here fails fast with a
   * clear error rather than letting an invalid definition execute. That matters
   * most for the exposure rules (R7): the runtime defends itself defensively —
   * a non-exposed input edge is ignored, a non-exposed output is stripped — so
   * an invalid edge would otherwise run to a silently wrong result instead of
   * an error the caller can act on.
   *
   * Validation runs the same rule set the save path runs, once per launch
   * (negligible against the pipeline it precedes) — with one deliberate
   * carve-out: errors coded in
   * {@see WorkflowValidatorInterface::SAVE_ONLY_CODES}
   * are dropped before deciding whether to refuse. Those codes gate a WRITE
   * boundary (save, import, migration) only; a definition that already
   * reached storage carrying one must still run, because the rule exists to
   * stop the defect from being written again, not to retroactively brick
   * every already-stored workflow that predates it. If dropping them leaves
   * no errors, the launch proceeds.
   *
   * @throws \Drupal\flowdrop_workflow_executor\Exception\WorkflowLaunchValidationException
   *   When the definition fails validation on a code outside
   *   {@see WorkflowValidatorInterface::SAVE_ONLY_CODES} — a 4xx-class
   *   condition the HTTP boundary maps to 422 with the per-error detail.
   */
  private function validateDefinition(WorkflowDefinitionInterface $workflow): void {
    $result = $this->validator->validate(
      $workflow->getNodes(),
      $workflow->getEdges(),
      $workflow->getInputPorts(),
      $workflow->getOutputPorts(),
    );
    if ($result->isValid()) {
      return;
    }

    $blockingErrors = array_values(array_filter(
      $result->getErrors(),
      static fn ($error): bool => !in_array($error->getCode(), WorkflowValidatorInterface::SAVE_ONLY_CODES, TRUE),
    ));
    if ($blockingErrors === []) {
      // Every error is save-only (e.g. R14): nothing here blocks execution
      // of an already-stored definition. Launch proceeds.
      return;
    }

    $details = implode('; ', array_map(
      static fn ($error): string => $error->getCode() . ': ' . $error->getMessage(),
      $blockingErrors,
    ));
    $this->logger->warning('Refused to launch invalid workflow @workflow: @details', [
      '@workflow' => (string) $workflow->id(),
      '@details' => $details,
    ]);
    throw new WorkflowLaunchValidationException(
      'Workflow ' . (string) $workflow->id()
      . ' failed validation and cannot be launched: ' . $details,
      $result,
    );
  }

  /**
   * Builds the run's tool plan from the workflow's (metadata-enriched) graph.
   *
   * Uses the same construction the orchestrators use for their run graph, so
   * the plan the launcher stamps is the one they would have built.
   *
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow being launched.
   * @param \Drupal\flowdrop\DTO\Tool\ToolPlanBinding|null $binding
   *   Tools the caller bound to one exposed tool port, or NULL.
   *
   * @return array<string, mixed>|null
   *   The plan's array form, or NULL when no builder is wired (the executor
   *   then builds one on first use).
   *
   * @throws \Drupal\flowdrop_workflow_executor\Exception\WorkflowLaunchException
   *   When the tool wiring is invalid — refused before anything is persisted.
   */
  private function buildToolPlan(WorkflowDefinitionInterface $workflow, ?ToolPlanBinding $binding): ?array {
    if ($binding !== NULL) {
      $binding = $this->authorizeToolBinding($binding);
    }
    if ($this->toolPlanBuilder === NULL) {
      return NULL;
    }
    $graphData = $workflow->getGraphData();
    if ($this->nodeMetadataResolver !== NULL) {
      $graphData = $this->nodeMetadataResolver->enrichWorkflow($graphData);
    }
    $graph = DependencyGraph::fromWorkflow(WorkflowDTO::fromArray($graphData));
    try {
      return $this->toolPlanBuilder->build($graph, $workflow->getInputPorts(), $binding)->toArray();
    }
    catch (ToolWiringException $e) {
      $this->logger->warning('Refused to launch workflow @workflow: @details', [
        '@workflow' => (string) $workflow->id(),
        '@details' => $e->getMessage(),
      ]);
      throw new WorkflowLaunchException(
        'Workflow ' . (string) $workflow->id()
        . ' cannot be launched: ' . $e->getMessage(),
        0,
        $e,
      );
    }
  }

  /**
   * Authorizes a caller's binding through the shared authorizer.
   *
   * The launcher has no parent context to verify a `parent` claim against,
   * so through this door a parent claim is refused like any unbacked claim;
   * a parent run forwards through WorkflowExecutionService.
   *
   * @throws \Drupal\flowdrop_workflow_executor\Exception\WorkflowLaunchException
   *   When the caller may not bind these tools — including when no authorizer
   *   is wired: with nobody to ask, the answer is no.
   */
  private function authorizeToolBinding(ToolPlanBinding $binding): ToolPlanBinding {
    try {
      if ($this->toolBindingAuthorizer === NULL) {
        throw new ToolBindingRefusedException('Tool bindings cannot be authorized: no authorizer is available.');
      }
      return $this->toolBindingAuthorizer->authorize($binding, []);
    }
    catch (ToolBindingRefusedException $e) {
      throw new WorkflowLaunchException($e->getMessage(), 0, $e);
    }
  }

  /**
   * Validates caller inputs against the workflow's declared input ports.
   *
   * Rejects unknown port names (which the schema resolver would otherwise
   * silently drop), missing required ports, and values that violate the
   * type/enum constraints in the stored parameter-schema snapshot — the
   * published contract callers code against. Inputs without a snapshot
   * fragment (workflows saved before snapshots existed) skip the value
   * check; the processor still validates on execution.
   *
   * The checks themselves live in WorkflowInputChecker so the session-turn
   * door reaches the identical verdict on the identical body; only the
   * exception type is this door's own.
   *
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow being launched.
   * @param array<string, mixed> $inputs
   *   The caller-supplied inputs, keyed by port name.
   *
   * @throws \Drupal\flowdrop_workflow_executor\Exception\InvalidLaunchInputException
   */
  private function validateInputs(WorkflowDefinitionInterface $workflow, array $inputs): void {
    $refusal = WorkflowInputChecker::check($workflow, $inputs);
    if ($refusal !== NULL) {
      throw new InvalidLaunchInputException($refusal);
    }
  }

  /**
   * Resolves the orchestrator type (and matching pipeline bundle).
   *
   * The workflow's declared `orchestrator_settings` (in its metadata)
   * wins; defaults to ASYNCHRONOUS for headless launches.
   *
   * @return array{0: string, 1: string}
   *   [orchestrator namespaced id, pipeline bundle].
   */
  private function resolveOrchestratorAndBundle(WorkflowDefinitionInterface $workflow): array {
    $metadata = $workflow->getMetadata();
    $rawSettings = $metadata['orchestrator_settings'] ?? [];
    $orchestratorSettings = [];
    if (is_array($rawSettings)) {
      foreach ($rawSettings as $key => $value) {
        $orchestratorSettings[(string) $key] = $value;
      }
    }

    return $this->resolveOrchestrator($orchestratorSettings);
  }

  /**
   * Resolves orchestrator settings to a namespaced type and pipeline bundle.
   *
   * @param array<string, mixed> $orchestratorSettings
   *   Orchestrator settings (`type`).
   *
   * @return array{0: string, 1: string}
   *   [orchestrator namespaced id, pipeline bundle].
   */
  private function resolveOrchestrator(array $orchestratorSettings): array {
    $orchestrator = $this->orchestratorHelper->getInstanceFromSettings(
      $orchestratorSettings,
      OrchestratorHelperInterface::ASYNCHRONOUS,
    );
    // The OrchestratorPluginInterface exposes a plugin id; namespaced form
    // is `<provider>:<id>`. We use the bundle resolver below rather than
    // string-matching the plugin id ourselves.
    $bundle = $this->pipelineStorageRegistry->getBundleForOrchestrator($orchestrator);

    // The orchestrator plugin manager already namespaces plugin ids as
    // `<provider>:<id>` during discovery, so getPluginId() is the
    // namespaced type. (Re-prepending the provider here used to double the
    // namespace — `flowdrop_runtime:flowdrop_runtime:asynchronous` — which
    // broke both the async queue-dispatch detection and the
    // orchestrator_type stamp the executor resolver routes by.)
    $orchestratorType = $orchestrator->getPluginId();

    return [$orchestratorType, $bundle];
  }

  /**
   * Creates and persists the pipeline entity in PENDING state.
   *
   * The resolved namespaced orchestrator type is stamped into the
   * pipeline's execution context so post-creation execution paths
   * (DeferredPipelineProcessor, interrupt resume) route the pipeline to
   * the executor its workflow declared.
   *
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow being launched.
   * @param string $bundle
   *   The pipeline entity bundle to create.
   * @param array<string, mixed> $initialData
   *   The initial pipeline input data.
   * @param string|null $sessionId
   *   The session ID to associate the pipeline with, if any.
   * @param string $orchestratorType
   *   The namespaced orchestrator type to stamp into the execution context.
   * @param array<string, mixed>|null $toolPlan
   *   The run's tool plan (array form) to stamp on creation, or NULL.
   * @param array<string, mixed> $pipelineValues
   *   Extra values: `started_by`, and scheduling settings.
   */
  private function createPipeline(
    WorkflowDefinitionInterface $workflow,
    string $bundle,
    array $initialData,
    ?string $sessionId,
    string $orchestratorType,
    ?array $toolPlan = NULL,
    array $pipelineValues = [],
  ): FlowDropPipelineRuntimeInterface {
    /** @var array<string, mixed>|null $toolPlan */
    $storage = $this->pipelineStorageRegistry->getStorage($bundle);

    $createValues = [
      'bundle' => $bundle,
      'label' => 'Launch ' . (string) $workflow->id() . ' ' . gmdate('Y-m-d H:i:s'),
      'workflow_id' => (string) $workflow->id(),
      'input_data' => $initialData,
      'status' => PipelineStatus::Pending->value,
    ];
    if ($sessionId !== NULL && $sessionId !== '') {
      $createValues['session_id'] = $sessionId;
    }
    foreach (['max_concurrent_jobs', 'job_priority_strategy', 'retry_strategy'] as $setting) {
      if (isset($pipelineValues[$setting])) {
        $createValues[$setting] = $pipelineValues[$setting];
      }
    }

    /** @var \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface $pipeline */
    $pipeline = $storage->create($createValues);
    // The execution_context field is JSON-encoded by its setter; it cannot
    // be passed as a raw create value.
    $pipeline->setExecutionContext(['orchestrator_type' => $orchestratorType]);
    // The plan rides on the same save as the rest of the row: one insert, and
    // never a pipeline that exists without the plan it was launched with.
    if ($toolPlan !== NULL) {
      $pipeline->setToolPlan($toolPlan);
    }
    // Provenance: who or what started the run (a call, a firing). Stored on
    // the pipeline entity; an in-memory run has nowhere to keep it.
    $startedBy = $pipelineValues['started_by'] ?? NULL;
    if (is_array($startedBy) && $pipeline instanceof FlowDropPipelineInterface) {
      $pipeline->setStartedBy(self::stringKeyedArray($startedBy));
    }
    $storage->save($pipeline);

    return $pipeline;
  }

  /**
   * Dispatches a created+generated pipeline to its execution path.
   *
   * @return bool
   *   TRUE if execution is queued to a worker; FALSE if it runs in this
   *   process (post-response destruct, or inline when $wait is set).
   */
  private function dispatch(FlowDropPipelineRuntimeInterface $pipeline, bool $isAsync, bool $wait): bool {
    if ($isAsync) {
      // markAsStarted before enqueue so a polling client sees RUNNING
      // immediately rather than briefly PENDING. Mirrors the form's
      // resumePipeline pattern.
      $pipeline->markAsStarted();
      if ($pipeline instanceof FlowDropPipelineInterface) {
        $pipeline->save();
      }
      $this->queueFactory->get(self::PIPELINE_EXECUTION_QUEUE)->createItem([
        'pipeline_id' => $pipeline->id(),
        'action' => 'execute',
      ]);
      return TRUE;
    }

    if ($wait) {
      // Sync (or stategraph) with wait — run inline, in this request,
      // before launch() returns.
      $this->deferredPipelineProcessor->executeNow($pipeline);
      return FALSE;
    }

    // Sync (or stategraph) — run in this PHP process after response flush.
    $this->deferredPipelineProcessor->schedule($pipeline);
    return FALSE;
  }

  /**
   * Re-keys an array with string keys.
   *
   * @param array<mixed> $values
   *   The array.
   *
   * @return array<string, mixed>
   *   The same values, string-keyed.
   */
  private static function stringKeyedArray(array $values): array {
    $keyed = [];
    foreach ($values as $key => $value) {
      $keyed[(string) $key] = $value;
    }
    return $keyed;
  }

}
