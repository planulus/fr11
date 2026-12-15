<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_node_processor\Kernel;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\flowdrop\Constants\ReservedName;
use Drupal\flowdrop_interrupt\Entity\FlowDropInterruptInterface;
use Drupal\flowdrop_interrupt\Enum\InterruptStatus;
use Drupal\flowdrop_interrupt\Service\ConfirmationGate;
use Drupal\flowdrop_interrupt\Service\InterruptManagerInterface;
use Drupal\flowdrop_job\Constants\JobStatus;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;

/**
 * Pins the confirmation gate and error-edge routing for `entity_save`.
 *
 * `EntitySave` implements `HasSideEffectsInterface` and writes Drupal
 * entities directly; per the test-coverage plan this is the fail-safe path
 * that no test had exercised: `NodeRuntimeService::deriveFromPlugin()`
 * derives gate-worthiness from `HasSideEffectsInterface` at gate time for
 * any node type whose confirmation policy is unset, and that derivation had
 * never been proven against a real entity-writing processor (only against
 * `logger`, which has no observable persisted effect).
 *
 * The active user is set to a privileged account for the whole class: the
 * shipped `entity_save` node type does not declare `access_check` (or its
 * sibling parameters) as configurable in its parameters map, so a fixture
 * cannot turn the access check off via node config the way it can for every
 * other parameter (see the plan-deviation note in the class's final test) —
 * every entity_save node here goes through the real, default, ON access
 * check, and the fixture's ambient user must therefore actually be allowed
 * to create/update `user` entities.
 *
 * @group flowdrop_node_processor
 */
