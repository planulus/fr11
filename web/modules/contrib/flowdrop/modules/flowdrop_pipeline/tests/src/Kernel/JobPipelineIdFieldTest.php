<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_pipeline\Kernel;

use Drupal\Core\Database\Database;
use Drupal\Core\Entity\ContentEntityTypeInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\flowdrop\Kernel\FlowDropKernelTestTrait;
use Drupal\flowdrop_job\FlowDropJobInterface;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipeline;
use PHPUnit\Framework\Attributes\Group;

/**
 * Pins the job's pipeline_id reference: column, index, and paging.
 *
 * The field exists so "the jobs of this pipeline, newest first" can be a
 * query. That needs two things to hold together and each is pinned here:
 * the column and its index have to be created by a fresh install (the field
 * is attached cross-module, which is the arrangement most likely to leave the
 * index behind), and the page itself has to be ordered and ranged by the
 * database rather than in PHP (#3592398).
 */
#[Group('flowdrop_pipeline')]
class JobPipelineIdFieldTest extends KernelTestBase {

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
   * A fresh install carries the column and an index over it.
   *
   * The index comes from core, which indexes every entity_reference base
   * field, so there is nothing module-specific to assert a name against — and
   * the name is not spelled out here for exactly that reason: it is Drupal's,
   * derived from the entity type and the column. Discovering it from the
   * schema the storage handler computes is the only way to assert on the
   * index that is actually declared rather than on the one this test assumed.
   * The column name is the same kind of trap: an entity_reference base field
   * with one stored property is `pipeline_id`, not `pipeline_id_target_id`.
   */
  public function testFreshInstallCarriesTheColumnAndItsIndex(): void {
    $schema = Database::getConnection()->schema();
    $this->assertTrue(
      $schema->fieldExists('flowdrop_job', 'pipeline_id'),
      'The pipeline_id column exists on the job table.',
    );

    $covering = $this->indexesCoveringPipelineId();
    $this->assertNotEmpty(
      $covering,
      'The job storage schema declares an index over pipeline_id.',
    );
    foreach ($covering as $name) {
      $this->assertTrue(
        $schema->indexExists('flowdrop_job', $name),
        sprintf('Declared index %s exists on flowdrop_job.', $name),
      );
    }
  }

  /**
   * The page is the newest jobs before a cursor, in descending id order.
   */
  public function testGetJobsNewestFirstPagesInDescendingIdOrder(): void {
    $pipeline = $this->createPipeline();
    $ids = [];
    for ($i = 1; $i <= 5; $i++) {
      $job = $this->createJob('Job ' . $i, $pipeline);
      $ids[$i] = (string) $job->id();
      $pipeline->addJob($job);
    }
    $pipeline->save();

    $page = $pipeline->getJobsNewestFirst(2, $ids[5]);
    // PHP canonicalizes numeric-string array keys to ints, so the keys come
    // back as ints however they were written; compared as strings.
    $this->assertSame(
      [$ids[4], $ids[3]],
      array_map(strval(...), array_keys($page)),
      'The page before the fifth job is the fourth and third, newest first.',
    );
    foreach ($page as $id => $job) {
      $this->assertInstanceOf(FlowDropJobInterface::class, $job);
      $this->assertSame((string) $id, (string) $job->id(), 'The page is keyed by job id.');
    }

    $this->assertSame(
      [$ids[2], $ids[1]],
      array_map(strval(...), array_keys($pipeline->getJobsNewestFirst(2, $ids[3]))),
      'The page before the third job is the second and first, newest first.',
    );
    $this->assertSame(
      [],
      $pipeline->getJobsNewestFirst(2, $ids[1]),
      'Nothing precedes the first job.',
    );
  }

