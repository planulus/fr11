<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_interrupt\Kernel;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Drupal\Component\Plugin\Exception\PluginException;
use Drupal\Component\Plugin\Exception\PluginNotFoundException;
use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\flowdrop\Constants\ReservedName;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\HasSideEffectsInterface;
use Drupal\flowdrop_interrupt\Entity\FlowDropInterruptInterface;
use Drupal\flowdrop_interrupt\Enum\InterruptStatus;
use Drupal\flowdrop_interrupt\Enum\InterruptType;
use Drupal\flowdrop_interrupt\Service\ConfirmationGate;
use Drupal\flowdrop_interrupt\Service\InterruptManagerInterface;
use Drupal\flowdrop_job\Constants\JobStatus;
use Drupal\flowdrop_node_type\ConfirmationSettings;
use Drupal\flowdrop_node_type\FlowDropNodeTypeInterface;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;

/**
 * Pins the confirmation gate on the graph plane, end to end.
 *
 * A node whose effective requires_confirmation is TRUE pauses the run via
 * the normal HITL channel BEFORE its processor is invoked — consent is asked
 * about the resolved call, pre-side-effect. Approval resumes and the node
 * executes; decline routes the structured `confirmation_declined` verdict
 * down the node's reserved error edge without ever invoking the processor.
 *
 * The effective flag resolves governance-first from the node type's
 * ConfirmationSettings: an allowed dynamic escalation wins, then an allowed
 * instance-level author choice, then the stored policy, and only an unset
 * policy derives from the executor plugin's HasSideEffectsInterface at gate
 * time (the shipped `logger` type derives ask; `repeat` derives skip).
 * Nothing arrives through a control the admin has not granted: a stored
 * author choice whose control was revoked is ignored, and a wired dynamic
 * value on an ungranted type is inert.
 *
 * Covers spec-registry: RT-GATE-1 (never reaches process() without consent),
 * RT-GATE-4 (declined routes the error port; processor never invoked),
 * RT-GATE-7 (effective-value resolution), RT-GATE-8 (revoked controls are
 * ignored), RT-GATE-9 (dynamic escalation asks and binds into consent;
 * ungranted stays inert), RT-GATE-11 (an unresolvable executor plugin
 * errors — the node never executes and no gate prompt is raised).
 *
 * @group flowdrop_interrupt
 */
#[Group('flowdrop_interrupt')]
#[RunTestsInSeparateProcesses]
class ConfirmationGateRuntimeTest extends WorkflowExecutionTestBase {

  /**
   * {@inheritdoc}
   *
   * The test-support module supplies the state-gated vanished-class
   * processor definition for the RT-GATE-11 derivation arm.
   */
  protected static $modules = ['flowdrop_node_type_test'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // The logger node type now SHIPS `policy: skip` (RT-GATE-15). Every case
    // here is about what the gate does when governance has NOT spoken, so
    // the fixture puts the node type back in the undecided state a pre-2.3
    // site is in.
    $this->undecideConfirmationPolicy('logger');
  }

  /**
   * Builds a gated-logger fixture: audit (gated) then a waived follower.
   *
   * The audit node carries NO instance override, so its gate derives from
   * the logger plugin's HasSideEffectsInterface.
   *
   * @param string $id
   *   The workflow id.
   * @param bool $withErrorEdge
   *   Whether to wire the audit node's reserved error port to a handler.
   */
  private function gatedWorkflow(string $id, bool $withErrorEdge = FALSE): WorkflowDefinitionInterface {
    $auditConfig = ['message' => 'external action', 'level' => 'info'];
    if ($withErrorEdge) {
      // The reserved error port ships hidden; the author exposes it to wire
      // a decline handler (validator R7 rejects edges from hidden ports).
      $auditConfig[ReservedName::PORTS] = [
        'outputs' => [['id' => 'error', 'exposed' => TRUE]],
      ];
    }
    $nodes = [
      $this->node('audit', 'logger', $auditConfig, ['name' => 'Logger']),
      $this->loggerNode('after', 'ran after approval'),
    ];
    $edges = [
      $this->edge('audit', 'trigger', 'after', 'trigger'),
    ];
    if ($withErrorEdge) {
      // The payload lands on the handler's trigger input: the error-edge
      // routing contract is pinned on the audit job's routed output below,
      // and a logger's `message` param would reject the payload array.
      $nodes[] = $this->loggerNode('handler', 'decline handled');
      $edges[] = $this->edge('audit', 'error', 'handler', 'trigger');
    }
    return $this->createStateGraphWorkflow($id, $nodes, $edges);
  }

