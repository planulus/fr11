<?php

declare(strict_types=1);

namespace Drupal\flowdrop_runtime\Service\Runtime;

use Drupal\Component\Plugin\Exception\PluginException;
use Drupal\flowdrop\Constants\ReservedName;
use Drupal\flowdrop\DTO\Output;
use Drupal\flowdrop\Utility\PortExposure;
use Drupal\flowdrop\Exception\RetryableExceptionInterface;
use Drupal\flowdrop\Exception\WorkflowStopException;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\flowdrop\DTO\ExecutionContextDTO;
use Drupal\flowdrop\DTO\ParameterBag;
use Drupal\flowdrop\DTO\ParameterBagInterface;
use Drupal\flowdrop\DTO\Tool\ToolCollectionInterface;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\ExecutionContextAwareInterface;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\FlowDropNodeProcessorInterface;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\HasSideEffectsInterface;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\ResumableNodeProcessorInterface;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\ToolsAwareInterface;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\TriggerNodeProcessorInterface;
use Drupal\flowdrop\Service\FlowDropNodeProcessorPluginManager;
use Drupal\flowdrop_orchestration\DTO\ResolvedInterruptInterface;
use Drupal\flowdrop_orchestration\Exception\ConfirmationDeclinedException;
use Drupal\flowdrop_orchestration\Gate\ConfirmationGateInterface;
use Drupal\flowdrop_orchestration\Gate\ConfirmationGateRequest;
use Drupal\flowdrop_node_type\ConfirmationSettings;
use Drupal\flowdrop_node_type\FlowDropNodeTypeInterface;
use Drupal\flowdrop_runtime\Constants\ExecutionStatus;
use Drupal\flowdrop_runtime\DTO\Runtime\NodeExecutionContext;
use Drupal\flowdrop_runtime\DTO\Runtime\NodeExecutionResult;
use Drupal\flowdrop_orchestration\Exception\InterruptExceptionInterface;
use Drupal\flowdrop_runtime\Exception\NonSerializableOutputException;
use Drupal\flowdrop_runtime\Exception\ParameterMissingSkipException;
use Drupal\flowdrop_runtime\Exception\RuntimeException;
use Drupal\flowdrop_runtime\Service\Logging\ExecutionLoggerInterface;
use Drupal\flowdrop_runtime\Event\JobInterruptCaughtEvent;
use Drupal\flowdrop_runtime\Event\NodeCompletedEvent;
use Drupal\flowdrop_runtime\Service\ParameterResolverInterface;
use Drupal\flowdrop_runtime\Service\RealTime\RealTimeManagerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * Core node runtime service with Unified Parameter System support.
 *
 * This service executes nodes using the Unified Parameter System:
 * 1. Loads the node type entity and its parameter configuration
 * 2. Gets the plugin's parameter schema
 * 3. Uses ParameterResolver to resolve parameters from multiple sources
 * 4. Executes the plugin with resolved parameters.
 *
 * All routine logging is handled via ExecutionLoggerInterface, which
 * provides centralized, verbosity-controlled logging.
 *
 * @internal This class is not part of the public API and may change without notice.
 *
 * @see docs/development/unified-parameter-system-spec.md
 * @see \Drupal\flowdrop_runtime\Service\Logging\ExecutionLoggerInterface
 */
class NodeRuntimeService implements NodeRuntimeServiceInterface {

  /**
   * Constructs a NodeRuntimeService.
   *
   * @param \Drupal\flowdrop_runtime\Service\Logging\ExecutionLoggerInterface $executionLogger
   *   The centralized execution logger.
   * @param \Symfony\Component\EventDispatcher\EventDispatcherInterface $eventDispatcher
   *   The event dispatcher.
   * @param \Drupal\flowdrop\Service\FlowDropNodeProcessorPluginManager $nodeProcessorManager
   *   The node processor plugin manager.
   * @param \Drupal\flowdrop_runtime\Service\RealTime\RealTimeManagerInterface $realTimeManager
   *   The real-time manager.
   * @param \Drupal\flowdrop_runtime\Service\ParameterResolverInterface $parameterResolver
   *   The parameter resolver.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\flowdrop_orchestration\Gate\ConfirmationGateInterface|null $confirmationGate
   *   The confirmation gate's consent store, injected optionally
   *   (implementation lives in flowdrop_interrupt). NULL when that module is
   *   absent — there is then no interrupt channel to pause through, so the
   *   gate is skipped entirely.
   */
  public function __construct(
    private readonly ExecutionLoggerInterface $executionLogger,
    private readonly EventDispatcherInterface $eventDispatcher,
    private readonly FlowDropNodeProcessorPluginManager $nodeProcessorManager,
    private readonly RealTimeManagerInterface $realTimeManager,
    private readonly ParameterResolverInterface $parameterResolver,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly ?ConfirmationGateInterface $confirmationGate = NULL,
  ) {}

