<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_pipeline\Unit\Controller;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use Drupal\Core\GeneratedUrl;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Entity\EntityListBuilder;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Url;
use Drupal\flowdrop_job\Constants\JobStatus;
use Drupal\flowdrop_job\FlowDropJobInterface;
use Drupal\flowdrop_pipeline\Controller\PipelineController;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface;
use Drupal\flowdrop_workflow\FlowDropWorkflowInterface;
use Drupal\Tests\UnitTestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;

/**
 * Tests PipelineController's job-list and pipeline-list render arrays.
 *
 * No specification-registry rule names this controller — a grep for
 * "PipelineController" in specification-registry.md returns nothing; the
 * coverage plan (`.claude/plans/test-coverage-program.md`, Wave 2b) files
 * this controller under "HTML/admin, lower risk" rather than under any of
 * the RT-PIPE JSON-polling contracts (those govern the pipeline *API*
 * payload shape, a different surface entirely — see `PipelineApiController`
 * / `PipelineJobApiPayloadShapeTest`). These tests pin listJobs()'s
 * empty/populated render-array shapes (including the operations-link access
 * gating and the job-summary counters) and listWorkflowPipelines()'s
 * delegation to the entity list builder.
 *
 * `FlowDropPipelineListBuilder` is `final`, so Prophecy cannot double it;
 * the `instanceof FlowDropPipelineListBuilder` branch of
 * listWorkflowPipelines() (which calls `setContextWorkflowId()` before
 * `render()`) is therefore left uncovered here — exercising it would need
 * either a real, fully-wired list builder (entity storage, form builder,
 * request stack) or reflection tricks against a final class, neither of
 * which is a Prophecy double. It is 4 of this file's 122 statements; the
 * generic-list-builder fallback branch (identical `render()` call, no
 * `setContextWorkflowId()`) is covered instead.
 *
 * @group flowdrop_pipeline
 */
#[Group('flowdrop_pipeline')]
#[CoversClass(PipelineController::class)]
class PipelineControllerTest extends UnitTestCase {

  use ProphecyTrait;

  /**
   * The entity type manager mock.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\Core\Entity\EntityTypeManagerInterface>
   */
  private $entityTypeManager;

  /**
   * The date formatter mock.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\Core\Datetime\DateFormatterInterface>
   */
  private $dateFormat;

  /**
   * The controller under test.
   */
  private PipelineController $controller;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->entityTypeManager = $this->prophesize(EntityTypeManagerInterface::class);
    $this->dateFormat = $this->prophesize(DateFormatterInterface::class);

