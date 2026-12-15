<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_pipeline\Kernel;

use Drupal\Component\Serialization\Json;
use Drupal\Component\Utility\Html;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\EntityInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\flowdrop_job\FlowDropJobInterface;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The grouped timeline on the pipeline page.
 *
 * Renders the real view, so the run-timeline component's schema is validated
 * too: kernel tests run under assertions.
 */
#[Group('flowdrop_pipeline')]
#[RunTestsInSeparateProcesses]
class PipelinePageTimelineTest extends KernelTestBase {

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
   * Groups come in order, tool calls nest, and a skipped row has no bar.
   */
  public function testLoopRunRendersGroupedTimeline(): void {
    $this->setUpCurrentUser([], ['view any flowdrop_pipeline', 'view any flowdrop_job']);
    $page = $this->renderPage($this->createLoopRun());
    $xpath = $this->pageXpath($page);

    $headers = $this->nodeTexts($xpath, '//summary[contains(@class, "fd-run-timeline__ghead")]/span[1]');
    $this->assertSame(['Before the loop', 'Iteration 1 of 2', 'Iteration 2 of 2', 'After the loop'], $headers);

    // The tool call sits in the calls list of its parent's item, and nowhere
    // else; the loop's iteration suffix is dropped from labels.
    $nested = $this->nodeTexts(
      $xpath,
      '//li[div[1]/div[1]/*[contains(@class, "fd-run-timeline__label")][normalize-space() = "Invoke"]]'
      . '/ol[contains(@class, "fd-run-timeline__rows--calls")]//*[contains(@class, "fd-run-timeline__label")]',
    );
    $this->assertSame(['HTML to Markdown'], $nested);
    $top = $this->nodeTexts(
      $xpath,
      '//ol[not(contains(@class, "fd-run-timeline__rows--calls"))]/li/div[contains(@class, "fd-run-timeline__row")]'
      . '//*[contains(@class, "fd-run-timeline__label")][normalize-space() = "HTML to Markdown"]',
    );
    $this->assertSame([], $top, 'The tool call is not a top-level row.');

    // A group header summarises the model time and the tool calls.
    $this->assertStringContainsString('Reason 5ms · called HTML to Markdown', $this->text($page));

    // The skipped row says so and has no bar.
    $this->assertSame(['skipped'], array_map(
      static fn (string $text): string => preg_replace('/.*\s(skipped)$/s', '$1', $text) ?? '',
      $this->nodeTexts($xpath, '//div[contains(@class, "fd-run-timeline__row--skipped")]'),
    ));
    $this->assertSame([], $this->nodeTexts($xpath, '//div[contains(@class, "fd-run-timeline__row--skipped")]//*[contains(@class, "fd-run-timeline__bar")]'));

    // A bar is placed with percent custom properties.
    $this->assertMatchesRegularExpression('/--fd-bar-left: [\d.]+%; --fd-bar-width: [\d.]+%/', $page);
  }

  /**
   * The representational caption is always shown.
   */
  public function testCaptionIsAlwaysShown(): void {
    $caption = "Representational, not exact: bars are placed in execution order using each job's measured duration; parallel jobs look sequential.";
    $this->assertStringContainsString($caption, $this->text($this->renderPage($this->createLoopRun())));
    $this->assertStringContainsString($caption, $this->text($this->renderPage($this->createPlainRun())));
  }

  /**
   * The time split shows for loops and tool calls, and not for a plain run.
   */
  public function testSplitBarOnlyForLoopsOrToolCalls(): void {
    $looped = $this->renderPage($this->createLoopRun());
    $this->assertStringContainsString('fd-run-timeline__split', $looped);
    $text = $this->text($looped);
    $this->assertStringContainsString('Model 9ms', $text);
    $this->assertStringContainsString('Tools', $text);

    $plain = $this->renderPage($this->createPlainRun());
    $this->assertStringNotContainsString('fd-run-timeline__split', $plain);
    // A run with no loops is one group, with no header.
    $this->assertStringNotContainsString('fd-run-timeline__ghead', $plain);

    // Tool calls alone are enough.
    $agent = $this->createJob('Agent', 'agent.1', 'completed', ['execution_order' => 1, 'execution_time_us' => 2000]);
    $call = $this->createJob('Search', 'search.1', 'completed', [
      'execution_order' => 2,
      'execution_time_us' => 1000,
      'tool_invocation' => TRUE,
      'invoked_by' => 'agent.1',
    ]);
    $page = $this->renderPage($this->createPipeline([$agent, $call]));
    $this->assertStringContainsString('fd-run-timeline__split', $page);
    $this->assertStringNotContainsString('fd-run-timeline__ghead', $page);
  }