  /**
   * Execute a single node with real-time updates.
   *
   * This method uses the Unified Parameter System to resolve parameters
   * from runtime inputs, workflow values, and defaults before execution.
   *
   * @param string $executionId
   *   The execution ID.
   * @param string $nodeId
   *   The node instance ID.
   * @param string $nodeType
   *   The node type ID (FlowDropNodeType entity ID).
   * @param array<string, mixed> $runtimeInputs
   *   Runtime inputs from upstream connections.
   * @param array<string, mixed> $workflowValues
   *   Workflow-level configuration values.
   * @param \Drupal\flowdrop_runtime\DTO\Runtime\NodeExecutionContext $context
   *   The execution context.
   * @param \Drupal\flowdrop\DTO\Tool\ToolCollectionInterface|null $tools
   *   Tools wired to this node, injected when the processor is ToolsAware.
   * @param callable|null $configureProcessor
   *   Optional hook called with the processor instance after the built-in
   *   capability injection, before parameter resolution. Lets orchestrators
   *   inject orchestrator-specific capabilities without the runtime
   *   depending on those modules.
   *
   * @return \Drupal\flowdrop_runtime\DTO\Runtime\NodeExecutionResult
   *   The execution result. A skipped result (isSkipped()) means a required
   *   `when_missing: skip` parameter had nothing to resolve: no processor ran,
   *   nothing was announced beyond the start, and the caller must record the
   *   node as skipped (CFG-21).
   *
   * @throws \Drupal\flowdrop_runtime\Exception\RuntimeException
   *   When node execution fails.
   */
  public function executeNode(
    string $executionId,
    string $nodeId,
    string $nodeType,
    array $runtimeInputs,
    array $workflowValues,
    NodeExecutionContext $context,
    ?ToolCollectionInterface $tools = NULL,
    ?callable $configureProcessor = NULL,
  ): NodeExecutionResult {
    // Log node start via centralized logger.
    $this->executionLogger->logNodeStart($executionId, $nodeId, $nodeType);

    // Update node status to running.
    // The broadcast payload names the node-type entity ID `node_type_id`, the
    // one spelling that concept has anywhere in the system.
    $this->realTimeManager->updateNodeStatus($executionId, $nodeId, ExecutionStatus::RUNNING, [
      "node_type_id" => $nodeType,
      "start_time" => time(),
    ]);

    $startTime = microtime(TRUE);

    try {
      // Load the node type entity.
      $nodeTypeEntity = $this->loadNodeTypeEntity($nodeType);
      $executorPlugin = $nodeTypeEntity->getExecutorPlugin();

      // Get the node processor plugin.
      $processor = $this->nodeProcessorManager->createInstance($executorPlugin);

      // Inject execution context for processors that need it.
      // This provides type-safe access to workflow data, IDs, and metadata.
      if ($processor instanceof ExecutionContextAwareInterface) {
        $executionContext = $this->buildExecutionContext($executionId, $nodeId, $context);
        $processor->setExecutionContext($executionContext);
      }

      // Inject connected tools for processors that consume them.
      if ($tools !== NULL && $processor instanceof ToolsAwareInterface) {
        $processor->setTools($tools);
      }

      // Let the caller inject orchestrator-specific capabilities (e.g.
      // StateGraph state) the runtime cannot know about.
      if ($configureProcessor !== NULL) {
        $configureProcessor($processor);
      }

      // Merge per-node initialData into runtime inputs.
      // If initialData contains an entry keyed by this node's ID, merge it
      // as a fallback — runtime inputs from edges take precedence.
      $allInitialData = $context->getInitialData();
      if (isset($allInitialData[$nodeId]) && is_array($allInitialData[$nodeId])) {
        $runtimeInputs = array_merge(self::stringKeyed($allInitialData[$nodeId]), $runtimeInputs);
      }
      elseif ($processor instanceof TriggerNodeProcessorInterface
        && ($allInitialData['trigger_node_id'] ?? NULL) === $nodeId
        && !array_key_exists(ReservedName::PORT_EVENT, $runtimeInputs)) {
        // 2.x compatibility, remove in 3.0: a run queued before triggers
        // received their event on the `event` input carries the event as a
        // flat bag naming the trigger that fired, and nothing keyed to it.
        // Without this its trigger would have nothing to resolve and skip.
        $runtimeInputs[ReservedName::PORT_EVENT] = $allInitialData;
      }

      // Resolve parameters using the Unified Parameter System.
      try {
        $parameterBag = $this->resolveParameters(
          $processor,
          $nodeTypeEntity,
          $runtimeInputs,
          $workflowValues
        );
      }
      catch (ParameterMissingSkipException $skip) {
        // A required `when_missing: skip` parameter had nothing to resolve
        // (CFG-21): the node is skipped, not failed. No processor runs and
        // there is no output to store or route. The caller records the skip
        // as BR-7 records one (log, real-time SKIPPED, NodeSkippedEvent), so
        // nothing is announced here: announcing completion or failure would
        // be wrong, and announcing the skip twice would be noise.
        return NodeExecutionResult::skipped(
          nodeId: $nodeId,
          nodeType: $nodeType,
          parameterName: $skip->getParameterName(),
          executionTime: microtime(TRUE) - $startTime,
          context: $context,
        );
      }

      // Log parameters at appropriate verbosity level.
      $this->executionLogger->logParameters($executionId, $nodeId, $parameterBag);

      // Execute using the unified parameter execution path.
      try {
        $contextMetadata = $context->getMetadata();
        $executingJobId = is_numeric($contextMetadata['job_id'] ?? NULL)
          ? (int) $contextMetadata['job_id']
          : NULL;
        $resumeInterrupt = $this->resolveResumeInterrupt($processor, $parameterBag, $executingJobId);

        // The confirmation gate fires only on the process() direction —
        // after parameter resolution (so the operator sees the resolved
        // arguments they are approving) and before the processor runs. A
        // resume() invocation continues a side effect that already passed
        // the gate, so gating it again would deadlock resumable
        // side-effecting nodes (gate consent is consume-once, and the
        // node's own resume interrupt is a different question).
        if ($resumeInterrupt === NULL
          && $this->confirmationGate !== NULL
          && $this->requiresConfirmation($nodeTypeEntity, $runtimeInputs, $workflowValues, $executorPlugin)) {
          $this->confirmationGate->enforce($this->buildGateRequest(
            $executionId,
            $nodeId,
            $executingJobId,
            $nodeTypeEntity,
            $parameterBag,
            $runtimeInputs,
            $workflowValues,
          ));
        }

        // resolveResumeInterrupt() only returns an interrupt for a resumable
        // processor; repeat the check here so that guarantee is visible where
        // resume() is actually called.
        $result = $resumeInterrupt !== NULL && $processor instanceof ResumableNodeProcessorInterface
          ? $processor->resume($resumeInterrupt, $parameterBag)
          : $processor->process($parameterBag);

        // Drop the values of any output ports the author left not-exposed
        // before anything else observes them. In v2 exposure is semantic: a
        // not-exposed output port's data must not leave the node. Filtering at
        // this production point keeps it out of the unified output below, job
        // records, checkpoints, real-time updates, and any tool result handed
        // back to a model — it is never serialized or stored anywhere.
        $result = $this->filterUnexposedOutputs($result, $processor, $workflowValues, $nodeTypeEntity->getOutputs());

        // Compose unified "output" port (reserved name) if configured.
        // This provides all exposed outputs as a single JSON object.
        if ($nodeTypeEntity->isUnifiedOutputExposed()) {
          $result["output"] = $this->composeUnifiedOutput($result, $nodeTypeEntity);
        }

        // Reject output json_encode cannot faithfully persist before it is
        // wrapped. Every engine stores node output through json_encode (job
        // records, StateGraph checkpoints), which silently emits {} for a
        // value it cannot represent — an entity, Url, Markup, closure or
        // resource — so the loss would otherwise surface as empty data at a
        // downstream node, or not at all on the in-memory synchronous path.
        // The thrown NonSerializableOutputException is a \RuntimeException, so
        // the inner catch below converts it to a non-retryable error Output:
        // it is not RetryableExceptionInterface (retrying a deterministic
        // output bug is pointless), so it takes the node's normal failure path
        // — error-edge routing if the author declared one, else failing the
        // run. Runs after filterUnexposedOutputs so a dropped, never-persisted
        // value is not policed.
        $this->assertSerializableOutput($result, $nodeId, $executorPlugin);

        $output = new Output();
        // Convert the result to output format first: fromArray() replaces the
        // internal data wholesale, so the status must be stamped afterwards.
        $output->fromArray($result);
        $output->setSuccess();
      }
      catch (ConfirmationDeclinedException $exception) {
        // The operator said "no" to this exact call: the processor was never
        // invoked, and the verdict rides the node's normal error channel —
        // error-edge routing where the author declared one, else the run's
        // default failure behavior; a tool consumer receives it as a
        // structured denial result. The decline facts travel as
        // error_details metadata so the error-edge payload can carry them.
        $output = new Output();
        $output->setError($exception->getMessage(), ConfirmationDeclinedException::ERROR_CODE);
        $output->addMetadata('error_details', [
          'type' => ConfirmationDeclinedException::ERROR_CODE,
          'reason' => $exception->reason,
          'declined_by' => $exception->declinedBy,
          'declined_at' => $exception->declinedAt,
          'interrupt_id' => $exception->interruptId,
        ]);
      }
      catch (\RuntimeException $exception) {
        // A node processor failure surfaces as an error-status Output rather
        // than propagating; the orchestrator turns that into a failed job.
        // The exception type itself does not survive past this point, so
        // preserve whether the failure is retryable (the Phase 1 marker) as
        // output metadata for the orchestrator's retry policy to act on.
        $output = new Output();
        $output->setError($exception->getMessage());
        if ($exception instanceof RetryableExceptionInterface) {
          $output->addMetadata('error_retryable', TRUE);
        }
      }

      $executionTime = microtime(TRUE) - $startTime;

      // Create execution result.
      $result = new NodeExecutionResult(
        nodeId: $nodeId,
        output: $output,
        status: $output->getStatus(),
        executionTime: $executionTime,
        nodeType: $nodeType,
        timestamp: time(),
        context: $context
      );

      // Update node status to complete.
      $this->realTimeManager->updateNodeStatus($executionId, $nodeId, ExecutionStatus::COMPLETED, [
        "execution_time" => $executionTime,
        "output_size" => strlen(serialize($output->toArray())),
        "end_time" => time(),
      ]);

      // Dispatch node execution completed event.
      $event = new NodeCompletedEvent(
        result: $result,
        executionId: $executionId,
        nodeId: $nodeId,
        executionTime: $executionTime,
        timestamp: time(),
      );
      $this->eventDispatcher->dispatch($event, NodeCompletedEvent::NAME);

      // Log completion via centralized logger.
      $this->executionLogger->logNodeComplete($executionId, $result);

      return $result;
    }
    catch (InterruptExceptionInterface $e) {
      // Bridge to flowdrop_interrupt without a hard module dependency. The
      // flowdrop_interrupt subscriber persists descriptor-shape exceptions,
      // marks the job interrupted directly, and attaches the resulting
      // entity to the event. The exception itself is immutable — read the
      // entity from the event, not from the exception.
      $metadata = $context->getMetadata();
      $sessionId = is_numeric($metadata['session_id'] ?? NULL) ? (int) $metadata['session_id'] : NULL;
      $jobId = is_numeric($metadata['job_id'] ?? NULL) ? (int) $metadata['job_id'] : NULL;
      $pipelineIdRaw = $context->getPipelineId();
      $event = new JobInterruptCaughtEvent(
        exception: $e,
        workflowId: $context->getWorkflowId(),
        pipelineId: $pipelineIdRaw !== '' ? $pipelineIdRaw : NULL,
        nodeId: $nodeId,
        jobId: $jobId,
        sessionId: $sessionId,
      );
      $this->eventDispatcher->dispatch($event, JobInterruptCaughtEvent::NAME);

      // Read the (possibly newly-persisted) entity from the event for
      // real-time status updates. For legacy-shape exceptions the
      // subscriber attaches the pre-existing entity; for descriptor-shape
      // it attaches the just-persisted one.
      $interrupt = $event->getInterrupt();
      $interruptId = $interrupt?->getInterruptId() ?? '';
      $interruptType = $interrupt?->getInterruptTypeId() ?? '';
      $executionTime = microtime(TRUE) - $startTime;
      $this->realTimeManager->updateNodeStatus($executionId, $nodeId, ExecutionStatus::INTERRUPTED, [
        "interrupt_id" => $interruptId,
        "interrupt_type" => $interruptType,
        "execution_time" => $executionTime,
        "end_time" => time(),
      ]);
      throw $e;
    }
    catch (WorkflowStopException $e) {
      // A terminal node signals a clean stop, not a failure. Extends
      // \Exception (not \RuntimeException), so it skipped the inner
      // error-routing catch; re-throw it unchanged here — before the generic
      // \Exception catch below, which would otherwise re-wrap it into a
      // RuntimeException and lose the stop signal — so the orchestrator can map
      // it to a completed run. The node itself completed its intent.
      $executionTime = microtime(TRUE) - $startTime;
      $this->realTimeManager->updateNodeStatus($executionId, $nodeId, ExecutionStatus::COMPLETED, [
        "execution_time" => $executionTime,
        "end_time" => time(),
      ]);
      throw $e;
    }
    catch (\Exception $e) {
      $executionTime = microtime(TRUE) - $startTime;

      // Update node status to failed.
      $this->realTimeManager->updateNodeStatus($executionId, $nodeId, ExecutionStatus::FAILED, [
        "error" => $e->getMessage(),
        "execution_time" => $executionTime,
        "end_time" => time(),
      ]);

      // Log failure via centralized logger.
      $this->executionLogger->logNodeFailure($executionId, $nodeId, $e, $executionTime);

      throw new RuntimeException(
        "Node execution failed for {$nodeId}: " . $e->getMessage(),
        0,
        $e
      );
    }
  }

