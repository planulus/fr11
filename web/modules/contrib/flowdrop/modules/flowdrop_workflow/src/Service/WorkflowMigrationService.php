<?php

declare(strict_types=1);

namespace Drupal\flowdrop_workflow\Service;

use Drupal\flowdrop\Constants\EdgeKeys;
use Drupal\flowdrop\Constants\ReservedName;
use Drupal\flowdrop\Utility\EdgePortClassifier;
use Drupal\flowdrop\Utility\NodeAnchor;
use Drupal\flowdrop_node_type\Service\NodeMetadataResolver;
use Drupal\flowdrop_workflow\Diagnostic\Mutation\AddEdge;
use Drupal\flowdrop_workflow\Diagnostic\Mutation\InsertNode;
use Drupal\flowdrop_workflow\Diagnostic\Mutation\RemoveEdge;
use Drupal\flowdrop_workflow\Diagnostic\Mutation\RemoveNode;
use Drupal\flowdrop_workflow\Diagnostic\Mutation\RenamePortHandles;
use Drupal\flowdrop_workflow\Diagnostic\Mutation\ReplaceNodeType;
use Drupal\flowdrop_workflow\Diagnostic\Mutation\RewireEdge;
use Drupal\flowdrop_workflow\Diagnostic\Mutation\WorkflowMutationInterface;
use Drupal\flowdrop_workflow\Migration\MigrationAbortException;
use Drupal\flowdrop_workflow\Migration\MigrationRefusal;
use Drupal\flowdrop_workflow\Migration\MigrationReport;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use Psr\Log\LoggerInterface;

/**
 * Default WorkflowMigrationService implementation.
 *
 * @internal
 */
final class WorkflowMigrationService implements WorkflowMigrationServiceInterface {

  /**
   * Whether a batch (via {@see self::migrate()}) is currently running.
   *
   * While TRUE, {@see self::finish()} applies mutations immediately but
   * defers validation/save to the batch, and {@see self::fail()} throws
   * {@see MigrationAbortException} instead of returning a refusal report.
   */
  private bool $inBatch = FALSE;

  /**
   * Change summaries accumulated across the current batch, in order.
   *
   * @var list<string>
   */
  private array $batchChanges = [];

