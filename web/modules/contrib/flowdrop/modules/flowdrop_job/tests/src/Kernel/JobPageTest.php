<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_job\Kernel;

use Drupal\Component\Serialization\Json;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Component\Utility\Html;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\flowdrop_job\FlowDropJobInterface;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The job page: header, lineage, facts, dependency chain and record details.
 *
 * These render the real entity view, template included, so the component
 * schemas are validated under assertions as well.
 */
#[Group('flowdrop_job')]
#[RunTestsInSeparateProcesses]
class JobPageTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * The started stamp: 2023-11-14 22:13:20 UTC.
   */
  private const STARTED = 1700000000;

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
    'flowdrop_node_category',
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
    $this->config('system.date')
      ->set('timezone.default', 'UTC')
      ->set('timezone.user.configurable', FALSE)
      ->save();

    // Uid 1 is exempt from nothing here, but keep it out of the way.
    $this->container->get('entity_type.manager')->getStorage('user')
      ->create(['name' => 'first', 'status' => 1])->save();
  }

  /**
   * Started and completed times carry seconds and the zone.
   */
  public function testTimesShowSeconds(): void {
    $job = $this->createJob('Seconds', [], self::STARTED, self::STARTED + 3);

    $page = $this->renderPage($job);
    $this->assertStringContainsString('14 Nov 2023, 22:13:20 UTC', $page);
    $this->assertStringContainsString('14 Nov 2023, 22:13:23 UTC', $page);
  }

  /**
   * The duration comes from execution_time_us, not the whole-second stamps.
   */
  public function testDurationUsesExecutionTimeMicroseconds(): void {
    $precise = $this->createJob('Precise', ['execution_time_us' => 7960], self::STARTED, self::STARTED + 3);
    $page = $this->renderPage($precise);
    $this->assertStringContainsString('7.96ms', $page);
    $this->assertStringNotContainsString('3s', $page, 'The whole-second stamps are not used when the metadata has the time.');

    $coarse = $this->createJob('Coarse', [], self::STARTED, self::STARTED + 3);
    $this->assertStringContainsString('3s', $this->renderPage($coarse), 'Without metadata the stamps give whole seconds.');

    $never = $this->createJob('Never run');
    $this->assertStringContainsString('N/A', $this->renderPage($never));
  }

  /**
   * The dependency chain links neighbours; a missing side is a dashed chip.
   */
  public function testDependencyChain(): void {
    $this->setUpCurrentUser([], ['view any flowdrop_job']);
    $parent = $this->createJob('The parent', ['execution_time_us' => 287]);
    $middle = $this->createJob('The middle');
    $middle->addDependentJob($parent);
    $middle->save();
    $child = $this->createJob('The child');
    $child->addDependentJob($middle);
    $child->save();
    $loner = $this->createJob('The loner');

    $page = $this->renderPage($parent);
    $this->assertStringNotContainsString('fd-dep-nav', $page, 'The old navigator is gone.');
    $this->assertStringContainsString('Pipeline start', $page);
    $this->assertStringNotContainsString('End of run', $page);
    $this->assertLinksToJob($page, $middle);

    $page = $this->renderPage($middle);
    $this->assertStringNotContainsString('Pipeline start', $page);
    $this->assertStringNotContainsString('End of run', $page);
    $this->assertLinksToJob($page, $parent);
    $this->assertLinksToJob($page, $child);
    $this->assertStringContainsString('287µs', $page, 'A neighbouring job shows its metadata time too.');
    foreach (['Runs after', 'This job', 'Runs next'] as $heading) {
      $this->assertMatchesRegularExpression('/fd-chain__heading">' . $heading . '\b/', $page, "The chain names its $heading side.");
    }
    $this->assertMatchesRegularExpression('/fd-chain__side--upstream">.*The parent.*fd-chain__side--current">.*The middle.*fd-chain__side--downstream">.*The child/s', $page, 'Each job sits in its own column.');

    $page = $this->renderPage($child);
    $this->assertStringContainsString('End of run', $page);
    $this->assertStringNotContainsString('Pipeline start', $page);

    $page = $this->renderPage($loner);
    $this->assertStringContainsString('Pipeline start', $page);
    $this->assertStringContainsString('End of run', $page);
  }

  /**
   * A chain card names the node as the workflow does, with type and category.
   */
  public function testChainCardShowsWorkflowTitleTypeAndCategory(): void {
    $this->setUpCurrentUser([], ['view any flowdrop_job']);
    $storage = $this->container->get('entity_type.manager');
    $storage->getStorage('flowdrop_node_category')->create([
      'id' => 'outputs',
      'label' => 'Outputs',
      'color' => '#3b82f6',
    ])->save();
    $storage->getStorage('flowdrop_node_category')->create([
      'id' => 'evil',
      'label' => 'Evil',
      'color' => 'red;background:url(x)',
    ])->save();
    $storage->getStorage('flowdrop_node_type')->create([
      'id' => 'text_output',
      'label' => 'Text Output',
      'enabled' => TRUE,
      'category' => 'outputs',
    ])->save();
    $storage->getStorage('flowdrop_node_type')->create([
      'id' => 'evil_output',
      'label' => 'Evil Output',
      'enabled' => TRUE,
      'category' => 'evil',
    ])->save();

    $titled = $this->createJob('Final Message #2', [
      'config' => ['instanceTitle' => 'Final Message'],
      'node_data' => ['label' => 'Text Output'],
      'loops' => ['reason_loop.1' => 2],
    ]);
    $page = $this->renderPage($titled);
    $this->assertMatchesRegularExpression('/fd-run-card__name">Final Message<\/span>\s*<span class="fd-run-card__suffix">#2<\/span>/', $page, 'The title given in the workflow wins over the default name; the loop suffix is apart.');
    $this->assertStringContainsString('<code class="fd-run-card__code">text_output</code>', $page);
    $this->assertStringContainsString('style="--fd-run-card-color: #3b82f6"', $page, 'The dot takes the category colour.');
    $this->assertStringContainsString('fd-status-badge', $page, 'The status is a status badge.');

    $default = $this->createJob('Text Output', ['node_data' => ['label' => 'Text Output']]);
    $this->assertMatchesRegularExpression('/fd-run-card__name">Text Output<\/span>\s*<span class="fd-run-card__status">/', $this->renderPage($default), 'Without a workflow title the default name stands alone.');

    $evil = $this->createJob('Evil', ['config' => ['instanceTitle' => '<em>x</em>']]);
    $evil->set('node_type_id', 'evil_output');
    $evil->save();
    $page = $this->renderPage($evil);
    $this->assertStringNotContainsString('--fd-run-card-color', $page, 'A colour that is not a hex value is dropped.');
    $this->assertStringContainsString('&lt;em&gt;x&lt;/em&gt;', $page, 'The workflow title is escaped.');
  }

  /**
   * A neighbour the viewer may not open is listed without a link.
   */
  public function testChainNeighbourWithoutAccessIsNotLinked(): void {
    $parent = $this->createJob('The parent');
    $child = $this->createJob('The child');
    $child->addDependentJob($parent);
    $child->save();

    $this->setUpCurrentUser([], ['view any flowdrop_job']);
    $this->assertLinksToJob($this->renderPage($child), $parent);

    $this->setUpCurrentUser([], []);
    $page = $this->renderPage($child);
    $this->assertStringContainsString('The parent', $page);
    $this->assertStringNotContainsString((string) $parent->toUrl()->toString(), $page);
  }

  /**
   * The lineage trail names the workflow and run, and links what is viewable.
   */
  public function testLineageTrailLinksWhatTheViewerMayOpen(): void {
    $this->createWorkflow('support_triage', 'Support triage');
    $job = $this->createJob('A job');
    $pipeline = $this->createPipelineFor($job, 'support_triage', '2026-10-05 12:00:00');
    $pipeline_url = (string) $pipeline->toUrl()->toString();

    $this->setUpCurrentUser([], ['view any flowdrop_job', 'view any flowdrop_pipeline', 'view flowdrop_workflow']);
    $page = $this->renderPage($job);
    $this->assertStringContainsString('Support triage', $page);
    $this->assertStringNotContainsString('2026-10-05 12:00:00', $page, 'The stored label is not the name of the run.');
    $this->assertMatchesRegularExpression('/<a class="fd-lineage__label" href="' . preg_quote($pipeline_url, '/') . '"[^>]*>' . $pipeline->id() . '<\/a>/', $page);
    $this->assertMatchesRegularExpression('/<span class="fd-lineage__label"[^>]*>' . $job->id() . '<\/span>/', $page, 'The current job is plain text.');
    $this->assertStringNotContainsString('/editor', $page, 'Without update access the workflow is not linked.');

    $this->setUpCurrentUser([], ['view any flowdrop_job']);
    $page = $this->renderPage($job);
    $this->assertMatchesRegularExpression('/<span class="fd-lineage__label"[^>]*>' . $pipeline->id() . '<\/span>/', $page, 'A pipeline the viewer cannot open is plain text.');
    $this->assertStringNotContainsString($pipeline_url, $page);
  }

  /**
   * A viewer who may see the run but not its workflow does not see its label.
   */
  public function testWorkflowLabelNeedsAccessToTheWorkflow(): void {
    $this->createWorkflow('secret_wf', 'Secret workflow');
    $job = $this->createJob('A job');
    $this->createPipelineFor($job, 'secret_wf', 'Run');

    $this->setUpCurrentUser([], ['view any flowdrop_job', 'view any flowdrop_pipeline']);
    $this->assertStringNotContainsString('Secret workflow', $this->renderPage($job));

    $this->setUpCurrentUser([], ['view any flowdrop_job', 'view any flowdrop_pipeline', 'view flowdrop_workflow']);
    $this->assertStringContainsString('Secret workflow', $this->renderPage($job));
  }

  /**
   * The page depends on the time zone, the job list and every neighbour.
   *
   * The viewer may not open the neighbours, yet their status and time print.
   */
  public function testCacheability(): void {
    $this->setUpCurrentUser([], ['view own flowdrop_job']);
    $upstream = $this->createJob('Upstream', [], self::STARTED, self::STARTED + 1);
    $job = $this->createJob('Middle', [], self::STARTED, self::STARTED + 1);
    $job->set('depends_on', [$upstream->id()]);
    $job->save();
    $downstream = $this->createJob('Downstream');
    $downstream->set('depends_on', [$job->id()]);
    $downstream->save();

    $cache = $this->renderedCacheability($job);
    $this->assertContains('timezone', $cache->getCacheContexts());
    $this->assertContains('flowdrop_job_list', $cache->getCacheTags());
    foreach ([$upstream, $downstream] as $neighbour) {
      $this->assertContains('flowdrop_job:' . $neighbour->id(), $cache->getCacheTags());
    }
    $this->assertNotSame(0, $cache->getCacheMaxAge());

    // A running neighbour prints the time since it started.
    $running = $this->createJob('Running');
    $running->set('status', 'running');
    $running->setStarted(time() - 5);
    $running->set('depends_on', [$job->id()]);
    $running->save();
    $this->assertSame(0, $this->renderedCacheability($job)->getCacheMaxAge());
  }

  /**
   * The job's own chip drops a " #n" suffix only for a job that ran in a loop.
   *
   * The title bar does not repeat the page title.
   */
  public function testTitleStripsLoopSuffixOnlyWithLoops(): void {
    $current = '/fd-run-card--selected" aria-current="true">\s*<span class="fd-run-card__head">\s*<span class="fd-run-card__dot"[^>]*><\/span>\s*<span class="fd-run-card__name">%s<\/span>/';
    $looped = $this->createJob('Reason #3', ['loops' => ['reason_loop.1' => 2]]);
    $page = $this->renderPage($looped);
    $this->assertMatchesRegularExpression(sprintf($current, 'Reason'), $page);
    $this->assertStringNotContainsString('class="fd-run-header__title"', $page, 'The page title is not repeated.');

    $plain = $this->createJob('Reason #3');
    $this->assertMatchesRegularExpression(sprintf($current, 'Reason #3'), $this->renderPage($plain));

    $empty = $this->createJob('Reason #3', ['loops' => []]);
    $this->assertMatchesRegularExpression(sprintf($current, 'Reason #3'), $this->renderPage($empty));
  }

  /**
   * The attempt fact reads "1 of 4" for retry_count 0 and max_retries 3.
   */
  public function testAttemptFact(): void {
    $job = $this->createJob('Retried');
    $job->set('retry_count', 0);
    $job->set('max_retries', 3);
    $job->save();
    $this->assertStringContainsString('Attempt 1 of 4', $this->pageText($this->renderPage($job)));

    $job->set('retry_count', 2);
    $job->save();
    $this->assertStringContainsString('Attempt 3 of 4', $this->pageText($this->renderPage($job)));
  }

  /**
   * The facts show the owner, linked when the viewer may open them.
   */
  public function testRunByFact(): void {
    $owner = $this->createUser([], 'maker');
    $job = $this->createJob('Made');
    $job->setOwnerId((int) $owner->id());
    $job->save();

    $this->setUpCurrentUser([], ['view any flowdrop_job', 'access user profiles']);
    $page = $this->renderPage($job);
    $this->assertStringContainsString('Run by maker', $this->pageText($page));
    $this->assertStringContainsString((string) $owner->toUrl()->toString(), $page);

    $this->setUpCurrentUser([], ['view any flowdrop_job']);
    $page = $this->renderPage($job);
    $this->assertStringContainsString('maker', $page);
    $this->assertStringNotContainsString((string) $owner->toUrl()->toString(), $page);
  }

  /**
   * The record details are folded in a closed <details>.
   */
  public function testRecordDetailsAreFolded(): void {
    $job = $this->createJob('Folded', ['node_id' => 'folded.1']);
    $page = $this->renderPage($job);
    $this->assertMatchesRegularExpression('/<details class="fd-record">.*Priority.*Retries.*Created.*Changed.*<\/details>/s', $page);
    $this->assertDoesNotMatchRegularExpression('/<details[^>]*\sopen/', $page);
    // Created and changed live only in there, not in the fact strip.
    $this->assertSame(1, preg_match('/<dl class="fd-fact-strip">.*?<\/dl>/s', $page, $match));
    $facts = $match[0];
    $this->assertStringNotContainsString('Created', $facts);
  }

  /**
   * The page has no action buttons.
   */
  public function testNoActions(): void {
    $this->setUpCurrentUser([], ['view any flowdrop_job']);
    $failed = $this->createJob('Broke');
    $failed->set('status', 'failed');
    $failed->set('error_message', 'It broke');
    $failed->save();
    $page = $this->renderPage($failed);
    foreach (['Run again', 'Cancel', 'Resume', 'Retry', 'Delete', 'Open session'] as $action) {
      $this->assertStringNotContainsString($action, $page);
    }
    $this->assertStringNotContainsString('type="submit"', $page);
  }

  /**
   * Labels reach the page escaped: workflow, node type, job and node ID.
   */
  public function testLabelsAreEscaped(): void {
    $this->setUpCurrentUser([], ['view any flowdrop_job', 'view any flowdrop_pipeline', 'view flowdrop_workflow']);
    $this->createWorkflow('evil', '<script>alert("wf")</script>');
    $this->container->get('entity_type.manager')->getStorage('flowdrop_node_type')->create([
      'id' => 'evil_type',
      'label' => '<script>alert("nt")</script>',
      'enabled' => TRUE,
      'executor_plugin' => '<script>alert("ex")</script>',
    ])->save();
    $job = $this->createJob('<script>alert("job")</script>', ['node_id' => '<script>alert("node")</script>.1']);
    $job->set('node_type_id', 'evil_type');
    $job->save();
    $this->createPipelineFor($job, 'evil', 'Run');

    $page = $this->renderPage($job);
    $this->assertStringNotContainsString('<script>', $page);
    foreach (['wf', 'nt', 'ex', 'job', 'node'] as $marker) {
      $this->assertStringContainsString('&lt;script&gt;alert(&quot;' . $marker . '&quot;)&lt;/script&gt;', $page, $marker);
    }
  }

  /**
   * A dotted node id may break after each dot.
   */
  public function testNodeIdBreaksAtDots(): void {
    $job = $this->createJob('Dotted', ['node_id' => 'reason_loop.conversation_buffer.3']);
    $page = $this->renderPage($job);
    $this->assertStringContainsString('reason_loop.<wbr>conversation_buffer.<wbr>3', $page);
  }

  /**
   * The inspector opens on Input, or on Error for a failed job.
   *
   * Input comes before Output, in the order the data flows.
   */
  public function testInspectorDefaultTab(): void {
    $completed = $this->createJob('Done', ['config' => ['a' => 1]], self::STARTED, self::STARTED + 1);
    $completed->set('output_data', '{"result":"<script>alert(1)</script>"}');
    $completed->save();
    $page = $this->renderPage($completed);
    $this->assertMatchesRegularExpression('/data-fd-panel="input"[^>]*data-fd-default/s', $page, 'A completed job opens on its input too.');
    $this->assertMatchesRegularExpression('/data-fd-tab="input".*data-fd-tab="output"/s', $page);
    $this->assertStringNotContainsString('data-fd-tab="error"', $page, 'No error, no Error tab.');
    $this->assertStringContainsString('&quot;result&quot;: &quot;&lt;script&gt;alert(1)&lt;/script&gt;&quot;', $page);
    $this->assertStringNotContainsString('<script>alert(1)</script>', $page);
    $this->assertStringContainsString('&quot;a&quot;: 1', $page, 'The Configuration tab shows metadata.config.');
    $this->assertStringContainsString('This job received no input.', $page);

    $failed = $this->createJob('Broke');
    $failed->set('status', 'failed');
    $failed->set('error_message', 'It broke');
    $failed->save();
    $page = $this->renderPage($failed);
    $this->assertMatchesRegularExpression('/data-fd-panel="error"[^>]*data-fd-default/s', $page);
    $this->assertStringContainsString('&quot;It broke&quot;', $page, 'The error is a JSON string.');

    $idle = $this->createJob('Waiting');
    $page = $this->renderPage($idle);
    $this->assertMatchesRegularExpression('/data-fd-panel="input"[^>]*data-fd-default/s', $page);
  }

  /**
   * A stored value that is not JSON reaches the viewer as a JSON string.
   */
  public function testNonJsonDataIsPassedAsString(): void {
    $job = $this->createJob('Odd');
    $job->set('output_data', 'plain text, not JSON');
    $job->save();
    $this->assertStringContainsString('&quot;plain text, not JSON&quot;', $this->renderPage($job));
  }

  /**
   * Asserts the page links to a job.
   *
   * @param string $page
   *   The markup.
   * @param \Drupal\flowdrop_job\FlowDropJobInterface $job
   *   The job that must be linked.
   */
  private function assertLinksToJob(string $page, FlowDropJobInterface $job): void {
    $this->assertStringContainsString('href="' . $job->toUrl()->toString() . '"', $page);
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
   * Creates a pipeline that owns a job, and points the job at it.
   *
   * @param \Drupal\flowdrop_job\FlowDropJobInterface $job
   *   The job.
   * @param string $workflow_id
   *   The workflow.
   * @param string $label
   *   The stored label.
   *
   * @return \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface
   *   The saved pipeline.
   */
  private function createPipelineFor(FlowDropJobInterface $job, string $workflow_id, string $label): FlowDropPipelineInterface {
    $pipeline = $this->container->get('entity_type.manager')->getStorage('flowdrop_pipeline')->create([
      'bundle' => 'default',
      'label' => $label,
      'status' => 'pending',
      'workflow_id' => $workflow_id,
      'job_id' => [$job->id()],
    ]);
    $this->assertInstanceOf(FlowDropPipelineInterface::class, $pipeline);
    $pipeline->save();
    $job->setMetadataValue('pipeline_id', $pipeline->id());
    $job->save();
    return $pipeline;
  }

  /**
   * Renders a job's full view.
   *
   * @param \Drupal\flowdrop_job\FlowDropJobInterface $job
   *   The job.
   *
   * @return string
   *   The markup.
   */
  private function renderPage(FlowDropJobInterface $job): string {
    $build = $this->container->get('entity_type.manager')
      ->getViewBuilder('flowdrop_job')
      ->view($job, 'full');
    return (string) $this->container->get('renderer')->renderInIsolation($build);
  }

  /**
   * Creates and saves a job.
   *
   * @param string $label
   *   The label.
   * @param array<string, mixed> $metadata
   *   The job metadata.
   * @param int $started
   *   The started stamp, 0 for none.
   * @param int $completed
   *   The completed stamp, 0 for none.
   *
   * @return \Drupal\flowdrop_job\FlowDropJobInterface
   *   The saved job.
   */
  private function createJob(string $label, array $metadata = [], int $started = 0, int $completed = 0): FlowDropJobInterface {
    $job = $this->container->get('entity_type.manager')->getStorage('flowdrop_job')->create([
      'bundle' => 'default',
      'label' => $label,
      'node_type_id' => 'text_output',
      'status' => $completed > 0 ? 'completed' : 'idle',
      'metadata' => Json::encode($metadata),
    ]);
    $this->assertInstanceOf(FlowDropJobInterface::class, $job);
    if ($started > 0) {
      $job->setStarted($started);
    }
    if ($completed > 0) {
      $job->setCompleted($completed);
    }
    $job->save();
    return $job;
  }

}