  /**
   * Asserts a node's output contains only json_encode-safe values.
   *
   * The three execution engines gather inputs differently but all converge on
   * this service and persist output through json_encode (job records,
   * StateGraph checkpoints). json_encode does not throw on an object it cannot
   * represent — it silently emits an empty object — so a stray entity, Url,
   * Markup, closure or resource in the output round-trips to nothing and the
   * loss only shows up as empty data at a downstream node, or not at all in
   * the in-memory synchronous path. Validating the composed output here, at
   * the single waist every engine shares, turns that silent corruption into a
   * loud, node-scoped failure.
   *
   * Called from within executeNode()'s processor try block, so the thrown
   * NonSerializableOutputException — a \RuntimeException — is caught by the
   * inner handler and converted to a non-retryable error Output (it is not
   * RetryableExceptionInterface). The node then follows its normal failure
   * path: error-edge routing where declared, else failing the run.
   *
   * We check against json_encode's own contract rather than the Symfony/Drupal
   * serializer: an entity normalises fine through the serializer but this
   * pipeline stores raw json_encode output, where it does not. Allowed leaves
   * are therefore scalars, null, arrays, stdClass, and \JsonSerializable — the
   * interface json_encode honours.
   *
   * @param array<string, mixed> $output
   *   The composed node output, before it is wrapped in an Output DTO.
   * @param string $nodeId
   *   The node id, for the error message.
   * @param string $executorPlugin
   *   The executor plugin id, for the error message.
   *
   * @throws \Drupal\flowdrop_runtime\Exception\NonSerializableOutputException
   *   When a value json_encode cannot faithfully persist is found.
   */
  protected function assertSerializableOutput(array $output, string $nodeId, string $executorPlugin): void {
    $this->assertSerializableValue($output, $nodeId, $executorPlugin, 'output');
  }

