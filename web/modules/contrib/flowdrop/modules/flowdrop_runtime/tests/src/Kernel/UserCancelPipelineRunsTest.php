<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\flowdrop\Kernel\FlowDropKernelTestTrait;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface;
use Drupal\flowdrop_runtime\Event\PipelineCompletedEvent;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;

/**
 * Blocking an account stops its runs, and every stop is announced.
 *
 * `user_cancel_block_unpublish` used to query pipelines for `status = 1` and
 * match nothing, because `status` is the lifecycle field and was never a
 * published flag (#3592456). It now cancels the account's unfinished runs —
 * and the announcement is the load-bearing half: without the
 * `PipelineCompletedEvent` that `PipelineCancellationAnnouncer` dispatches,
 * `TerminalPipelineSignalReaper` never reaps inward signals left on the dead
 * run and `PipelineCompletionSubscriber` never resolves the sub-workflow
 * completion sentinel, so another account's parent workflow hangs. That is
 * also why the hook lives in flowdrop_runtime: the announcer and the event
 * are this module's, and modules depend downward only.
 */
#[Group('flowdrop_runtime')]
class UserCancelPipelineRunsTest extends KernelTestBase {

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
    'flowdrop_runtime',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('flowdrop_workflow');
    $this->installEntitySchema('flowdrop_node_type');
    $this->installEntitySchema('flowdrop_job');
    $this->installEntitySchema('flowdrop_workflow_snapshot');
    $this->installEntitySchema('flowdrop_pipeline');
    $this->installConfig(['user']);
  }

  /**
   * Unfinished runs are cancelled and announced; nothing else is touched.
   */
  public function testBlockedAccountsUnfinishedRunsAreCancelledAndAnnounced(): void {
    $owner = $this->createUserAccount('owner');
    $other = $this->createUserAccount('other');

    $running = $this->createPipeline($owner->id(), PipelineStatus::Running);
    $paused = $this->createPipeline($owner->id(), PipelineStatus::Paused);
    $pending = $this->createPipeline($owner->id(), PipelineStatus::Pending);
    $completed = $this->createPipeline($owner->id(), PipelineStatus::Completed);
    $failed = $this->createPipeline($owner->id(), PipelineStatus::Failed);
    $foreign = $this->createPipeline($other->id(), PipelineStatus::Running);

    $announced = $this->captureAnnouncements();

    \Drupal::moduleHandler()->invokeAll(
      'user_cancel',
      [[], $owner, 'user_cancel_block_unpublish'],
    );

    $this->assertPipelineStatus($running, PipelineStatus::Cancelled);
    $this->assertPipelineStatus($paused, PipelineStatus::Cancelled);
    $this->assertPipelineStatus($pending, PipelineStatus::Cancelled);
    // Terminal runs are historical record: untouched.
    $this->assertPipelineStatus($completed, PipelineStatus::Completed);
    $this->assertPipelineStatus($failed, PipelineStatus::Failed);
    // Another account's run is none of this hook's business.
    $this->assertPipelineStatus($foreign, PipelineStatus::Running);

    // Exactly one announcement per cancelled run, each carrying CANCELLED.
    // This is what the signal reaper and the sub-workflow sentinel listen for.
    $expected = [
      (string) $running->id(),
      (string) $paused->id(),
      (string) $pending->id(),
    ];
    sort($expected);
    $actual = $announced->pipelineIds;
    sort($actual);
    $this->assertSame($expected, $actual);
    $this->assertSame(
      [PipelineStatus::Cancelled->value],
      array_values(array_unique($announced->statuses)),
    );

    // Cancellation stamps a completion time on the runs it stopped.
    $this->assertGreaterThan(0, $this->reload($running)->getCompleted());
  }

  /**
   * An account with nothing unfinished announces nothing.
   */
  public function testFinishedAccountAnnouncesNothing(): void {
    $owner = $this->createUserAccount('owner');
    $this->createPipeline($owner->id(), PipelineStatus::Completed);

    $announced = $this->captureAnnouncements();

    \Drupal::moduleHandler()->invokeAll(
      'user_cancel',
      [[], $owner, 'user_cancel_block_unpublish'],
    );

    $this->assertSame([], $announced->pipelineIds);
  }

  /**
   * The reassign method anonymizes runs instead of cancelling them.
   *
   * Its sweep is chunked like the cancellation one, so more than one entity is
   * used: a bug in the chunking is invisible with a single row.
   */
  public function testReassignAnonymizesEveryRunWithoutCancelling(): void {
    $owner = $this->createUserAccount('owner');
    $other = $this->createUserAccount('other');

    $running = $this->createPipeline($owner->id(), PipelineStatus::Running);
    $completed = $this->createPipeline($owner->id(), PipelineStatus::Completed);
    $foreign = $this->createPipeline($other->id(), PipelineStatus::Running);

    \Drupal::moduleHandler()->invokeAll(
      'user_cancel',
      [[], $owner, 'user_cancel_reassign'],
    );

    $this->assertSame(0, (int) $this->reload($running)->getOwnerId());
    $this->assertSame(0, (int) $this->reload($completed)->getOwnerId());
    $this->assertSame((int) $other->id(), (int) $this->reload($foreign)->getOwnerId());

    // Reassignment is not cancellation: statuses are left alone.
    $this->assertPipelineStatus($running, PipelineStatus::Running);
    $this->assertPipelineStatus($completed, PipelineStatus::Completed);
  }

  /**
   * Subscribes to PipelineCompletedEvent and records what is announced.
   *
   * @return object{pipelineIds: string[], statuses: string[]}
   *   A recorder filled in as events arrive.
   */
  private function captureAnnouncements(): object {
    $recorder = new class() {
      /**
       * Pipeline ids seen, in dispatch order.
       *
       * @var string[]
       */
      public array $pipelineIds = [];

      /**
       * Statuses seen, in dispatch order.
       *
       * @var string[]
       */
      public array $statuses = [];

    };

    \Drupal::service('event_dispatcher')->addListener(
      PipelineCompletedEvent::NAME,
      static function (PipelineCompletedEvent $event) use ($recorder): void {
        $recorder->pipelineIds[] = (string) $event->getPipelineId();
        $recorder->statuses[] = $event->getStatus();
      },
    );

    return $recorder;
  }

  /**
   * Creates a saved user account.
   */
  private function createUserAccount(string $name): User {
    $account = User::create(['name' => $name, 'status' => 1]);
    $account->save();
    return $account;
  }

  /**
   * Creates a saved pipeline owned by a user, in a given status.
   */
  private function createPipeline(mixed $uid, PipelineStatus $status): FlowDropPipelineInterface {
    $pipeline = \Drupal::entityTypeManager()
      ->getStorage('flowdrop_pipeline')
      ->create([
        'bundle' => 'default',
        'label' => 'run-' . $status->value,
        'workflow_id' => 'wf',
        'uid' => $uid,
        'status' => $status->value,
        'started' => time() - 10,
      ]);
    $this->assertInstanceOf(FlowDropPipelineInterface::class, $pipeline);
    $pipeline->save();
    return $pipeline;
  }

  /**
   * Reloads a pipeline from storage, bypassing the static cache.
   */
  private function reload(FlowDropPipelineInterface $pipeline): FlowDropPipelineInterface {
    $reloaded = \Drupal::entityTypeManager()
      ->getStorage('flowdrop_pipeline')
      ->loadUnchanged((string) $pipeline->id());
    $this->assertInstanceOf(FlowDropPipelineInterface::class, $reloaded);
    return $reloaded;
  }

  /**
   * Asserts a pipeline's persisted status.
   */
  private function assertPipelineStatus(FlowDropPipelineInterface $pipeline, PipelineStatus $expected): void {
    $this->assertSame($expected->value, $this->reload($pipeline)->getStatus());
  }

}
