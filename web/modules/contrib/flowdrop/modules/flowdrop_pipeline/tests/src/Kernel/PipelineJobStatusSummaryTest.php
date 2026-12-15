<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_pipeline\Kernel;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\flowdrop_job\Constants\JobStatus;
use Drupal\flowdrop_pipeline\Controller\PipelineApiController;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Log\AbstractLogger;

/**
 * Pins the `job_status_summary` shape of the live pipeline polling payload.
 *
 * The editor polls GET /api/flowdrop/pipeline/{id} while a run is in flight,
 * so the summary is a consumed contract: one shape, whatever code path built
 * it. Every branch of the jobs read — the real one, the "pipeline vanished"
 * fallback and the failure catch — must emit `total` plus one counter per
 * status in the vocabulary, and a persisted status outside that vocabulary
 * must neither warn nor add a key.
 *
 * Covers spec-registry: PIPE-2 (one job_status_summary shape covering every
 * JobStatus case)
 * Covers spec-registry: PIPE-3 (counting is guarded against statuses outside
 * the vocabulary)
 *
 * @group flowdrop_pipeline
 */
#[Group('flowdrop_pipeline')]
#[RunTestsInSeparateProcesses]
class PipelineJobStatusSummaryTest extends WorkflowExecutionTestBase {

  use UserCreationTrait;

  /**
   * The controller under test, built the way the router builds it.
   */
  protected PipelineApiController $controller;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    // Burn uid 1 (it bypasses access), then run as a user allowed to read
    // pipelines so the controller's access gate passes like it does live.
    $this->createUser();
    $this->setCurrentUser($this->createUser(['view any flowdrop_pipeline']));

