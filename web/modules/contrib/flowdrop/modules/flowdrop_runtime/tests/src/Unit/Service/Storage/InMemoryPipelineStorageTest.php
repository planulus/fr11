<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Unit\Service\Storage;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Component\Uuid\UuidInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop_runtime\Service\Storage\InMemoryPipeline;
use Drupal\flowdrop_runtime\Service\Storage\InMemoryPipelineStorage;
use Prophecy\PhpUnit\ProphecyTrait;

/**
 * Tests InMemoryPipelineStorage and InMemoryPipeline.
 *
 * @group flowdrop_runtime
 */
#[Group('flowdrop_runtime')]
#[CoversClass(InMemoryPipelineStorage::class)]
class InMemoryPipelineStorageTest extends UnitTestCase {

  use ProphecyTrait;

  /**
   * Returns a storage instance backed by a predictable UUID stub.
   */
  private function createStorage(string $fixedUuid = 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee'): InMemoryPipelineStorage {
    $uuid = $this->prophesize(UuidInterface::class);
    $uuid->generate()->willReturn($fixedUuid);
    return new InMemoryPipelineStorage($uuid->reveal());
  }

  // ---------------------------------------------------------------------------
  // create()
  // ---------------------------------------------------------------------------

  /**
   * Tests create().
   */
  public function testCreateReturnsInMemoryPipeline(): void {
    $storage = $this->createStorage();
    $pipeline = $storage->create(['workflow_id' => 'wf1']);

    $this->assertInstanceOf(InMemoryPipeline::class, $pipeline);
  }

  /**
   * Tests create().
   */
  public function testCreateAssignsUniqueId(): void {
    $storage = $this->createStorage('aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee');
    $pipeline = $storage->create([]);

    $this->assertSame('inmem_aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee', $pipeline->id());
  }

  /**
   * Tests create().
   */
  public function testCreateAssignsProperUuid(): void {
    $storage = $this->createStorage('aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee');
    $pipeline = $storage->create([]);

    $this->assertSame('aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee', $pipeline->uuid());
  }

  // ---------------------------------------------------------------------------
  // save() / load()
  // ---------------------------------------------------------------------------

  /**
   * Tests save() and load().
   */
  public function testSaveAndLoadRoundTrip(): void {
    $storage = $this->createStorage();
    $pipeline = $storage->create(['label' => 'Test pipeline']);
    $storage->save($pipeline);

    $id = $pipeline->id();
    $this->assertNotNull($id);
    $loaded = $storage->load($id);

    $this->assertSame($pipeline, $loaded);
  }

  /**
   * Tests load().
   */
  public function testLoadReturnsNullForUnknownId(): void {
    $storage = $this->createStorage();

    $this->assertNull($storage->load('does-not-exist'));
  }

  // ---------------------------------------------------------------------------
  // delete()
  // ---------------------------------------------------------------------------

  /**
   * Tests delete().
   */
  public function testDeleteRemovesPipelineFromStorage(): void {
    $storage = $this->createStorage();
    $pipeline = $storage->create([]);
    $storage->save($pipeline);
    $id = $pipeline->id();
    $this->assertNotNull($id);
    $storage->delete($pipeline);

    $this->assertNull($storage->load($id));
  }

  // ---------------------------------------------------------------------------
  // resetCache()
  // ---------------------------------------------------------------------------

  /**
   * Tests resetCache().
   */
  public function testResetCacheIsNoOpAndDoesNotRemovePipelines(): void {
    $storage = $this->createStorage();
    $pipeline = $storage->create([]);
    $storage->save($pipeline);
    $id = $pipeline->id();
    $this->assertNotNull($id);

    // Must not throw and must not wipe data.
    $storage->resetCache([$id]);
    $this->assertSame($pipeline, $storage->load($id));

    $storage->resetCache();
    $this->assertSame($pipeline, $storage->load($id));
  }

  // ---------------------------------------------------------------------------
  // clear() / getAll()
  // ---------------------------------------------------------------------------

  /**
   * Tests the covered class.
   */
  public function testClearRemovesAllPipelines(): void {
    $uuid = $this->prophesize(UuidInterface::class);
    $uuid->generate()->willReturn(
      'aaaaaaaa-0000-0000-0000-000000000001',
      'aaaaaaaa-0000-0000-0000-000000000002',
    );
    $storage = new InMemoryPipelineStorage($uuid->reveal());

    $storage->save($storage->create([]));
    $storage->save($storage->create([]));
    $this->assertCount(2, $storage->getAll());

    $storage->clear();
    $this->assertCount(0, $storage->getAll());
  }

}