  /**
   * Constructs a WorkflowMigrationService.
   *
   * @param \Drupal\flowdrop_workflow\Service\WorkflowMutatorInterface $mutator
   *   The single applier of mutation primitives.
   * @param \Drupal\flowdrop_workflow\Service\WorkflowValidatorInterface $validator
   *   The full structural validator.
   * @param \Drupal\flowdrop_node_type\Service\NodeMetadataResolver $metadataResolver
   *   Resolves a node type's declared ports (the same source of truth the
   *   validator and schema builder use).
   * @param \Psr\Log\LoggerInterface $logger
   *   The flowdrop_workflow logger channel.
   */
  public function __construct(
    private readonly WorkflowMutatorInterface $mutator,
    private readonly WorkflowValidatorInterface $validator,
    private readonly NodeMetadataResolver $metadataResolver,
    private readonly LoggerInterface $logger,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function replaceNodeType(WorkflowDefinitionInterface $workflow, string $nodeId, string $newTypeId, array $portMap): MigrationReport {
    $node = $this->findNode($workflow, $nodeId);
    $newMetadata = $this->metadataResolver->buildForNodeTypeId($newTypeId);

    if ($node === NULL || $newMetadata === NULL) {
      $refusals = [];
      if ($node === NULL) {
        $refusals[] = new MigrationRefusal(self::UNKNOWN_NODE, sprintf('Node "%s" does not exist.', $nodeId), ['node_id' => $nodeId]);
      }
      if ($newMetadata === NULL) {
        $refusals[] = new MigrationRefusal(self::UNKNOWN_NODE_TYPE, sprintf('Node type "%s" does not exist.', $newTypeId), ['node_type_id' => $newTypeId]);
      }
      return $this->fail($workflow, 'replaceNodeType', $refusals);
    }

    $inputsMap = $this->stringMap($portMap['inputs'] ?? []);
    $outputsMap = $this->stringMap($portMap['outputs'] ?? []);
    $newInputNames = $this->portNames(array_values($newMetadata->inputs));
    $newOutputNames = $this->portNames(array_values($newMetadata->outputs));

    $wiredInputs = $this->wiredPorts($workflow, $nodeId, ReservedName::PORT_INPUT);
    $wiredOutputs = $this->wiredPorts($workflow, $nodeId, ReservedName::PORT_OUTPUT);
    $exposedInputs = $this->exposedPorts($workflow->getInputPorts(), $nodeId);
    $exposedOutputs = $this->exposedPorts($workflow->getOutputPorts(), $nodeId);

    $refusals = [];
    $this->collectUnmappedRefusals($refusals, $wiredInputs, $inputsMap, $newInputNames, self::UNMAPPED_WIRED_PORT, $nodeId, ReservedName::PORT_INPUT, $newTypeId);
    $this->collectUnmappedRefusals($refusals, $wiredOutputs, $outputsMap, $newOutputNames, self::UNMAPPED_WIRED_PORT, $nodeId, ReservedName::PORT_OUTPUT, $newTypeId);
    $this->collectUnmappedRefusals($refusals, $exposedInputs, $inputsMap, $newInputNames, self::UNMAPPED_EXPOSED_PORT, $nodeId, ReservedName::PORT_INPUT, $newTypeId);
    $this->collectUnmappedRefusals($refusals, $exposedOutputs, $outputsMap, $newOutputNames, self::UNMAPPED_EXPOSED_PORT, $nodeId, ReservedName::PORT_OUTPUT, $newTypeId);

    if ($refusals !== []) {
      return $this->fail($workflow, 'replaceNodeType', $refusals);
    }

    $currentType = NodeAnchor::read($node);
    if ($currentType === $newTypeId
      && !$this->anyOldNameStillReferenced($inputsMap, $wiredInputs, $exposedInputs)
      && !$this->anyOldNameStillReferenced($outputsMap, $wiredOutputs, $exposedOutputs)
    ) {
      return MigrationReport::noop();
    }

    $mutations = [new ReplaceNodeType($nodeId, $newTypeId)];
    $this->appendPortRenames($mutations, $nodeId, ReservedName::PORT_INPUT, $inputsMap, $wiredInputs, $workflow->getInputPorts());
    $this->appendPortRenames($mutations, $nodeId, ReservedName::PORT_OUTPUT, $outputsMap, $wiredOutputs, $workflow->getOutputPorts());

    return $this->finish($workflow, $mutations, 'replaceNodeType');
  }

  /**
   * {@inheritdoc}
   */
  public function insertNodeBetween(WorkflowDefinitionInterface $workflow, string $edgeId, array $newNode, string $inPort, string $outPort): MigrationReport {
    $newNodeId = $newNode['id'] ?? NULL;
    if (!is_string($newNodeId) || $newNodeId === '') {
      return $this->fail($workflow, 'insertNodeBetween', [
        new MigrationRefusal(self::MISSING_NODE_ID, 'The new node must carry a caller-supplied "id".', []),
      ]);
    }

    $edge = $this->findEdge($workflow, $edgeId);
    if ($edge === NULL) {
      return $this->fail($workflow, 'insertNodeBetween', [
        new MigrationRefusal(self::UNKNOWN_EDGE, sprintf('Edge "%s" does not exist.', $edgeId), ['edge_id' => $edgeId]),
      ]);
    }

    $existing = $this->findNode($workflow, $newNodeId);
    if ($existing !== NULL) {
      $existingType = NodeAnchor::read($existing);
      $newType = NodeAnchor::read($newNode);
      if ($existingType !== $newType) {
        return $this->fail($workflow, 'insertNodeBetween', [
          new MigrationRefusal(self::NODE_ID_CONFLICT, sprintf('Node "%s" already exists anchored to a different node type.', $newNodeId), [
            'node_id' => $newNodeId,
            'existing_node_type_id' => $existingType,
            'requested_node_type_id' => $newType,
          ]),
        ]);
      }
      // Idempotent: the node is already present with the same type.
      return MigrationReport::noop();
    }

    $originalTarget = $edge[EdgeKeys::TARGET] ?? NULL;
    $originalTargetHandle = $edge[EdgeKeys::TARGET_HANDLE] ?? NULL;

    $mutations = [
      new InsertNode($newNode),
      new RewireEdge(
        $edgeId,
        newTarget: $newNodeId,
        newTargetHandle: $this->handle($newNodeId, ReservedName::PORT_INPUT, $inPort),
      ),
      new AddEdge([
        'id' => sprintf('%s__%s__out', $edgeId, $newNodeId),
        EdgeKeys::SOURCE => $newNodeId,
        EdgeKeys::SOURCE_HANDLE => $this->handle($newNodeId, ReservedName::PORT_OUTPUT, $outPort),
        EdgeKeys::TARGET => $originalTarget,
        EdgeKeys::TARGET_HANDLE => $originalTargetHandle,
      ]),
    ];

    return $this->finish($workflow, $mutations, 'insertNodeBetween');
  }

  /**
   * {@inheritdoc}
   */
  public function renamePort(WorkflowDefinitionInterface $workflow, string $nodeId, string $side, string $from, string $to): MigrationReport {
    if ($this->findNode($workflow, $nodeId) === NULL) {
      return $this->fail($workflow, 'renamePort', [
        new MigrationRefusal(self::UNKNOWN_NODE, sprintf('Node "%s" does not exist.', $nodeId), ['node_id' => $nodeId]),
      ]);
    }
    if ($side !== ReservedName::PORT_INPUT && $side !== ReservedName::PORT_OUTPUT) {
      return $this->fail($workflow, 'renamePort', [
        new MigrationRefusal(self::INVALID_SIDE, sprintf('Side "%s" must be "%s" or "%s".', $side, ReservedName::PORT_INPUT, ReservedName::PORT_OUTPUT), ['side' => $side]),
      ]);
    }

    $wired = $this->wiredPorts($workflow, $nodeId, $side);
    $exposureList = $side === ReservedName::PORT_INPUT ? $workflow->getInputPorts() : $workflow->getOutputPorts();
    $exposed = $this->exposedPorts($exposureList, $nodeId);

    if ($from === $to || (!in_array($from, $wired, TRUE) && !in_array($from, $exposed, TRUE))) {
      return MigrationReport::noop();
    }

    if (in_array($to, $wired, TRUE) || in_array($to, $exposed, TRUE)) {
      return $this->fail($workflow, 'renamePort', [
        new MigrationRefusal(self::PORT_COLLISION, sprintf('Port "%s" already exists on node "%s" (%s side).', $to, $nodeId, $side), [
          'node_id' => $nodeId,
          'side' => $side,
          'port' => $to,
        ]),
      ]);
    }

    // The noop check above already established that $from is either wired or
    // exposed on this node + side, so a single bare-name RenamePortHandles
    // covers both domains: it rewrites every matching edge handle AND every
    // matching exposure entry (see WorkflowMutator::apply()).
    $mutations = [new RenamePortHandles($nodeId, $side, $from, $to)];

    return $this->finish($workflow, $mutations, 'renamePort');
  }

  /**
   * {@inheritdoc}
   */
  public function rewireEdge(WorkflowDefinitionInterface $workflow, string $edgeId, ?string $newSource = NULL, ?string $newSourceHandle = NULL, ?string $newTarget = NULL, ?string $newTargetHandle = NULL): MigrationReport {
    $edge = $this->findEdge($workflow, $edgeId);
    if ($edge === NULL) {
      return $this->fail($workflow, 'rewireEdge', [
        new MigrationRefusal(self::UNKNOWN_EDGE, sprintf('Edge "%s" does not exist.', $edgeId), ['edge_id' => $edgeId]),
      ]);
    }

    foreach (['newSource' => $newSource, 'newTarget' => $newTarget] as $label => $candidate) {
      if ($candidate !== NULL && $this->findNode($workflow, $candidate) === NULL) {
        return $this->fail($workflow, 'rewireEdge', [
          new MigrationRefusal(self::UNKNOWN_NODE, sprintf('Node "%s" (%s) does not exist.', $candidate, $label), ['node_id' => $candidate]),
        ]);
      }
    }

    $currentSource = $this->scalarString($edge[EdgeKeys::SOURCE] ?? '');
    $currentSourceHandle = $edge[EdgeKeys::SOURCE_HANDLE] ?? NULL;
    $currentTarget = $this->scalarString($edge[EdgeKeys::TARGET] ?? '');
    $currentTargetHandle = $edge[EdgeKeys::TARGET_HANDLE] ?? NULL;

    $changed = ($newSource !== NULL && $newSource !== $currentSource)
      || ($newSourceHandle !== NULL && $newSourceHandle !== $currentSourceHandle)
      || ($newTarget !== NULL && $newTarget !== $currentTarget)
      || ($newTargetHandle !== NULL && $newTargetHandle !== $currentTargetHandle);

    if (!$changed) {
      return MigrationReport::noop();
    }

    $mutations = [new RewireEdge($edgeId, $newSource, $newSourceHandle, $newTarget, $newTargetHandle)];
    return $this->finish($workflow, $mutations, 'rewireEdge');
  }

  /**
   * {@inheritdoc}
   */
  public function removeNodeReconnect(WorkflowDefinitionInterface $workflow, string $nodeId, array $throughMap): MigrationReport {
    if ($this->findNode($workflow, $nodeId) === NULL) {
      // Already removed.
      return MigrationReport::noop();
    }

    $incoming = [];
    $outgoing = [];
    foreach ($workflow->getEdges() as $edge) {
      if (!is_array($edge)) {
        continue;
      }
      if ($this->scalarString($edge[EdgeKeys::TARGET] ?? '') === $nodeId) {
        $incoming[] = $edge;
      }
      if ($this->scalarString($edge[EdgeKeys::SOURCE] ?? '') === $nodeId) {
        $outgoing[] = $edge;
      }
    }

    // $throughMap carries BARE port names: keys are the removed node's input
    // port names, values its output port names. Handles are parsed to their
    // bare port name for both sides of the check — symmetric with the
    // incoming check below.
    $mappedOutgoingPorts = array_values($throughMap);

    $refusals = [];
    foreach ($incoming as $edge) {
      $targetHandle = $this->scalarString($edge[EdgeKeys::TARGET_HANDLE] ?? '');
      $inputPort = EdgePortClassifier::portName($targetHandle, ReservedName::PORT_INPUT);
      if (!array_key_exists($inputPort, $throughMap)) {
        $refusals[] = new MigrationRefusal(self::UNMAPPED_INCOMING_PORT, sprintf('Incoming port "%s" on node "%s" is wired but not in the reconnect map.', $inputPort, $nodeId), [
          'node_id' => $nodeId,
          'side' => ReservedName::PORT_INPUT,
          'port' => $inputPort,
        ]);
      }
    }
    foreach ($outgoing as $edge) {
      $sourceHandle = $this->scalarString($edge[EdgeKeys::SOURCE_HANDLE] ?? '');
      $outputPort = EdgePortClassifier::portName($sourceHandle, ReservedName::PORT_OUTPUT);
      if (!in_array($outputPort, $mappedOutgoingPorts, TRUE)) {
        $refusals[] = new MigrationRefusal(self::UNMAPPED_OUTGOING_PORT, sprintf('Outgoing port "%s" on node "%s" is wired but not in the reconnect map.', $outputPort, $nodeId), [
          'node_id' => $nodeId,
          'side' => ReservedName::PORT_OUTPUT,
          'port' => $outputPort,
        ]);
      }
    }
    if ($refusals !== []) {
      return $this->fail($workflow, 'removeNodeReconnect', $refusals);
    }

    $mutations = [];
    $bridgeIndex = 0;
    foreach ($incoming as $inEdge) {
      $targetHandle = $this->scalarString($inEdge[EdgeKeys::TARGET_HANDLE] ?? '');
      $inputPort = EdgePortClassifier::portName($targetHandle, ReservedName::PORT_INPUT);
      $mappedOutgoingPort = $throughMap[$inputPort] ?? NULL;
      if (!is_string($mappedOutgoingPort) || $mappedOutgoingPort === '') {
        continue;
      }
      foreach ($outgoing as $outEdge) {
        $sourceHandle = $this->scalarString($outEdge[EdgeKeys::SOURCE_HANDLE] ?? '');
        if (EdgePortClassifier::portName($sourceHandle, ReservedName::PORT_OUTPUT) !== $mappedOutgoingPort) {
          continue;
        }
        $mutations[] = new AddEdge([
          'id' => sprintf('%s__%s__bridge%d', $this->scalarString($inEdge['id'] ?? 'e'), $this->scalarString($outEdge['id'] ?? 'e'), $bridgeIndex++),
          EdgeKeys::SOURCE => $inEdge[EdgeKeys::SOURCE] ?? '',
          EdgeKeys::SOURCE_HANDLE => $inEdge[EdgeKeys::SOURCE_HANDLE] ?? NULL,
          EdgeKeys::TARGET => $outEdge[EdgeKeys::TARGET] ?? '',
          EdgeKeys::TARGET_HANDLE => $outEdge[EdgeKeys::TARGET_HANDLE] ?? NULL,
        ]);
      }
    }

    // Disclose every edge this removal takes with it: an explicit RemoveEdge
    // per connected incoming/outgoing edge, so its summary() line appears in
    // the applied report. WorkflowMutator's node-removal cascade remains a
    // backstop (e.g. for an idless edge, keyed by index) but the report must
    // enumerate every edge that disappears, not just the bridges replacing
    // them.
    foreach ([...$incoming, ...$outgoing] as $edge) {
      $edgeId = $this->scalarString($edge['id'] ?? '');
      if ($edgeId !== '') {
        $mutations[] = new RemoveEdge($edgeId);
      }
    }

    $mutations[] = new RemoveNode($nodeId);

    return $this->finish($workflow, $mutations, 'removeNodeReconnect');
  }

  /**
   * {@inheritdoc}
   */
  public function migrate(WorkflowDefinitionInterface $workflow, callable $ops): MigrationReport {
    if ($this->inBatch) {
      throw new \LogicException('Nested migrate() calls are not supported.');
    }

    $snapshot = $this->snapshot($workflow);
    $this->beginBatch();

    try {
      $ops($this, $workflow);
    }
    catch (MigrationAbortException $e) {
      $this->restore($workflow, $snapshot);
      $this->endBatch();
      return $e->report;
    }
    catch (\Throwable $e) {
      // Any other exception from the callable must not leave the service
      // stuck in batch mode, nor the workflow holding partially-applied,
      // unsaved in-memory mutations: restore the pre-batch snapshot, exit
      // batch mode, and let the exception propagate.
      $this->restore($workflow, $snapshot);
      $this->endBatch();
      throw $e;
    }

    $changes = $this->endBatch();

    if ($changes === []) {
      return MigrationReport::noop();
    }

    $result = $this->validator->validate(
      $workflow->getNodes(),
      $workflow->getEdges(),
      $workflow->getInputPorts(),
      $workflow->getOutputPorts(),
    );
    if (!$result->isValid()) {
      $this->restore($workflow, $snapshot);
      $this->logWarning($workflow, 'migrate', [self::VALIDATION_FAILED]);
      return MigrationReport::refused(
        [new MigrationRefusal(self::VALIDATION_FAILED, 'The migrated workflow failed validation.', [])],
        array_values($result->getErrors()),
      );
    }

    $workflow->save();
    $this->logNotice($workflow, 'migrate', $changes);
    return MigrationReport::applied($changes);
  }

  /**
   * Starts a batch: enters batch mode with a clean change accumulator.
   *
   * Nested `migrate()` calls are rejected at the top of {@see self::migrate()}
   * before this runs, so batch mode only ever transitions FALSE → TRUE here
   * and TRUE → FALSE in {@see self::endBatch()} — there is no batch state to
   * resume.
   *
   * Deliberately isolated in its own method (rather than inlined in {@see
   * self::migrate()}) so a fresh read of `$this->batchChanges` in {@see
   * self::endBatch()} is not statically narrowed by this assignment — the
   * two live in different method scopes even though a single batch is one
   * logical operation.
   */
  private function beginBatch(): void {
    $this->inBatch = TRUE;
    $this->batchChanges = [];
  }

  /**
   * Ends a batch: reads the accumulated changes and exits batch mode.
   *
   * @return list<string>
   *   The change summaries accumulated during the batch.
   */
  private function endBatch(): array {
    $changes = $this->batchChanges;
    $this->inBatch = FALSE;
    $this->batchChanges = [];
    return $changes;
  }

  /**
   * Ends an operation that found nothing to refuse, in single-op or batch mode.
   *
   * Single-op mode: snapshots, applies, validates; invalid → restores and
   * returns a `Refused` report, valid → saves and returns `Applied`.
   * Batch mode: applies immediately (no snapshot/validate/save — that is
   * {@see self::migrate()}'s job) and accumulates the change summaries.
   *
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow being migrated.
   * @param list<\Drupal\flowdrop_workflow\Diagnostic\Mutation\WorkflowMutationInterface> $mutations
   *   The mutations to apply.
   * @param string $op
   *   The operation name, for logging.
   *
   * @return \Drupal\flowdrop_workflow\Migration\MigrationReport
   *   The report.
   */
  private function finish(WorkflowDefinitionInterface $workflow, array $mutations, string $op): MigrationReport {
    $changes = array_map(static fn (WorkflowMutationInterface $mutation): string => $mutation->summary(), $mutations);

    if ($this->inBatch) {
      $this->mutator->apply($workflow, $mutations);
      $this->batchChanges = [...$this->batchChanges, ...$changes];
      return MigrationReport::applied($changes);
    }

    $snapshot = $this->snapshot($workflow);
    $this->mutator->apply($workflow, $mutations);

    $result = $this->validator->validate(
      $workflow->getNodes(),
      $workflow->getEdges(),
      $workflow->getInputPorts(),
      $workflow->getOutputPorts(),
    );
    if (!$result->isValid()) {
      $this->restore($workflow, $snapshot);
      $this->logWarning($workflow, $op, [self::VALIDATION_FAILED]);
      return MigrationReport::refused(
        [new MigrationRefusal(self::VALIDATION_FAILED, 'The migrated workflow failed validation.', [])],
        array_values($result->getErrors()),
      );
    }

    $workflow->save();
    $this->logNotice($workflow, $op, $changes);
    return MigrationReport::applied($changes);
  }

  /**
   * Ends an operation that refused preflight, in single-op or batch mode.
   *
   * Single-op mode: logs and returns the `Refused` report directly. Batch
   * mode: logs and throws {@see MigrationAbortException} so {@see
   * self::migrate()} can restore the pre-batch snapshot.
   *
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow being migrated.
   * @param string $op
   *   The operation name, for logging.
   * @param list<\Drupal\flowdrop_workflow\Migration\MigrationRefusal> $refusals
   *   The refusal reasons; never empty.
   *
   * @return \Drupal\flowdrop_workflow\Migration\MigrationReport
   *   The refusal report (only when not in batch mode; otherwise this method
   *   never returns).
   */
  private function fail(WorkflowDefinitionInterface $workflow, string $op, array $refusals): MigrationReport {
    $report = MigrationReport::refused($refusals);
    $this->logWarning($workflow, $op, $report->refusalCodes());
    if ($this->inBatch) {
      throw new MigrationAbortException($report);
    }
    return $report;
  }

  /**
   * Logs one notice for an applied migration.
   *
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow.
   * @param string $op
   *   The operation name.
   * @param list<string> $changes
   *   The applied change summaries.
   */
  private function logNotice(WorkflowDefinitionInterface $workflow, string $op, array $changes): void {
    $this->logger->notice('FlowDrop workflow migration "@op" applied to workflow "@id": @count change(s).', [
      '@op' => $op,
      '@id' => (string) $workflow->id(),
      '@count' => count($changes),
    ]);
  }

  /**
   * Logs one warning for a refused migration.
   *
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow.
   * @param string $op
   *   The operation name.
   * @param list<string> $codes
   *   The refusal reason codes.
   */
  private function logWarning(WorkflowDefinitionInterface $workflow, string $op, array $codes): void {
    $this->logger->warning('FlowDrop workflow migration "@op" on workflow "@id" refused: @codes', [
      '@op' => $op,
      '@id' => (string) $workflow->id(),
      '@codes' => implode(', ', $codes),
    ]);
  }

  /**
   * Snapshots the workflow's four mutable collections.
   *
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow.
   *
   * @return array{nodes: array<int, array<string, mixed>>, edges: array<int, array<string, mixed>>, inputPorts: list<array{name: string, node_id: string, port: string, title?: string, description?: string, examples?: list<mixed>}>, outputPorts: list<array{name: string, node_id: string, port: string}>}
   *   The snapshot.
   */
  private function snapshot(WorkflowDefinitionInterface $workflow): array {
    return [
      'nodes' => $workflow->getNodes(),
      'edges' => $workflow->getEdges(),
      'inputPorts' => $workflow->getInputPorts(),
      'outputPorts' => $workflow->getOutputPorts(),
    ];
  }

  /**
   * Restores a snapshot taken by {@see self::snapshot()}.
   *
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow to restore.
   * @param array{nodes: array<int, array<string, mixed>>, edges: array<int, array<string, mixed>>, inputPorts: list<array{name: string, node_id: string, port: string, title?: string, description?: string, examples?: list<mixed>}>, outputPorts: list<array{name: string, node_id: string, port: string}>} $snapshot
   *   The snapshot.
   */
  private function restore(WorkflowDefinitionInterface $workflow, array $snapshot): void {
    $workflow->setNodes($snapshot['nodes']);
    $workflow->setEdges($snapshot['edges']);
    $workflow->setInputPorts($snapshot['inputPorts']);
    $workflow->setOutputPorts($snapshot['outputPorts']);
  }

  /**
   * Finds a stored node by id.
   *
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow.
   * @param string $nodeId
   *   The node id.
   *
   * @return array<string, mixed>|null
   *   The node, or NULL when no node with that id exists.
   */
  private function findNode(WorkflowDefinitionInterface $workflow, string $nodeId): ?array {
    foreach ($workflow->getNodes() as $node) {
      if (is_array($node) && $this->scalarString($node['id'] ?? '') === $nodeId) {
        return $node;
      }
    }
    return NULL;
  }

  /**
   * Finds a stored edge by id.
   *
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow.
   * @param string $edgeId
   *   The edge id.
   *
   * @return array<string, mixed>|null
   *   The edge, or NULL when no edge with that id exists.
   */
  private function findEdge(WorkflowDefinitionInterface $workflow, string $edgeId): ?array {
    foreach ($workflow->getEdges() as $edge) {
      if (is_array($edge) && $this->scalarString($edge['id'] ?? '') === $edgeId) {
        return $edge;
      }
    }
    return NULL;
  }

  /**
   * Builds the port names a node type declares, one direction.
   *
   * @param list<\Drupal\flowdrop\DTO\NodeMetadata\NodePort> $ports
   *   The node type's input or output ports.
   *
   * @return list<string>
   *   The distinct port names.
   */
  private function portNames(array $ports): array {
    $names = [];
    foreach ($ports as $port) {
      if (!in_array($port->id, $names, TRUE)) {
        $names[] = $port->id;
      }
    }
    return $names;
  }

  /**
   * Finds the distinct port names of a node actually wired by an edge.
   *
   * For `output`, scans edges whose source is `$nodeId` and reads the parsed
   * port name off `sourceHandle`; for `input`, edges whose target is
   * `$nodeId` and `targetHandle`. Handles are parsed via
   * {@see EdgePortClassifier::portName()}, the same handle format the
   * validator's own exposure checks (R7/R10) rely on.
   *
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface $workflow
   *   The workflow.
   * @param string $nodeId
   *   The node id.
   * @param string $direction
   *   {@see ReservedName::PORT_INPUT} or {@see ReservedName::PORT_OUTPUT}.
   *
   * @return list<string>
   *   The distinct wired port names.
   */
  private function wiredPorts(WorkflowDefinitionInterface $workflow, string $nodeId, string $direction): array {
    $names = [];
    foreach ($workflow->getEdges() as $edge) {
      if (!is_array($edge)) {
        continue;
      }
      if ($direction === ReservedName::PORT_OUTPUT) {
        $endpoint = $this->scalarString($edge[EdgeKeys::SOURCE] ?? '');
        $handle = $this->scalarString($edge[EdgeKeys::SOURCE_HANDLE] ?? '');
      }
      else {
        $endpoint = $this->scalarString($edge[EdgeKeys::TARGET] ?? '');
        $handle = $this->scalarString($edge[EdgeKeys::TARGET_HANDLE] ?? '');
      }
      if ($endpoint !== $nodeId || $handle === '') {
        continue;
      }
      $port = EdgePortClassifier::portName($handle, $direction);
      if ($port !== '' && !in_array($port, $names, TRUE)) {
        $names[] = $port;
      }
    }
    return $names;
  }

  /**
   * Finds the distinct port names a node exposes on one exposure side.
   *
   * @param array<int, array<string, mixed>> $entries
   *   The exposure entries for one side.
   * @param string $nodeId
   *   The node id.
   *
   * @return list<string>
   *   The distinct exposed port names.
   */
  private function exposedPorts(array $entries, string $nodeId): array {
    $names = [];
    foreach ($entries as $entry) {
      if (!is_array($entry) || $this->scalarString($entry['node_id'] ?? '') !== $nodeId) {
        continue;
      }
      $port = $this->scalarString($entry['port'] ?? '');
      if ($port !== '' && !in_array($port, $names, TRUE)) {
        $names[] = $port;
      }
    }
    return $names;
  }

  /**
   * Finds the exposed names of every entry targeting a node's port.
   *
   * @param array<int, array<string, mixed>> $entries
   *   The exposure entries for one side.
   * @param string $nodeId
   *   The node id.
   * @param string $port
   *   The port name.
   *
   * @return list<string>
   *   The matching exposed names.
   */
  private function exposureEntryNames(array $entries, string $nodeId, string $port): array {
    $names = [];
    foreach ($entries as $entry) {
      if (!is_array($entry)) {
        continue;
      }
      if ($this->scalarString($entry['node_id'] ?? '') === $nodeId && $this->scalarString($entry['port'] ?? '') === $port) {
        $name = $this->scalarString($entry['name'] ?? '');
        if ($name !== '') {
          $names[] = $name;
        }
      }
    }
    return $names;
  }

  /**
   * Builds a handle string in the `{nodeId}-{direction}-{port}` convention.
   *
   * See {@see EdgePortClassifier} for the format this mirrors.
   *
   * @param string $nodeId
   *   The node id.
   * @param string $direction
   *   {@see ReservedName::PORT_INPUT} or {@see ReservedName::PORT_OUTPUT}.
   * @param string $port
   *   The port name.
   *
   * @return string
   *   The handle.
   */
  private function handle(string $nodeId, string $direction, string $port): string {
    return sprintf('%s-%s-%s', $nodeId, $direction, $port);
  }

  /**
   * Appends the RenamePortHandles mutations for a port-rename map.
   *
   * Bare-name RenamePortHandles now owns both domains (see
   * {@see WorkflowMutator::apply()}): a single record rewrites every matching
   * edge handle AND every matching exposure entry, so no companion
   * RewriteExposureEntry is emitted here. Emitted whenever the old name is
   * wired OR exposed — not only when wired — since an exposed-only port
   * still needs its exposure entry renamed.
   *
   * @param list<\Drupal\flowdrop_workflow\Diagnostic\Mutation\WorkflowMutationInterface> $mutations
   *   Accumulator, by reference.
   * @param string $nodeId
   *   The node id being re-anchored.
   * @param string $side
   *   {@see ReservedName::PORT_INPUT} or {@see ReservedName::PORT_OUTPUT}.
   * @param array<string, string> $map
   *   The old-name => new-name map for this side.
   * @param list<string> $wired
   *   The node's currently wired port names on this side.
   * @param array<int, array<string, mixed>> $exposureEntries
   *   The workflow's exposure entries for this side.
   */
  private function appendPortRenames(array &$mutations, string $nodeId, string $side, array $map, array $wired, array $exposureEntries): void {
    foreach ($map as $old => $new) {
      if ($old === $new) {
        continue;
      }
      $isWired = in_array($old, $wired, TRUE);
      $isExposed = $this->exposureEntryNames($exposureEntries, $nodeId, $old) !== [];
      if ($isWired || $isExposed) {
        $mutations[] = new RenamePortHandles($nodeId, $side, $old, $new);
      }
    }
  }

  /**
   * Collects unmapped-port refusals for one direction's wired or exposed set.
   *
   * @param list<\Drupal\flowdrop_workflow\Migration\MigrationRefusal> $refusals
   *   Accumulator, by reference.
   * @param list<string> $ports
   *   The port names in use (wired or exposed).
   * @param array<string, string> $map
   *   The portMap for this direction.
   * @param list<string> $newTypePortNames
   *   The port names the new node type declares for this direction.
   * @param string $code
   *   The refusal code to raise.
   * @param string $nodeId
   *   The node id.
   * @param string $side
   *   {@see ReservedName::PORT_INPUT} or {@see ReservedName::PORT_OUTPUT}.
   * @param string $newTypeId
   *   The new node type id, for the message.
   */
  private function collectUnmappedRefusals(array &$refusals, array $ports, array $map, array $newTypePortNames, string $code, string $nodeId, string $side, string $newTypeId): void {
    foreach ($ports as $port) {
      // Acceptable when: the port is a map key (about to be renamed), a map
      // value (already renamed to its target — the idempotent re-run case),
      // or present under the same name on the new type.
      if (array_key_exists($port, $map) || in_array($port, $map, TRUE) || in_array($port, $newTypePortNames, TRUE)) {
        continue;
      }
      $refusals[] = new MigrationRefusal($code, sprintf('%s port "%s" on node "%s" is neither mapped nor present on node type "%s".', ucfirst($side), $port, $nodeId, $newTypeId), [
        'node_id' => $nodeId,
        'side' => $side,
        'port' => $port,
      ]);
    }
  }

  /**
   * Whether any of a map's old names is still wired or exposed.
   *
   * @param array<string, string> $map
   *   The old-name => new-name map.
   * @param list<string> $wired
   *   The currently wired port names.
   * @param list<string> $exposed
   *   The currently exposed port names.
   *
   * @return bool
   *   TRUE when at least one differently-named mapping's old name is still
   *   referenced.
   */
  private function anyOldNameStillReferenced(array $map, array $wired, array $exposed): bool {
    foreach ($map as $old => $new) {
      if ($old !== $new && (in_array($old, $wired, TRUE) || in_array($old, $exposed, TRUE))) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Narrows a portMap side to a string => string array.
   *
   * @param mixed $value
   *   The raw `inputs`/`outputs` value from the caller-supplied port map.
   *
   * @return array<string, string>
   *   The narrowed map; non-scalar keys/values are dropped.
   */
  private function stringMap(mixed $value): array {
    if (!is_array($value)) {
      return [];
    }
    $map = [];
    foreach ($value as $key => $val) {
      if (is_scalar($val)) {
        $map[(string) $key] = (string) $val;
      }
    }
    return $map;
  }

  /**
   * Narrows a raw-shape value to a string.
   *
   * @param mixed $value
   *   The raw value.
   *
   * @return string
   *   The value cast to string, or '' if it is not scalar.
   */
  private function scalarString(mixed $value): string {
    return is_scalar($value) ? (string) $value : '';
  }

}