  /**
   * A job the viewer cannot open is plain text.
   */
  public function testJobsTheViewerCannotOpenAreNotLinked(): void {
    $run = $this->createLoopRun();

    $this->setUpCurrentUser([], ['view any flowdrop_pipeline']);
    $page = $this->renderPage($run);
    $this->assertStringNotContainsString('a class="fd-run-rows__label fd-run-timeline__label"', $page);
    $this->assertStringContainsString('>Invoke<', $page, 'The label is still there, as text.');

    $this->setUpCurrentUser([], ['view any flowdrop_pipeline', 'view any flowdrop_job']);
    $page = $this->renderPage($run);
    $this->assertStringContainsString('<a class="fd-run-rows__label fd-run-timeline__label" href="/admin/flowdrop/jobs/', $page);
    $this->assertStringNotContainsString('data-fd-peek-url', $page, 'The timeline has no output peek.');
  }

  /**
   * What the page prints depends on the viewer's time zone and on every job.
   */
  public function testCacheability(): void {
    $this->setUpCurrentUser([], ['view any flowdrop_pipeline']);
    $run = $this->createLoopRun();
    $cache = $this->renderedCacheability($run);
    $this->assertContains('timezone', $cache->getCacheContexts());
    // The viewer may not open the jobs, yet their status and time are printed.
    foreach ($run->getJobs() as $job) {
      $this->assertContains('flowdrop_job:' . $job->id(), $cache->getCacheTags());
    }
    $this->assertNotSame(0, $cache->getCacheMaxAge(), 'A finished run can be cached.');

    // A running job prints the time since it started, which cannot be cached.
    $running = $this->createJob('Still going', 'run.1', 'running', ['execution_order' => 1]);
    $running->set('started', time() - 3);
    $running->save();
    $pipeline = $this->createPipeline([$running]);
    $this->assertSame(0, $this->renderedCacheability($pipeline)->getCacheMaxAge());
  }

  /**
   * A tool name and a trigger type are escaped once, not twice.
   */
  public function testToolLabelWithAnAmpersandIsEscapedOnce(): void {
    $agent = $this->createJob('Agent', 'agent.1', 'completed', [
      'execution_order' => 1,
      'execution_time_us' => 2000,
      'loops' => ['loop.1' => 0],
    ]);
    $call = $this->createJob('Search & replace', 'search.1', 'completed', [
      'execution_order' => 2,
      'execution_time_us' => 1000,
      'loops' => ['loop.1' => 0],
      'tool_invocation' => TRUE,
      'invoked_by' => 'agent.1',
    ]);
    $page = $this->renderPage($this->createPipeline([$agent, $call]));
    $this->assertStringContainsString('called Search &amp; replace', $page);
    $this->assertStringNotContainsString('&amp;amp;', $page);
  }

  /**
   * Orchestration time is a hatched row, when the run is longer than its jobs.
   */
  public function testOrchestrationRow(): void {
    $this->setUpCurrentUser([], ['view any flowdrop_pipeline', 'view any flowdrop_job']);
    $a = $this->createJob('A', 'a.1', 'completed', [
      'execution_order' => 1,
      'execution_time_us' => 1000000,
    ]);
    $pipeline = $this->createPipeline([$a]);
    $pipeline->set('started', 1000);
    $pipeline->set('completed', 1005);
    $pipeline->save();

    $page = $this->renderPage($pipeline);
    $this->assertStringContainsString('Orchestration: time between jobs', $page);
    $this->assertStringContainsString('fd-run-timeline__row--orchestration', $page);
    $this->assertStringNotContainsString('fd-run-timeline__row--orchestration', $this->renderPage($this->createPlainRun()));
  }

  /**
   * A label with markup reaches the page escaped.
   */
  public function testLabelsAreEscaped(): void {
    $job = $this->createJob('<script>alert("t")</script>', 'x.1', 'completed', [
      'execution_order' => 1,
      'execution_time_us' => 1000,
    ]);
    $page = $this->renderPage($this->createPipeline([$job]));
    $this->assertStringNotContainsString('<script>', $page);
    $this->assertStringContainsString('&lt;script&gt;alert(&quot;t&quot;)&lt;/script&gt;', $page);
  }

