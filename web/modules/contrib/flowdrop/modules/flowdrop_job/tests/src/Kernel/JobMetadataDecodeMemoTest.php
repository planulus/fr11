<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_job\Kernel;

use Drupal\Component\Serialization\Json;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\flowdrop\Kernel\FlowDropKernelTestTrait;
use Drupal\flowdrop_job\Entity\FlowDropJob;
use PHPUnit\Framework\Attributes\Group;

/**
 * The `metadata` field is decoded once per stored value, not once per reader.
 *
 * `metadata` is a `string_long` holding JSON, and `getMetadata()` used to
 * `Json::decode()` it on every call. The readers are repetitive by nature —
 * one scan of a pipeline asks every job for one key, and that scan runs on
 * every execute and every resume — so the decode was paid per job per scan
 * (#3592398).
 *
 * The cost is not measured here in wall time, which would be a flaky way to
 * pin it. It is measured structurally: the memo is keyed on the raw field
 * value, so planting a sentinel beside the raw string the field currently
 * holds makes any *second* decode visible — a call that decodes returns the
 * real metadata, a call that does not returns the sentinel.
 */
#[Group('flowdrop_job')]
class JobMetadataDecodeMemoTest extends KernelTestBase {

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
    'flowdrop_job',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('flowdrop_node_type');
    $this->installEntitySchema('flowdrop_job');
    $this->installConfig(['user']);
  }

  /**
   * Repeated reads of one job's metadata decode the field exactly once.
   */
  public function testRepeatedReadsDecodeTheFieldOnce(): void {
    $job = $this->job(['loops' => ['reason' => 3], 'node_id' => 'reason']);

    $first = $job->getMetadata();
    $this->assertSame(['loops' => ['reason' => 3], 'node_id' => 'reason'], $first);

    // Whatever the next reads return now came out of the memo, because the
    // memo no longer agrees with the field it was built from.
    $this->plantSentinel($job);
    for ($i = 0; $i < 5; $i++) {
      $this->assertSame(['sentinel' => TRUE], $job->getMetadata(),
        "Read {$i} decoded the metadata field again instead of reusing the "
        . "value the first read decoded.");
    }

    // The accessors built on it read through the same memo.
    $this->assertTrue($job->getMetadataValue('sentinel'));
  }

  /**
   * Writing the metadata invalidates the memo.
   *
   * A cached decode that outlives the value it was decoded from is worse than
   * no cache at all: the round-counter restore would read a job's stamp as it
   * was before the round it is being asked about.
   */
  public function testWritingTheMetadataInvalidatesTheMemo(): void {
    $job = $this->job(['loops' => ['reason' => 0]]);
    $this->assertSame(['loops' => ['reason' => 0]], $job->getMetadata());

    $job->setMetadata(['loops' => ['reason' => 1]]);
    $this->assertSame(['loops' => ['reason' => 1]], $job->getMetadata(),
      "setMetadata() must not leave the previous decode standing.");

    $job->setMetadataValue('skip_reason', 'superseded_round');
    $this->assertSame(
      ['loops' => ['reason' => 1], 'skip_reason' => 'superseded_round'],
      $job->getMetadata(),
      "setMetadataValue() is a read-modify-write and must invalidate too.",
    );
  }

  /**
   * A write straight to the field, bypassing the setter, is still seen.
   *
   * The memo is keyed on the raw field value rather than being dropped only
   * in `setMetadata()`, so nothing that can change the field behind the
   * entity's back — the generic field API, a duplicate, a re-read after a
   * save — can serve a value the field no longer holds.
   */
  public function testWritingTheFieldDirectlyIsStillSeen(): void {
    $job = $this->job(['loops' => ['reason' => 0]]);
    $this->assertSame(['loops' => ['reason' => 0]], $job->getMetadata());

    $job->set('metadata', Json::encode(['loops' => ['reason' => 7]]));
    $this->assertSame(['loops' => ['reason' => 7]], $job->getMetadata());

    $duplicate = $job->createDuplicate();
    $this->assertInstanceOf(FlowDropJob::class, $duplicate);
    $duplicate->set('metadata', Json::encode(['loops' => ['reason' => 9]]));
    $this->assertSame(['loops' => ['reason' => 9]], $duplicate->getMetadata());
    $this->assertSame(['loops' => ['reason' => 7]], $job->getMetadata(),
      "The duplicate must not share the original's memo.");
  }

  /**
   * Replaces the decoded half of the memo, leaving the raw half alone.
   */
  private function plantSentinel(FlowDropJob $job): void {
    $property = new \ReflectionProperty(FlowDropJob::class, 'metadataCache');
    /** @var array{string, array<string, mixed>}|null $memo */
    $memo = $property->getValue($job);
    $this->assertIsArray($memo, "The first read should have filled the memo.");
    $property->setValue($job, [$memo[0], ['sentinel' => TRUE]]);
  }

  /**
   * Creates an unsaved job carrying the given metadata.
   *
   * @param array<string, mixed> $metadata
   *   The metadata to store.
   */
  private function job(array $metadata): FlowDropJob {
    $job = FlowDropJob::create([
      'label' => 'Memo test job',
      'bundle' => 'default',
      'metadata' => Json::encode($metadata),
    ]);
    $this->assertInstanceOf(FlowDropJob::class, $job);
    return $job;
  }

}
