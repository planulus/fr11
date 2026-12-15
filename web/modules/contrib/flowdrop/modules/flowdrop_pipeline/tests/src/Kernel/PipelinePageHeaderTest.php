<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_pipeline\Kernel;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityViewBuilder;
use Drupal\Component\Serialization\Json;
use Drupal\Component\Utility\Html;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\flowdrop_job\FlowDropJobInterface;
use Drupal\flowdrop_pipeline\Controller\PipelineController;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The pipeline page header: title, stored-label note, chips and facts.
 *
 * The stored label is a UTC timestamp stamped on purpose; the page is titled by
 * the workflow, and the jobs fact counts skipped and tool-call jobs.
 */
#[Group('flowdrop_pipeline')]
#[RunTestsInSeparateProcesses]
class PipelinePageHeaderTest extends KernelTestBase {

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
  }

  /**
   * The canonical route's title callback returns the workflow's label.
   */
  public function testTitleCallbackReturnsTheWorkflowLabel(): void {
    $this->setUpCurrentUser([], ['view flowdrop_workflow']);
    $this->createWorkflow('support_triage', 'Support triage');
    $with_workflow = $this->createPipeline('2026-10-05 12:00:00', 'support_triage');
    $without_workflow = $this->createPipeline('2026-10-05 13:00:00', NULL);

    $route = $this->container->get('router.route_provider')
      ->getRouteByName('entity.flowdrop_pipeline.canonical');
    $callback = $route->getDefault('_title_callback');
    $this->assertSame('\Drupal\flowdrop_pipeline\Controller\PipelineController::viewTitle', $callback);

    $controller = PipelineController::create($this->container);
    $this->assertSame('Support triage', $controller->viewTitle($with_workflow)['#plain_text']);
    $this->assertSame('2026-10-05 13:00:00', $controller->viewTitle($without_workflow)['#plain_text'], 'Without a workflow the label is all there is.');
    $title_cache = CacheableMetadata::createFromRenderArray($controller->viewTitle($with_workflow));
    $this->assertContains('user.permissions', $title_cache->getCacheContexts(), 'The title depends on who may view the workflow.');
  }

  /**
   * Core's label-field title cannot override the callback.
   *
   * EntityViewController titles a page by the rendered label field whenever
   * the build holds one, which wins over the route's title callback.
   */
  public function testViewBuildHasNoLabelFieldToTitleThePage(): void {
    $pipeline = $this->createPipeline('2026-10-05 12:00:00', NULL);

    $view_builder = $this->container->get('entity_type.manager')->getViewBuilder('flowdrop_pipeline');
    $this->assertInstanceOf(EntityViewBuilder::class, $view_builder);
    $build = $view_builder->build($view_builder->view($pipeline, 'full'));
    $this->assertIsArray($build);
    $this->assertArrayNotHasKey('label', $build);
  }

  /**
   * The stored label stays on the page, marked as UTC.
   */
  public function testStoredLabelIsShownAsUtc(): void {
    $this->createWorkflow('support_triage', 'Support triage');
    $pipeline = $this->createPipeline('2026-10-05 12:00:00', 'support_triage');

    $page = $this->renderPage($pipeline);
    $this->assertMatchesRegularExpression('/2026-10-05 12:00:00\s*<span[^>]*>\(UTC\)<\/span>/', $page);
    $this->assertStringNotContainsString('class="fd-run-header__title"', $page, 'The title bar does not repeat the page title.');
  }

  /**
   * The jobs fact counts skipped jobs and tool calls.
   */
  public function testJobsFactCountsSkippedAndToolCalls(): void {
    $jobs = [];
    foreach (['completed', 'completed', 'completed', 'skipped'] as $status) {
      $jobs[] = $this->createJob($status);
    }
    $jobs[] = $this->createJob('completed', ['tool_invocation' => TRUE, 'invoked_by' => 'agent.1']);
    $jobs[] = $this->createJob('completed', ['tool_invocation' => TRUE, 'invoked_by' => 'agent.1']);
    $pipeline = $this->createPipeline('Run', NULL, $jobs);

    $text = $this->pageText($this->renderPage($pipeline));
    $this->assertStringContainsString('Jobs 5 done · 1 skipped · 2 tool calls', $text);
    // Statuses nobody has are not listed.
    $this->assertStringNotContainsString('0 running', $text);
    $this->assertStringNotContainsString('0 failed', $text);
    $this->assertStringNotContainsString('fd-progress-bar', $this->renderPage($pipeline), 'The progress bar is gone.');
  }

  /**
   * The run settings are one quiet line, replacing the Configuration section.
   */
  public function testRunSettingsAreOneLine(): void {
    $pipeline = $this->createPipeline('Run', NULL);
    $page = $this->renderPage($pipeline);
    $this->assertStringContainsString('Run settings 5 at once · dependency order · retry each job', $this->pageText($page));
    $this->assertStringNotContainsString('Configuration', $page);
  }

  /**
   * A nested run and a trigger are named by chips.
   */
  public function testChips(): void {
    $parent = $this->createPipeline('Parent', NULL);
    $nested = $this->createPipeline('Nested', NULL);
    $nested->set('parent_pipeline_id', $parent->id());
    $nested->set('root_pipeline_id', $parent->id());
    $nested->set('input_data', '{"trigger_type":"cron"}');
    $nested->save();

    $page = $this->renderPage($nested);
    $this->assertStringContainsString('>Nested run<', $page);
    $this->assertStringContainsString('>Triggered by cron<', $page);
    $this->assertStringNotContainsString('>Nested run<', $this->renderPage($parent));
    $this->assertStringNotContainsString('Triggered by', $this->renderPage($parent));
  }

  /**
   * A trigger type with an ampersand is escaped once.
   */
  public function testTriggerChipIsEscapedOnce(): void {
    $pipeline = $this->createPipeline('Run', NULL);
    $pipeline->set('input_data', '{"trigger_type":"a&b"}');
    $pipeline->save();
    $page = $this->renderPage($pipeline);
    $this->assertStringContainsString('>Triggered by a&amp;b<', $page);
    $this->assertStringNotContainsString('&amp;amp;', $page);
  }

  /**
   * A viewer who may see the run but not its workflow does not see its label.
   */
  public function testWorkflowLabelNeedsAccessToTheWorkflow(): void {
    $this->createWorkflow('secret_wf', 'Secret workflow');
    $pipeline = $this->createPipeline('Run', 'secret_wf');

    $this->setUpCurrentUser([], ['view any flowdrop_pipeline']);
    $page = $this->renderPage($pipeline);
    $this->assertStringNotContainsString('Secret workflow', $page);
    $title = PipelineController::create($this->container)->viewTitle($pipeline);
    $this->assertSame('Pipeline ' . $pipeline->id(), $title['#plain_text']);

    $this->setUpCurrentUser([], ['view any flowdrop_pipeline', 'view flowdrop_workflow']);
    $this->assertStringContainsString('Secret workflow', $this->renderPage($pipeline));
    $this->assertSame('Secret workflow', PipelineController::create($this->container)->viewTitle($pipeline)['#plain_text']);
  }

  /**
   * The page depends on the viewer's time zone.
   */
  public function testPageVariesByTimezone(): void {
    $pipeline = $this->createPipeline('Run', NULL);
    $this->assertContains('timezone', $this->renderedCacheability($pipeline)->getCacheContexts());
  }

  /**
   * The page has no action buttons.
   */
  public function testNoActions(): void {
    $this->setUpCurrentUser([], ['view any flowdrop_pipeline']);
    $pipeline = $this->createPipeline('Run', NULL);
    $pipeline->set('status', 'failed');
    $pipeline->set('error_message', 'Run failed');
    $pipeline->save();
    $page = $this->renderPage($pipeline);
    foreach (['Run again', 'Cancel', 'Resume', 'Retry', 'Delete', 'Open session'] as $action) {
      $this->assertStringNotContainsString($action, $page);
    }
    $this->assertMatchesRegularExpression('/data-fd-panel="input"[^>]*data-fd-default/s', $page);
  }

  /**
   * A workflow label and a node-type label reach the page escaped.
   */
  public function testLabelsAreEscaped(): void {
    $this->setUpCurrentUser([], ['view any flowdrop_pipeline', 'view any flowdrop_job', 'view flowdrop_workflow']);
    $this->createWorkflow('evil', '<script>alert("wf")</script>');
    $this->container->get('entity_type.manager')->getStorage('flowdrop_node_type')->create([
      'id' => 'evil_type',
      'label' => '<script>alert("nt")</script>',
      'enabled' => TRUE,
      'executor_plugin' => 'x',
    ])->save();
    $job = $this->createJob('completed');
    $job->set('node_type_id', 'evil_type');
    $job->set('label', '<script>alert("job")</script>');
    $job->save();
    $pipeline = $this->createPipeline('<script>alert("pl")</script>', 'evil', [$job]);

    $page = $this->renderPage($pipeline);
    $this->assertStringNotContainsString('<script>', $page);
    foreach (['wf', 'pl', 'job'] as $marker) {
      $this->assertStringContainsString('&lt;script&gt;alert(&quot;' . $marker . '&quot;)&lt;/script&gt;', $page, $marker);
    }
  }

  /**
   * The Snapshot fact links to the snapshot when the viewer may view it.
   */
  public function testSnapshotFactIsLinkedWithAccess(): void {
    $snapshot = $this->createSnapshot();
    $pipeline = $this->createPipeline('Run', NULL);
    $pipeline->set('snapshot_id', $snapshot->id());
    $pipeline->save();

    $this->setUpCurrentUser([], ['view any flowdrop_pipeline', 'view any flowdrop_workflow_snapshot']);
    $page = $this->renderPage($pipeline);
    $this->assertMatchesRegularExpression(
      '#<dt[^>]*>Snapshot</dt>\s*<dd[^>]*>\s*<a href="[^"]*/admin/flowdrop/snapshots/' . $snapshot->id() . '">\#' . $snapshot->id() . '</a>#',
      $page,
    );
    $cacheability = $this->renderedCacheability($pipeline);
    $this->assertContains('user.permissions', $cacheability->getCacheContexts());
    $this->assertContains('flowdrop_workflow_snapshot:' . $snapshot->id(), $cacheability->getCacheTags());
  }

  /**
   * Without access to the snapshot its id is plain text, not a link.
   */
  public function testSnapshotFactIsTextWithoutAccess(): void {
    $snapshot = $this->createSnapshot();
    $pipeline = $this->createPipeline('Run', NULL);
    $pipeline->set('snapshot_id', $snapshot->id());
    $pipeline->save();

    $this->setUpCurrentUser([], ['view any flowdrop_pipeline']);
    $page = $this->renderPage($pipeline);
    $this->assertMatchesRegularExpression('#<dt[^>]*>Snapshot</dt>\s*<dd[^>]*>\s*\#' . $snapshot->id() . '\s#', $page);
    $this->assertStringNotContainsString('/admin/flowdrop/snapshots/', $page);
  }

  /**
   * A run without a snapshot has no Snapshot fact.
   */
  public function testNoSnapshotFactWithoutSnapshot(): void {
    $this->setUpCurrentUser([], ['view any flowdrop_pipeline', 'view any flowdrop_workflow_snapshot']);
    $pipeline = $this->createPipeline('Run', NULL);
    $this->assertStringNotContainsString('>Snapshot<', $this->renderPage($pipeline));
  }

  /**
   * Creates and saves a snapshot.
   *
   * @return \Drupal\Core\Entity\EntityInterface
   *   The saved snapshot.
   */
  private function createSnapshot(): EntityInterface {
    $snapshot = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_workflow_snapshot')
      ->create([
        'label' => 'Snapshot',
        'workflow_id' => 'test_workflow',
        'workflow_version' => '1.0',
        'snapshot_status' => 'completed',
        'execution_id' => 'exec_row',
        'uid' => 0,
      ]);
    $snapshot->save();
    return $snapshot;
  }

  /**
   * Renders the full view and returns the cacheability that bubbled up.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The entity.
   *
   * @return \Drupal\Core\Cache\CacheableMetadata
   *   The cacheability of the rendered page.
   */
  private function renderedCacheability(EntityInterface $entity): CacheableMetadata {
    $build = $this->container->get('entity_type.manager')
      ->getViewBuilder($entity->getEntityTypeId())
      ->view($entity, 'full');
    $this->container->get('renderer')->renderInIsolation($build);
    return CacheableMetadata::createFromRenderArray($build);
  }

  /**
   * The visible text of a page, with whitespace collapsed.
   *
   * @param string $page
   *   The markup.
   *
   * @return string
   *   The text.
   */
  private function pageText(string $page): string {
    return trim((string) preg_replace('/\s+/', ' ', Html::decodeEntities(strip_tags($page))));
  }

  /**
   * Creates and saves a workflow.
   *
   * @param string $id
   *   The machine name.
   * @param string $label
   *   The label.
   */
  private function createWorkflow(string $id, string $label): void {
    $this->container->get('entity_type.manager')->getStorage('flowdrop_workflow')->create([
      'id' => $id,
      'label' => $label,
      'nodes' => [],
      'edges' => [],
    ])->save();
  }

  /**
   * Creates and saves a job in a status.
   *
   * @param string $status
   *   The job status.
   * @param array<string, mixed> $metadata
   *   The job metadata.
   *
   * @return \Drupal\flowdrop_job\FlowDropJobInterface
   *   The saved job.
   */
  private function createJob(string $status, array $metadata = []): FlowDropJobInterface {
    $job = $this->container->get('entity_type.manager')->getStorage('flowdrop_job')->create([
      'bundle' => 'default',
      'label' => 'job-' . $status,
      'node_type_id' => 'text_output',
      'status' => $status,
      'metadata' => Json::encode($metadata),
    ]);
    $this->assertInstanceOf(FlowDropJobInterface::class, $job);
    $job->save();
    return $job;
  }

  /**
   * Creates and saves a pipeline.
   *
   * @param string $label
   *   The stored label.
   * @param string|null $workflow_id
   *   The workflow, if any.
   * @param \Drupal\flowdrop_job\FlowDropJobInterface[] $jobs
   *   The jobs on the pipeline.
   *
   * @return \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface
   *   The saved pipeline.
   */
  private function createPipeline(string $label, ?string $workflow_id, array $jobs = []): FlowDropPipelineInterface {
    $values = [
      'label' => $label,
      'bundle' => 'default',
      'status' => 'pending',
      'job_id' => array_map(static fn (FlowDropJobInterface $job) => $job->id(), $jobs),
    ];
    if ($workflow_id !== NULL) {
      $values['workflow_id'] = $workflow_id;
    }
    $pipeline = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_pipeline')
      ->create($values);
    $pipeline->save();
    $this->assertInstanceOf(FlowDropPipelineInterface::class, $pipeline);
    return $pipeline;
  }

  /**
   * Renders a pipeline's full view.
   *
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface $pipeline
   *   The pipeline.
   *
   * @return string
   *   The markup.
   */
  private function renderPage(FlowDropPipelineInterface $pipeline): string {
    $build = $this->container->get('entity_type.manager')
      ->getViewBuilder('flowdrop_pipeline')
      ->view($pipeline, 'full');
    return (string) $this->container->get('renderer')->renderInIsolation($build);
  }

}