  /**
   * Recursively validates a single output value for json_encode safety.
   *
   * @param mixed $value
   *   The value to validate.
   * @param string $nodeId
   *   The node id, for the error message.
   * @param string $executorPlugin
   *   The executor plugin id, for the error message.
   * @param string $path
   *   Dotted path to $value within the output, for the error message.
   *
   * @throws \Drupal\flowdrop_runtime\Exception\NonSerializableOutputException
   *   When $value (or a nested value) cannot be faithfully json_encoded.
   */
  private function assertSerializableValue(mixed $value, string $nodeId, string $executorPlugin, string $path): void {
    if ($value === NULL || is_scalar($value)) {
      return;
    }
    if (is_array($value)) {
      foreach ($value as $key => $item) {
        $this->assertSerializableValue($item, $nodeId, $executorPlugin, $path . '.' . $key);
      }
      return;
    }
    // stdClass round-trips through json_encode, but its properties may not —
    // recurse so a nested entity is still caught.
    if ($value instanceof \stdClass) {
      foreach (get_object_vars($value) as $key => $item) {
        $this->assertSerializableValue($item, $nodeId, $executorPlugin, $path . '.' . $key);
      }
      return;
    }
    // Objects that explicitly opt into json_encode are safe by contract.
    if ($value instanceof \JsonSerializable) {
      return;
    }
    $type = is_object($value) ? get_class($value) : gettype($value);
    throw new NonSerializableOutputException(sprintf(
      'Node "%s" (plugin "%s") returned a non-serializable value at "%s": %s. Node output is persisted via json_encode across all execution engines and must contain only JSON-safe values — reduce entities to a reference such as {entity_type, id} and cast Markup/Url objects to strings before returning them.',
      $nodeId,
      $executorPlugin,
      $path,
      $type,
    ));
  }

  /**
   * Resolves the interrupt entity for a resume invocation.
   *
   * Detects four conditions and returns a ResolvedInterruptInterface only
   * when all four hold:
   *
   *  1. The parameter bag carries a `__interrupt_id__` (orchestrator
   *     injected this for jobs whose metadata.interrupt_id is set).
   *  2. The processor opts into the resume hook by implementing
   *     {@see ResumableNodeProcessorInterface}.
   *  3. The pointed-to interrupt has reached a terminal state — signalled
   *     by `getResolvedAt() !== NULL`. Pending interrupts fall through to
   *     `process()` (typically a race condition during pipeline resume).
   *  4. The interrupt is OWNED by the executing job: its `getJobId()`
   *     matches $executingJobId. A resolution is the answer to one specific
   *     question asked by one specific job; job metadata can carry a foreign
   *     interrupt UUID (loop-iteration clones, retries, copies), and
   *     honoring it would replay another execution's answer — for HITL
   *     gates, a silent auto-approve. Strict on missing data: if either id
   *     is NULL the interrupt is NOT honored, because falling through to
   *     `process()` re-asks the question, which is always the safe
   *     direction for a consent gate.
   *
   * Returns NULL otherwise — the caller invokes `process()` as before.
   * The runtime intentionally does not import flowdrop_interrupt types;
   * the load goes through entity_type.manager with the entity type ID as
   * a string and the result is narrowed by the orchestration-layer
   * interface.
   */
  protected function resolveResumeInterrupt(
    FlowDropNodeProcessorInterface $processor,
    ParameterBagInterface $parameterBag,
    ?int $executingJobId,
  ): ?ResolvedInterruptInterface {
    if (!$processor instanceof ResumableNodeProcessorInterface) {
      return NULL;
    }
    $interruptId = $parameterBag->get('__interrupt_id__');
    if (!is_scalar($interruptId) || (string) $interruptId === '') {
      return NULL;
    }
    if (!$this->entityTypeManager->hasDefinition('flowdrop_interrupt')) {
      return NULL;
    }
    $entities = $this->entityTypeManager
      ->getStorage('flowdrop_interrupt')
      ->loadByProperties(['uuid' => (string) $interruptId]);
    $entity = reset($entities) ?: NULL;
    if (!$entity instanceof ResolvedInterruptInterface) {
      return NULL;
    }
    // A gate interrupt is the runtime's own question, never the processor's.
    // A node can be both resumable AND side-effecting (call-and-wait), so
    // job metadata can legitimately point at a gate interrupt at the moment
    // the node resumes past the gate — handing that resolution to the
    // processor's resume() would feed it the operator's consent instead of
    // its own answer. Fall through to process(); the gate consumes its
    // consent there.
    if ($this->confirmationGate?->isGateInterrupt($entity)) {
      return NULL;
    }
    // Pending interrupts: keep the job interrupted; do NOT call resume().
    if ($entity->getResolvedAt() === NULL) {
      return NULL;
    }
    // Ownership gate: only the job that raised the interrupt may consume
    // its resolution. Foreign or unverifiable interrupts fall through to
    // process(), which re-asks — the safe direction for a consent gate.
    $ownerJobId = $entity->getJobId();
    if ($executingJobId === NULL || $ownerJobId === NULL || $ownerJobId !== $executingJobId) {
      return NULL;
    }
    return $entity;
  }

