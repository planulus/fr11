<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_job\Unit\Service;

use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop_job\FlowDropJobInterface;
use Drupal\flowdrop_job\Service\JobPayloadFormatter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\MockObject;
use Prophecy\Prophecy\ObjectProphecy;

/**
 * Covers JobPayloadFormatter: the single job API payload contract.
 *
 * Union of the two `formatJobData()` implementations this service replaces
 * (`JobApiController` and `PipelineApiController`), plus the F5 fix
 * (non-scalar `pipeline_id` metadata is discarded rather than emitted).
 *
 * Covers spec-registry: PIPE-7 (one formatter owns the job entry shape, its
 * key order, the `pipeline_id` narrowing and the warning that narrowing now
 * raises, and the lazy `\Closure` form of the caller-supplied pipeline id).
 *
 * @group flowdrop_job
 */
#[Group('flowdrop_job')]
#[CoversClass(JobPayloadFormatter::class)]
class JobPayloadFormatterTest extends UnitTestCase {

  /**
   * The documented key order the payload contract guarantees.
   *
   * @var list<string>
   */
  private const KEY_ORDER = [
    'id',
    'label',
    'status',
    'priority',
    'node_id',
    'pipeline_id',
    'created_at',
    'started',
    'completed',
    'execution_time_us',
    'retry_count',
    'max_retries',
    'error_message',
    'input_data',
    'output_data',
    'metadata',
    'timestamp',
  ];

  /**
   * The service under test.
   */
  private JobPayloadFormatter $formatter;

  /**
   * The logger channel the formatter reports discarded metadata on.
   */
  private LoggerChannelInterface&MockObject $logger;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->logger = $this->createMock(LoggerChannelInterface::class);
    $loggerFactory = $this->createMock(LoggerChannelFactoryInterface::class);
    $loggerFactory->method('get')->with('flowdrop_job')->willReturn($this->logger);

