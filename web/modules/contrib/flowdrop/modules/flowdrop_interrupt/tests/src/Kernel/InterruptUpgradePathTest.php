<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_interrupt\Kernel;

use Drupal\Component\Render\MarkupInterface;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\flowdrop_interrupt\Entity\FlowDropInterruptInterface;
use Drupal\flowdrop_interrupt\Enum\InterruptDirection;
use Drupal\flowdrop_interrupt\Enum\InterruptStatus;
use Drupal\flowdrop_interrupt\Enum\InterruptType;
use Drupal\flowdrop_job\Constants\JobStatus;
use Drupal\flowdrop_job\FlowDropJobInterface;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface;
use PHPUnit\Framework\Attributes\Group;

/**
 * Covers the two sandboxed interrupt backfills and their job lookup.
 *
 * These run once per site during `drush updb`. There is no second chance and
 * no failing test on the site they break, which is why the assertions here go
 * past "one entity got the right value": both hooks are BATCHED, so the shape
 * that matters is the multi-pass one — the sandbox surviving between passes,
 * `#finished` advancing monotonically, and the loop actually TERMINATING.
 *
 * The termination case is the sharp one. Drupal's update runner re-invokes a
 * sandboxed hook until `#finished >= 1`, and both hooks derive that number
 * from a progress counter incremented per entity. If the counter can skip an
 * id the query returned — an entity deleted between the query and the load,
 * or a row whose bundle no longer resolves — the id list empties while
 * `#finished` is still below 1 and `drush updb` spins forever on a site with
 * nothing left to do.
 *
 * Covers spec-registry: UPD-1 (the progress counter counts ids CONSUMED, not
 * entities processed — the property whose absence let an infinite `drush updb`
 * ship, asserted here by deleting a row mid-run and requiring convergence).
 * Covers spec-registry: UPD-2 (a backfill writes only where the destination is
 * empty, and re-running it changes nothing).
 * Covers spec-registry: INT-3 (the stamped `job_id` is the primary resolution
 * lookup; this backfill is what supplies it on rows written before the column
 * existed, so the node-id scan stays the legacy fallback it is documented as).
 *
 * @group flowdrop
 * @group flowdrop_interrupt
 */
