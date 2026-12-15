<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_interrupt\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\flowdrop_node_type\ConfirmationSettings;
use Drupal\flowdrop_node_type\FlowDropNodeTypeInterface;
use PHPUnit\Framework\Attributes\Group;

/**
 * Covers delivery of this module's shipped confirmation policy.
 *
 * `call_and_wait` declares `policy: ask` in `config/install`, which reaches
 * fresh installs only; on every existing site the node type sits undecided
 * and keeps deriving from `HasSideEffectsInterface`. The sibling pass in
 * flowdrop_memory has a test; this one — the module whose node type actually
 * calls a third party — did not, and it is the one whose wrong answer either
 * double-prompts an operator or lets an outbound call go ungated.
 *
 * Covers spec-registry: RT-GATE-15 (a shipped side-effecting type states its
 * policy; the delivering pass never overwrites an answer).
 *
 * @group flowdrop
 * @group flowdrop_interrupt
 */
#[Group('flowdrop')]
#[Group('flowdrop_interrupt')]
class InterruptShippedConfirmationPolicyTest extends KernelTestBase {

  /**
   * The node type this module ships with a declared policy.
   */
  private const NODE_TYPE = 'call_and_wait';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'options',
    'text',
    'flowdrop',
    'flowdrop_node_category',
    'flowdrop_node_type',
    'flowdrop_orchestration',
    'flowdrop_workflow',
    'flowdrop_job',
    'flowdrop_pipeline',
    'flowdrop_runtime',
    'flowdrop_session',
    'flowdrop_interrupt',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['flowdrop_node_category', 'flowdrop_node_type', 'flowdrop_interrupt']);
    $this->container->get('module_handler')
      ->loadInclude('flowdrop_interrupt', 'post_update.php');
  }

  /**
   * Loads a node type, failing the test rather than returning NULL.
   */
  private function load(string $id): FlowDropNodeTypeInterface {
    $entity = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_node_type')
      ->load($id);
    $this->assertInstanceOf(FlowDropNodeTypeInterface::class, $entity);
    return $entity;
  }

  /**
   * Reproduces a pre-upgrade site: the confirmation mapping never stored.
   */
  private function undecide(string $id): void {
    $nodeType = $this->load($id);
    $nodeType->setConfirmation(ConfirmationSettings::defaults());
    $nodeType->save();
    $this->assertNull($this->load($id)->getConfirmation()->policy);
  }

  /**
   * The shipped `ask` reaches an existing site's undecided node type.
   */
  public function testUndecidedTypeReceivesTheShippedPolicy(): void {
    $this->undecide(self::NODE_TYPE);

    $summary = flowdrop_interrupt_post_update_stamp_shipped_confirmation_policies();

    $this->assertSame(ConfirmationSettings::POLICY_ASK, $this->load(self::NODE_TYPE)->getConfirmation()->policy);
    $this->assertStringContainsString(self::NODE_TYPE, $summary);
  }

  /**
   * A site already holding the shipped policy is told nothing was applied.
   *
   * Also the idempotency arm: the second run of the same pass finds the type
   * decided and reports the no-op summary rather than restamping.
   */
  public function testAnAlreadyDecidedSiteGetsTheNoOpSummary(): void {
    $this->undecide(self::NODE_TYPE);
    flowdrop_interrupt_post_update_stamp_shipped_confirmation_policies();

    $summary = flowdrop_interrupt_post_update_stamp_shipped_confirmation_policies();

    $this->assertStringNotContainsString('Applied', $summary);
    $this->assertStringContainsString('already had a decided confirmation policy', $summary);
    $this->assertSame(ConfirmationSettings::POLICY_ASK, $this->load(self::NODE_TYPE)->getConfirmation()->policy);
  }

  /**
   * An operator who waived the gate keeps the waiver.
   *
   * `skip` is the opposite of what this module ships, so a pass that
   * reinstated its own default would be unmistakable here — and it would
   * re-gate an outbound call the operator deliberately un-gated.
   */
  public function testAnOperatorDecisionIsNeverOverwritten(): void {
    $nodeType = $this->load(self::NODE_TYPE);
    $nodeType->setConfirmation(new ConfirmationSettings(
      policy: ConfirmationSettings::POLICY_SKIP,
      authorControls: [],
      dynamicControls: [],
    ));
    $nodeType->save();

    flowdrop_interrupt_post_update_stamp_shipped_confirmation_policies();

    $confirmation = $this->load(self::NODE_TYPE)->getConfirmation();
    $this->assertSame(ConfirmationSettings::POLICY_SKIP, $confirmation->policy);
    $this->assertSame([], $confirmation->authorControls);
  }

}