    $this->formatter = new JobPayloadFormatter($loggerFactory);
  }

  /**
   * Asserts exactly one warning naming the job id and the discarded type.
   *
   * @param string $type
   *   The `get_debug_type()` spelling the message must carry.
   */
  private function expectDiscardWarning(string $type): void {
    $this->logger->expects($this->once())
      ->method('warning')
      ->with(
        $this->stringContains('non-scalar `pipeline_id`'),
        $this->callback(function (array $context) use ($type): bool {
          $this->assertSame('42', $context['@job']);
          $this->assertSame($type, $context['@type']);
          return TRUE;
        }),
      );
  }

  /**
   * Builds a field-item-list double whose `->value` resolves to $value.
   *
   * `FieldItemListInterface::__get()` is a declared interface method (the
   * magic accessor is part of the contract), so a PHPUnit double stubbing it
   * answers the `->value` property reads the formatter performs. Prophecy
   * cannot be used here — `__call`/`__get` collide with its own dispatch.
   *
   * @param mixed $value
   *   The value the field's `->value` property should resolve to.
   *
   * @return \Drupal\Core\Field\FieldItemListInterface<\Drupal\Core\Field\FieldItemInterface>
   *   The field double.
   */
  private function field(mixed $value): FieldItemListInterface {
    $field = $this->createMock(FieldItemListInterface::class);
    $field->method('__get')->willReturn($value);

    return $field;
  }

  /**
   * Builds a job prophecy with sensible defaults, overridable per test.
   *
   * @param array<string, mixed> $fields
   *   Raw field values keyed by field name (created, started, completed,
   *   retry_count, max_retries, error_message).
   * @param array<string, mixed> $metadataValues
   *   Values `getMetadataValue()` should resolve, keyed by metadata key.
   *
   * @return \Prophecy\Prophecy\ObjectProphecy<\Drupal\flowdrop_job\FlowDropJobInterface>
   *   The job prophecy.
   */
  private function jobProphecy(array $fields = [], array $metadataValues = []): ObjectProphecy {
    $fields += [
      'created' => 1_700_000_000,
      'started' => 1_700_000_010,
      'completed' => 1_700_000_012,
      'retry_count' => 1,
      'max_retries' => 3,
      'error_message' => NULL,
    ];

    $job = $this->prophesize(FlowDropJobInterface::class);
    $job->id()->willReturn('42');
    $job->label()->willReturn('Job 42');
    $job->getStatus()->willReturn('completed');
    $job->getPriority()->willReturn(5);
    $job->getNodeId()->willReturn('node-a');
    $job->getInputData()->willReturn(['in' => 1]);
    $job->getOutputData()->willReturn(['out' => 2]);
    $job->getMetadata()->willReturn(['stamped' => TRUE]);

    foreach ($fields as $name => $value) {
      $job->get($name)->willReturn($this->field($value));
    }

    $job->getMetadataValue('pipeline_id')->willReturn($metadataValues['pipeline_id'] ?? NULL);
    $job->getMetadataValue('execution_time_us')->willReturn($metadataValues['execution_time_us'] ?? NULL);

    return $job;
  }

  /**
   * The payload carries exactly the documented keys, in the documented order.
   */
  public function testFullKeySetAndOrder(): void {
    $job = $this->jobProphecy()->reveal();

    $payload = $this->formatter->format($job);

    $this->assertSame(self::KEY_ORDER, array_keys($payload));
  }

  /**
   * A precise metadata-stamped `execution_time_us` wins over the fallback.
   */
  public function testExecutionTimeUsPrefersMetadataStamp(): void {
    $job = $this->jobProphecy(
      fields: ['started' => 1_700_000_000, 'completed' => 1_700_000_010],
      metadataValues: ['execution_time_us' => 123456],
    )->reveal();

    $payload = $this->formatter->format($job);

    $this->assertSame(123456, $payload['execution_time_us']);
  }

  /**
   * Falls back to the second-granularity started/completed timestamps.
   */
  public function testExecutionTimeUsFallsBackToStartedCompleted(): void {
    $job = $this->jobProphecy(
      fields: ['started' => 1_700_000_000, 'completed' => 1_700_000_010],
      metadataValues: ['execution_time_us' => NULL],
    )->reveal();

    $payload = $this->formatter->format($job);

    $this->assertSame((1_700_000_010 - 1_700_000_000) * 1_000_000, $payload['execution_time_us']);
  }

  /**
   * Resolves to NULL when neither the stamp nor a completed timestamp exists.
   */
  public function testExecutionTimeUsNullWhenNeitherAvailable(): void {
    $job = $this->jobProphecy(
      fields: ['started' => 1_700_000_000, 'completed' => NULL],
      metadataValues: ['execution_time_us' => NULL],
    )->reveal();

    $payload = $this->formatter->format($job);

    $this->assertNull($payload['execution_time_us']);
  }

  /**
   * A non-numeric metadata stamp is rejected the same as an absent one.
   */
  public function testExecutionTimeUsRejectsNonNumericMetadataStamp(): void {
    $job = $this->jobProphecy(
      fields: ['started' => 1_700_000_000, 'completed' => 1_700_000_010],
      metadataValues: ['execution_time_us' => 'not-a-number'],
    )->reveal();

    $payload = $this->formatter->format($job);

    $this->assertSame((1_700_000_010 - 1_700_000_000) * 1_000_000, $payload['execution_time_us']);
  }

  /**
   * Narrows a boolean field value: TRUE narrows to 1.
   */
  public function testIntValueNarrowsBooleanTrue(): void {
    $job = $this->jobProphecy(fields: ['retry_count' => TRUE])->reveal();
    $this->assertSame(1, $this->formatter->format($job)['retry_count']);
  }

  /**
   * Narrows a boolean field value: FALSE narrows to 0.
   */
  public function testIntValueNarrowsBooleanFalse(): void {
    $job = $this->jobProphecy(fields: ['retry_count' => FALSE])->reveal();
    $this->assertSame(0, $this->formatter->format($job)['retry_count']);
  }

  /**
   * Narrows a non-numeric string to 0.
   */
  public function testIntValueNarrowsNonNumericStringToZero(): void {
    $job = $this->jobProphecy(fields: ['max_retries' => 'garbage'])->reveal();
    $this->assertSame(0, $this->formatter->format($job)['max_retries']);
  }

  /**
   * Narrows NULL to 0.
   */
  public function testIntValueNarrowsNullToZero(): void {
    $job = $this->jobProphecy(fields: ['max_retries' => NULL])->reveal();
    $this->assertSame(0, $this->formatter->format($job)['max_retries']);
  }

  /**
   * Narrows a numeric string to its integer value.
   */
  public function testIntValueNarrowsNumericString(): void {
    $job = $this->jobProphecy(fields: ['retry_count' => '7'])->reveal();
    $this->assertSame(7, $this->formatter->format($job)['retry_count']);
  }

  /**
   * F5: an array metadata value is discarded in favour of the caller id.
   *
   * And the discard is reported: only something outside FlowDrop writes a
   * non-scalar under this key, so a silent discard hides the writer.
   */
  public function testPipelineIdDiscardsArrayMetadataValue(): void {
    $this->expectDiscardWarning('array');
    $job = $this->jobProphecy(metadataValues: ['pipeline_id' => ['not', 'a', 'scalar']])->reveal();

    $payload = $this->formatter->format($job, 'caller-pipeline');

    $this->assertSame('caller-pipeline', $payload['pipeline_id']);
  }

  /**
   * F5: an object metadata value is discarded in favour of the caller id.
   */
  public function testPipelineIdDiscardsObjectMetadataValue(): void {
    $this->expectDiscardWarning('stdClass');
    $job = $this->jobProphecy(metadataValues: ['pipeline_id' => new \stdClass()])->reveal();

    $payload = $this->formatter->format($job, 'caller-pipeline');

    $this->assertSame('caller-pipeline', $payload['pipeline_id']);
  }

  /**
   * F5: a boolean metadata value is discarded with no caller id fallback.
   */
  public function testPipelineIdDiscardsBooleanMetadataValueWithNoFallback(): void {
    $this->expectDiscardWarning('bool');
    $job = $this->jobProphecy(metadataValues: ['pipeline_id' => TRUE])->reveal();

    $payload = $this->formatter->format($job);

    $this->assertNull($payload['pipeline_id']);
  }

  /**
   * An absent stamp is the normal case and is not worth a log line.
   */
  public function testAbsentPipelineIdMetadataIsNotLogged(): void {
    $this->logger->expects($this->never())->method('warning');
    $job = $this->jobProphecy()->reveal();

    $this->assertSame('caller-pipeline', $this->formatter->format($job, 'caller-pipeline')['pipeline_id']);
  }

  /**
   * A usable stamp is honoured silently too.
   */
  public function testUsablePipelineIdMetadataIsNotLogged(): void {
    $this->logger->expects($this->never())->method('warning');
    $job = $this->jobProphecy(metadataValues: ['pipeline_id' => 'pipe-7'])->reveal();

    $this->assertSame('pipe-7', $this->formatter->format($job)['pipeline_id']);
  }

  /**
   * A closure second argument resolves the id lazily, and is honoured.
   *
   * The single-job endpoint pays an entity query plus a pipeline load to find
   * the owning pipeline, so it hands that work over as a closure rather than
   * doing it up front for a value the metadata branch may discard.
   */
  public function testPipelineIdAcceptsLazyResolver(): void {
    $job = $this->jobProphecy()->reveal();
    $calls = 0;

    $payload = $this->formatter->format($job, function () use (&$calls): string {
      $calls++;
      return 'lazy-pipeline';
    });

    $this->assertSame('lazy-pipeline', $payload['pipeline_id']);
    $this->assertSame(1, $calls, 'The resolver runs exactly once when it is needed.');
  }

  /**
   * A lazy resolver returning NULL is the same as no id at all.
   */
  public function testLazyResolverMayResolveToNull(): void {
    $job = $this->jobProphecy()->reveal();

    $payload = $this->formatter->format($job, static fn (): ?string => NULL);

    $this->assertNull($payload['pipeline_id']);
  }

  /**
   * The whole point: a usable metadata stamp means the resolver never runs.
   *
   * Eagerly resolving an owning pipeline and letting the formatter discard it
   * is exactly the wasted query on a polling endpoint this argument form
   * exists to avoid, so "was not invoked" is the assertion that matters.
   */
  public function testLazyResolverIsNotInvokedWhenMetadataCarriesUsableStamp(): void {
    $job = $this->jobProphecy(metadataValues: ['pipeline_id' => 'pipe-7'])->reveal();

    $payload = $this->formatter->format($job, function (): string {
      $this->fail('The owning-pipeline resolver must not run when metadata already carries a usable pipeline_id.');
    });

    $this->assertSame('pipe-7', $payload['pipeline_id']);
  }

  /**
   * A discarded stamp does fall through to the lazy resolver.
   */
  public function testLazyResolverRunsWhenTheMetadataStampIsDiscarded(): void {
    $this->expectDiscardWarning('array');
    $job = $this->jobProphecy(metadataValues: ['pipeline_id' => ['garbage']])->reveal();

    $payload = $this->formatter->format($job, static fn (): string => 'lazy-pipeline');

    $this->assertSame('lazy-pipeline', $payload['pipeline_id']);
  }

  /**
   * F5: an int metadata value is honoured (cast to string).
   */
  public function testPipelineIdHonoursIntMetadataValue(): void {
    $job = $this->jobProphecy(metadataValues: ['pipeline_id' => 99])->reveal();

    $payload = $this->formatter->format($job, 'caller-pipeline');

    $this->assertSame('99', $payload['pipeline_id']);
  }

  /**
   * F5: a string metadata value is honoured as-is.
   */
  public function testPipelineIdHonoursStringMetadataValue(): void {
    $job = $this->jobProphecy(metadataValues: ['pipeline_id' => 'pipe-7'])->reveal();

    $payload = $this->formatter->format($job, 'caller-pipeline');

    $this->assertSame('pipe-7', $payload['pipeline_id']);
  }

  /**
   * The caller-supplied pipeline id is the fallback when metadata has none.
   */
  public function testPipelineIdFallsBackToCallerSuppliedId(): void {
    $job = $this->jobProphecy()->reveal();

    $payload = $this->formatter->format($job, 'caller-pipeline');

    $this->assertSame('caller-pipeline', $payload['pipeline_id']);
  }

  /**
   * An integer caller-supplied id is normalised to a string.
   */
  public function testPipelineIdNormalisesIntCallerSuppliedId(): void {
    $job = $this->jobProphecy()->reveal();

    $payload = $this->formatter->format($job, 7);

    $this->assertSame('7', $payload['pipeline_id']);
  }

  /**
   * With no metadata value and no caller-supplied id, `pipeline_id` is NULL.
   */
  public function testPipelineIdIsNullWithNoSourceAtAll(): void {
    $job = $this->jobProphecy()->reveal();

    $payload = $this->formatter->format($job);

    $this->assertNull($payload['pipeline_id']);
  }

}
