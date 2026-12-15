<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_pipeline\Kernel;

use Drupal\Component\Serialization\Json;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\flowdrop_job\FlowDropJobInterface;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The pipeline page's data inspector: tabs, and hints that link to jobs.
 *
 * These render the real entity view, template included.
 */
#[Group('flowdrop_pipeline')]
#[RunTestsInSeparateProcesses]
class PipelinePageInspectorTest extends KernelTestBase {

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

    // Uid 1 is exempt from nothing here, but keep it out of the way.
    $this->createUser();
  }

  /**
   * The tabs, the default and the empty texts.
   */
  public function testTabs(): void {
    $this->setUpCurrentUser([], ['view any flowdrop_pipeline']);
    $pipeline = $this->createPipeline();

    $page = $this->renderPage($pipeline);
    foreach (['Output by node', 'Input', 'Execution context'] as $label) {
      $this->assertStringContainsString('>' . $label . '</button>', $page);
    }
    $this->assertMatchesRegularExpression('/>Input<\/button>.*>Output by node<\/button>.*>Execution context<\/button>/s', $page, 'The tabs follow the data: input, then output.');
    $this->assertStringNotContainsString('data-fd-tab="error"', $page);
    $this->assertMatchesRegularExpression('/data-fd-panel="input"[^>]*data-fd-default/s', $page);
    $this->assertStringContainsString('This run has no output yet.', $page);
    $this->assertDoesNotMatchRegularExpression('/data-fd-panel="input"\s+hidden/', $page);

    $pipeline->set('error_message', 'Run failed');
    $pipeline->save();
    $page = $this->renderPage($pipeline);
    $this->assertStringContainsString('data-fd-tab="error"', $page);
    $this->assertMatchesRegularExpression('/data-fd-panel="input"[^>]*data-fd-default/s', $page, 'The input stays the default.');
  }

  /**
   * Hints name the job behind each output key, loop iterations included.
   */
  public function testHintsLinkJobsByNodeAndIteration(): void {
    $this->setUpCurrentUser([], ['view any flowdrop_pipeline', 'view any flowdrop_job']);
    $pipeline = $this->createPipeline();
    $first = $this->createJob($pipeline, 'loop.1', ['loops' => ['loop.1' => 0]]);
    $second = $this->createJob($pipeline, 'loop.1', ['loops' => ['loop.1' => 1]]);
    $plain = $this->createJob($pipeline, 'solo.1');
    $pipeline->set('output_data', Json::encode([
      'loop.1' => ['v' => 1],
      'loop.1:1' => ['v' => 2],
      'solo.1' => ['v' => 3],
    ]));
    $pipeline->save();

    $hints = $this->hintsOf($this->renderPage($pipeline));
    $this->assertSame('iteration 1 · job ' . $first->id(), $hints['loop.1']['label']);
    $this->assertSame((string) $first->toUrl()->toString(), $hints['loop.1']['url']);
    $this->assertSame('iteration 2 · job ' . $second->id(), $hints['loop.1:1']['label']);
    $this->assertSame('job ' . $plain->id(), $hints['solo.1']['label']);
  }

  /**
   * A loop run is keyed by its loop_iteration, not by how often it ran.
   *
   * The run with loop_iteration 1 produced no output, so the next run is the
   * node's second occurrence with output, but the orchestrator keys it by its
   * loop_iteration 2.
   */
  public function testHintsFollowLoopIterationOverOccurrence(): void {
    $this->setUpCurrentUser([], ['view any flowdrop_pipeline', 'view any flowdrop_job']);
    $pipeline = $this->createPipeline();
    $this->createJob($pipeline, 'loop.1', ['loops' => ['loop.1' => 0]]);
    $silent = $this->createJob($pipeline, 'loop.1', ['loops' => ['loop.1' => 1], 'loop_iteration' => 1]);
    $silent->set('output_data', '{}');
    $silent->save();
    $third = $this->createJob($pipeline, 'loop.1', ['loops' => ['loop.1' => 2], 'loop_iteration' => 2]);
    $pipeline->set('output_data', Json::encode(['loop.1' => ['v' => 1], 'loop.1:2' => ['v' => 3]]));
    $pipeline->save();

    $hints = $this->hintsOf($this->renderPage($pipeline));
    $this->assertSame('iteration 3 · job ' . $third->id(), $hints['loop.1:2']['label']);
    $this->assertArrayNotHasKey('loop.1:1', $hints);
  }

  /**
   * Hints link only to jobs the current user may view.
   */
  public function testHintsOnlyLinkViewableJobs(): void {
    $owner = $this->createUser();
    $viewer = $this->setUpCurrentUser([], ['view own flowdrop_pipeline', 'view own flowdrop_job']);
    $pipeline = $this->createPipeline((int) $viewer->id());
    $mine = $this->createJob($pipeline, 'mine.1', [], (int) $viewer->id());
    $theirs = $this->createJob($pipeline, 'theirs.1', [], (int) $owner->id());
    $pipeline->set('output_data', Json::encode(['mine.1' => ['v' => 1], 'theirs.1' => ['v' => 2]]));
    $pipeline->save();

    $page = $this->renderPage($pipeline);
    $hints = $this->hintsOf($page);
    $this->assertArrayHasKey('mine.1', $hints);
    $this->assertArrayNotHasKey('theirs.1', $hints);
    $this->assertSame((string) $mine->toUrl()->toString(), $hints['mine.1']['url']);
    $this->assertStringNotContainsString('job ' . $theirs->id(), $page);
  }

  /**
   * Extracts the data-hints attribute of the inspector.
   *
   * @param string $page
   *   The rendered page.
   *
   * @return array<string, array{label: string, url: string}>
   *   The hints; empty when there are none.
   */
  private function hintsOf(string $page): array {
    if (!preg_match('/data-hints="([^"]*)"/', $page, $m)) {
      return [];
    }
    $hints = json_decode(html_entity_decode($m[1]), TRUE);
    $this->assertIsArray($hints);
    /** @var array<string, array{label: string, url: string}> $hints */
    return $hints;
  }

  /**
   * Renders a pipeline's full view.
   */
  private function renderPage(FlowDropPipelineInterface $pipeline): string {
    $build = $this->container->get('entity_type.manager')
      ->getViewBuilder('flowdrop_pipeline')
      ->view($pipeline, 'full');
    return (string) $this->container->get('renderer')->renderInIsolation($build);
  }

  /**
   * Creates and saves a pipeline.
   */
  private function createPipeline(?int $uid = NULL): FlowDropPipelineInterface {
    $pipeline = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_pipeline')
      ->create([
        'label' => 'A run',
        'bundle' => 'default',
        'status' => 'completed',
        'uid' => $uid ?? (int) $this->container->get('current_user')->id(),
      ]);
    $pipeline->save();
    $this->assertInstanceOf(FlowDropPipelineInterface::class, $pipeline);
    return $pipeline;
  }

  /**
   * Creates a completed job with output and adds it to the pipeline.
   *
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface $pipeline
   *   The pipeline.
   * @param string $node_id
   *   The node id.
   * @param array<string, mixed> $metadata
   *   Extra job metadata.
   * @param int|null $uid
   *   The owner; the current user when NULL.
   *
   * @return \Drupal\flowdrop_job\FlowDropJobInterface
   *   The saved job.
   */
  private function createJob(FlowDropPipelineInterface $pipeline, string $node_id, array $metadata = [], ?int $uid = NULL): FlowDropJobInterface {
    $job = $this->container->get('entity_type.manager')->getStorage('flowdrop_job')->create([
      'bundle' => 'default',
      'label' => $node_id,
      'node_type_id' => 'text_output',
      'status' => 'completed',
      'output_data' => '{"v":1}',
      'metadata' => Json::encode(['node_id' => $node_id] + $metadata),
      'uid' => $uid ?? (int) $this->container->get('current_user')->id(),
    ]);
    $this->assertInstanceOf(FlowDropJobInterface::class, $job);
    $job->save();
    $pipeline->addJob($job);
    $pipeline->save();
    return $job;
  }

}
