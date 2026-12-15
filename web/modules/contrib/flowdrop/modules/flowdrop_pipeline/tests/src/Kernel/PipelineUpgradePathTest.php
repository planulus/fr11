<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_pipeline\Kernel;

use Drupal\Component\Render\MarkupInterface;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface;
use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use PHPUnit\Framework\Attributes\Group;

/**
 * Covers this module's sandboxed post_update backfills.
 *
 * Both run once per site during `drush updb` with no undo, and both are
 * BATCHED (50 rows per pass), so the sandbox handoff — the id list, the
 * counters, and `#finished` — has to survive between passes and converge. A
 * fixture that completes in one pass exercises none of it, so each hook is
 * driven over a pass boundary and through a row deleted mid-run.
 *
 * `backfill_session_and_pending_interrupt` lifts per-run state off session
 * metadata onto typed pipeline columns. It DELETES the legacy metadata keys
 * as it goes, which is the point of no return: if the move onto the pipeline
 * is wrong, or the pipeline it picks is the wrong one, the source data is
 * already gone by the time anyone notices.
 *
 * `clear_unfinished_completed_stamps` erases `completed` values that only the
 * old `created` field type ever wrote. It is a destructive correction applied
 * on a status test, so the two directions — cleared where provably bogus,
 * untouched where the row's own lifecycle wrote it — are both asserted.
 *
 * Covers spec-registry: UPD-1 (the progress counter counts ids consumed).
 * Covers spec-registry: UPD-2 (a stored value is a fact, never overwritten).
 * Covers spec-registry: UPD-3 (the stamp clear touches non-terminal rows only).
 * Covers spec-registry: UPD-4 (the `execution_context` JSON-substring probe).
 * Covers spec-registry: PIPE-9 (the correction behind the NULL `lastExecuted`).
 *
 * @group flowdrop
 * @group flowdrop_pipeline
 */