  /**
   * Resolves whether this execution must pass the confirmation gate.
   *
   * Governance-first resolution (spec RT-GATE-7): the node type's
   * ConfirmationSettings declare the policy and, per mode, which controls
   * may change it — nothing arrives through a control the admin has not
   * granted, and a stored choice whose control was since revoked is
   * ignored. In order:
   * 1. an allowed dynamic `require` whose runtime input is truthy → ask;
   * 2. an allowed instance-level author choice → its value;
   * 3. the stored policy;
   * 4. derived from the executor plugin's HasSideEffectsInterface — at gate
   *    time, from the plugin class, never baked into stored config, so a
   *    plugin that adopts the marker later re-gates existing config
   *    automatically (fail closed).
   *
   * The derivation resolves the plugin strictly (spec RT-GATE-11): the
   * manager's probe-freely reading of an unresolvable plugin as "no side
   * effects" would silently ungate the node, and deriving to "ask" instead
   * would spend an operator's approval on an action createInstance() can
   * never execute. So an unresolvable definition or class throws here —
   * the node fails like any other unresolvable plugin, no interrupt raised.
   *
   * @param \Drupal\flowdrop_node_type\FlowDropNodeTypeInterface $nodeTypeEntity
   *   The node type entity.
   * @param array<string, mixed> $runtimeInputs
   *   The node's runtime inputs; the reserved `requiresConfirmation` key
   *   carries the dynamic escalation value when wired.
   * @param array<string, mixed> $workflowValues
   *   The node instance config; the reserved `requiresConfirmation` key
   *   carries the author's choice.
   * @param string $executorPlugin
   *   The executor plugin ID, for interface derivation.
   *
   * @return bool
   *   TRUE when the gate must be enforced before process().
   *
   * @throws \Drupal\Component\Plugin\Exception\PluginException
   *   When the policy must derive and the executor plugin's definition or
   *   class cannot be resolved.
   */
  protected function requiresConfirmation(
    FlowDropNodeTypeInterface $nodeTypeEntity,
    array $runtimeInputs,
    array $workflowValues,
    string $executorPlugin,
  ): bool {
    $settings = $nodeTypeEntity->getConfirmation();
    if ($this->dynamicEscalation($settings, $runtimeInputs) === TRUE) {
      return TRUE;
    }
    $author = $this->normalizeAuthorChoice($workflowValues[ReservedName::REQUIRES_CONFIRMATION] ?? NULL);
    if ($author !== NULL
      && $settings->authorMay($author ? ConfirmationSettings::CONTROL_REQUIRE : ConfirmationSettings::CONTROL_WAIVE)) {
      return $author;
    }
    return $settings->policyAsBool() ?? $this->deriveFromPlugin($executorPlugin);
  }

  /**
   * Derives the gate flag from the executor plugin, failing closed.
   *
   * @param string $executorPlugin
   *   The executor plugin ID.
   *
   * @return bool
   *   TRUE when the plugin class implements HasSideEffectsInterface.
   *
   * @throws \Drupal\Component\Plugin\Exception\PluginException
   *   When the plugin's definition or class cannot be resolved.
   */
  protected function deriveFromPlugin(string $executorPlugin): bool {
    $definition = $this->nodeProcessorManager->getDefinition($executorPlugin);
    $class = is_array($definition) ? ($definition['class'] ?? NULL) : NULL;
    if (!is_string($class) || !class_exists($class)) {
      throw new PluginException(sprintf(
        'The class of the "%s" plugin cannot be resolved for confirmation-gate derivation.',
        $executorPlugin,
      ));
    }
    return is_a($class, HasSideEffectsInterface::class, TRUE);
  }