    $this->controller = new PipelineController(
      $this->entityTypeManager->reveal(),
      $this->dateFormat->reveal(),
    );
    $this->controller->setStringTranslation($this->getStringTranslationStub());
  }

  /**
   * Builds a job mock with the given field overrides.
   *
   * @param array<string, mixed> $overrides
   *   Value overrides keyed by field name.
   *
   * @return \Prophecy\Prophecy\ObjectProphecy<\Drupal\flowdrop_job\FlowDropJobInterface>
   *   The job entity prophecy, not yet revealed.
   */
  private function mockJob(array $overrides = []) {
    $defaults = [
      'label' => 'Job Label',
      'node_id' => 'node_1',
      'status' => 'completed',
      'priority' => 0,
      'dependent_jobs' => [],
      'started' => 1000,
      'completed' => 2000,
      'access_update' => TRUE,
      'access_delete' => TRUE,
    ];
    $values = $overrides + $defaults;

    $this->assertIsString($values['label']);
    $label = $values['label'];

    $job = $this->prophesize(FlowDropJobInterface::class);
    $job->label()->willReturn($label);
    $job->getNodeId()->willReturn($values['node_id']);
    $job->getStatus()->willReturn($values['status']);
    $job->getPriority()->willReturn($values['priority']);
    $job->getDependentJobs()->willReturn($values['dependent_jobs']);
    $job->getStarted()->willReturn($values['started']);
    $job->getCompleted()->willReturn($values['completed']);
    $job->access('update')->willReturn($values['access_update']);
    $job->access('delete')->willReturn($values['access_delete']);
    $job->toLink($label)->willReturn('LINK:' . $label);
    $job->toUrl('canonical')->willReturn(Url::fromRoute('<front>'));
    $job->toUrl('edit-form')->willReturn(Url::fromRoute('<front>'));
    $job->toUrl('delete-form')->willReturn(Url::fromRoute('<front>'));

    return $job;
  }

  /**
   * Calls listJobs() and narrows the render array, for reuse across tests.
   *
   * @return array<mixed>
   *   The render array.
   */
  private function listJobsBuild(FlowDropPipelineInterface $pipeline): array {
    // listJobs() is deprecated; the tests pin its output, not the notice (see
    // testListJobsIsDeprecated()).
    set_error_handler(static fn (): bool => TRUE, E_USER_DEPRECATED);
    try {
      // @phpstan-ignore method.deprecated
      $build = $this->controller->listJobs($pipeline);
    }
    finally {
      restore_error_handler();
    }
    $this->assertIsArray($build);

    return $build;
  }

  // -------------------------------------------------------------------
  // jobsRedirect() and the listJobs() deprecation.
  // -------------------------------------------------------------------

  /**
   * The old jobs page answers with a 301 to the pipeline page's timeline.
   */
  public function testJobsRedirectGoesToTheTimeline(): void {
    $generated = (new GeneratedUrl())->setGeneratedUrl('/admin/flowdrop/pipelines/7#timeline');
    $url = $this->prophesize(Url::class);
    $url->setOption('fragment', 'timeline')->willReturn($url->reveal())->shouldBeCalled();
    $url->toString(TRUE)->willReturn($generated);
    $pipeline = $this->prophesize(FlowDropPipelineInterface::class);
    $pipeline->toUrl('canonical')->willReturn($url->reveal());
    $pipeline->getCacheTags()->willReturn([]);
    $pipeline->getCacheContexts()->willReturn([]);
    $pipeline->getCacheMaxAge()->willReturn(-1);

    $response = $this->controller->jobsRedirect($pipeline->reveal());

    $this->assertSame(301, $response->getStatusCode());
    $this->assertSame('/admin/flowdrop/pipelines/7#timeline', $response->getTargetUrl());
  }

  /**
   * Calling listJobs() directly says it is deprecated, and still renders.
   */
  #[IgnoreDeprecations]
  public function testListJobsIsDeprecated(): void {
    $pipeline = $this->prophesize(FlowDropPipelineInterface::class);
    $pipeline->getJobs()->willReturn([]);
    $pipeline->id()->willReturn('pipeline_1');
    $messages = [];
    set_error_handler(static function (int $errno, string $message) use (&$messages): bool {
      $messages[] = $message;
      return TRUE;
    }, E_USER_DEPRECATED);
    try {
      // @phpstan-ignore method.deprecated
      $build = $this->controller->listJobs($pipeline->reveal());
    }
    finally {
      restore_error_handler();
    }
    $this->assertArrayHasKey('generate_link', $build);
    $this->assertCount(1, $messages);
    $this->assertStringContainsString('deprecated in flowdrop:2.7.0 and is removed from flowdrop:3.0.0', $messages[0]);
  }

  /**
   * Returns a single narrowed row from listJobs()'s jobs table.
   *
   * @return array<mixed>
   *   The row array.
   */
  private function listJobsRow(FlowDropPipelineInterface $pipeline, int $index): array {
    $build = $this->listJobsBuild($pipeline);

    $this->assertIsArray($build['jobs_table']);
    $jobsTable = $build['jobs_table'];

    $this->assertIsArray($jobsTable['#rows']);
    $row = $jobsTable['#rows'][$index];
    $this->assertIsArray($row);

    return $row;
  }

  // -------------------------------------------------------------------
  // listJobs() — empty pipeline.
  // -------------------------------------------------------------------

  /**
   * A pipeline with no jobs renders the empty message and a generate link.
   */
  public function testListJobsEmptyPipelineShowsGenerateLink(): void {
    $pipeline = $this->prophesize(FlowDropPipelineInterface::class);
    $pipeline->getJobs()->willReturn([]);
    $pipeline->id()->willReturn('pipeline_1');

    $build = $this->listJobsBuild($pipeline->reveal());

    $this->assertIsArray($build['empty']);
    $this->assertSame(
      '<p>No jobs found for this pipeline.</p>',
      $build['empty']['#markup'],
    );

    $this->assertIsArray($build['generate_link']);
    $generateLink = $build['generate_link'];
    $this->assertSame('link', $generateLink['#type']);
    $this->assertInstanceOf(\Stringable::class, $generateLink['#title']);
    $this->assertSame('Generate Jobs', (string) $generateLink['#title']);
    $this->assertInstanceOf(Url::class, $generateLink['#url']);
    $this->assertSame('flowdrop.pipeline.generate_jobs', $generateLink['#url']->getRouteName());
    $this->assertSame(['flowdrop_pipeline' => 'pipeline_1'], $generateLink['#url']->getRouteParameters());
    $this->assertIsArray($generateLink['#attributes']);
    $this->assertSame(['button', 'button--primary'], $generateLink['#attributes']['class']);
    // The empty-pipeline branch returns early — no actions/table/summary.
    $this->assertArrayNotHasKey('actions', $build);
    $this->assertArrayNotHasKey('jobs_table', $build);
    $this->assertArrayNotHasKey('summary', $build);
  }

  // -------------------------------------------------------------------
  // listJobs() — populated pipeline.
  // -------------------------------------------------------------------

  /**
   * The Clear Jobs action link is always present when jobs exist.
   */
  public function testListJobsClearActionLink(): void {
    $job = $this->mockJob();
    $pipeline = $this->prophesize(FlowDropPipelineInterface::class);
    $pipeline->getJobs()->willReturn([$job->reveal()]);
    $pipeline->id()->willReturn('pipeline_1');
    $pipeline->calculateJobCounts()->willReturn([]);

    $build = $this->listJobsBuild($pipeline->reveal());

    $this->assertIsArray($build['actions']);
    $actions = $build['actions'];

    $this->assertIsArray($actions['clear']);
    $clear = $actions['clear'];
    $this->assertSame('link', $clear['#type']);
    $this->assertInstanceOf(\Stringable::class, $clear['#title']);
    $this->assertSame('Clear Jobs', (string) $clear['#title']);
    $this->assertInstanceOf(Url::class, $clear['#url']);
    $this->assertSame('flowdrop.pipeline.clear_jobs', $clear['#url']->getRouteName());
    $this->assertSame(['flowdrop_pipeline' => 'pipeline_1'], $clear['#url']->getRouteParameters());
    $this->assertIsArray($clear['#attributes']);
    $this->assertSame(['button'], $clear['#attributes']['class']);
    $this->assertSame(-10, $actions['#weight']);
  }

  /**
   * The jobs table header names all eight documented columns, in order.
   */
  public function testListJobsTableHeader(): void {
    $job = $this->mockJob();
    $pipeline = $this->prophesize(FlowDropPipelineInterface::class);
    $pipeline->getJobs()->willReturn([$job->reveal()]);
    $pipeline->id()->willReturn('p1');
    $pipeline->calculateJobCounts()->willReturn([]);

    $build = $this->listJobsBuild($pipeline->reveal());

    $this->assertIsArray($build['jobs_table']);
    $jobsTable = $build['jobs_table'];

    $this->assertIsArray($jobsTable['#header']);
    $header = [];
    foreach ($jobsTable['#header'] as $h) {
      $this->assertInstanceOf(\Stringable::class, $h);
      $header[] = (string) $h;
    }
    $this->assertSame(
      ['Label', 'Node ID', 'Status', 'Priority', 'Dependencies', 'Started', 'Completed', 'Operations'],
      $header,
    );
    $this->assertIsArray($jobsTable['#cache']);
    $this->assertSame(['flowdrop_job_list'], $jobsTable['#cache']['tags']);
  }

  /**
   * A job row carries formatted timestamps and both edit/delete operations.
   *
   * Also asserts a rendered dependency list when access is granted.
   */
  public function testListJobsRowWithFullAccessAndDependencies(): void {
    $dependency = $this->mockJob(['label' => 'Dep A']);
    $job = $this->mockJob([
      'label' => 'Main Job',
      'dependent_jobs' => [$dependency->reveal()],
      'started' => 1500,
      'completed' => 2500,
      'access_update' => TRUE,
      'access_delete' => TRUE,
    ]);
    $pipeline = $this->prophesize(FlowDropPipelineInterface::class);
    $pipeline->getJobs()->willReturn([$job->reveal()]);
    $pipeline->id()->willReturn('p1');
    $pipeline->calculateJobCounts()->willReturn([]);

    $this->dateFormat->format(1500, 'short')->willReturn('2024-01-01 00:00');
    $this->dateFormat->format(2500, 'short')->willReturn('2024-01-01 01:00');

    $row = $this->listJobsRow($pipeline->reveal(), 0);

    $this->assertSame('LINK:Main Job', $row[0]);
    $this->assertSame('node_1', $row[1]);
    $this->assertSame('completed', $row[2]);
    $this->assertSame(0, $row[3]);
    $this->assertSame('Dep A', $row[4]);
    $this->assertSame('2024-01-01 00:00', $row[5]);
    $this->assertSame('2024-01-01 01:00', $row[6]);

    $this->assertIsArray($row[7]);
    $this->assertIsArray($row[7]['data']);
    $this->assertIsArray($row[7]['data']['#links']);
    $operations = $row[7]['data']['#links'];
    $this->assertSame(['view', 'edit', 'delete'], array_keys($operations));
  }

  /**
   * With no dependencies, timestamps, or mutate access, the row falls back.
   *
   * Expected fallbacks: "None", "-", "-" and only the View operation.
   */
  public function testListJobsRowWithNoAccessNoDependenciesNoTimestamps(): void {
    $job = $this->mockJob([
      'label' => 'Solo Job',
      'dependent_jobs' => [],
      'started' => 0,
      'completed' => 0,
      'access_update' => FALSE,
      'access_delete' => FALSE,
    ]);
    $pipeline = $this->prophesize(FlowDropPipelineInterface::class);
    $pipeline->getJobs()->willReturn([$job->reveal()]);
    $pipeline->id()->willReturn('p1');
    $pipeline->calculateJobCounts()->willReturn([]);

    // The date formatter must not be consulted when there is no timestamp.
    $this->dateFormat->format(Argument::any(), Argument::any())->shouldNotBeCalled();

    $row = $this->listJobsRow($pipeline->reveal(), 0);

    $this->assertInstanceOf(\Stringable::class, $row[4]);
    $this->assertSame('None', (string) $row[4]);
    $this->assertSame('-', $row[5]);
    $this->assertSame('-', $row[6]);

    $this->assertIsArray($row[7]);
    $this->assertIsArray($row[7]['data']);
    $this->assertIsArray($row[7]['data']['#links']);
    $operations = $row[7]['data']['#links'];
    $this->assertSame(['view'], array_keys($operations));
  }

  /**
   * The job summary reports every JobStatus bucket.
   *
   * Any status calculateJobCounts() didn't return defaults to 0.
   */
  public function testListJobsSummaryDefaultsMissingCountsToZero(): void {
    $job = $this->mockJob();
    $pipeline = $this->prophesize(FlowDropPipelineInterface::class);
    $pipeline->getJobs()->willReturn([$job->reveal()]);
    $pipeline->id()->willReturn('p1');
    $pipeline->calculateJobCounts()->willReturn([
      'total' => 3,
      JobStatus::Completed->value => 3,
    ]);

    $build = $this->listJobsBuild($pipeline->reveal());

    $this->assertIsArray($build['summary']);
    $summary = $build['summary'];

    $this->assertTrue($summary['#open']);
    $this->assertSame(10, $summary['#weight']);
    $this->assertIsArray($summary['content']);
    $this->assertIsString($summary['content']['#markup']);
    $content = $summary['content']['#markup'];
    $this->assertStringContainsString('Total Jobs: 3', $content);
    $this->assertStringContainsString('Pending: 0', $content);
    $this->assertStringContainsString('Running: 0', $content);
    $this->assertStringContainsString('Completed: 3', $content);
    $this->assertStringContainsString('Failed: 0', $content);
    $this->assertStringContainsString('Cancelled: 0', $content);
  }

  // -------------------------------------------------------------------
  // listWorkflowPipelines().
  // -------------------------------------------------------------------

  /**
   * A non-FlowDrop list builder still gets its render() delegated to.
   *
   * E.g. a site override — the controller does not attempt
   * setContextWorkflowId() on it.
   */
  public function testListWorkflowPipelinesFallsBackForGenericListBuilder(): void {
    $listBuilder = $this->prophesize(EntityListBuilder::class);
    $listBuilder->render()->willReturn(['#markup' => 'generic list']);
    $definition = $this->prophesize(EntityTypeInterface::class);
    $definition->getListBuilderClass()->willReturn(EntityListBuilder::class);
    $this->entityTypeManager->getDefinition('flowdrop_pipeline')->willReturn($definition->reveal());
    $this->entityTypeManager->createHandlerInstance(EntityListBuilder::class, $definition->reveal())->willReturn($listBuilder->reveal());

    $workflow = $this->prophesize(FlowDropWorkflowInterface::class);
    $workflow->id()->willReturn('wf_1');

    $build = $this->controller->listWorkflowPipelines($workflow->reveal());

    $this->assertSame(['#markup' => 'generic list'], $build);
  }

}