#[Group('flowdrop')]
#[Group('flowdrop_pipeline')]
class PipelineUpgradePathTest extends KernelTestBase {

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
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('flowdrop_workflow');
    $this->installEntitySchema('flowdrop_workflow_snapshot');
    $this->installEntitySchema('flowdrop_pipeline');
    $this->installEntitySchema('flowdrop_job');
    $this->installEntitySchema('flowdrop_session');
    $this->installEntitySchema('flowdrop_session_message');
    $this->installConfig(['flowdrop_pipeline']);
    $this->container->get('module_handler')
      ->loadInclude('flowdrop_pipeline', 'post_update.php');
  }

  /**
   * Drives the backfill to completion, returning each pass's `#finished`.
   *
   * The pass count is bounded so a hook that cannot converge fails the test
   * instead of hanging the suite — which is exactly how it would present on a
   * production `drush updb`.
   *
   * @return list<float>
   *   The `#finished` value observed after each pass, in order.
   */
  private function drive(): array {
    $sandbox = NULL;
    $observed = [];
    for ($i = 0; $i < 20; $i++) {
      flowdrop_pipeline_post_update_backfill_session_and_pending_interrupt($sandbox);
      $this->assertIsArray($sandbox, 'The hook must leave an array sandbox.');
      $finished = $this->sandboxFinished($sandbox);
      $observed[] = $finished;
      if ($finished >= 1.0) {
        return $observed;
      }
    }
    $this->fail('The backfill never reported #finished >= 1 in 20 passes; drush updb would not return.');
  }

  /**
   * The one status message the completed hook wrote.
   */
  private function soleStatusMessage(): string {
    $messages = $this->container->get('messenger')
      ->messagesByType(MessengerInterface::TYPE_STATUS);
    $this->assertCount(1, $messages, 'The completion message belongs to the final pass alone.');
    $first = reset($messages);
    $this->assertTrue(is_string($first) || $first instanceof MarkupInterface);
    return (string) $first;
  }

  /**
   * The `#finished` value the hook left in the sandbox.
   *
   * @param array<string, mixed> $sandbox
   *   The sandbox as the hook left it after a pass.
   *
   * @return float
   *   The reported progress, asserted to be a number the runner can read.
   */
  private function sandboxFinished(array $sandbox): float {
    $this->assertArrayHasKey('#finished', $sandbox, 'Every pass must report #finished.');
    $finished = $sandbox['#finished'];
    $this->assertIsNumeric($finished, '#finished must be a number the update runner can compare.');
    return (float) $finished;
  }

  /**
   * The `#finished` value from one pass, asserting the pass happened.
   *
   * @param list<float> $observed
   *   The progression returned by the driver.
   * @param int $index
   *   The zero-based pass number.
   *
   * @return float
   *   That pass's `#finished` value.
   */
  private function passFinished(array $observed, int $index): float {
    $this->assertArrayHasKey($index, $observed,
      sprintf('Pass %d never ran; the batch size or the fixture size moved.', $index + 1));
    $value = $observed[$index] ?? NULL;
    $this->assertIsFloat($value);
    return $value;
  }

  /**
   * Creates a session carrying the given legacy metadata.
   *
   * @param array<string, mixed> $metadata
   *   The session metadata, where the pre-migration pending state lived.
   * @param string $name
   *   The session label, so a multi-session fixture stays readable.
   */
  private function createSession(array $metadata = [], string $name = 'session'): FlowDropSessionInterface {
    $session = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_session')
      ->create(['name' => $name]);
    $this->assertInstanceOf(FlowDropSessionInterface::class, $session);
    $session->setMetadata($metadata);
    $session->save();
    return $session;
  }

  /**
   * Creates a pipeline, optionally with an execution context.
   *
   * @param array<string, mixed> $executionContext
   *   The execution context blob the LIKE probe reads.
   */
  private function createPipeline(array $executionContext = []): FlowDropPipelineInterface {
    $pipeline = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_pipeline')
      ->create([
        'label' => 'upgrade_fixture',
        'bundle' => 'default',
        'workflow_id' => 'upgrade_workflow',
        'status' => PipelineStatus::Paused->value,
        'started' => 1000,
      ]);
    $this->assertInstanceOf(FlowDropPipelineInterface::class, $pipeline);
    if ($executionContext !== []) {
      $pipeline->setExecutionContext($executionContext);
    }
    $pipeline->save();
    return $pipeline;
  }

  /**
   * Reloads a pipeline fresh from storage.
   */
  private function reloadPipeline(FlowDropPipelineInterface $pipeline): FlowDropPipelineInterface {
    $storage = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_pipeline');
    $id = $pipeline->id();
    $this->assertNotNull($id);
    $storage->resetCache([$id]);
    $reloaded = $storage->load($id);
    $this->assertInstanceOf(FlowDropPipelineInterface::class, $reloaded);
    return $reloaded;
  }

  /**
   * Reloads a session fresh from storage.
   */
  private function reloadSession(FlowDropSessionInterface $session): FlowDropSessionInterface {
    $storage = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_session');
    $id = $session->id();
    $this->assertNotNull($id);
    $storage->resetCache([$id]);
    $reloaded = $storage->load($id);
    $this->assertInstanceOf(FlowDropSessionInterface::class, $reloaded);
    return $reloaded;
  }

  /**
   * The pending state moves onto its pipeline and leaves the metadata.
   *
   * Both halves are asserted because the metadata deletion is unconditional:
   * a move that silently failed would still shed the source keys, and the
   * site would come up with the pending interrupt gone from both places.
   */
  public function testPendingInterruptMovesOntoItsPipeline(): void {
    $pipeline = $this->createPipeline();
    $session = $this->createSession([
      'pending_interrupt_id' => 'interrupt-uuid',
      'pending_interrupt_type' => 'confirmation',
      'pending_execution_id' => (string) $pipeline->id(),
      'unrelated' => 'kept',
    ]);

    $this->assertSame([1.0], $this->drive());

    $moved = $this->reloadPipeline($pipeline);
    $this->assertSame('interrupt-uuid', $moved->getPendingInterruptId());
    $this->assertSame('confirmation', $moved->getPendingInterruptType());
    $this->assertSame((string) $session->id(), $moved->getSessionId());

    $metadata = $this->reloadSession($session)->getMetadata();
    $this->assertArrayNotHasKey('pending_interrupt_id', $metadata);
    $this->assertArrayNotHasKey('pending_interrupt_type', $metadata);
    $this->assertArrayNotHasKey('pending_execution_id', $metadata);
    $this->assertSame('kept', $metadata['unrelated'] ?? NULL,
      'The pass sheds three named keys, not the metadata blob.');

    $this->assertStringContainsString('1 session_id stamps', $this->soleStatusMessage());
  }

  /**
   * A pending type that is not a string lands as NULL, not as a cast.
   */
  public function testNonStringPendingTypeIsDiscarded(): void {
    $pipeline = $this->createPipeline();
    $this->createSession([
      'pending_interrupt_id' => 'interrupt-uuid',
      'pending_interrupt_type' => ['confirmation'],
      'pending_execution_id' => (string) $pipeline->id(),
    ]);

    $this->drive();

    $moved = $this->reloadPipeline($pipeline);
    $this->assertSame('interrupt-uuid', $moved->getPendingInterruptId());
    $this->assertNull($moved->getPendingInterruptType());
  }

  /**
   * Pipelines naming the session in their execution context get stamped.
   *
   * This is the second, independent source of the session link: a playground
   * run records the session inside `execution_context` and never had a typed
   * column to write it to.
   */
  public function testPlaygroundContextPipelinesAreStamped(): void {
    $session = $this->createSession();
    $first = $this->createPipeline([
      'playground' => ['session_id' => (string) $session->id()],
    ]);
    $second = $this->createPipeline([
      'playground' => ['session_id' => (string) $session->id()],
    ]);
    $unrelated = $this->createPipeline([
      'playground' => ['session_id' => '9999'],
    ]);

    $this->drive();

    $this->assertSame((string) $session->id(), $this->reloadPipeline($first)->getSessionId());
    $this->assertSame((string) $session->id(), $this->reloadPipeline($second)->getSessionId());
    $this->assertNull($this->reloadPipeline($unrelated)->getSessionId(),
      'A pipeline naming another session must not be claimed.');
    $this->assertStringContainsString('2 session_id stamps', $this->soleStatusMessage());
  }

  /**
   * A stored session_id or pending id is a fact and is never overwritten.
   */
  public function testAlreadyMigratedColumnsAreLeftAlone(): void {
    $pipeline = $this->createPipeline();
    $otherSession = $this->createSession([], 'the session already linked');
    $pipeline->setSessionId((string) $otherSession->id());
    $pipeline->setPendingInterruptId('already-pending');
    $pipeline->setPendingInterruptType('schema_form');
    $pipeline->save();
    $session = $this->createSession([
      'pending_interrupt_id' => 'stale-uuid',
      'pending_interrupt_type' => 'confirmation',
      'pending_execution_id' => (string) $pipeline->id(),
    ]);

    $this->drive();

    $kept = $this->reloadPipeline($pipeline);
    $this->assertSame((string) $otherSession->id(), $kept->getSessionId());
    $this->assertSame('already-pending', $kept->getPendingInterruptId());
    $this->assertSame('schema_form', $kept->getPendingInterruptType());
    $this->assertArrayNotHasKey('pending_interrupt_id', $this->reloadSession($session)->getMetadata(),
      'The stale source keys go regardless — the typed column is authoritative now.');
    $this->assertStringContainsString('0 session_id stamps, 0 pending-interrupt moves', $this->soleStatusMessage());
  }

  /**
   * Legacy keys naming a pipeline that no longer exists are still shed.
   *
   * Nothing can be moved, but leaving the keys behind would keep a second,
   * contradictory source of pending state on the site forever.
   */
  public function testKeysNamingTheMissingPipelineAreStillShed(): void {
    $session = $this->createSession([
      'pending_interrupt_id' => 'interrupt-uuid',
      'pending_execution_id' => '4242',
    ]);

    $this->drive();

    $this->assertSame([], $this->reloadSession($session)->getMetadata());
  }

  /**
   * An empty pending_execution_id is not a pipeline reference.
   */
  public function testAnEmptyPendingExecutionIdIsIgnored(): void {
    $pipeline = $this->createPipeline();
    $session = $this->createSession([
      'pending_interrupt_id' => 'interrupt-uuid',
      'pending_execution_id' => '',
    ]);

    $this->drive();

    $this->assertNull($this->reloadPipeline($pipeline)->getPendingInterruptId());
    $this->assertArrayNotHasKey('pending_execution_id', $this->reloadSession($session)->getMetadata());
  }

  /**
   * A session with no legacy keys at all is left completely untouched.
   */
  public function testSessionWithNothingToMigrateIsUntouched(): void {
    $session = $this->createSession(['unrelated' => 'kept']);

    $this->drive();

    $this->assertSame(['unrelated' => 'kept'], $this->reloadSession($session)->getMetadata());
  }

  /**
   * The backfill spans several passes and carries its counters across them.
   *
   * 55 sessions against a batch of 50 is two passes, with the pipeline stamps
   * split across the boundary — the shape a single-entity fixture cannot
   * produce and where a reset counter would show.
   */
  public function testBackfillSpansPassesAndAccumulatesCounters(): void {
    $sessions = [];
    $pipelines = [];
    for ($i = 0; $i < 55; $i++) {
      $session = $this->createSession([], 'session ' . $i);
      $sessions[] = $session;
      $pipelines[] = $this->createPipeline([
        'playground' => ['session_id' => (string) $session->id()],
      ]);
    }

    $observed = $this->drive();

    $this->assertCount(2, $observed, 'The batch size of 50 decides the pass count.');
    $this->assertEqualsWithDelta(50 / 55, $this->passFinished($observed, 0), 0.0001);
    $this->assertSame(1.0, $this->passFinished($observed, 1));
    foreach ($pipelines as $index => $pipeline) {
      $session = $sessions[$index] ?? NULL;
      $this->assertInstanceOf(FlowDropSessionInterface::class, $session);
      $this->assertSame(
        (string) $session->id(),
        $this->reloadPipeline($pipeline)->getSessionId(),
        sprintf('Pipeline %d was not stamped; a pass boundary dropped it.', $index),
      );
    }
    $this->assertStringContainsString('55 session_id stamps', $this->soleStatusMessage());
  }

  /**
   * A session deleted mid-batch is skipped and the pass still converges.
   */
  public function testDeletedSessionDoesNotStrandTheUpdate(): void {
    $doomed = NULL;
    for ($i = 0; $i < 55; $i++) {
      $session = $this->createSession([], 'session ' . $i);
      if ($i === 54) {
        $doomed = $session;
      }
    }
    $this->assertInstanceOf(FlowDropSessionInterface::class, $doomed);

    $sandbox = NULL;
    flowdrop_pipeline_post_update_backfill_session_and_pending_interrupt($sandbox);
    $this->assertIsArray($sandbox);
    $this->assertLessThan(1.0, $this->sandboxFinished($sandbox));

    $doomed->delete();

    for ($pass = 0; $pass < 20; $pass++) {
      flowdrop_pipeline_post_update_backfill_session_and_pending_interrupt($sandbox);
      $this->assertIsArray($sandbox);
      if ($this->sandboxFinished($sandbox) >= 1.0) {
        return;
      }
    }
    $this->fail('A deleted session left the sandbox below #finished 1 forever.');
  }

  /**
   * Creates a pipeline in a given status carrying a `completed` stamp.
   *
   * The stamp is written explicitly because the defect the stamp-clearing
   * hook repairs no longer exists in this code: `completed` is a plain
   * `timestamp` now, so nothing writes it on create and the pre-migration
   * row shape has to be reconstructed by hand.
   */
  private function createStampedPipeline(PipelineStatus $status, int $completed): FlowDropPipelineInterface {
    $pipeline = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_pipeline')
      ->create([
        'label' => 'stamp_fixture',
        'bundle' => 'default',
        'workflow_id' => 'upgrade_workflow',
        'status' => $status->value,
        'completed' => $completed,
      ]);
    $this->assertInstanceOf(FlowDropPipelineInterface::class, $pipeline);
    $pipeline->save();
    return $pipeline;
  }

  /**
   * Drives the stamp-clearing backfill to completion.
   *
   * Bounded for the same reason as {@see self::drive()}: a hook that cannot
   * converge must fail the test rather than model a `drush updb` that never
   * returns.
   *
   * @return list<float>
   *   The `#finished` value observed after each pass, in order.
   */
  private function driveStampClear(): array {
    $sandbox = NULL;
    $observed = [];
    for ($i = 0; $i < 20; $i++) {
      flowdrop_pipeline_post_update_clear_unfinished_completed_stamps($sandbox);
      $this->assertIsArray($sandbox, 'The hook must leave an array sandbox.');
      $finished = $this->sandboxFinished($sandbox);
      $observed[] = $finished;
      if ($finished >= 1.0) {
        return $observed;
      }
    }
    $this->fail('The stamp clear never reported #finished >= 1 in 20 passes; drush updb would not return.');
  }

  /**
   * The stamp goes from every unfinished run and stays on every finished one.
   *
   * The asymmetry is the whole hook: a pending/running/paused row cannot have
   * acquired a `completed` value legitimately, because the three writers of
   * that column each set a terminal status in the same call. A terminal row's
   * stamp is its own lifecycle's and is not second-guessed.
   */
  public function testOnlyUnfinishedRunsLoseTheirCompletionStamp(): void {
    $unfinished = [];
    foreach ([PipelineStatus::Pending, PipelineStatus::Running, PipelineStatus::Paused] as $status) {
      $unfinished[$status->value] = $this->createStampedPipeline($status, 1000);
    }
    $finished = [];
    foreach ([PipelineStatus::Completed, PipelineStatus::Failed, PipelineStatus::Cancelled] as $status) {
      $finished[$status->value] = $this->createStampedPipeline($status, 2000);
    }

    $this->assertSame([1.0], $this->driveStampClear());

    foreach ($unfinished as $status => $pipeline) {
      $this->assertNull(
        $this->reloadPipeline($pipeline)->get('completed')->value,
        sprintf('A %s run kept a finish time it never had.', $status),
      );
    }
    foreach ($finished as $status => $pipeline) {
      $this->assertSame(
        2000,
        $this->reloadPipeline($pipeline)->getCompleted(),
        sprintf('A %s run had its own completion stamp overwritten.', $status),
      );
    }

    $this->assertStringContainsString('Cleared 3 completion stamp(s)', $this->soleStatusMessage());
  }

  /**
   * A second run of the stamp clear changes nothing and still converges.
   */
  public function testStampClearIsIdempotent(): void {
    $unfinished = $this->createStampedPipeline(PipelineStatus::Running, 1000);
    $terminal = $this->createStampedPipeline(PipelineStatus::Completed, 2000);

    $this->driveStampClear();
    $this->container->get('messenger')->deleteAll();
    $this->assertSame([1.0], $this->driveStampClear());

    $this->assertNull($this->reloadPipeline($unfinished)->get('completed')->value);
    $this->assertSame(2000, $this->reloadPipeline($terminal)->getCompleted());
    $this->assertStringContainsString('Cleared 0 completion stamp(s)', $this->soleStatusMessage());
  }

  /**
   * The stamp clear spans passes and carries its counter across them.
   *
   * 55 stamped rows against a batch of 50 is two passes, with the clears
   * split across the boundary — the shape a single-entity fixture cannot
   * produce and where a reset counter would show.
   */
  public function testStampClearSpansPassesAndAccumulatesItsCounter(): void {
    $pipelines = [];
    for ($i = 0; $i < 55; $i++) {
      $pipelines[] = $this->createStampedPipeline(PipelineStatus::Running, 1000);
    }

    $observed = $this->driveStampClear();

    $this->assertCount(2, $observed, 'The batch size of 50 decides the pass count.');
    $this->assertEqualsWithDelta(50 / 55, $this->passFinished($observed, 0), 0.0001);
    $this->assertSame(1.0, $this->passFinished($observed, 1));
    foreach ($pipelines as $index => $pipeline) {
      $this->assertNull(
        $this->reloadPipeline($pipeline)->get('completed')->value,
        sprintf('Pipeline %d kept its stamp; a pass boundary dropped it.', $index),
      );
    }
    $this->assertStringContainsString('Cleared 55 completion stamp(s)', $this->soleStatusMessage());
  }

  /**
   * A pipeline deleted mid-batch is skipped and the pass still converges.
   *
   * `$progress` counts ids CONSUMED, not entities processed. Counting the
   * latter is what made the interrupt backfills re-invoke forever when a row
   * vanished between the id query and the pass that reached it.
   */
  public function testDeletedPipelineDoesNotStrandTheStampClear(): void {
    $doomed = NULL;
    for ($i = 0; $i < 55; $i++) {
      $pipeline = $this->createStampedPipeline(PipelineStatus::Running, 1000);
      if ($i === 54) {
        $doomed = $pipeline;
      }
    }
    $this->assertInstanceOf(FlowDropPipelineInterface::class, $doomed);

    $sandbox = NULL;
    flowdrop_pipeline_post_update_clear_unfinished_completed_stamps($sandbox);
    $this->assertIsArray($sandbox);
    $this->assertLessThan(1.0, $this->sandboxFinished($sandbox));

    $doomed->delete();

    for ($pass = 0; $pass < 20; $pass++) {
      flowdrop_pipeline_post_update_clear_unfinished_completed_stamps($sandbox);
      $this->assertIsArray($sandbox);
      if ($this->sandboxFinished($sandbox) >= 1.0) {
        return;
      }
    }
    $this->fail('A deleted pipeline left the sandbox below #finished 1 forever.');
  }

  /**
   * A site with no stamped pipelines finishes in one pass.
   */
  public function testStampClearWhenThereIsNothingToCorrect(): void {
    $this->createPipeline();

    $this->assertSame([1.0], $this->driveStampClear());
    $this->assertStringContainsString('Cleared 0 completion stamp(s)', $this->soleStatusMessage());
  }

  /**
   * A site with no sessions finishes in one pass, and a rerun is a no-op.
   */
  public function testEmptySiteAndRerunAreBothNoOps(): void {
    $this->assertSame([1.0], $this->drive());

    $pipeline = $this->createPipeline();
    $session = $this->createSession([
      'pending_interrupt_id' => 'interrupt-uuid',
      'pending_execution_id' => (string) $pipeline->id(),
    ]);
    $this->drive();
    $afterFirst = $this->reloadPipeline($pipeline);

    $this->assertSame([1.0], $this->drive());

    $afterSecond = $this->reloadPipeline($pipeline);
    $this->assertSame($afterFirst->getPendingInterruptId(), $afterSecond->getPendingInterruptId());
    $this->assertSame($afterFirst->getSessionId(), $afterSecond->getSessionId());
    $this->assertSame([], $this->reloadSession($session)->getMetadata());
  }

}
