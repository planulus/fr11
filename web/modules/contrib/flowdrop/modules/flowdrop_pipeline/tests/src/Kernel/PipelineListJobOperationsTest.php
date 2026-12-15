<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_pipeline\Kernel;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Url;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\flowdrop_job\FlowDropJobInterface;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface;
use Drupal\flowdrop_pipeline\FlowDropPipelineListBuilder;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The Generate jobs / Clear jobs row operations of the Pipelines list.
 */
#[Group('flowdrop_pipeline')]
#[RunTestsInSeparateProcesses]
class PipelineListJobOperationsTest extends KernelTestBase {

  use UserCreationTrait;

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
    'flowdrop_ui_components',
    'flowdrop_workflow',
    'flowdrop_orchestration',
    'flowdrop_runtime',
    'flowdrop_pipeline',
    'flowdrop_job',
    'flowdrop_node_type',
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
    $this->installEntitySchema('flowdrop_node_type');
    $this->installConfig(['system']);
    // Burn uid 1: the superuser would pass every access check.
    $this->createUser();
  }

  /**
   * An empty pipeline offers Generate jobs, and only that.
   */
  public function testEmptyPipelineOffersGenerateOnly(): void {
    $this->setUpCurrentUser([], ['view any flowdrop_pipeline', 'edit any flowdrop_pipeline']);
    $pipeline = $this->createPipeline(FALSE);

    $operations = $this->operations($pipeline);

    $this->assertArrayHasKey('generate_jobs', $operations);
    $this->assertArrayNotHasKey('clear_jobs', $operations);
    $this->assertSame(30, $operations['generate_jobs']['weight']);
    $url = $operations['generate_jobs']['url'];
    $this->assertInstanceOf(Url::class, $url);
    $this->assertSame('flowdrop.pipeline.generate_jobs', $url->getRouteName());
    $this->assertEquals(['flowdrop_pipeline' => $pipeline->id()], $url->getRouteParameters());
  }

  /**
   * A pipeline with jobs offers Clear jobs, and only that.
   */
  public function testPipelineWithJobsOffersClearOnly(): void {
    $this->setUpCurrentUser([], ['view any flowdrop_pipeline', 'edit any flowdrop_pipeline']);
    $pipeline = $this->createPipeline(TRUE);

    $operations = $this->operations($pipeline);

    $this->assertArrayHasKey('clear_jobs', $operations);
    $this->assertArrayNotHasKey('generate_jobs', $operations);
    $this->assertSame(31, $operations['clear_jobs']['weight']);
    $url = $operations['clear_jobs']['url'];
    $this->assertInstanceOf(Url::class, $url);
    $this->assertSame('flowdrop.pipeline.clear_jobs', $url->getRouteName());
  }

  /**
   * Without update access neither operation shows.
   */
  public function testNoUpdateAccessOffersNeither(): void {
    $this->setUpCurrentUser([], ['view any flowdrop_pipeline']);

    foreach ([FALSE, TRUE] as $withJobs) {
      $operations = $this->operations($this->createPipeline($withJobs));
      $this->assertArrayNotHasKey('generate_jobs', $operations);
      $this->assertArrayNotHasKey('clear_jobs', $operations);
    }
  }

  /**
   * The operations carry the route access's cacheability.
   */
  public function testOperationsAddCacheability(): void {
    $this->setUpCurrentUser([], ['view any flowdrop_pipeline', 'edit any flowdrop_pipeline']);
    $cacheability = new CacheableMetadata();

    $this->operations($this->createPipeline(FALSE), $cacheability);

    $this->assertContains('user.permissions', $cacheability->getCacheContexts());
  }

  /**
   * A denied update access is recorded too, so the denial is cached by it.
   */
  public function testDeniedUpdateAccessAddsCacheability(): void {
    $this->setUpCurrentUser([], ['view any flowdrop_pipeline']);
    $cacheability = new CacheableMetadata();

    $operations = $this->operations($this->createPipeline(FALSE), $cacheability);

    $this->assertArrayNotHasKey('generate_jobs', $operations);
    $this->assertContains('user.permissions', $cacheability->getCacheContexts());
  }

  /**
   * Returns the list's default operations for a pipeline.
   *
   * @return array<string, array<string, mixed>>
   *   The operations.
   */
  private function operations(FlowDropPipelineInterface $pipeline, ?CacheableMetadata $cacheability = NULL): array {
    $builder = $this->container->get('entity_type.manager')->getListBuilder('flowdrop_pipeline');
    $this->assertInstanceOf(FlowDropPipelineListBuilder::class, $builder);
    /** @var array<string, array<string, mixed>> $operations */
    $operations = $builder->getDefaultOperations($pipeline, $cacheability);
    return $operations;
  }

  /**
   * Creates and saves a pipeline, with one job or none.
   */
  private function createPipeline(bool $withJob): FlowDropPipelineInterface {
    $manager = $this->container->get('entity_type.manager');
    $jobIds = [];
    if ($withJob) {
      $job = $manager->getStorage('flowdrop_job')->create([
        'bundle' => 'default',
        'label' => 'Job',
        'node_type_id' => 'text_output',
        'status' => 'completed',
        'metadata' => '{}',
      ]);
      $this->assertInstanceOf(FlowDropJobInterface::class, $job);
      $job->save();
      $jobIds[] = $job->id();
    }
    $pipeline = $manager->getStorage('flowdrop_pipeline')->create([
      'label' => 'Run',
      'bundle' => 'default',
      'status' => 'completed',
      'job_id' => $jobIds,
    ]);
    $pipeline->save();
    $this->assertInstanceOf(FlowDropPipelineInterface::class, $pipeline);
    return $pipeline;
  }

}