#[Group('flowdrop')]
#[Group('flowdrop_interrupt')]
class InterruptUpgradePathTest extends KernelTestBase {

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
    $this->installEntitySchema('user');
    $this->installEntitySchema('flowdrop_workflow');
    $this->installEntitySchema('flowdrop_workflow_snapshot');
    $this->installEntitySchema('flowdrop_pipeline');
    $this->installEntitySchema('flowdrop_job');
    $this->installEntitySchema('flowdrop_session');
    $this->installEntitySchema('flowdrop_session_message');
    $this->installEntitySchema('flowdrop_interrupt');
    $this->installConfig(['flowdrop_pipeline', 'flowdrop_job']);
    $this->container->get('module_handler')
      ->loadInclude('flowdrop_interrupt', 'post_update.php');
  }

  /**
   * Drives a sandboxed hook to completion, returning each pass's `#finished`.
   *
   * The pass count is bounded deliberately: an unbounded `while` here would
   * reproduce the production hang as a test-suite hang instead of a failure.
   *
   * @param \Closure(array<string, mixed>|null): array<string, mixed> $pass
   *   A closure invoking the hook with the sandbox and returning it, so the
   *   sandbox the hook wrote travels back out with a type attached.
   *
   * @return list<float>
   *   The `#finished` value observed after each pass, in order.
   */
  private function drive(\Closure $pass): array {
    $sandbox = NULL;
    $observed = [];
    for ($i = 0; $i < 20; $i++) {
      $sandbox = $pass($sandbox);
      $this->assertIsArray($sandbox, 'The hook must leave an array sandbox.');
      $finished = $this->sandboxFinished($sandbox);
      $observed[] = $finished;
      if ($finished >= 1.0) {
        return $observed;
      }
    }
    $this->fail(sprintf(
      'The backfill never reported #finished >= 1 in 20 passes: %s. On a real site this is an unbounded drush updb.',
      implode(', ', array_map(static fn (float $value): string => (string) $value, $observed)),
    ));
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
   * Asserts a progression is strictly increasing and ends exactly at 1.
   *
   * @param list<float> $observed
   *   The `#finished` values, in pass order.
   * @param int $expectedPasses
   *   How many passes the batch size implies for the seeded fixture.
   */
  private function assertProgression(array $observed, int $expectedPasses): void {
    $this->assertCount($expectedPasses, $observed,
      'The batch size must decide the pass count; a different count means the splice moved.');
    $this->assertSame(1.0, end($observed), 'The final pass must report completion.');
    $previous = 0.0;
    foreach ($observed as $index => $value) {
      $this->assertGreaterThan($previous, $value,
        sprintf('Pass %d did not advance #finished — a stalled counter is an infinite update.', $index + 1));
      $previous = $value;
    }
  }

  /**
   * Creates an interrupt with no stored direction, as a pre-1.13 row had.
   *
   * @param array<string, mixed> $overrides
   *   Field values layered onto the legacy shape.
   */
  private function createLegacyInterrupt(array $overrides = []): FlowDropInterruptInterface {
    $values = $overrides + [
      'type' => InterruptType::Confirmation->value,
      'workflow_id' => 'upgrade_fixture',
      'node_id' => 'confirm.1',
      'message' => 'Proceed?',
      'status' => InterruptStatus::Pending->value,
      // A row written before the schema addition has no stored direction.
      'direction' => NULL,
    ];
    $interrupt = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_interrupt')
      ->create($values);
    $this->assertInstanceOf(FlowDropInterruptInterface::class, $interrupt);
    $interrupt->save();
    return $interrupt;
  }

  /**
   * Creates a saved pipeline.
   */
  private function createPipeline(): FlowDropPipelineInterface {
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
    $pipeline->save();
    return $pipeline;
  }

  /**
   * Creates a job on the given pipeline.
   *
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface $pipeline
   *   The pipeline the job is attached to.
   * @param string $nodeId
   *   The workflow node the job runs.
   * @param array<string, mixed> $metadata
   *   The job metadata, which is where the legacy interrupt link lives.
   */
  private function createJob(
    FlowDropPipelineInterface $pipeline,
    string $nodeId,
    array $metadata,
  ): FlowDropJobInterface {
    $job = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_job')
      ->create([
        'bundle' => 'default',
        'label' => 'job for ' . $nodeId,
        'status' => JobStatus::Pending->value,
      ]);
    $this->assertInstanceOf(FlowDropJobInterface::class, $job);
    // Order matters: a job's node id lives inside the metadata blob, so
    // setMetadata() would drop it if it ran second.
    $job->setMetadata($metadata);
    $job->setNodeId($nodeId);
    $job->save();
    $pipeline->addJob($job);
    $pipeline->save();
    return $job;
  }

  /**
   * Reloads an interrupt fresh from storage.
   */
  private function reload(FlowDropInterruptInterface $interrupt): FlowDropInterruptInterface {
    $storage = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_interrupt');
    $id = $interrupt->id();
    $this->assertNotNull($id);
    $storage->resetCache([$id]);
    $reloaded = $storage->load($id);
    $this->assertInstanceOf(FlowDropInterruptInterface::class, $reloaded);
    return $reloaded;
  }

  /**
   * Runs the direction/job_id backfill to completion.
   *
   * @return list<float>
   *   The `#finished` progression.
   */
  private function runDirectionBackfill(): array {
    return $this->drive(static function (?array $sandbox): array {
      flowdrop_interrupt_post_update_backfill_direction_and_job_id($sandbox);
      return $sandbox;
    });
  }

  /**
   * Runs the linked_interrupt_id backfill to completion.
   *
   * @return list<float>
   *   The `#finished` progression.
   */
  private function runLinkedBackfill(): array {
    return $this->drive(static function (?array $sandbox): array {
      flowdrop_interrupt_post_update_backfill_linked_interrupt_id($sandbox);
      return $sandbox;
    });
  }

  /**
   * The one status message the completed hook wrote.
   *
   * Asserting there is exactly one is half the point: the message is written
   * on the final pass only, so a second copy means a pass reported completion
   * early.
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
   * The raw stored direction value, which is what the backfill writes.
   */
  private function storedDirection(FlowDropInterruptInterface $interrupt): ?string {
    $value = $this->reload($interrupt)->get('direction')->value;
    return is_string($value) ? $value : NULL;
  }

  /**
   * The direction backfill spans several passes and stamps every row.
   *
   * 105 rows against a batch of 50 is three passes: 50, 50, 5. A one-entity
   * fixture completes in a single pass and proves none of the sandbox
   * handoff, which is the only place this hook can go wrong.
   */
  public function testDirectionBackfillStampsEveryRowAcrossPasses(): void {
    $interrupts = [];
    for ($i = 0; $i < 105; $i++) {
      $interrupts[] = $this->createLegacyInterrupt(['node_id' => 'confirm.' . $i]);
    }
    $first = reset($interrupts);
    $this->assertInstanceOf(FlowDropInterruptInterface::class, $first);
    $this->assertNull($this->storedDirection($first),
      'The fixture must start with no stored direction, or the backfill proves nothing.');

    $observed = $this->runDirectionBackfill();

    $this->assertProgression($observed, 3);
    $this->assertEqualsWithDelta(50 / 105, $this->passFinished($observed, 0), 0.0001);
    $this->assertEqualsWithDelta(100 / 105, $this->passFinished($observed, 1), 0.0001);
    foreach ($interrupts as $interrupt) {
      $this->assertSame(InterruptDirection::Outward->value, $this->storedDirection($interrupt));
    }
  }

  /**
   * The completion message reports the totals accumulated across passes.
   *
   * The counters live in the sandbox, so a pass that dropped them would still
   * finish and still write a message — reporting only the last batch.
   */
  public function testDirectionBackfillReportsTotalsAccumulatedAcrossPasses(): void {
    for ($i = 0; $i < 60; $i++) {
      $this->createLegacyInterrupt(['node_id' => 'confirm.' . $i]);
    }

    $this->runDirectionBackfill();

    $this->assertStringContainsString('Backfilled 60 interrupts', $this->soleStatusMessage());
  }

  /**
   * A site with no interrupts finishes in one pass and says so.
   */
  public function testDirectionBackfillOnAnEmptySiteFinishesImmediately(): void {
    $observed = $this->runDirectionBackfill();

    $this->assertSame([1.0], $observed);
    $this->assertStringContainsString('Backfilled 0 interrupts', $this->soleStatusMessage());
  }

  /**
   * Re-running the completed backfill changes nothing and re-finishes.
   */
  public function testDirectionBackfillIsIdempotent(): void {
    $interrupt = $this->createLegacyInterrupt();
    $this->runDirectionBackfill();

    $observed = $this->runDirectionBackfill();

    $this->assertSame([1.0], $observed);
    $this->assertSame(InterruptDirection::Outward->value, $this->storedDirection($interrupt));
  }

  /**
   * A row whose entity vanishes mid-batch must not strand the update.
   *
   * The id list is captured on the first pass; anything deleted afterwards
   * fails to load on the pass that reaches it. The hook must still converge,
   * because the runner's only exit is `#finished >= 1`.
   */
  public function testDirectionBackfillTerminatesWhenRowVanishesMidBatch(): void {
    $doomed = NULL;
    for ($i = 0; $i < 55; $i++) {
      $interrupt = $this->createLegacyInterrupt(['node_id' => 'confirm.' . $i]);
      if ($i === 54) {
        $doomed = $interrupt;
      }
    }
    $this->assertInstanceOf(FlowDropInterruptInterface::class, $doomed);

    $sandbox = NULL;
    flowdrop_interrupt_post_update_backfill_direction_and_job_id($sandbox);
    $this->assertIsArray($sandbox);
    $this->assertLessThan(1.0, $this->sandboxFinished($sandbox));

    // The row is gone by the time the second pass reaches it.
    $doomed->delete();

    for ($pass = 0; $pass < 20; $pass++) {
      flowdrop_interrupt_post_update_backfill_direction_and_job_id($sandbox);
      $this->assertIsArray($sandbox);
      if ($this->sandboxFinished($sandbox) >= 1.0) {
        return;
      }
    }
    $this->fail('A deleted row left the sandbox below #finished 1 forever — drush updb would never return.');
  }

  /**
   * The stamped job is the one matching BOTH node id and interrupt uuid.
   *
   * A pipeline holds many jobs and several may share a node id across
   * retries, so matching on either half alone stamps the wrong job — and the
   * stamp is what INT-3 resolves against afterwards.
   */
  public function testJobIdIsBackfilledFromTheMatchingJobOnly(): void {
    $pipeline = $this->createPipeline();
    $interrupt = $this->createLegacyInterrupt();
    $interrupt->setPipelineId((string) $pipeline->id());
    $interrupt->save();

    // Right node, wrong interrupt.
    $this->createJob($pipeline, 'confirm.1', ['interrupt_id' => 'some-other-uuid']);
    // Right interrupt, wrong node.
    $this->createJob($pipeline, 'other.1', ['interrupt_id' => (string) $interrupt->uuid()]);
    // The only job that is both.
    $match = $this->createJob($pipeline, 'confirm.1', ['interrupt_id' => (string) $interrupt->uuid()]);

    $this->runDirectionBackfill();

    $this->assertSame((int) $match->id(), $this->reload($interrupt)->getJobId());
    $this->assertStringContainsString('1 linked to a job', $this->soleStatusMessage());
  }

  /**
   * The pipeline reference is resolved by uuid when it is not an entity id.
   *
   * Legacy rows stored whichever identifier the caller had; both must resolve
   * or the job stamp silently does not happen.
   */
  public function testJobIdIsBackfilledWhenThePipelineIsReferencedByUuid(): void {
    $pipeline = $this->createPipeline();
    $interrupt = $this->createLegacyInterrupt();
    $interrupt->setPipelineId((string) $pipeline->uuid());
    $interrupt->save();
    $match = $this->createJob($pipeline, 'confirm.1', ['interrupt_id' => (string) $interrupt->uuid()]);

    $this->runDirectionBackfill();

    $this->assertSame((int) $match->id(), $this->reload($interrupt)->getJobId());
  }

  /**
   * Rows that cannot be linked keep a NULL job_id rather than a guess.
   *
   * Three ways to be unlinkable, all of which must leave the column NULL so
   * the resume path falls back to the legacy scan instead of resuming the
   * wrong job: no pipeline at all, a pipeline that no longer exists, and a
   * pipeline whose jobs carry no matching metadata.
   */
  public function testUnlinkableRowsKeepTheirNullJobId(): void {
    $noPipeline = $this->createLegacyInterrupt();

    $emptyPipelineId = $this->createLegacyInterrupt();
    $emptyPipelineId->setPipelineId('');
    $emptyPipelineId->save();

    $missingPipeline = $this->createLegacyInterrupt();
    $missingPipeline->setPipelineId('4242');
    $missingPipeline->save();

    $pipeline = $this->createPipeline();
    $noJobs = $this->createLegacyInterrupt();
    $noJobs->setPipelineId((string) $pipeline->id());
    $noJobs->save();

    $unmatchedJob = $this->createLegacyInterrupt();
    $unmatchedJob->setPipelineId((string) $pipeline->id());
    $unmatchedJob->save();
    $this->createJob($pipeline, 'confirm.1', ['interrupt_id' => 'not-this-one']);

    $this->runDirectionBackfill();

    foreach ([$noPipeline, $emptyPipelineId, $missingPipeline, $noJobs, $unmatchedJob] as $interrupt) {
      $this->assertNull($this->reload($interrupt)->getJobId());
      $this->assertSame(InterruptDirection::Outward->value, $this->storedDirection($interrupt),
        'An unlinkable row still gets its direction — the two halves are independent.');
    }
  }

  /**
   * An already-stamped job_id is a fact, not a default, and survives.
   */
  public function testAnExistingJobIdIsNeverRecomputed(): void {
    $pipeline = $this->createPipeline();
    $interrupt = $this->createLegacyInterrupt();
    $interrupt->setPipelineId((string) $pipeline->id());
    $stamped = $this->createJob($pipeline, 'confirm.1', ['interrupt_id' => 'unrelated']);
    $interrupt->setJobId((int) $stamped->id());
    $interrupt->save();
    $this->createJob($pipeline, 'confirm.1', ['interrupt_id' => (string) $interrupt->uuid()]);

    $this->runDirectionBackfill();

    $this->assertSame((int) $stamped->id(), $this->reload($interrupt)->getJobId());
    $this->assertStringContainsString('0 linked to a job', $this->soleStatusMessage());
  }

  /**
   * The linked-id promotion spans several passes and moves only what it must.
   *
   * Batch of 100 against 105 rows is two passes. The fixture mixes every
   * skip arm in with the rows that do migrate, so a pass that promoted
   * indiscriminately fails on the same run that proves the multi-pass path.
   */
  public function testLinkedInterruptIdPromotionAcrossPasses(): void {
    $migrating = [];
    for ($i = 0; $i < 102; $i++) {
      $interrupt = $this->createLegacyInterrupt(['node_id' => 'confirm.' . $i]);
      $interrupt->setContext(['linked_interrupt_id' => 'linked-uuid-' . $i]);
      $interrupt->save();
      $migrating[] = $interrupt;
    }

    // No context key at all.
    $noContext = $this->createLegacyInterrupt(['node_id' => 'plain']);
    // An empty context value is not an identifier.
    $emptyValue = $this->createLegacyInterrupt(['node_id' => 'empty']);
    $emptyValue->setContext(['linked_interrupt_id' => '']);
    $emptyValue->save();
    // A non-string value is not an identifier either.
    $wrongType = $this->createLegacyInterrupt(['node_id' => 'wrong_type']);
    $wrongType->setContext(['linked_interrupt_id' => 17]);
    $wrongType->save();

    $observed = $this->runLinkedBackfill();

    $this->assertProgression($observed, 2);
    $this->assertEqualsWithDelta(100 / 105, $this->passFinished($observed, 0), 0.0001);
    foreach ($migrating as $index => $interrupt) {
      $this->assertSame('linked-uuid-' . $index, $this->reload($interrupt)->getLinkedInterruptId());
    }
    foreach ([$noContext, $emptyValue, $wrongType] as $interrupt) {
      $this->assertNull($this->reload($interrupt)->getLinkedInterruptId());
    }
    $this->assertStringContainsString('Backfilled 102 interrupts with linked_interrupt_id', $this->soleStatusMessage());
  }

  /**
   * A typed column already populated wins over the context scaffolding.
   */
  public function testStoredLinkedIdIsNeverOverwrittenByContext(): void {
    $interrupt = $this->createLegacyInterrupt();
    $interrupt->setLinkedInterruptId('already-typed');
    $interrupt->setContext(['linked_interrupt_id' => 'stale-scaffolding']);
    $interrupt->save();

    $this->runLinkedBackfill();

    $this->assertSame('already-typed', $this->reload($interrupt)->getLinkedInterruptId());
    $this->assertStringContainsString('Backfilled 0 interrupts', $this->soleStatusMessage());
  }

  /**
   * The promotion is idempotent, and empty on a site with no interrupts.
   */
  public function testLinkedBackfillIsIdempotentAndSurvivesAnEmptySite(): void {
    $this->assertSame([1.0], $this->runLinkedBackfill());

    $interrupt = $this->createLegacyInterrupt();
    $interrupt->setContext(['linked_interrupt_id' => 'linked-uuid']);
    $interrupt->save();
    $this->runLinkedBackfill();

    $this->assertSame([1.0], $this->runLinkedBackfill());
    $this->assertSame('linked-uuid', $this->reload($interrupt)->getLinkedInterruptId());
  }

  /**
   * The promotion also converges when a row vanishes mid-batch.
   */
  public function testLinkedBackfillTerminatesWhenRowVanishesMidBatch(): void {
    $doomed = NULL;
    for ($i = 0; $i < 105; $i++) {
      $interrupt = $this->createLegacyInterrupt(['node_id' => 'confirm.' . $i]);
      if ($i === 104) {
        $doomed = $interrupt;
      }
    }
    $this->assertInstanceOf(FlowDropInterruptInterface::class, $doomed);

    $sandbox = NULL;
    flowdrop_interrupt_post_update_backfill_linked_interrupt_id($sandbox);
    $this->assertIsArray($sandbox);
    $this->assertLessThan(1.0, $this->sandboxFinished($sandbox));

    $doomed->delete();

    for ($pass = 0; $pass < 20; $pass++) {
      flowdrop_interrupt_post_update_backfill_linked_interrupt_id($sandbox);
      $this->assertIsArray($sandbox);
      if ($this->sandboxFinished($sandbox) >= 1.0) {
        return;
      }
    }
    $this->fail('A deleted row left the sandbox below #finished 1 forever — drush updb would never return.');
  }

}
