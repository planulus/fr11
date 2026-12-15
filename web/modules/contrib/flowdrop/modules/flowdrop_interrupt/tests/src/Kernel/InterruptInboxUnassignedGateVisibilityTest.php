<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_interrupt\Kernel;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\flowdrop_interrupt\Entity\FlowDropInterruptInterface;
use Drupal\flowdrop_interrupt\Enum\InterruptStatus;
use Drupal\flowdrop_interrupt\Enum\InterruptType;
use Drupal\flowdrop_interrupt\Form\InterruptInboxForm;
use Drupal\flowdrop_interrupt\Service\ConfirmationGate;

/**
 * Pins the inbox's fallback visibility for unassigned gate interrupts.
 *
 * The inbox is scoped to the viewer's own interrupts. A confirmation-gate
 * question raised on a run with no initiator (cron, webhook, anonymous
 * trigger) persists unassigned — uid 0 — which matches no `*_own`
 * permission and would otherwise be visible to nobody. Holders of
 * `resolve any flowdrop interrupts` see those unassigned gate rows; the
 * relaxation covers unassigned gate rows ONLY:
 *
 * - an unassigned NON-gate interrupt stays out of everyone's inbox
 *   (unchanged behavior — nothing routes it to an operator);
 * - another user's ASSIGNED interrupt stays out of a resolve-any
 *   holder's inbox (the permission grants resolution, not a merged view);
 * - a viewer without resolve-any never sees an unassigned row.
 *
 * Covers spec-registry: RT-GATE-13 (fallback visibility arm).
 *
 * @group flowdrop_interrupt
 */
#[Group('flowdrop_interrupt')]
#[RunTestsInSeparateProcesses]
class InterruptInboxUnassignedGateVisibilityTest extends WorkflowExecutionTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // The inbox renders created/expires cells through the date formatter,
    // which needs the system date-format config entities.
    $this->installConfig(['system']);
    // Burn uid 1: the superuser bypasses all access checks.
    $this->createUser();
  }

  /**
   * Creates a pending SchemaForm interrupt, optionally gate-flavored.
   *
   * @param int $uid
   *   The owner uid; 0 is an unassigned row.
   * @param bool $gate
   *   Whether the row carries the confirmation-gate context marker.
   */
  private function createInterrupt(int $uid, bool $gate): FlowDropInterruptInterface {
    $storage = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_interrupt');
    /** @var \Drupal\flowdrop_interrupt\Entity\FlowDropInterruptInterface $interrupt */
    $interrupt = $storage->create([
      'type' => InterruptType::SchemaForm->value,
      'workflow_id' => 'inbox_fixture',
      'node_id' => 'gated.1',
      'message' => 'Approve?',
      'status' => InterruptStatus::Pending->value,
      'uid' => $uid,
    ]);
    if ($gate) {
      $interrupt->setContext([
        ConfirmationGate::CONTEXT_KEY => [
          'args_hash' => 'irrelevant',
          'consumed_at' => NULL,
        ],
      ]);
    }
    $interrupt->save();
    return $interrupt;
  }

  /**
   * Builds the inbox for the current user and returns the row UUIDs.
   *
   * @return array<int, string>
   *   The UUIDs of the rows the inbox shows.
   */
  private function inboxRowUuids(): array {
    $form = $this->container->get('form_builder')->getForm(InterruptInboxForm::class);
    $interrupts = $form['interrupts'] ?? NULL;
    $this->assertIsArray($interrupts);
    $options = $interrupts['#options'] ?? NULL;
    $this->assertIsArray($options);
    return array_map('strval', array_keys($options));
  }

  /**
   * Resolve-any holders see unassigned gate rows — and nothing more.
   */
  public function testResolveAnySeesUnassignedGateRowsOnly(): void {
    $other = $this->createUser([]);

    $unassignedGate = $this->createInterrupt(0, TRUE);
    $unassignedPlain = $this->createInterrupt(0, FALSE);
    $foreignAssigned = $this->createInterrupt((int) $other->id(), TRUE);

    $operator = $this->createUser(['resolve any flowdrop interrupts']);
    $this->setCurrentUser($operator);
    $own = $this->createInterrupt((int) $operator->id(), FALSE);

    $uuids = $this->inboxRowUuids();
    $this->assertContains((string) $unassignedGate->uuid(), $uuids,
      'An unassigned gate question surfaces in a resolve-any inbox — otherwise nobody would ever see it.');
    $this->assertContains((string) $own->uuid(), $uuids,
      'The operator keeps their own rows.');
    $this->assertNotContains((string) $unassignedPlain->uuid(), $uuids,
      'The relaxation covers gate rows only — an unassigned non-gate interrupt stays invisible.');
    $this->assertNotContains((string) $foreignAssigned->uuid(), $uuids,
      'An assigned row stays scoped to its owner; resolve-any grants resolution, not a merged inbox.');
  }

  /**
   * Without resolve-any, an unassigned gate row is visible to nobody.
   */
  public function testUnassignedGateRowInvisibleWithoutResolveAny(): void {
    $unassignedGate = $this->createInterrupt(0, TRUE);

    $viewer = $this->createUser([
      'view own flowdrop interrupts',
      'resolve own flowdrop interrupts',
    ]);
    $this->setCurrentUser($viewer);

    $this->assertNotContains(
      (string) $unassignedGate->uuid(),
      $this->inboxRowUuids(),
      'The uid filter stays hard for viewers without the resolve-any permission.',
    );
  }

}
