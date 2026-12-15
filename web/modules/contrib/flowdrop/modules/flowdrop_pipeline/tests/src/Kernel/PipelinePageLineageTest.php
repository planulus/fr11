<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_pipeline\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The pipeline page links a nested run to its parent, root and children.
 *
 * A Workflow Executor node records its child run as a pipeline of its own,
 * with `parent_pipeline_id` and `root_pipeline_id` set (#3592461). The page
 * used to render neither, so from a parent run there was no click to the
 * child and back. These render the real entity view, template included.
 */
#[Group('flowdrop_pipeline')]
#[RunTestsInSeparateProcesses]
class PipelinePageLineageTest extends KernelTestBase {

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
   * A three-level chain: each page links where the issue asks it to.
   */
  public function testNestedRunsLinkEachOther(): void {
    $this->setUpCurrentUser([], ['view any flowdrop_pipeline']);

    $root = $this->createPipeline('Root run');
    $child = $this->createPipeline('Child run', $root, $root);
    $grandchild = $this->createPipeline('Grandchild run', $child, $root);
    $this->createPipeline('Unrelated run');

    $root_page = $this->renderPage($root);
    $this->assertStringContainsString('Sub-pipelines (1)', $root_page);
    $this->assertLinksTo($root_page, $child, 'Child run');
    $this->assertStringNotContainsString('Grandchild run', $root_page, 'Only direct children are listed.');
    $this->assertStringNotContainsString('Unrelated run', $root_page);
    $this->assertStringNotContainsString('Root pipeline', $root_page, 'A root run has no root crumb.');
    $this->assertStringNotContainsString('fd-lineage__kind">via', $root_page);

    $child_page = $this->renderPage($child);
    $this->assertTrailLinksTo($child_page, $root);
    $this->assertStringNotContainsString('Root pipeline', $child_page, 'The root crumb is left out when the parent is the root.');
    $this->assertLinksTo($child_page, $grandchild, 'Grandchild run');
    $this->assertStringContainsString('Nested run', $child_page);

    $grandchild_page = $this->renderPage($grandchild);
    $this->assertStringContainsString('Root pipeline', $grandchild_page);
    $this->assertTrailLinksTo($grandchild_page, $child);
    $this->assertTrailLinksTo($grandchild_page, $root);
    $this->assertStringNotContainsString('Sub-pipelines', $grandchild_page, 'A run without children has no section.');
    $this->assertStringNotContainsString('Parent pipeline', $grandchild_page, 'The grid rows moved into the trail.');
  }

  /**
   * A nested run's trail names the job of the parent that started it.
   */
  public function testTrailNamesTheExecutorJob(): void {
    $this->setUpCurrentUser([], ['view any flowdrop_pipeline', 'view any flowdrop_job', 'view flowdrop_workflow']);
    $storage = $this->container->get('entity_type.manager')->getStorage('flowdrop_workflow');
    $storage->create(['id' => 'outer_wf', 'label' => 'Outer', 'nodes' => [], 'edges' => []])->save();
    $storage->create(['id' => 'inner_wf', 'label' => 'Inner', 'nodes' => [], 'edges' => []])->save();

    $job_storage = $this->container->get('entity_type.manager')->getStorage('flowdrop_job');
    $unrelated = $job_storage->create([
      'bundle' => 'default',
      'label' => 'Other',
      'node_type_id' => 'text_output',
      'status' => 'completed',
    ]);
    $unrelated->save();
    $executor = $job_storage->create([
      'bundle' => 'default',
      'label' => 'Inner agent',
      'node_type_id' => 'flowdrop_workflow_inner_wf',
      'status' => 'completed',
    ]);
    $executor->save();
    $parent = $this->createPipeline('Outer run');
    $parent->set('workflow_id', 'outer_wf');
    $parent->set('job_id', [$unrelated->id(), $executor->id()]);
    $parent->save();
    $child = $this->createPipeline('Inner run', $parent, $parent);
    $child->set('workflow_id', 'inner_wf');
    $child->save();

    $page = $this->renderPage($child);
    $this->assertStringContainsString('Outer', $page, 'The parent run\'s workflow is in the trail.');
    $this->assertStringContainsString('Inner', $page);
    $this->assertMatchesRegularExpression('/fd-lineage__kind">via<\/span>\s*<a class="fd-lineage__label" href="' . preg_quote((string) $executor->toUrl()->toString(), '/') . '"[^>]*>job ' . $executor->id() . '<\/a>/', $page);
    $this->assertStringNotContainsString('job ' . $unrelated->id(), $page);
    $this->assertStringNotContainsString('fd-lineage__note', $page, 'The trail does not repeat the Started fact.');

    // The parent lists the child as a card named after the executor node.
    $page = $this->renderPage($parent);
    $this->assertMatchesRegularExpression('/<a class="fd-run-card fd-run-card--link" href="' . preg_quote((string) $child->toUrl()->toString(), '/') . '">/', $page);
    $this->assertStringContainsString('fd-run-card__name">Inner agent</span>', $page, 'The card is named as the parent workflow names the node.');
    $this->assertStringContainsString('<code class="fd-run-card__code">inner_wf</code>', $page);
    $this->assertStringContainsString('pipeline ' . $child->id() . ' · 0 jobs', $page);
    $this->assertStringContainsString('via job ' . $executor->id(), $page);
  }

  /**
   * Two runs of one workflow created in the same second each name their job.
   *
   * The jobs and the runs are paired by position, so a tie in time does not
   * send both runs to the same job.
   */
  public function testSiblingRunsNameTheirOwnExecutorJobOnTies(): void {
    $this->setUpCurrentUser([], ['view any flowdrop_pipeline', 'view any flowdrop_job']);
    $storage = $this->container->get('entity_type.manager')->getStorage('flowdrop_workflow');
    $storage->create(['id' => 'outer_wf', 'label' => 'Outer', 'nodes' => [], 'edges' => []])->save();
    $storage->create(['id' => 'inner_wf', 'label' => 'Inner', 'nodes' => [], 'edges' => []])->save();

    $job_storage = $this->container->get('entity_type.manager')->getStorage('flowdrop_job');
    $jobs = [];
    foreach (['First call', 'Second call'] as $label) {
      $job = $job_storage->create([
        'bundle' => 'default',
        'label' => $label,
        'node_type_id' => 'flowdrop_workflow_inner_wf',
        'status' => 'completed',
        'started' => 1000,
      ]);
      $job->save();
      $jobs[] = $job;
    }
    $parent = $this->createPipeline('Outer run');
    $parent->set('workflow_id', 'outer_wf');
    $parent->set('job_id', [$jobs[0]->id(), $jobs[1]->id()]);
    $parent->save();
    $children = [];
    foreach ([0, 1] as $i) {
      $child = $this->createPipeline('Inner run ' . $i, $parent, $parent);
      $child->set('workflow_id', 'inner_wf');
      $child->save();
      $children[] = $child;
    }

    foreach ([0, 1] as $i) {
      $page = $this->renderPage($children[$i]);
      $this->assertStringContainsString('href="' . $jobs[$i]->toUrl()->toString() . '"', $page, 'Run ' . $i . ' names its own job.');
      $this->assertStringNotContainsString('href="' . $jobs[1 - $i]->toUrl()->toString() . '"', $page);
    }
  }

  /**
   * A run the viewer may not open is named by id, never linked or labelled.
   */
  public function testRunsTheViewerCannotOpenAreNotLinked(): void {
    $owner = $this->createUser();
    $viewer = $this->setUpCurrentUser([], ['view own flowdrop_pipeline']);

    $parent = $this->createPipeline('Secret parent', NULL, NULL, (int) $owner->id());
    $mine = $this->createPipeline('My run', $parent, $parent, (int) $viewer->id());
    $this->createPipeline('Secret child', $mine, $parent, (int) $owner->id());

    $page = $this->renderPage($mine);
    $this->assertMatchesRegularExpression('/<span class="fd-lineage__label"[^>]*>' . $parent->id() . '<\/span>/', $page, 'A run the viewer cannot open is plain text.');
    $this->assertStringNotContainsString('Secret parent', $page);
    $this->assertStringNotContainsString((string) $parent->toUrl()->toString(), $page);
    $this->assertStringNotContainsString('Secret child', $page);
    $this->assertStringContainsString('This run started sub-pipelines you do not have access to.', $page);
  }

  /**
   * A deleted parent is named as deleted; labels are escaped.
   */
  public function testDeletedParentAndEscaping(): void {
    $this->setUpCurrentUser([], ['view any flowdrop_pipeline']);

    $parent = $this->createPipeline('<em>gone</em>');
    $root = $this->createPipeline('<script>alert(1)</script>');
    $child = $this->createPipeline('Child run', $parent, $root);
    $parent_id = $parent->id();
    $parent->delete();

    $page = $this->renderPage($child);
    $this->assertStringContainsString($parent_id . ' (deleted)', $page);
    $this->assertStringNotContainsString('<script>alert(1)</script>', $page);

    // The stored label of the run itself is printed, escaped.
    $page = $this->renderPage($root);
    $this->assertStringNotContainsString('<script>alert(1)</script>', $page);
    $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $page);
  }

  /**
   * The list follows children created after the page was cached.
   *
   * The page is render-cached under the pipeline's own tags, which creating a
   * child does not touch; the section depends on the pipeline list tag.
   */
  public function testTheListCarriesThePipelineListTag(): void {
    $this->setUpCurrentUser([], ['view any flowdrop_pipeline']);
    $root = $this->createPipeline('Root run');

    $build = $this->container->get('entity_type.manager')
      ->getViewBuilder('flowdrop_pipeline')
      ->view($root, 'full');
    $this->container->get('renderer')->renderInIsolation($build);

    $cache = $build['#cache'] ?? [];
    $this->assertIsArray($cache);
    $tags = $cache['tags'] ?? [];
    $this->assertIsArray($tags);
    $this->assertContains('flowdrop_pipeline_list', $tags);
  }

  /**
   * Asserts the lineage trail links to a pipeline, by its id.
   *
   * @param string $html
   *   The rendered page.
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface $target
   *   The pipeline that must be linked.
   */
  private function assertTrailLinksTo(string $html, FlowDropPipelineInterface $target): void {
    $url = preg_quote((string) $target->toUrl()->toString(), '/');
    $this->assertMatchesRegularExpression(
      '/<a class="fd-lineage__label" href="' . $url . '"[^>]*>' . $target->id() . '<\/a>/',
      $html,
      sprintf('The trail links to pipeline %s.', $target->id()),
    );
  }

  /**
   * Asserts the page links to a pipeline under its label.
   *
   * @param string $html
   *   The rendered page.
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface $target
   *   The pipeline that must be linked.
   * @param string $label
   *   The label the link must carry.
   */
  private function assertLinksTo(string $html, FlowDropPipelineInterface $target, string $label): void {
    $url = preg_quote((string) $target->toUrl()->toString(), '/');
    $this->assertMatchesRegularExpression(
      '/<a [^>]*href="' . $url . '"[^>]*>.*?' . preg_quote($label, '/') . '/s',
      $html,
      sprintf('The page links to "%s".', $label),
    );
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

  /**
   * Creates and saves a pipeline.
   *
   * @param string $label
   *   The label.
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface|null $parent
   *   The run that started it, if nested.
   * @param \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface|null $root
   *   The top of its chain, if nested.
   * @param int|null $uid
   *   The owner; the current user when NULL.
   *
   * @return \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface
   *   The saved pipeline.
   */
  private function createPipeline(string $label, ?FlowDropPipelineInterface $parent = NULL, ?FlowDropPipelineInterface $root = NULL, ?int $uid = NULL): FlowDropPipelineInterface {
    $values = [
      'label' => $label,
      'bundle' => 'default',
      'status' => 'pending',
      'uid' => $uid ?? (int) $this->container->get('current_user')->id(),
    ];
    if ($parent !== NULL) {
      $values['parent_pipeline_id'] = $parent->id();
      $values['root_pipeline_id'] = ($root ?? $parent)->id();
    }
    $pipeline = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_pipeline')
      ->create($values);
    $pipeline->save();
    $this->assertInstanceOf(FlowDropPipelineInterface::class, $pipeline);
    return $pipeline;
  }

}