    $controller = $this->container->get('class_resolver')
      ->getInstanceFromDefinition(PipelineApiController::class);
    $this->assertInstanceOf(PipelineApiController::class, $controller);
    $this->controller = $controller;
  }

  /**
   * The expected summary keys, in the payload's order.
   *
   * @return string[]
   *   'total' followed by every status value of the vocabulary.
   */
  protected function expectedKeys(): array {
    return array_merge(['total'], array_map(
      static fn (JobStatus $status): string => $status->value,
      JobStatus::cases(),
    ));
  }

  /**
   * Runs a workflow and returns its pipeline id.
   */
  protected function launchPipeline(string $id): string {
    $workflow = $this->createStateGraphWorkflow($id, [
      $this->loggerNode('sink', 'ran'),
    ], []);

    return $this->launchAndWait($workflow)->pipelineId;
  }

  /**
   * Reads `job_status_summary` off the real polling payload.
   *
   * @return array<string, mixed>
   *   The decoded summary.
   */
  protected function pollSummary(string $pipelineId): array {
    $response = $this->controller->getPipeline($pipelineId);
    $this->assertSame(200, $response->getStatusCode());
    $payload = $this->getJsonArray($response);
    $this->assertTrue($payload['success']);

    return $this->assertArrayPathArray($payload, 'data.job_status_summary');
  }

  /**
   * Invokes the protected jobs read directly, for the fallback branches.
   *
   * @return array<string, mixed>
   *   The jobs data array.
   */
  protected function readJobsData(string $pipelineId): array {
    $method = new \ReflectionMethod($this->controller, 'getPipelineJobs');

    /** @var array<string, mixed> $data */
    $data = $method->invoke($this->controller, $pipelineId);

    return $data;
  }

  /**
   * The polled summary covers the whole vocabulary with real counts.
   */
  public function testMainPathSummaryCoversTheWholeVocabulary(): void {
    $pipelineId = $this->launchPipeline('summary_main');
    $pipeline = $this->loadPipeline($pipelineId);
    $jobs = $pipeline->getJobs();
    $this->assertNotEmpty($jobs, 'The launch produced jobs to count.');

    $summary = $this->pollSummary($pipelineId);
    $this->assertSame($this->expectedKeys(), array_keys($summary));
    $this->assertSame(count($jobs), $summary['total']);

    // The per-status counters add up to the total and match the entities.
    $expectedCounts = array_fill_keys(array_map(
      static fn (JobStatus $status): string => $status->value,
      JobStatus::cases(),
    ), 0);
    foreach ($jobs as $job) {
      $expectedCounts[$job->getStatus()]++;
    }
    foreach ($expectedCounts as $status => $count) {
      $this->assertSame($count, $summary[$status], sprintf('Count for "%s".', $status));
    }
    $this->assertSame($summary['total'], array_sum($expectedCounts));

    // Every counter is an int — the shape is stable for typed consumers.
    foreach ($summary as $key => $value) {
      $this->assertIsInt($value, sprintf('Counter "%s" is an integer.', $key));
    }
  }

  /**
   * The "no such pipeline" fallback emits the same shape, all zeroes.
   */
  public function testFallbackPathEmitsTheSameShape(): void {
    $data = $this->readJobsData('4242');

    $this->assertSame([], $data['jobs']);
    $this->assertSame([], $data['node_statuses']);
    $this->assertSame(
      array_fill_keys($this->expectedKeys(), 0),
      $data['status_summary'],
    );
  }

  /**
   * The failure catch emits the same shape, all zeroes.
   */
  public function testCatchPathEmitsTheSameShape(): void {
    $pipelineId = $this->launchPipeline('summary_catch');

    // Make the storage read blow up so the catch arm builds the payload.
    $broken = $this->createMock(EntityTypeManagerInterface::class);
    $broken->method('getStorage')
      ->willThrowException(new \RuntimeException('storage is down'));
    $property = new \ReflectionProperty($this->controller, 'entityTypeManager');
    $property->setValue($this->controller, $broken);

    $data = $this->readJobsData($pipelineId);

    $this->assertSame([], $data['jobs']);
    $this->assertSame([], $data['node_statuses']);
    $this->assertSame(
      array_fill_keys($this->expectedKeys(), 0),
      $data['status_summary'],
    );
  }

  /**
   * All three build paths agree on the summary keys.
   */
  public function testAllThreePathsAgreeOnTheKeys(): void {
    $pipelineId = $this->launchPipeline('summary_parity');

    $main = array_keys($this->pollSummary($pipelineId));
    $fallback = array_keys($this->assertArrayPathArray($this->readJobsData('4242'), 'status_summary'));

    $broken = $this->createMock(EntityTypeManagerInterface::class);
    $broken->method('getStorage')
      ->willThrowException(new \RuntimeException('storage is down'));
    $property = new \ReflectionProperty($this->controller, 'entityTypeManager');
    $property->setValue($this->controller, $broken);
    $catch = array_keys($this->assertArrayPathArray($this->readJobsData($pipelineId), 'status_summary'));

    $this->assertSame($main, $fallback);
    $this->assertSame($main, $catch);
  }

  /**
   * A status outside the vocabulary neither warns nor corrupts the summary.
   */
  public function testUnknownStatusIsNotCountedAndDoesNotWarn(): void {
    $pipelineId = $this->launchPipeline('summary_unknown');
    $pipeline = $this->loadPipeline($pipelineId);
    $jobs = $pipeline->getJobs();
    $this->assertNotEmpty($jobs);

    $before = $this->pollSummary($pipelineId);

    $job = reset($jobs);
    $previousStatus = $job->getStatus();
    // A value no enum case backs — e.g. left behind by an older release.
    $job->set('status', 'from_the_future');
    $job->save();

    // Incrementing an undefined key would raise a PHP warning here, which the
    // suite treats as a failure (failOnWarning).
    $summary = $this->pollSummary($pipelineId);

    $this->assertSame($this->expectedKeys(), array_keys($summary));
    $this->assertArrayNotHasKey('from_the_future', $summary);
    // The job still counts towards the total; only its per-status bucket is
    // dropped, so the buckets sum to one less than the total.
    $this->assertSame(count($jobs), $summary['total']);
    $total = $summary['total'];
    $this->assertIsInt($total);
    $this->assertSame(
      $total - 1,
      array_sum(array_diff_key($summary, ['total' => 0])),
    );
    // The status it used to hold lost exactly that one job.
    $previousCount = $before[$previousStatus] ?? NULL;
    $this->assertIsInt($previousCount);
    $this->assertSame($previousCount - 1, $summary[$previousStatus]);
  }

  /**
   * The guard is scoped to the summary: `status_counts` counts raw values.
   *
   * `node_statuses[*].status_counts` (and `node_statuses[*].status`) are built
   * from the persisted string with no `tryFrom()` gate, so an out-of-enum value
   * DOES appear there as a key even though `job_status_summary` refuses it.
   * That asymmetry is deliberate — the summary is a fixed-shape contract, the
   * per-node counts are a raw tally — and it is pinned here so the two halves
   * of PIPE-3 cannot be conflated. The read also logs exactly one warning
   * naming the distinct unknown values.
   *
   * Covers spec-registry: PIPE-3 (the vocabulary guard covers
   * job_status_summary only; status_counts is an unguarded raw tally)
   */
  public function testUnknownStatusStillAppearsInNodeStatusCounts(): void {
    $pipelineId = $this->launchPipeline('summary_unguarded');
    $pipeline = $this->loadPipeline($pipelineId);
    $jobs = $pipeline->getJobs();
    $this->assertNotEmpty($jobs);

    $job = reset($jobs);
    $nodeId = $job->getNodeId();
    $this->assertNotEmpty($nodeId);
    $job->set('status', 'from_the_future');
    $job->save();

    $records = $this->captureLogs();
    $payload = $this->getJsonArray($this->controller->getPipeline($pipelineId));

    $nodeStatuses = $this->assertArrayPathArray($payload, 'data.node_statuses');
    $this->assertArrayHasKey($nodeId, $nodeStatuses);
    $nodeEntry = $this->assertArrayPathArray($nodeStatuses, $nodeId);
    $this->assertArrayHasKey('from_the_future', $this->assertArrayPathArray($nodeEntry, 'status_counts'));
    $this->assertSame('from_the_future', $nodeEntry['status']);
    // While the guarded summary in the same payload refuses the key.
    $this->assertArrayNotHasKey('from_the_future', $this->assertArrayPathArray($payload, 'data.job_status_summary'));

    // Exactly one warning per read, naming the distinct unknown values.
    $warnings = array_filter(
      iterator_to_array($records),
      static fn (array $record): bool => is_string($record['message'] ?? NULL) && str_contains(
        $record['message'],
        'outside the job status vocabulary',
      ),
    );
    $this->assertCount(1, $warnings);
    $warning = reset($warnings);
    $this->assertIsArray($warning);
    $this->assertSame(
      'from_the_future',
      $this->assertArrayPath($warning, 'context.@statuses'),
    );
  }

  /**
   * Registers a recording logger on the factory and returns its record sink.
   *
   * @return \ArrayObject<int, array<string, mixed>>
   *   The live sink; each appended entry is
   *   ['level' => int, 'message' => string, 'context' => array].
   */
  private function captureLogs(): \ArrayObject {
    /** @var \ArrayObject<int, array<string, mixed>> $records */
    $records = new \ArrayObject();

    $recorder = new class($records) extends AbstractLogger {

      /**
       * Constructs the recorder.
       *
       * @param \ArrayObject<int, array<string, mixed>> $records
       *   The sink to append every record to.
       */
      public function __construct(private readonly \ArrayObject $records) {
      }

      /**
       * {@inheritdoc}
       */
      public function log(mixed $level, string|\Stringable $message, array $context = []): void {
        $this->records->append([
          'level' => $level,
          'message' => (string) $message,
          'context' => $context,
        ]);
      }

    };

    $factory = $this->container->get('logger.factory');
    assert($factory instanceof LoggerChannelFactoryInterface);
    $factory->addLogger($recorder);

    return $records;
  }

}
