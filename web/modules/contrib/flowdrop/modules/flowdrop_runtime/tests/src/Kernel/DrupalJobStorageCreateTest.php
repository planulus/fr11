<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Kernel;

use Drupal\flowdrop_job\FlowDropJobInterface;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipeline;
use Drupal\flowdrop_pipeline\Service\JobGenerationService;
use Drupal\flowdrop_runtime\Service\Storage\DrupalJobStorage;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\flowdrop\Kernel\FlowDropKernelTestTrait;
use PHPUnit\Framework\Attributes\Group;

/**
 * Pins that DrupalJobStorage::create() writes the job's pipeline_id.
 *
 * The runtime job storage is the creator the StateGraph orchestrator uses for
 * loop-iteration clones. It used to rewrite `pipeline_id` onto a `pipeline`
 * key that names no field on flowdrop_job, so the value was discarded on the
 * way in and every clone reached the table without its pipeline; the
 * by-pipeline loop-round restore then saw none of them (#3592398). A stamp
 * that is lost between the caller and the row is invisible to every test that
 * asserts on the caller, so it is asserted here on the row.
 */
#[Group('flowdrop_runtime')]
class DrupalJobStorageCreateTest extends KernelTestBase {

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
    'flowdrop_orchestration',
    'flowdrop_node_category',
    'flowdrop_node_type',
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
    $this->installEntitySchema('flowdrop_pipeline');
  }

  /**
   * A job created with pipeline_id carries it, in memory and on the row.
   */
  public function testCreatePassesThePipelineIdThroughToTheRow(): void {
    $pipeline = \Drupal::entityTypeManager()
      ->getStorage('flowdrop_pipeline')
      ->create([
        'label' => 'Test pipeline',
        'bundle' => 'default',
        'status' => 'pending',
      ]);
    $this->assertInstanceOf(FlowDropPipeline::class, $pipeline);
    $pipeline->save();

    $storage = $this->jobStorage();

    $job = $storage->create([
      'label' => 'Stamped',
      'bundle' => 'default',
      'node_type_id' => 'default',
      'pipeline_id' => $pipeline->id(),
      'metadata' => ['loops' => ['loop_a' => 3]],
    ]);
    $this->assertSame((string) $pipeline->id(), $job->getPipelineId(), 'The stamp survives create().');
    $storage->save($job);

    $entity_storage = \Drupal::entityTypeManager()->getStorage('flowdrop_job');
    $entity_storage->resetCache();
    $reloaded = $entity_storage->load((string) $job->id());
    $this->assertInstanceOf(FlowDropJobInterface::class, $reloaded);
    $this->assertSame((string) $pipeline->id(), $reloaded->getPipelineId(), 'The stamp is on the row.');
    $this->assertSame(['loops' => ['loop_a' => 3]], $reloaded->getMetadata(), 'Array metadata is still encoded on the way in.');
  }

  /**
   * A job created without pipeline_id has none, and no unknown key is set.
   */
  public function testCreateWithoutPipelineLeavesTheStampEmpty(): void {
    $storage = $this->jobStorage();

    $job = $storage->create([
      'label' => 'Unstamped',
      'bundle' => 'default',
      'node_type_id' => 'default',
    ]);
    $this->assertNull($job->getPipelineId());
    $this->assertFalse($job->hasField('pipeline'), 'No phantom `pipeline` field exists on the job.');
  }

  /**
   * The runtime job storage, built directly: its service is private.
   */
  private function jobStorage(): DrupalJobStorage {
    $generation = $this->container->get('flowdrop_pipeline.job_generation');
    $this->assertInstanceOf(JobGenerationService::class, $generation);
    return new DrupalJobStorage($this->container->get('entity_type.manager'), $generation);
  }

}