  /**
   * A page costs the same number of queries however long the history is.
   *
   * This is the property the field was added for, and it is the one a
   * refactor is most likely to lose while every other assertion stays green —
   * an implementation that read every job id and sliced the front off in PHP
   * would return exactly the same page. So the assertion is not on a query
   * count (which is a constant of the entity system: one ranged query for the
   * ids, then loadMultiple's base and field-table reads) but on that count
   * being the *same* for a 5-job run and a 120-job one. A walk of the whole
   * history cannot satisfy that.
   *
   * The orchestrator's restore is private and reachable only from a full run,
   * so the count is asserted here, on the accessor it pages through, rather
   * than through the orchestrator.
   */
  public function testOnePageCostsTheSameHoweverLongTheHistory(): void {
    $short = $this->countedPageQueries(5);
    $long = $this->countedPageQueries(120);

    $this->assertNotSame([], $short, 'The short run produced queries to count.');
    $this->assertCount(
      count($short),
      $long,
      sprintf(
        "A page must cost the same on a long history as on a short one.\n"
        . "5 jobs: %d queries\n120 jobs: %d queries",
        count($short),
        count($long),
      ),
    );
  }

  /**
   * Builds a pipeline of $count jobs and logs one page's worth of queries.
   *
   * @param int $count
   *   How many jobs the pipeline gets.
   *
   * @return string[]
   *   The logged queries that touched a flowdrop_job table.
   */
  private function countedPageQueries(int $count): array {
    $pipeline = $this->createPipeline();
    for ($i = 1; $i <= $count; $i++) {
      $pipeline->addJob($this->createJob('Job ' . $i, $pipeline));
    }
    $pipeline->save();
    \Drupal::entityTypeManager()->getStorage('flowdrop_job')->resetCache();

    $key = 'page' . $count;
    Database::startLog($key);
    $page = $pipeline->getJobsNewestFirst(5);
    $log = Database::getLog($key);

    $this->assertCount(min(5, $count), $page, 'A page of the history came back.');

    $touching_jobs = [];
    foreach ($log as $entry) {
      $query = is_array($entry) ? ($entry['query'] ?? NULL) : NULL;
      if (is_string($query) && str_contains($query, 'flowdrop_job')) {
        $touching_jobs[] = $query;
      }
    }
    return $touching_jobs;
  }

  /**
   * The declared indexes on flowdrop_job whose columns include pipeline_id.
   *
   * Read out of the live storage schema handler rather than out of the
   * database, so it works on every driver and names the index Drupal actually
   * derived instead of one spelled out here.
   *
   * @return string[]
   *   Index names.
   */
  private function indexesCoveringPipelineId(): array {
    $storage = \Drupal::entityTypeManager()->getStorage('flowdrop_job');
    $handler = (new \ReflectionMethod($storage, 'getStorageSchema'))->invoke($storage);
    $this->assertIsObject($handler);

    $definition = \Drupal::entityTypeManager()->getDefinition('flowdrop_job');
    $this->assertInstanceOf(ContentEntityTypeInterface::class, $definition);

    $schema = (new \ReflectionMethod($handler, 'getEntitySchema'))->invoke($handler, $definition, TRUE);
    $this->assertIsArray($schema);
    $table = $schema['flowdrop_job'] ?? NULL;
    $indexes = is_array($table) ? ($table['indexes'] ?? NULL) : NULL;
    if (!is_array($indexes)) {
      return [];
    }

    $covering = [];
    foreach ($indexes as $name => $columns) {
      if (!is_string($name) || !is_array($columns)) {
        continue;
      }
      foreach ($columns as $column) {
        // A specifier is either a column name or a [column, length] prefix.
        $column = is_array($column) ? ($column[0] ?? NULL) : $column;
        if ($column === 'pipeline_id') {
          $covering[] = $name;
          break;
        }
      }
    }
    return $covering;
  }

  /**
   * Creates and saves a pipeline.
   */
  private function createPipeline(): FlowDropPipeline {
    $pipeline = \Drupal::entityTypeManager()
      ->getStorage('flowdrop_pipeline')
      ->create([
        'label' => 'Test pipeline',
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
