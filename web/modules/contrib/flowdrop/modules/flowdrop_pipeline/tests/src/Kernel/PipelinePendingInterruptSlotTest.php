<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_pipeline\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\flowdrop\Kernel\FlowDropKernelTestTrait;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * A terminal pipeline holds no pending-interrupt slot.
 *
 * `pending_interrupt_id` had no owner. Exactly one path cleared it —
 * `SessionInterruptResolvedSubscriber` on resolution — while the only two
 * others are a session *reset* and a stuck-session cron *recovery*, neither
 * of which fires on a normal finish. So a run that completed, failed or was
 * cancelled by any other route kept the pointer; its interrupt then reached
 * `resolved` and `InterruptManager::cleanupOldInterrupts()` deleted it, which
 * it is entitled to do. Measured on a dev site: 56 finished pipelines pointing
 * at interrupts that no longer existed, and the API surfaced every one of them
 * as a live `pendingInterrupt` a client could try to resolve.
 *
 * The fix is the invariant, not the route: `preSave()` clears the slot on any
 * terminal status, so how the run ended stops mattering.
 */
#[Group('flowdrop_pipeline')]
#[RunTestsInSeparateProcesses]
final class PipelinePendingInterruptSlotTest extends KernelTestBase {

  use FlowDropKernelTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'views',
    'field',
    'options',
    'text',
    'flowdrop',
    'flowdrop_node_category',
    'flowdrop_node_type',
    'flowdrop_workflow',
    'flowdrop_orchestration',
    'flowdrop_job',
    'flowdrop_pipeline',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    require_once $this->root . '/' . $this->container->get('extension.list.module')->getPath('flowdrop_pipeline') . '/flowdrop_pipeline.post_update.php';
    $this->installEntitySchema('user');
    $this->installEntitySchema('flowdrop_workflow');
    $this->installEntitySchema('flowdrop_pipeline');
    $this->installEntitySchema('flowdrop_job');
    $this->installEntitySchema('flowdrop_node_type');
    $this->installConfig(['user']);
  }

  /**
   * Tests that reaching any terminal status clears the slot.
   *
   * All three terminal values, because the bug was that only one route
   * cleared it and the route is what stopped mattering.
   */
  public function testEveryTerminalStatusClearsTheSlot(): void {
    foreach (PipelineStatus::terminalStatuses() as $terminal) {
      $pipeline = $this->pausedPipelineAwaitingInterrupt($terminal);

      $pipeline->setStatus($terminal);
      $pipeline->save();

      $this->assertNull($pipeline->getPendingInterruptId(), $terminal);
      $this->assertNull($pipeline->getPendingInterruptType(), $terminal);
      $this->assertNull($this->reload($pipeline)->getPendingInterruptId(), "$terminal, reloaded");
    }
  }

  /**
   * Tests that a paused pipeline keeps its slot.
   *
   * This is the half that must not regress: `paused` is not terminal, the
   * interrupt is live, and clearing the slot would turn a resumable run into
   * one nothing can resume.
   */
  public function testPausedPipelineKeepsTheSlot(): void {
    $pipeline = $this->pausedPipelineAwaitingInterrupt('paused');

    $pipeline->save();

    $reloaded = $this->reload($pipeline);
    $this->assertSame('interrupt-uuid-paused', $reloaded->getPendingInterruptId());
    $this->assertSame('confirmation', $reloaded->getPendingInterruptType());
  }

  /**
   * Tests that a running pipeline keeps its slot.
   */
  public function testRunningPipelineKeepsTheSlot(): void {
    $pipeline = $this->pausedPipelineAwaitingInterrupt('running');

    $pipeline->setStatus(PipelineStatus::Running->value);
    $pipeline->save();

    $this->assertSame('interrupt-uuid-running', $this->reload($pipeline)->getPendingInterruptId());
  }

  /**
   * Tests that a late stamp onto a finished run does not persist.
   *
   * The four sites that stamp the slot load the pipeline and save it without
   * consulting its status, so a stamp can land after the orchestrator wrote
   * the terminal status. 50 of the 56 measured danglers have exactly this
   * shape — `completed`, type `workflow_execution`, every child finished. The
   * run is over either way, so the stamp is meaningless and dropping it is
   * what keeps the invariant true regardless of ordering.
   */
  public function testStampOntoFinishedRunDoesNotPersist(): void {
    $pipeline = $this->pausedPipelineAwaitingInterrupt('late');
    $pipeline->setPendingInterruptId(NULL);
    $pipeline->setPendingInterruptType(NULL);
    $pipeline->setStatus(PipelineStatus::Completed->value);
    $pipeline->save();

    $pipeline->setPendingInterruptId('interrupt-uuid-late');
    $pipeline->setPendingInterruptType('workflow_execution');
    $pipeline->save();

    $this->assertNull($this->reload($pipeline)->getPendingInterruptId());
  }

  /**
   * Tests that a terminal pipeline with no slot is untouched.
   *
   * The clear is guarded on the slot being set, so the overwhelmingly common
   * case — a run that never paused — writes no field.
   */
  public function testTerminalPipelineWithoutSlotIsUnaffected(): void {
    $account = User::create(['name' => 'owner-plain', 'status' => 1]);
    $account->save();

    $pipeline = \Drupal::entityTypeManager()
      ->getStorage('flowdrop_pipeline')
      ->create([
        'bundle' => 'default',
        'label' => 'plain run',
        'workflow_id' => 'wf',
        'uid' => $account->id(),
        'status' => PipelineStatus::Completed->value,
      ]);
    $this->assertInstanceOf(FlowDropPipelineInterface::class, $pipeline);
    $pipeline->save();

    $this->assertNull($this->reload($pipeline)->getPendingInterruptId());
  }

  /**
   * Tests that the repair clears finished runs and leaves unfinished ones.
   *
   * The asymmetry is the whole design. A finished run's slot means nothing,
   * so nulling it is a repair. A paused run's slot is the only record of what
   * it was waiting for, so nulling it converts a run nothing can resume into
   * one that merely looks resumable — the repair must refuse.
   */
  public function testRepairClearsFinishedRunsOnly(): void {
    $done = $this->pausedPipelineAwaitingInterrupt('repair-done');
    $done->setStatus(PipelineStatus::Completed->value);
    // Bypass preSave, which is what stops NEW rows acquiring the state this
    // repair exists to clean up; the fixture has to look like a stored row
    // from before that existed.
    $done->save();
    $this->assertNull($this->reload($done)->getPendingInterruptId());
    \Drupal::database()->update('flowdrop_pipeline')
      ->fields([
        'pending_interrupt_id' => 'interrupt-uuid-repair-done',
        'pending_interrupt_type' => 'workflow_execution',
      ])
      ->condition('id', (int) $done->id())
      ->execute();

    $stuck = $this->pausedPipelineAwaitingInterrupt('repair-stuck');
    $changedBefore = $this->reload($done)->getChangedTime();

    flowdrop_pipeline_post_update_clear_finished_pending_interrupts($sandbox);

    $this->assertNull($this->reload($done)->getPendingInterruptId(), 'The finished run was repaired.');
    $this->assertNull($this->reload($done)->getPendingInterruptType());
    $this->assertSame(
      'interrupt-uuid-repair-stuck',
      $this->reload($stuck)->getPendingInterruptId(),
      'The paused run was left alone.',
    );
    $this->assertSame(
      $changedBefore,
      $this->reload($done)->getChangedTime(),
      'The repair did not make a finished run look freshly changed — `changed` is the field retention ages it by.',
    );
  }

  /**
   * Creates a saved `paused` pipeline carrying a pending-interrupt slot.
   *
   * @param string $key
   *   A discriminator, so each case gets its own user and interrupt id.
   *
   * @return \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface
   *   The saved pipeline.
   */
  private function pausedPipelineAwaitingInterrupt(string $key): FlowDropPipelineInterface {
    $account = User::create(['name' => 'owner-' . $key, 'status' => 1]);
    $account->save();

    $pipeline = \Drupal::entityTypeManager()
      ->getStorage('flowdrop_pipeline')
      ->create([
        'bundle' => 'default',
        'label' => 'run-' . $key,
        'workflow_id' => 'wf',
        'uid' => $account->id(),
        'status' => PipelineStatus::Paused->value,
        'pending_interrupt_id' => 'interrupt-uuid-' . $key,
        'pending_interrupt_type' => 'confirmation',
      ]);
    $this->assertInstanceOf(FlowDropPipelineInterface::class, $pipeline);
    $pipeline->save();

    $reloaded = $this->reload($pipeline);
    $this->assertSame('interrupt-uuid-' . $key, $reloaded->getPendingInterruptId(), 'The fixture stored its slot.');

    return $pipeline;
  }

  /**
   * Reloads a pipeline from storage, bypassing the static cache.
   *
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface $pipeline
   *   The pipeline to reload.
   *
   * @return \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface
   *   The stored pipeline.
   */
  private function reload(FlowDropPipelineInterface $pipeline): FlowDropPipelineInterface {
    $storage = \Drupal::entityTypeManager()->getStorage('flowdrop_pipeline');
    $storage->resetCache([(string) $pipeline->id()]);
    $reloaded = $storage->load((string) $pipeline->id());
    $this->assertInstanceOf(FlowDropPipelineInterface::class, $reloaded);

    return $reloaded;
  }

}