  /**
   * Loads the single gate interrupt of the run.
   */
  private function loadGateInterrupt(): FlowDropInterruptInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('flowdrop_interrupt');
    $ids = $storage->getQuery()->accessCheck(FALSE)->execute();
    $storage->resetCache($ids);
    $gates = array_values(array_filter(
      $storage->loadMultiple($ids),
      fn ($interrupt): bool => $interrupt instanceof FlowDropInterruptInterface
        && isset($interrupt->getContext()[ConfirmationGate::CONTEXT_KEY]),
    ));
    $this->assertCount(1, $gates, 'Exactly one gate interrupt must exist.');
    return $gates[0];
  }

  /**
   * Returns the interrupt manager.
   */
  private function interruptManager(): InterruptManagerInterface {
    $manager = $this->container->get('flowdrop_interrupt.manager');
    $this->assertInstanceOf(InterruptManagerInterface::class, $manager);
    return $manager;
  }

  /**
   * Asserts the run paused on the audit node with nothing executed yet.
   */
  private function assertPausedPreExecution(FlowDropPipelineRuntimeInterface $pipeline): FlowDropInterruptInterface {
    $this->assertSame(PipelineStatus::Paused->value, $pipeline->getStatus(), $this->jobTrail($pipeline));
    $this->assertSame(JobStatus::Interrupted->value, $this->jobStatusForNode($pipeline, 'audit'));

    // Pre-side-effect: the processor never ran, so the job has no output.
    $this->assertSame([], $this->jobOutputForNode($pipeline, 'audit'));

    $gate = $this->loadGateInterrupt();
    $this->assertSame('audit', $gate->getNodeId());
    $this->assertSame(InterruptType::SchemaForm, $gate->getType());
    $this->assertSame(InterruptStatus::Pending, $gate->getStatus());
    // The UI contract is ConfirmationNode's shape verbatim — zero new UI.
    $this->assertSame('boolean', $gate->getSchema()['type'] ?? NULL);
    $this->assertSame('confirmation', $gate->getSchema()['presentation'] ?? NULL);
    // The question is bounded: the persisted interrupt carries the
    // configured gate_expiry TTL, so an abandoned run is swept, not
    // immortal (spec-registry: RT-GATE-1, expiry arm).
    $ttl = $this->config('flowdrop_interrupt.settings')->get('gate_expiry');
    $this->assertIsInt($ttl);
    $expires = $gate->getExpires();
    $this->assertNotNull($expires, 'The gate interrupt carries an expiry.');
    $this->assertEqualsWithDelta(time() + $ttl, $expires, 60);
    return $gate;
  }

  /**
   * A derived-gated node pauses pre-execution; approval runs it exactly once.
   *
   * Covers spec-registry: RT-GATE-1 (a node whose effective flag is TRUE
   * never reaches process() without a consumed, hash-matching confirmed
   * consent — the gate fires pre-side-effect).
   */
  public function testGateAsksBeforeExecutionAndApprovalRunsTheNode(): void {
    $result = $this->launchAndWait($this->gatedWorkflow('gate1_approve'));
    $pipeline = $this->loadPipeline($result->pipelineId);
    $gate = $this->assertPausedPreExecution($pipeline);

    $this->interruptManager()->resolveInterrupt((string) $gate->uuid(), TRUE);

    $pipeline = $this->loadPipeline($result->pipelineId);
    $this->assertSame(PipelineStatus::Completed->value, $pipeline->getStatus(), $this->jobTrail($pipeline));
    $this->assertSame(JobStatus::Completed->value, $this->jobStatusForNode($pipeline, 'audit'));
    $this->assertSame(JobStatus::Completed->value, $this->jobStatusForNode($pipeline, 'after'));
    $this->assertTrue((bool) ($this->jobOutputForNode($pipeline, 'audit')['logged'] ?? FALSE));

    // The consent was consumed by the one execution it authorized.
    $storage = $this->container->get('entity_type.manager')->getStorage('flowdrop_interrupt');
    $storage->resetCache([(string) $gate->id()]);
    $reloaded = $storage->load((string) $gate->id());
    $this->assertInstanceOf(FlowDropInterruptInterface::class, $reloaded);
    $marker = $reloaded->getContext()[ConfirmationGate::CONTEXT_KEY];
    $this->assertIsArray($marker);
    $this->assertNotNull($marker['consumed_at']);
  }

  /**
   * Decline routes confirmation_declined down the error edge, node unrun.
   *
   * Covers spec-registry: RT-GATE-4 (declined graph node routes
   * `confirmation_declined` via the error port; the processor is never
   * invoked).
   */
  public function testDeclineRoutesTheErrorEdgeWithoutExecuting(): void {
    $result = $this->launchAndWait($this->gatedWorkflow('gate4_decline', withErrorEdge: TRUE));
    $pipeline = $this->loadPipeline($result->pipelineId);
    $gate = $this->assertPausedPreExecution($pipeline);

    $this->interruptManager()->resolveInterrupt((string) $gate->uuid(), FALSE);

    $pipeline = $this->loadPipeline($result->pipelineId);
    // A handled decline is a completed run: the error handler took over.
    $this->assertSame(PipelineStatus::Completed->value, $pipeline->getStatus(), $this->jobTrail($pipeline));

    // The audit node is FAILED + error_routed, and its routed payload is the
    // structured decline verdict — the processor itself never ran.
    $this->assertSame(JobStatus::Failed->value, $this->jobStatusForNode($pipeline, 'audit'));
    $auditOutput = $this->jobOutputForNode($pipeline, 'audit');
    $payload = $auditOutput['error'] ?? [];
    $this->assertIsArray($payload);
    $details = $payload['details'] ?? [];
    $this->assertIsArray($details);
    $this->assertSame('confirmation_declined', $payload['code'] ?? NULL);
    $this->assertSame('confirmation_declined', $details['type'] ?? NULL);
    $this->assertSame('declined', $details['reason'] ?? NULL);
    $this->assertSame((string) $gate->uuid(), $details['interrupt_id'] ?? NULL);
    $this->assertArrayNotHasKey('logged', $auditOutput, 'The processor never produced output.');

    // Error path ran; success path never became ready.
    $this->assertSame(JobStatus::Completed->value, $this->jobStatusForNode($pipeline, 'handler'));
    $this->assertNotSame(JobStatus::Completed->value, $this->jobStatusForNode($pipeline, 'after'));
  }

  /**
   * Stores confirmation settings on a node type.
   */
  private function setTypeConfirmation(string $typeId, ?ConfirmationSettings $settings): void {
    $type = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_node_type')
      ->load($typeId);
    $this->assertInstanceOf(FlowDropNodeTypeInterface::class, $type);
    $type->setConfirmation($settings)->save();
  }

  /**
   * Governance-first resolution: dynamic, then author, then policy, derived.
   *
   * Covers spec-registry: RT-GATE-7 (an allowed instance choice beats the
   * policy; an unset policy derives from HasSideEffectsInterface at
   * runtime).
   * Covers spec-registry: RT-GATE-8 (a stored author choice whose control
   * the admin revoked is ignored — governance can revoke).
   */
  public function testEffectiveValueResolution(): void {
    // Unset policy + no choice + side-effect-free plugin: never gated.
    $result = $this->launchAndWait($this->createStateGraphWorkflow('gate7_plain', [
      $this->repeatNode('echo', 'plain', 1),
    ], []));
    $pipeline = $this->loadPipeline($result->pipelineId);
    $this->assertSame(PipelineStatus::Completed->value, $pipeline->getStatus(), $this->jobTrail($pipeline));
    $this->assertSame(JobStatus::Completed->value, $this->jobStatusForNode($pipeline, 'echo'));

    // Unset policy + allowed author waive on a derived gate (logger runs).
    $result = $this->launchAndWait($this->createStateGraphWorkflow('gate7_waived', [
      $this->loggerNode('log', 'waived'),
    ], []));
    $pipeline = $this->loadPipeline($result->pipelineId);
    $this->assertSame(PipelineStatus::Completed->value, $pipeline->getStatus(), $this->jobTrail($pipeline));

    // An allowed author require escalates a side-effect-free plugin — and
    // the served select's string form reads the same as the 2.1.x boolean.
    $result = $this->launchAndWait($this->createStateGraphWorkflow('gate7_escalated', [
      $this->node('echo', 'repeat', [
        'value' => 'escalated',
        'count' => 1,
        ReservedName::REQUIRES_CONFIRMATION => ConfirmationSettings::CONTROL_REQUIRE,
      ], ['name' => 'Repeat', 'category' => 'tools']),
    ], []));
    $pipeline = $this->loadPipeline($result->pipelineId);
    $this->assertSame(PipelineStatus::Paused->value, $pipeline->getStatus(), $this->jobTrail($pipeline));

    // Policy ask with the waive control withheld: the 2.1.x lock as
    // governance — the instance waiver is ignored.
    $this->setTypeConfirmation('logger', new ConfirmationSettings(
      policy: ConfirmationSettings::POLICY_ASK,
      authorControls: [ConfirmationSettings::CONTROL_REQUIRE],
      dynamicControls: [],
    ));
    $result = $this->launchAndWait($this->createStateGraphWorkflow('gate7_locked', [
      $this->loggerNode('log', 'cannot be waived'),
    ], []));
    $pipeline = $this->loadPipeline($result->pipelineId);
    $this->assertSame(PipelineStatus::Paused->value, $pipeline->getStatus(), $this->jobTrail($pipeline));

    // Revocation (RT-GATE-8): waive granted in the mapping is not enough —
    // an emptied author_controls list makes the stored waiver inert even
    // though the policy is unset and the waiver was legal when stored.
    $this->setTypeConfirmation('logger', new ConfirmationSettings(
      policy: NULL,
      authorControls: [],
      dynamicControls: [],
    ));
    $result = $this->launchAndWait($this->createStateGraphWorkflow('gate8_revoked', [
      $this->loggerNode('log', 'waiver revoked'),
    ], []));
    $pipeline = $this->loadPipeline($result->pipelineId);
    $this->assertSame(PipelineStatus::Paused->value, $pipeline->getStatus(), $this->jobTrail($pipeline));

    // Policy skip turns the derived gate off with no instance opinion.
    $this->setTypeConfirmation('logger', new ConfirmationSettings(
      policy: ConfirmationSettings::POLICY_SKIP,
      authorControls: ConfirmationSettings::defaults()->authorControls,
      dynamicControls: [],
    ));
    $result = $this->launchAndWait($this->createStateGraphWorkflow('gate7_type_off', [
      $this->node('log', 'logger', ['message' => 'off', 'level' => 'info'], ['name' => 'Logger']),
    ], []));
    $pipeline = $this->loadPipeline($result->pipelineId);
    $this->assertSame(PipelineStatus::Completed->value, $pipeline->getStatus(), $this->jobTrail($pipeline));
  }

  /**
   * A granted dynamic escalation asks; an ungranted wired value is inert.
   *
   * Covers spec-registry: RT-GATE-9 (an allowed dynamic `require` whose
   * runtime input is truthy gates the execution and binds into the consent
   * args; without the grant the same wiring changes nothing).
   */
  public function testDynamicEscalation(): void {
    // Grant the dynamic control on `repeat` — the reserved escalation input
    // becomes a declared (hidden) port; the author exposes it to wire it.
    $this->setTypeConfirmation('repeat', new ConfirmationSettings(
      policy: NULL,
      authorControls: ConfirmationSettings::defaults()->authorControls,
      dynamicControls: [ConfirmationSettings::CONTROL_REQUIRE],
    ));
    $escalated = $this->createStateGraphWorkflow('gate9_escalates', [
      $this->loggerNode('policy', 'risk check says ask'),
      $this->node('echo', 'repeat', [
        'value' => 'gated dynamically',
        'count' => 1,
        ReservedName::PORTS => [
          'inputs' => [['id' => ReservedName::REQUIRES_CONFIRMATION, 'exposed' => TRUE]],
        ],
      ], ['name' => 'Repeat', 'category' => 'tools']),
    ], [
      $this->edge('policy', 'logged', 'echo', ReservedName::REQUIRES_CONFIRMATION),
    ]);
    $result = $this->launchAndWait($escalated);
    $pipeline = $this->loadPipeline($result->pipelineId);
    $this->assertSame(PipelineStatus::Paused->value, $pipeline->getStatus(), $this->jobTrail($pipeline));
    $this->assertSame(JobStatus::Interrupted->value, $this->jobStatusForNode($pipeline, 'echo'));

    // The escalation is part of what the operator consents to.
    $gate = $this->loadGateInterrupt();
    $this->assertSame('echo', $gate->getNodeId());

    // Approval runs the node; the run completes.
    $this->interruptManager()->resolveInterrupt((string) $gate->uuid(), TRUE);
    $pipeline = $this->loadPipeline($result->pipelineId);
    $this->assertSame(PipelineStatus::Completed->value, $pipeline->getStatus(), $this->jobTrail($pipeline));

    // Without the grant, the identical wiring is inert: the value still
    // arrives (an undeclared port is inherently wireable) but governance
    // never granted the control, so the gate ignores it.
    $this->setTypeConfirmation('repeat', NULL);
    $inert = $this->createStateGraphWorkflow('gate9_inert', [
      $this->loggerNode('policy', 'nobody granted this'),
      $this->node('echo', 'repeat', [
        'value' => 'not gated',
        'count' => 1,
      ], ['name' => 'Repeat', 'category' => 'tools']),
    ], [
      $this->edge('policy', 'logged', 'echo', ReservedName::REQUIRES_CONFIRMATION),
    ]);
    $result = $this->launchAndWait($inert);
    $pipeline = $this->loadPipeline($result->pipelineId);
    $this->assertSame(PipelineStatus::Completed->value, $pipeline->getStatus(), $this->jobTrail($pipeline));
    $this->assertSame(JobStatus::Completed->value, $this->jobStatusForNode($pipeline, 'echo'));
  }

  /**
   * Creates a node type carrying the given executor plugin ID as-is.
   */
  private function createNodeTypeWithPlugin(string $id, string $plugin): FlowDropNodeTypeInterface {
    $storage = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_node_type');
    $storage->create([
      'id' => $id,
      'label' => ucfirst($id),
      'enabled' => TRUE,
      'executor_plugin' => $plugin,
    ])->save();
    $entity = $storage->load($id);
    $this->assertInstanceOf(FlowDropNodeTypeInterface::class, $entity);
    return $entity;
  }

  /**
   * An unresolvable executor plugin errors: no execution, no gate prompt.
   *
   * Covers spec-registry: RT-GATE-11 (a gated node whose executor plugin
   * definition or class cannot be resolved never executes and never raises
   * a gate prompt — fail-closed means error, not ask: a question the
   * operator answers about an action that can never execute only trains
   * rubber-stamping).
   *
   * A MISSING definition never even launches (validator R1 blocks it), so
   * the end-to-end arm uses the runnable shape: a definition whose class
   * vanished — R1 sees the definition and passes, execution must fail.
   */
  public function testUnresolvablePluginFailsClosedWithoutAsking(): void {
    $this->container->get('state')->set('flowdrop_node_type_test.vanished_probe', TRUE);
    $this->container->get('flowdrop.node_processor_plugin_manager')->clearCachedDefinitions();
    $this->createNodeTypeWithPlugin('ghost', 'flowdrop_node_type_test:vanished_probe');
    $result = $this->launchAndWait($this->createStateGraphWorkflow('gate11_ghost', [
      $this->node('spectre', 'ghost', [], ['name' => 'Ghost']),
    ], []));
    $pipeline = $this->loadPipeline($result->pipelineId);
    $this->assertSame(PipelineStatus::Failed->value, $pipeline->getStatus(), $this->jobTrail($pipeline));
    $this->assertSame(JobStatus::Failed->value, $this->jobStatusForNode($pipeline, 'spectre'));

    // No interrupt of any flavor exists: the operator was never asked.
    $ids = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_interrupt')
      ->getQuery()->accessCheck(FALSE)->execute();
    $this->assertSame([], $ids, 'An unresolvable plugin must not raise an interrupt.');
  }

  /**
   * The gate derivation itself resolves the plugin strictly, both arms.
   *
   * Covers spec-registry: RT-GATE-11 (derivation arm: the probe-freely
   * plugin manager reads an unresolvable plugin as "no side effects", which
   * would silently ungate the node — the gate call site throws instead, for
   * a missing definition and for a definition whose class vanished alike,
   * while the manager keeps its documented probe-freely default for every
   * other caller).
   */
  public function testDerivationThrowsForUnresolvablePlugin(): void {
    $runtime = $this->container->get('flowdrop_runtime.node_runtime');
    $derive = new \ReflectionMethod($runtime, 'requiresConfirmation');

    // The manager's probe-freely contract is unchanged for other callers.
    $manager = $this->container->get('flowdrop.node_processor_plugin_manager');
    $this->assertFalse($manager->definitionClassImplements('flowdrop_node_type_test:never_existed', HasSideEffectsInterface::class));

    // Arm 1: no definition at all.
    $missing = $this->createNodeTypeWithPlugin('ghost', 'flowdrop_node_type_test:never_existed');
    try {
      $derive->invoke($runtime, $missing, [], [], 'flowdrop_node_type_test:never_existed');
      $this->fail('A missing plugin definition must not derive silently.');
    }
    catch (PluginNotFoundException) {
      // Fail-closed: thrown, never asked.
    }

    // Arm 2: definition present, class unresolvable.
    $this->container->get('state')->set('flowdrop_node_type_test.vanished_probe', TRUE);
    $manager->clearCachedDefinitions();
    $vanished = $this->createNodeTypeWithPlugin('vanished', 'flowdrop_node_type_test:vanished_probe');
    $this->expectException(PluginException::class);
    $derive->invoke($runtime, $vanished, [], [], 'flowdrop_node_type_test:vanished_probe');
  }

}