#[Group('flowdrop_node_processor')]
#[RunTestsInSeparateProcesses]
class EntitySaveTest extends WorkflowExecutionTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->setCurrentUser($this->createUser(['administer users']));
    // entity_save now SHIPS `policy: skip` (RT-GATE-15), and the gate case
    // below covers the derivation, so the fixture returns the node type to
    // the undecided state a pre-2.3 site is in.
    $this->undecideConfirmationPolicy('entity_save');
  }

  /**
   * Loads the single PENDING gate interrupt across all runs so far.
   *
   * Filtered to Pending (not merely "is a gate interrupt") because a single
   * test method here launches more than one workflow in turn, and a
   * resolved interrupt from an earlier launch is not deleted — only the
   * fresh, still-open one is what "the" gate interrupt means at each call
   * site.
   */
  private function loadGateInterrupt(): FlowDropInterruptInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('flowdrop_interrupt');
    $ids = $storage->getQuery()->accessCheck(FALSE)->execute();
    $storage->resetCache($ids);
    $gates = array_values(array_filter(
      $storage->loadMultiple($ids),
      fn ($interrupt): bool => $interrupt instanceof FlowDropInterruptInterface
        && isset($interrupt->getContext()[ConfirmationGate::CONTEXT_KEY])
        && $interrupt->getStatus() === InterruptStatus::Pending,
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
   * Whether a user account with the given name exists.
   */
  private function userExists(string $name): bool {
    $ids = $this->container->get('entity_type.manager')
      ->getStorage('user')
      ->getQuery()
      ->accessCheck(FALSE)
      ->condition('name', $name)
      ->execute();
    return $ids !== [];
  }

  /**
   * Builds an entity_save node writing a `user` entity by name.
   *
   * `user` is used instead of `node` because it needs no bundle/content
   * type fixture and its schema is already installed by the base class —
   * exactly the kind of fieldable entity the plugin is written to handle
   * generically.
   *
   * `access_check` cannot be turned off per fixture the way every other
   * parameter can: the live `entity_save` node type does not declare it (or
   * `access_check_user`/`access_check_user_id`) in its parameters map, so
   * `ParameterResolver::resolve()` treats it as neither configurable nor
   * connectable and always falls back to the plugin schema default
   * (`access_check: TRUE`) regardless of what a fixture's node config says —
   * see the class docblock. These fixtures run under the real default
   * access check instead, with the class's privileged ambient user.
   *
   * @param string $id
   *   The node instance id.
   * @param string $name
   *   The account name to create.
   * @param array<string, mixed> $configOverrides
   *   Additional config merged over the defaults.
   *
   * @return array<string, mixed>
   *   The node definition.
   */
  private function entitySaveNode(string $id, string $name, array $configOverrides = []): array {
    return $this->node('save', 'entity_save', $configOverrides + [
      'entity_type' => 'user',
      'values' => ['name' => $name],
      // Every output on this node type ships `exposed_by_default: false`
      // except entity_id, so entity_type/is_new would otherwise be silently
      // stripped from job output before these tests could assert on them
      // (port exposure is config-only, per the module's architecture
      // invariant — the plugin never sees or controls this).
      ReservedName::PORTS => [
        'outputs' => [
          ['id' => 'entity_type', 'exposed' => TRUE],
          ['id' => 'is_new', 'exposed' => TRUE],
        ],
      ],
    ], ['name' => 'Entity Save']);
  }

  /**
   * A gated entity_save node pauses BEFORE writing.
   *
   * Approval writes exactly once, and decline never writes at all. This is
   * the single most valuable assertion in the wave: it proves the
   * fail-safe path (RT-GATE-7's `HasSideEffectsInterface` derivation) holds
   * for a processor whose side effect is externally observable — a
   * persisted entity — rather than merely a logged message.
   *
   * spec-registry: RT-GATE-7 (unset policy derives from the executor
   * plugin's HasSideEffectsInterface at gate time); RT-GATE-1 (the node
   * never reaches process() without consumed consent, so no entity exists
   * pre-approval); RT-GATE-4 (decline routes the error edge without ever
   * invoking the processor, so no entity exists post-decline either).
   */
  public function testGateDerivesFromHasSideEffectsInterfaceAndGuardsTheWrite(): void {
    // Approval arm: the run pauses pre-write, and the entity does not exist
    // until consent is given.
    $approveName = 'gate-approve-user';
    $workflow = $this->createStateGraphWorkflow('entity_save_gate_approve', [
      $this->entitySaveNode('save', $approveName),
    ], []);
    $result = $this->launchAndWait($workflow);
    $pipeline = $this->loadPipeline($result->pipelineId);

    $this->assertSame(PipelineStatus::Paused->value, $pipeline->getStatus(), $this->jobTrail($pipeline));
    $this->assertSame(JobStatus::Interrupted->value, $this->jobStatusForNode($pipeline, 'save'));
    $this->assertSame([], $this->jobOutputForNode($pipeline, 'save'), 'No output: the processor never ran.');
    $this->assertFalse($this->userExists($approveName), 'The account must not exist before consent is given.');

    $gate = $this->loadGateInterrupt();
    $this->interruptManager()->resolveInterrupt((string) $gate->uuid(), TRUE);

    $pipeline = $this->loadPipeline($result->pipelineId);
    $this->assertSame(PipelineStatus::Completed->value, $pipeline->getStatus(), $this->jobTrail($pipeline));
    $this->assertSame(JobStatus::Completed->value, $this->jobStatusForNode($pipeline, 'save'));
    $this->assertTrue($this->userExists($approveName), 'Approval must write the account exactly once.');

    $output = $this->jobOutputForNode($pipeline, 'save');
    $this->assertTrue($output['is_new'] ?? NULL);
    $this->assertNotSame('', $output['entity_id'] ?? '');

    // Decline arm: a fresh workflow, the interrupt is declined, and the
    // account is never created.
    $declineName = 'gate-decline-user';
    $declineWorkflow = $this->createStateGraphWorkflow('entity_save_gate_decline', [
      $this->entitySaveNode('save', $declineName),
    ], []);
    $declineResult = $this->launchAndWait($declineWorkflow);
    $declinePipeline = $this->loadPipeline($declineResult->pipelineId);
    $this->assertSame(PipelineStatus::Paused->value, $declinePipeline->getStatus(), $this->jobTrail($declinePipeline));

    $declineGate = $this->loadGateInterrupt();
    $this->interruptManager()->resolveInterrupt((string) $declineGate->uuid(), FALSE);

    $declinePipeline = $this->loadPipeline($declineResult->pipelineId);
    // No error edge is wired, so a declined gate on this node fails the run
    // (ERR-8) rather than being routed and handled.
    $this->assertSame(PipelineStatus::Failed->value, $declinePipeline->getStatus(), $this->jobTrail($declinePipeline));
    $this->assertFalse($this->userExists($declineName), 'A decline must never write the account.');
  }

  /**
   * A processor validation failure with a wired error edge is handled.
   *
   * It is not fatal, and the entity is never written. The confirmation gate
   * is waived per-instance so this test isolates
   * RT-ERR from RT-GATE: entity_save is exercised as an ordinary
   * side-effecting processor whose own \RuntimeException-family validation
   * failure must take the error-edge channel like any other node's.
   *
   * spec-registry: ERR-7 (error Output + a wired error edge routes
   * the structured `{error:{...}}` payload and the run continues).
   */
  public function testValidationFailureRoutesTheErrorEdgeWithoutWriting(): void {
    $nodes = [
      // entity_id is NOT author-configurable on the live node type either
      // (`configurable: false`, connectable only), so an invalid entity_id
      // set via node config would be silently dropped the same way
      // access_check is — an invalid entity_type IS configurable and
      // reliably reaches InvalidNodeConfigurationException before any
      // storage lookup.
      $this->entitySaveNode('save', 'unused', [
        'entity_type' => 'this_entity_type_does_not_exist',
        ReservedName::REQUIRES_CONFIRMATION => FALSE,
        ReservedName::PORTS => [
          'outputs' => [['id' => 'error', 'exposed' => TRUE]],
        ],
      ]),
      $this->loggerNode('handler', 'handled'),
    ];
    $edges = [
      $this->edge('save', 'error', 'handler', 'trigger'),
    ];
    $workflow = $this->createStateGraphWorkflow('entity_save_error_routed', $nodes, $edges);

    $result = $this->launchAndWait($workflow);
    $pipeline = $this->loadPipeline($result->pipelineId);

    // A handled failure completes the run.
    $this->assertSame(PipelineStatus::Completed->value, $pipeline->getStatus(), $this->jobTrail($pipeline));
    $this->assertSame(JobStatus::Failed->value, $this->jobStatusForNode($pipeline, 'save'));
    $this->assertSame(JobStatus::Completed->value, $this->jobStatusForNode($pipeline, 'handler'));

    $output = $this->jobOutputForNode($pipeline, 'save');
    $error = $output['error'] ?? [];
    $this->assertIsArray($error);
    $this->assertSame('Invalid entity type: this_entity_type_does_not_exist', $error['message'] ?? NULL);
    $this->assertArrayHasKey('code', $error);
    $this->assertNull($error['code'], 'No retry code: this is a plain, non-retryable failure.');
    $this->assertFalse($error['retryable'] ?? TRUE);
    $this->assertFalse($this->userExists('unused'), 'The failed node must never write anything.');
  }

  /**
   * The same validation failure with no error edge fails the whole run.
   *
   * Spec-registry: ERR-8 (no error edge → the run fails).
   */
  public function testValidationFailureWithoutErrorEdgeFailsTheRun(): void {
    $workflow = $this->createStateGraphWorkflow('entity_save_error_unrouted', [
      $this->entitySaveNode('save', 'unused', [
        'entity_type' => 'this_entity_type_does_not_exist',
        ReservedName::REQUIRES_CONFIRMATION => FALSE,
      ]),
    ], []);

    $result = $this->launchAndWait($workflow);
    $pipeline = $this->loadPipeline($result->pipelineId);

    $this->assertSame(PipelineStatus::Failed->value, $pipeline->getStatus(), $this->jobTrail($pipeline));
    $this->assertSame(JobStatus::Failed->value, $this->jobStatusForNode($pipeline, 'save'));
  }

  /**
   * A waived entity_save node runs immediately and its write is observable.
   *
   * End-to-end through the real orchestrator (schema install, job
   * scheduling, entity persistence) — the orchestration-semantics floor
   * this Kernel base exists for, distinct from the unit-level process()
   * assertions.
   */
  public function testWaivedNodeWritesTheEntityImmediately(): void {
    $name = 'waived-immediate-user';
    $workflow = $this->createStateGraphWorkflow('entity_save_waived', [
      $this->entitySaveNode('save', $name, [
        ReservedName::REQUIRES_CONFIRMATION => FALSE,
      ]),
    ], []);

    $result = $this->launchAndWait($workflow);
    $pipeline = $this->loadPipeline($result->pipelineId);

    $this->assertSame(PipelineStatus::Completed->value, $pipeline->getStatus(), $this->jobTrail($pipeline));
    $this->assertTrue($this->userExists($name));

    $output = $this->jobOutputForNode($pipeline, 'save');
    $this->assertSame('user', $output['entity_type'] ?? NULL);
    $this->assertTrue($output['is_new'] ?? NULL);
  }

}
