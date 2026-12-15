<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop\Kernel;

use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\flowdrop_job\FlowDropJobInterface;
use Drupal\flowdrop_session\Entity\FlowDropSession;
use Drupal\flowdrop_workflow\Entity\FlowDropWorkflow;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The runtime entity types stay out of the persistent entity cache.
 *
 * A job is saved twice per execution (three times before #3592449 Phase 2)
 * and a pipeline once per pass; every save refilled and deleted the entity's
 * `cache_entity` row inside the save transaction, two parallel runs
 * deadlocked on those rows, and a
 * concurrent reader could put a pre-save copy back after the invalidation
 * (#3592449, #3592444, #3592435). With `persistent_cache: FALSE` none of that
 * runs: core's storage skips the cache on load, save and reset.
 *
 * The session is the one exception — read on every poll, written once per
 * message — and keeps the cache on purpose, so the expectation is per type
 * rather than "none": a new runtime entity type, or a copy-pasted attribute,
 * has to be classified here before it ships.
 *
 * Covers spec-registry: REC-1 (runtime entities are not persistently cached;
 * the session is the exception)
 *
 * @group flowdrop
 */
#[Group('flowdrop')]
#[RunTestsInSeparateProcesses]
class RuntimeEntityCacheTest extends KernelTestBase {

  /**
   * Whether each FlowDrop content entity type is persistently cached.
   *
   * @var array<string, bool>
   */
  private const PERSISTENTLY_CACHED = [
    'flowdrop_job' => FALSE,
    'flowdrop_pipeline' => FALSE,
    'state_checkpoint' => FALSE,
    'flowdrop_workflow_snapshot' => FALSE,
    'flowdrop_memory_record' => FALSE,
    'flowdrop_interrupt' => FALSE,
    'flowdrop_session_message' => FALSE,
    'flowdrop_session' => TRUE,
  ];

  /**
   * {@inheritdoc}
   *
   * @var list<string>
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'options',
    'text',
    'flowdrop',
    'flowdrop_workflow',
    'flowdrop_orchestration',
    'flowdrop_runtime',
    'flowdrop_pipeline',
    'flowdrop_job',
    'flowdrop_node_type',
    'flowdrop_node_processor',
    'flowdrop_trigger',
    'flowdrop_memory',
    'flowdrop_session',
    'flowdrop_interrupt',
    'flowdrop_stategraph',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('flowdrop_workflow');
    $this->installEntitySchema('flowdrop_pipeline');
    $this->installEntitySchema('flowdrop_job');
    $this->installEntitySchema('flowdrop_session');
    $this->installConfig(['flowdrop_pipeline', 'flowdrop_job']);
  }

  /**
   * Every FlowDrop content entity type is classified, and as expected.
   */
  public function testEveryContentEntityTypeIsClassified(): void {
    $entityTypeManager = $this->entityTypeManager();
    $actual = [];
    foreach ($entityTypeManager->getDefinitions() as $id => $definition) {
      if (str_starts_with($definition->getProvider(), 'flowdrop') && $definition->getGroup() === 'content') {
        $actual[$id] = $definition->isPersistentlyCacheable();
      }
    }
    ksort($actual);
    $expected = self::PERSISTENTLY_CACHED;
    ksort($expected);
    $this->assertSame($expected, $actual, 'Every FlowDrop content entity type must be listed here with its persistent-cache decision.');

    foreach (array_keys(self::PERSISTENTLY_CACHED) as $id) {
      $this->assertTrue(
        $entityTypeManager->getDefinition($id)->isStaticallyCacheable(),
        "$id keeps the request-scoped static cache; only the persistent one is off.",
      );
    }
  }

  /**
   * Saving and loading a job never touches the entity cache bin.
   *
   * A session save does, which shows the recording bin is the one the
   * storage handlers hold.
   */
  public function testJobSavesNeverTouchTheEntityCacheBin(): void {
    $inner = $this->container->get('cache.entity');
    $this->assertInstanceOf(CacheTagsInvalidatorInterface::class, $inner);
    $cache = new RecordingCacheBackend($inner);
    $this->container->set('cache.entity', $cache);
    // The storage handlers hold the bin they were built with; rebuild them.
    $entityTypeManager = $this->entityTypeManager();
    $entityTypeManager->clearCachedDefinitions();

    $pipeline = $entityTypeManager->getStorage('flowdrop_pipeline')->create([
      'label' => 'Uncached pipeline',
      'bundle' => 'default',
    ]);
    $pipeline->save();
    $jobStorage = $entityTypeManager->getStorage('flowdrop_job');
    $job = $jobStorage->create([
      'label' => 'Uncached job',
      'bundle' => 'default',
      'node_type_id' => 'text_output',
    ]);
    $this->assertInstanceOf(FlowDropJobInterface::class, $job);
    $job->save();
    $job->set('label', 'Uncached job, renamed');
    $job->save();
    $jobId = $job->id();
    $this->assertNotNull($jobId);
    $jobStorage->resetCache([$jobId]);
    $jobStorage->load($jobId);
    $jobStorage->loadUnchanged($jobId);

    $this->assertSame(['written' => [], 'read' => []], $cache->touched('flowdrop_job'), 'A job save or load must not write to, delete from or read the entity cache bin.');
    $this->assertSame(['written' => [], 'read' => []], $cache->touched('flowdrop_pipeline'));

    // The control: the session still goes through the bin.
    FlowDropWorkflow::create(['id' => 'cached_session', 'label' => 'Cached session'])->save();
    $session = FlowDropSession::create([
      'workflow_id' => 'cached_session',
      'name' => 'Still cached',
      'status' => 'idle',
      'metadata' => '{}',
    ]);
    $session->save();
    $sessionId = $session->id();
    $this->assertNotNull($sessionId);
    $sessionStorage = $entityTypeManager->getStorage('flowdrop_session');
    $sessionStorage->resetCache([$sessionId]);
    $sessionStorage->load($sessionId);
    $touched = $cache->touched('flowdrop_session');
    $this->assertNotEmpty($touched['written'], 'The recording bin must see the session save, or the job assertion above proves nothing.');
    $this->assertNotEmpty($touched['read']);
  }

  /**
   * The entity type manager, typed.
   */
  private function entityTypeManager(): EntityTypeManagerInterface {
    $manager = $this->container->get('entity_type.manager');
    $this->assertInstanceOf(EntityTypeManagerInterface::class, $manager);
    return $manager;
  }

}