  /**
   * A two-iteration loop run with a tool call and a skipped job.
   */
  private function createLoopRun(): FlowDropPipelineInterface {
    $reason = 'flowdrop_node_processor_reason';
    $invoke = 'flowdrop_node_processor_tool_invoke';
    $loop = ['loop.1' => 0];
    $second = ['loop.1' => 1];
    $jobs = [
      $this->createJob('Input', 'input.1', 'completed', ['execution_order' => 1, 'execution_time_us' => 1000]),
      $this->createJob('Reason #1', 'reason.1', 'completed', [
        'execution_order' => 2,
        'execution_time_us' => 5000,
        'loops' => $loop,
        'node_type_id' => $reason,
      ]),
      $this->createJob('Invoke #1', 'invoke.1', 'completed', [
        'execution_order' => 3,
        'execution_time_us' => 3000,
        'loops' => $loop,
        'node_type_id' => $invoke,
      ]),
      $this->createJob('HTML to Markdown', 'tool.1', 'completed', [
        'execution_order' => 4,
        'execution_time_us' => 2000,
        'loops' => $loop,
        'tool_invocation' => TRUE,
        'invoked_by' => 'invoke.1',
      ]),
      $this->createJob('Reason #2', 'reason.1', 'completed', [
        'execution_order' => 5,
        'execution_time_us' => 4000,
        'loops' => $second,
        'node_type_id' => $reason,
      ]),
      $this->createJob('Gateway #2', 'gateway.1', 'skipped', ['execution_order' => 5, 'loops' => $second]),
      $this->createJob('Output', 'output.1', 'completed', ['execution_order' => 9, 'execution_time_us' => 1000]),
    ];
    return $this->createPipeline($jobs);
  }

  /**
   * A run with no loops and no tool calls.
   */
  private function createPlainRun(): FlowDropPipelineInterface {
    return $this->createPipeline([
      $this->createJob('First', 'first.1', 'completed', ['execution_order' => 1, 'execution_time_us' => 1000]),
      $this->createJob('Second', 'second.1', 'completed', ['execution_order' => 2, 'execution_time_us' => 2000]),
    ]);
  }

  /**
   * Creates and saves a job.
   *
   * @param string $label
   *   The label.
   * @param string $node_id
   *   The node ID.
   * @param string $status
   *   The status.
   * @param array<string, mixed> $metadata
   *   The job metadata.
   *
   * @return \Drupal\flowdrop_job\FlowDropJobInterface
   *   The saved job.
   */
  private function createJob(string $label, string $node_id, string $status, array $metadata = []): FlowDropJobInterface {
    $job = $this->container->get('entity_type.manager')->getStorage('flowdrop_job')->create([
      'bundle' => 'default',
      'label' => $label,
      // The entity field and the metadata agree, as they do on a real run.
      'node_type_id' => $metadata['node_type_id'] ?? 'text_output',
      'status' => $status,
      'metadata' => Json::encode($metadata + ['node_id' => $node_id]),
    ]);
    $this->assertInstanceOf(FlowDropJobInterface::class, $job);
    $job->save();
    return $job;
  }

  /**
   * Creates and saves a pipeline holding jobs.
   *
   * @param \Drupal\flowdrop_job\FlowDropJobInterface[] $jobs
   *   The jobs.
   *
   * @return \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface
   *   The saved pipeline.
   */
  private function createPipeline(array $jobs): FlowDropPipelineInterface {
    $pipeline = $this->container->get('entity_type.manager')->getStorage('flowdrop_pipeline')->create([
      'label' => 'Run',
      'bundle' => 'default',
      'status' => 'completed',
      'job_id' => array_map(static fn (FlowDropJobInterface $job) => $job->id(), $jobs),
    ]);
    $pipeline->save();
    $this->assertInstanceOf(FlowDropPipelineInterface::class, $pipeline);
    return $pipeline;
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
   * The visible text of a page, entities decoded and whitespace collapsed.
   */
  private function text(string $page): string {
    return trim((string) preg_replace('/\s+/', ' ', Html::decodeEntities(strip_tags($page))));
  }

  /**
   * The trimmed text of each element an XPath query matches.
   *
   * @return list<string>
   *   The texts, in document order.
   */
  private function nodeTexts(\DOMXPath $xpath, string $query): array {
    $texts = [];
    foreach ($xpath->query($query) ?: [] as $node) {
      if ($node instanceof \DOMElement) {
        $texts[] = trim((string) preg_replace('/\s+/', ' ', $node->textContent));
      }
    }
    return $texts;
  }

  /**
   * An XPath over a page.
   */
  private function pageXpath(string $page): \DOMXPath {
    return new \DOMXPath(Html::load($page));
  }

}