  /**
   * The allowed dynamic escalation value for this execution, if any.
   *
   * Only the `require` control exists dynamically: a runtime value can add
   * an approval, never remove one — a falsy input (or one arriving when the
   * control is not granted) simply does not participate. Truthiness is
   * deliberately loose (`filter_var` boolean semantics, with any
   * unparseable value treated as an escalation): the value crosses a port
   * from arbitrary upstream data, and over-asking is the fail-safe
   * direction.
   *
   * @param \Drupal\flowdrop_node_type\ConfirmationSettings $settings
   *   The node type's confirmation settings.
   * @param array<string, mixed> $runtimeInputs
   *   The node's runtime inputs.
   *
   * @return true|null
   *   TRUE when an allowed dynamic escalation fires, NULL otherwise.
   */
  protected function dynamicEscalation(ConfirmationSettings $settings, array $runtimeInputs): ?bool {
    if (!$settings->dynamicMay(ConfirmationSettings::CONTROL_REQUIRE)
      || !array_key_exists(ReservedName::REQUIRES_CONFIRMATION, $runtimeInputs)) {
      return NULL;
    }
    $value = $runtimeInputs[ReservedName::REQUIRES_CONFIRMATION];
    if ($value === NULL) {
      return NULL;
    }
    $bool = is_scalar($value)
      ? filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE)
      : TRUE;
    return ($bool ?? TRUE) ? TRUE : NULL;
  }

  /**
   * Normalizes the instance-level author choice to the gate's boolean.
   *
   * Accepts the 2.1.x boolean form and the served enum select's strings
   * (`require` / `waive`, plus common boolean spellings). Anything else —
   * including the select's empty "Default" option — reads as no choice.
   *
   * @return bool|null
   *   TRUE (require), FALSE (waive), or NULL when no choice was made.
   */
  protected function normalizeAuthorChoice(mixed $value): ?bool {
    if (is_bool($value)) {
      return $value;
    }
    return match ($value) {
      ConfirmationSettings::CONTROL_REQUIRE, '1', 'true', 1 => TRUE,
      ConfirmationSettings::CONTROL_WAIVE, '0', 'false', 0 => FALSE,
      default => NULL,
    };
  }

  /**
   * Builds the gate request for a node execution about to run process().
   *
   * Consent binds to the resolved semantic arguments: everything in the
   * bag except internal (`__`-prefixed) parameters, which carry engine
   * plumbing (`__interrupt_id__` changes across resumes and must never
   * force a re-ask). The prompt shows a narrower set — only parameters a
   * model would be allowed to fill for this node (connectable + exposed,
   * per ToolParameterScope), so config-only values such as credentials and
   * endpoints never surface in the operator's inbox — and any exposed value
   * a `${{ secrets.* }}` reference was substituted into is replaced by
   * `<secret>` in the prompt before it can be persisted.
   *
   * @param string $executionId
   *   The execution ID.
   * @param string $nodeId
   *   The node instance ID.
   * @param int|null $executingJobId
   *   The executing job's entity ID, when known.
   * @param \Drupal\flowdrop_node_type\FlowDropNodeTypeInterface $nodeTypeEntity
   *   The node type entity.
   * @param \Drupal\flowdrop\DTO\ParameterBagInterface $parameterBag
   *   The resolved parameters.
   * @param array<string, mixed> $runtimeInputs
   *   The node's runtime inputs, for the dynamic escalation value.
   * @param array<string, mixed> $workflowValues
   *   The node instance config.
   *
   * @return \Drupal\flowdrop_orchestration\Gate\ConfirmationGateRequest
   *   The gate request.
   */
  protected function buildGateRequest(
    string $executionId,
    string $nodeId,
    ?int $executingJobId,
    FlowDropNodeTypeInterface $nodeTypeEntity,
    ParameterBagInterface $parameterBag,
    array $runtimeInputs,
    array $workflowValues,
  ): ConfirmationGateRequest {
    $consentArgs = array_filter(
      $parameterBag->all(),
      static fn (string $name): bool => !str_starts_with($name, '__'),
      ARRAY_FILTER_USE_KEY,
    );
    // The dynamic escalation value is not a resolved parameter, so it never
    // reaches the bag — bind it into the consent explicitly. A policy flip
    // between executions must force a re-ask, never reuse stale consent.
    if ($this->dynamicEscalation($nodeTypeEntity->getConfirmation(), $runtimeInputs) === TRUE) {
      $consentArgs[ReservedName::REQUIRES_CONFIRMATION] = TRUE;
    }
    $fillable = ToolParameterScope::fillableNames(
      $nodeTypeEntity->getParameters(),
      $workflowValues,
    );
    $promptArgs = array_intersect_key($consentArgs, array_flip($fillable));

    // Redact resolved secrets from the prompt ONLY: promptArgs is persisted
    // verbatim in the interrupt message body, so any value a secret was
    // substituted into is replaced wholesale — the substitution may be
    // partial ("Bearer <token>") or nested inside an array, so the whole
    // value goes, never a scalar match. consentArgs keeps the real values:
    // the hash must bind consent to the exact call, and only the sha256
    // digest is ever persisted.
    if ($parameterBag instanceof ParameterBag) {
      foreach ($parameterBag->getSecretParameterNames() as $secretName) {
        if (array_key_exists($secretName, $promptArgs)) {
          $promptArgs[$secretName] = '<secret>';
        }
      }
    }

    $instanceTitle = $workflowValues[ReservedName::INSTANCE_TITLE] ?? NULL;
    return new ConfirmationGateRequest(
      executionId: $executionId,
      nodeId: $nodeId,
      jobId: $executingJobId,
      nodeLabel: is_string($instanceTitle) && $instanceTitle !== '' ? $instanceTitle : $nodeId,
      nodeTypeLabel: $nodeTypeEntity->getLabel(),
      consentArgs: $consentArgs,
      promptArgs: $promptArgs,
    );
  }

  /**
   * Resolve parameters using the Unified Parameter System.
   *
   * @param \Drupal\flowdrop\Plugin\FlowDropNodeProcessor\FlowDropNodeProcessorInterface $processor
   *   The node processor plugin instance.
   * @param \Drupal\flowdrop_node_type\FlowDropNodeTypeInterface $nodeTypeEntity
   *   The node type entity with parameter configuration.
   * @param array<string, mixed> $runtimeInputs
   *   Runtime inputs from upstream connections.
   * @param array<string, mixed> $workflowValues
   *   Workflow-level configuration values.
   *
   * @return \Drupal\flowdrop\DTO\ParameterBagInterface
   *   The resolved parameters.
   */
  protected function resolveParameters(
    FlowDropNodeProcessorInterface $processor,
    FlowDropNodeTypeInterface $nodeTypeEntity,
    array $runtimeInputs,
    array $workflowValues,
  ): ParameterBagInterface {
    // Get the plugin's parameter schema.
    $parameterSchema = $processor->getParameterSchema();

    // Get the entity's parameter configuration (overrides).
    $entityParameters = $nodeTypeEntity->getParameters();

    // A trigger's event input is always exposed (SCH-47): an instance-level
    // exposure setting must not hide it, or a firing could never reach it.
    if ($processor instanceof TriggerNodeProcessorInterface) {
      $workflowValues = self::withoutInputExposureOverride($workflowValues, ReservedName::PORT_EVENT);
    }

    // Use ParameterResolver to resolve values from all sources.
    return $this->parameterResolver->resolve(
      $parameterSchema,
      $entityParameters,
      $workflowValues,
      $runtimeInputs
    );
  }

  /**
   * Drops an instance's exposure override for one input port.
   *
   * @param array<string, mixed> $workflowValues
   *   The node instance config.
   * @param string $port
   *   The input port name.
   *
   * @return array<string, mixed>
   *   The config without the port's entry in `ports.inputs`.
   */
  private static function withoutInputExposureOverride(array $workflowValues, string $port): array {
    $ports = $workflowValues[ReservedName::PORTS] ?? NULL;
    if (is_array($ports) && is_array($ports['inputs'] ?? NULL)) {
      $ports['inputs'] = array_values(array_filter(
        $ports['inputs'],
        static fn(mixed $entry): bool => !is_array($entry) || ($entry['id'] ?? NULL) !== $port,
      ));
      $workflowValues[ReservedName::PORTS] = $ports;
    }
    return $workflowValues;
  }

  /**
   * Load a node type entity.
   *
   * @param string $nodeType
   *   The node type ID.
   *
   * @return \Drupal\flowdrop_node_type\FlowDropNodeTypeInterface
   *   The node type entity.
   *
   * @throws \Drupal\flowdrop_runtime\Exception\RuntimeException
   *   When node type is not found.
   */
  protected function loadNodeTypeEntity(string $nodeType): FlowDropNodeTypeInterface {
    $entity = $this->entityTypeManager
      ->getStorage("flowdrop_node_type")
      ->load($nodeType);

    if (!$entity instanceof FlowDropNodeTypeInterface) {
      throw new RuntimeException("Node type '{$nodeType}' not found");
    }

    return $entity;
  }

  /**
   * Execute multiple nodes in sequence with real-time updates.
   *
   * @param string $executionId
   *   The execution ID.
   * @param array<array<string, mixed>> $nodes
   *   Array of node definitions with 'id', 'type', 'inputs', and 'config'.
   * @param \Drupal\flowdrop_runtime\DTO\Runtime\NodeExecutionContext $context
   *   The execution context.
   *
   * @return array<string, \Drupal\flowdrop_runtime\DTO\Runtime\NodeExecutionResult>
   *   Array of execution results keyed by node ID.
   */
  public function executeNodes(
    string $executionId,
    array $nodes,
    NodeExecutionContext $context,
  ): array {
    $results = [];

    foreach ($nodes as $node) {
      $nodeId = is_scalar($node["id"] ?? NULL) ? (string) $node["id"] : "";
      $nodeType = is_scalar($node["type"] ?? NULL) ? (string) $node["type"] : "";
      $inputs = is_array($node["inputs"] ?? NULL) ? self::stringKeyed($node["inputs"]) : [];
      $config = is_array($node["config"] ?? NULL) ? self::stringKeyed($node["config"]) : [];
      $result = $this->executeNode(
        $executionId,
        $nodeId,
        $nodeType,
        $inputs,
        $config,
        $context
      );

      $results[$nodeId] = $result;

      // Update context with node output for next nodes. A skipped node has
      // none.
      if (!$result->isSkipped()) {
        $context->addNodeOutput($nodeId, $result->getOutput());
      }
    }

    return $results;
  }

  /**
   * Get node processor information.
   *
   * @param string $nodeType
   *   The node type ID.
   *
   * @return array<string, mixed>
   *   Node processor information.
   */
  public function getNodeProcessorInfo(string $nodeType): array {
    try {
      $nodeTypeEntity = $this->loadNodeTypeEntity($nodeType);
      $processor = $this->nodeProcessorManager->createInstance(
        $nodeTypeEntity->getExecutorPlugin()
      );

      return [
        "id" => $processor->getId(),
        "name" => $processor->getName(),
        "description" => $processor->getDescription(),
        "category" => $nodeTypeEntity->getCategory(),
        "tags" => $nodeTypeEntity->getTags(),
        "version" => $processor->getVersion(),
        "parameter_schema" => $processor->getParameterSchema(),
        "output_schema" => $processor->getOutputSchema(),
      ];
    }
    catch (\Exception $e) {
      return [];
    }
  }

  /**
   * Builds an ExecutionContextDTO from NodeExecutionContext.
   *
   * Context is now always passed via NodeExecutionContext, which is
   * injected into processors implementing ExecutionContextAwareInterface.
   *
   * @param string $executionId
   *   The execution ID.
   * @param string $nodeId
   *   The node instance ID.
   * @param \Drupal\flowdrop_runtime\DTO\Runtime\NodeExecutionContext $context
   *   The node execution context.
   *
   * @return \Drupal\flowdrop\DTO\ExecutionContextDTO
   *   The execution context DTO.
   */
  protected function buildExecutionContext(
    string $executionId,
    string $nodeId,
    NodeExecutionContext $context,
  ): ExecutionContextDTO {
    return new ExecutionContextDTO(
      initialData: $context->getInitialData(),
      workflowId: $context->getWorkflowId(),
      pipelineId: $context->getPipelineId(),
      executionId: $executionId,
      nodeId: $nodeId,
      metadata: $context->getMetadata(),
    );
  }

  /**
   * Get the execution logger.
   *
   * Allows external code to access the logger for workflow-level logging.
   *
   * @return \Drupal\flowdrop_runtime\Service\Logging\ExecutionLoggerInterface
   *   The execution logger.
   */
  public function getExecutionLogger(): ExecutionLoggerInterface {
    return $this->executionLogger;
  }

  /**
   * Strips the values of output ports the author left not-exposed.
   *
   * Exposure is semantic, not cosmetic: a not-exposed port is hidden, not
   * wireable, and the engine must not surface its data. For an
   * output port that means its value must not leave the node — it cannot be
   * read by a downstream edge, and for a tool-exposed node it must never be
   * handed back to the model (which would leak data the author deliberately
   * withheld, e.g. PII). This runs at the production point, before the Output
   * is built, so a not-exposed output is never serialized into the unified
   * "output" port, job records, checkpoints, real-time updates, or a tool
   * result.
   *
   * Effective exposure is read through {@see PortExposure}, mirroring the input
   * side in {@see \Drupal\flowdrop_runtime\Service\ParameterResolver}: the
   * instance's `config.ports` override (carried in $workflowValues) else the
   * node type config's `exposed_by_default` for the output (an absent key means
   * exposed). Exposure is config-only — the plugin schema's
   * `x-exposed-by-default` is a form-time suggestion and is not read here. The
   * processor's output schema is one source of the candidate port ids, not
   * the only one (EXPO-11): the node type's own output map and the instance's
   * `ports` override are folded into the same key set, so a processor that
   * declares an empty or absent output schema cannot bypass an `exposed:
   * false` marking. Keys none of the three sources name — dynamic outputs,
   * reserved control ports — pass through untouched. Outputs are exposed by
   * default, so an untouched node strips nothing.
   *
   * @param array<string, mixed> $result
   *   The processor's raw output (port id => value).
   * @param \Drupal\flowdrop\Plugin\FlowDropNodeProcessor\FlowDropNodeProcessorInterface $processor
   *   The node processor plugin instance.
   * @param array<string, mixed> $workflowValues
   *   The node instance config; the reserved `ports` key carries per-port
   *   exposure overrides.
   * @param array<string, array<string, mixed>> $entityOutputs
   *   The node type's output config map (name => flags), as returned by
   *   FlowDropNodeTypeInterface::getOutputs(); carries `exposed` and
   *   `exposed_by_default`.
   *
   * @return array<string, mixed>
   *   The output with the values of effectively-hidden ports removed:
   *   ports that do not exist (`exposed: false`), and ports whose resolved
   *   exposure (instance override, else the type's `exposed_by_default`)
   *   is FALSE.
   */
  protected function filterUnexposedOutputs(array $result, FlowDropNodeProcessorInterface $processor, array $workflowValues, array $entityOutputs): array {
    if ($result === []) {
      return $result;
    }

    $outputSchema = $processor->getOutputSchema();
    $properties = is_array($outputSchema["properties"] ?? NULL) ? $outputSchema["properties"] : [];

    $configPorts = is_array($workflowValues[ReservedName::PORTS] ?? NULL)
      ? self::stringKeyed($workflowValues[ReservedName::PORTS])
      : [];

    // EXPO-11: the schema's `properties` is a deny-list source, not the only
    // one — a node type that marks an output `exposed: FALSE`, or an instance
    // override that hides one, must still be honoured when the processor
    // declares no output schema at all (a processor with a dynamic or absent
    // schema is not a licence to leak). So the key set to consider is the
    // union of what the schema declares, what the node type declares, and
    // what the instance overrides; the `!array_key_exists($portId, $result)`
    // guard below still limits the work to keys the processor actually
    // returned.
    $configOutputPortIds = [];
    $configOutputs = is_array($configPorts['outputs'] ?? NULL) ? $configPorts['outputs'] : [];
    foreach ($configOutputs as $entry) {
      if (is_array($entry) && is_string($entry['id'] ?? NULL)) {
        $configOutputPortIds[$entry['id']] = TRUE;
      }
    }
    $portIds = array_keys($properties + $entityOutputs + $configOutputPortIds);

    foreach ($portIds as $portId) {
      $portId = (string) $portId;
      if (!array_key_exists($portId, $result)) {
        continue;
      }
      // Control outputs are the engine's own channel — exposure governs
      // wireable, persisted data, not flow control. Dropping one here is
      // silent and total: a filtered `state_update` leaves ForEach's iterator
      // frozen, so `has_more` stays TRUE and the loop runs to max_iterations.
      if (in_array($portId, ReservedName::CONTROL_OUTPUTS, TRUE)) {
        continue;
      }
      $outputConfig = is_array($entityOutputs[$portId] ?? NULL) ? $entityOutputs[$portId] : [];

      // `exposed` is existence: the node type declares whether this output is
      // a port at all. A port that does not exist reports no value.
      if (($outputConfig["exposed"] ?? TRUE) === FALSE) {
        unset($result[$portId]);
        continue;
      }

      // `exposed_by_default` is nothing more than the default value of the
      // instance-level exposure toggle: one flag, one meaning, resolved
      // instance ports → type default → TRUE. The canvas is the contract —
      // a port whose effective exposure is FALSE does not exist on this
      // node instance (not wireable per validator R7, not delivering, not
      // persisted), exactly as the input side already treats it.
      $exposedByDefault = ($outputConfig['exposed_by_default'] ?? TRUE) !== FALSE;
      if (!PortExposure::isExposed($configPorts, ReservedName::PORT_OUTPUT, $portId, $exposedByDefault)) {
        unset($result[$portId]);
      }
    }

    return $result;
  }

  /**
   * Compose unified output from exposed outputs.
   *
   * Creates a single JSON object containing all output values that are
   * configured as exposed (exposed: true) in the node type entity.
   * Internal outputs (starting with _) and trigger are excluded.
   *
   * @param array<string, mixed> $outputData
   *   Raw output data from the plugin's process() method.
   * @param \Drupal\flowdrop_node_type\FlowDropNodeTypeInterface $nodeTypeEntity
   *   The node type entity with output configuration.
   *
   * @return array<string, mixed>
   *   Filtered output containing only exposed keys.
   */
  protected function composeUnifiedOutput(
    array $outputData,
    FlowDropNodeTypeInterface $nodeTypeEntity,
  ): array {
    $entityOutputs = $nodeTypeEntity->getOutputs();
    $unified = [];

    foreach ($outputData as $key => $value) {
      // Skip internal keys (starting with _ or __).
      if (str_starts_with($key, "_")) {
        continue;
      }

      // Skip trigger - it has its own port.
      if ($key === "trigger") {
        continue;
      }

      // Check if exposed (default to TRUE if not configured).
      $outputConfig = $entityOutputs[$key] ?? [];
      $exposed = $outputConfig["exposed"] ?? TRUE;

      if ($exposed) {
        $unified[$key] = $value;
      }
    }

    return $unified;
  }

  /**
   * Re-keys an array with string keys.
   *
   * PHP canonicalizes numeric-string keys back to integers, so this is a
   * runtime no-op; it exists to state the string-keyed shape node inputs,
   * config and ports overrides carry.
   *
   * @param array<mixed> $values
   *   The raw array.
   *
   * @return array<string, mixed>
   *   The same array, typed with string keys.
   */
  private static function stringKeyed(array $values): array {
    $result = [];
    foreach ($values as $key => $item) {
      $result[(string) $key] = $item;
    }
    return $result;
  }

}
