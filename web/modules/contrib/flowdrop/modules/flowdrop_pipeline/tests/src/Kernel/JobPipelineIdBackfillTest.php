<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_pipeline\Kernel;

use Drupal\Core\Database\Database;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\flowdrop\Kernel\FlowDropKernelTestTrait;
use Drupal\flowdrop_job\FlowDropJobInterface;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipeline;
use PHPUnit\Framework\Attributes\Group;

/**
 * Pins the backfill that fills pipeline_id in on an upgraded site.
 *
 * Update 10007 creates the column empty, so on every existing site the field
 * is worthless until this post-update has run — a by-pipeline query would see
 * none of the history. The pairing it projects already exists as
 * `flowdrop_pipeline__job_id` rows, so the test builds the pipelines through
 * the real entities and then reproduces the pre-update state by NULLing the
 * column directly, which is exactly what those sites look like.
 *
 * The job that was never attached to any pipeline is the assertion that
 * matters most: the backfill projects a pairing rather than guessing one, so
 * a job with no pipeline must come out of it still NULL rather than
 * attributed to whichever run happened to be nearby.
 */
#[Group('flowdrop_pipeline')]
class JobPipelineIdBackfillTest extends KernelTestBase {

  use FlowDropKernelTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'options',
    'text',
    'views',
    'flowdrop',
    'flowdrop_workflow',
    'flowdrop_node_category',
    'flowdrop_node_type',
    'flowdrop_job',
    'flowdrop_pipeline',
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
    $this->installEntitySchema('flowdrop_pipeline');
  }

  /**
   * Every attached job is backfilled; an unattached one stays NULL.
   */
  public function testTheBackfillRestoresEveryPairingAndInventsNone(): void {
    $expected = [];
    foreach ([1, 2] as $n) {
      $pipeline = $this->createPipeline('Pipeline ' . $n);
      for ($i = 1; $i <= 3; $i++) {
        $job = $this->createJob(sprintf('P%d job %d', $n, $i), $pipeline);
        $pipeline->addJob($job);
        $expected[(string) $job->id()] = (string) $pipeline->id();
      }
      $pipeline->save();
    }
    // A job that belongs to no run at all.
    $orphan = $this->createJob('Orphan');
    $expected[(string) $orphan->id()] = NULL;

    $this->runBackfillFromPreUpdateState();

    $this->assertSame($expected, $this->storedPipelineIds());
  }

  /**
   * A job referenced by two pipelines keeps the one with the lower id.
   *
   * Nothing creates such a job, but the reference field does not forbid it.
   * Both pipelines land in the same pass, which reads their references in one
   * statement, so this pins that the write order inside a pass is still
   * ascending pipeline id.
   */
  public function testJobOnTwoPipelinesKeepsTheLowerPipelineId(): void {
    $first = $this->createPipeline('First');
    $second = $this->createPipeline('Second');
    $this->assertLessThan((int) $second->id(), (int) $first->id());

    $shared = $this->createJob('Shared', $first);
    // Both pipelines list the shared job, so whichever writes first keeps it.
    // Pipelines written in descending id order, or without the IS NULL
    // guard, would hand it to the higher id.
    $second->addJob($shared);
    $second->save();
    $first->addJob($shared);
    $first->save();

    $this->runBackfillFromPreUpdateState();

    $this->assertSame([(string) $shared->id() => (string) $first->id()], $this->storedPipelineIds());
  }

  /**
   * A pipeline with more jobs than one UPDATE carries is written in chunks.
   *
   * The job ids go into the statement as literal placeholders, 500 at a time.
   * The jobs past the first chunk are cloned from one saved row rather than
   * saved as entities, which would make the test slow without testing more.
   */
  public function testPipelineWithManyJobsIsBackfilledCompletely(): void {
    $pipeline = $this->createPipeline('Long history');
    $template = $this->createJob('Job 0', $pipeline);
    $pipeline->addJob($template);
    $pipeline->save();

    $database = Database::getConnection();
    $job_row = (array) $database->select('flowdrop_job', 'j')
      ->fields('j')
      ->condition('j.id', $template->id())
      ->execute()
      ?->fetchAssoc();
    $reference_row = (array) $database->select('flowdrop_pipeline__job_id', 'r')
      ->fields('r')
      ->condition('r.entity_id', $pipeline->id())
      ->execute()
      ?->fetchAssoc();
    $this->assertNotSame([], $job_row);
    $this->assertNotSame([], $reference_row);

    $expected = [(string) $template->id() => (string) $pipeline->id()];
    $uuid = \Drupal::service('uuid');
    for ($delta = 1; $delta <= 1100; $delta++) {
      $row = $job_row;
      unset($row['id']);
      $row['uuid'] = $uuid->generate();
      $id = $database->insert('flowdrop_job')->fields($row)->execute();
      $database->insert('flowdrop_pipeline__job_id')
        ->fields(['delta' => $delta, 'job_id_target_id' => $id] + $reference_row)
        ->execute();
      $expected[(string) $id] = (string) $pipeline->id();
    }

    $this->runBackfillFromPreUpdateState();

    $this->assertSame($expected, $this->storedPipelineIds());
  }

  /**
   * NULLs every job's pipeline_id, then runs the backfill to completion.
   *
   * That is exactly what an upgraded site looks like before the post-update:
   * the reference rows exist, the column does not yet carry them.
   */
  private function runBackfillFromPreUpdateState(): void {
    Database::getConnection()->update('flowdrop_job')
      ->fields(['pipeline_id' => NULL])
      ->execute();
    $this->assertSame(
      [],
      array_filter($this->storedPipelineIds()),
      'Every job starts the backfill with a NULL pipeline_id.',
    );

    \Drupal::moduleHandler()->loadInclude('flowdrop_pipeline', 'php', 'flowdrop_pipeline.post_update');

    $sandbox = [];
    $passes = 0;
    do {
      $message = flowdrop_pipeline_post_update_backfill_job_pipeline_id($sandbox);
      $this->assertNotSame('', $message, 'Each pass reports progress.');
      $this->assertLessThan(20, ++$passes, 'The batch terminates.');
      $finished = is_numeric($sandbox['#finished'] ?? NULL) ? (float) $sandbox['#finished'] : 0.0;
    } while ($finished < 1);
  }

  /**
   * Every job's stored pipeline id, keyed by job id.
   *
   * Read from the column rather than through the entity, so the assertion is
   * about the rows the backfill wrote and not about an entity cache.
   *
   * @return array<string, string|null>
   *   Pipeline id per job id.
   */
  private function storedPipelineIds(): array {
    $rows = Database::getConnection()->select('flowdrop_job', 'j')
      ->fields('j', ['id', 'pipeline_id'])
      ->orderBy('j.id', 'ASC')
      ->execute()
      ?->fetchAllKeyed() ?? [];

    $found = [];
    foreach ($rows as $id => $pipeline_id) {
      $found[(string) $id] = is_scalar($pipeline_id) && (string) $pipeline_id !== ''
        ? (string) $pipeline_id
        : NULL;
    }
    return $found;
  }

  /**
   * Creates and saves a pipeline.
   */
  private function createPipeline(string $label): FlowDropPipeline {
    $pipeline = \Drupal::entityTypeManager()
      ->getStorage('flowdrop_pipeline')
      ->create([
        'label' => $label,
        'bundle' => 'default',
        'status' => 'pending',
      ]);
    $this->assertInstanceOf(FlowDropPipeline::class, $pipeline);
    $pipeline->save();
    return $pipeline;
  }

  /**
   * Creates and saves a job, optionally stamped with a pipeline.
   */
  private function createJob(string $label, ?FlowDropPipeline $pipeline = NULL): FlowDropJobInterface {
    $values = [
      'label' => $label,
      'bundle' => 'default',
      'node_type_id' => 'default',
      'status' => 'idle',
    ];
    if ($pipeline !== NULL) {
      $values['pipeline_id'] = $pipeline->id();
    }
    $job = \Drupal::entityTypeManager()->getStorage('flowdrop_job')->create($values);
    $this->assertInstanceOf(FlowDropJobInterface::class, $job);
    $job->save();
    return $job;
  }

}
