<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Kernel;

use Drupal\Component\Utility\Html;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\flowdrop\Utility\RunPresenter;
use Drupal\flowdrop_job\FlowDropJobInterface;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface;
use Drupal\flowdrop_runtime\Entity\FlowDropWorkflowSnapshotInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The snapshot page rendered end to end.
 *
 * Renders the real full view, so the components' schemas are validated too:
 * kernel tests run under assertions. The fixtures follow snapshot 2768 (a
 * synchronous cron run, linked) and 2764 (a StateGraph loop, unlinked).
 */
#[Group('flowdrop_runtime')]
#[RunTestsInSeparateProcesses]
class SnapshotPageRenderTest extends KernelTestBase {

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
   * Every permission that lets a viewer open all the page links.
   */
  private const VIEW_ALL = [
    'view any flowdrop_workflow_snapshot',
    'view any flowdrop_pipeline',
    'view any flowdrop_job',
    'view flowdrop_workflow',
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
    // Burn uid 1: the superuser bypasses all access checks.
    $this->createUser();
  }

  /**
   * A synchronous, linked snapshot: run crumb, run card, job links, no loop.
   */
  public function testSynchronousLinkedSnapshot(): void {
    $this->setUpCurrentUser([], self::VIEW_ALL);
    $this->saveWorkflow('cron_test', 'Cron Test');
    [$snapshot, $run, $jobs] = $this->createCronSnapshot();

    $page = $this->renderPage($snapshot);
    $xpath = $this->pageXpath($page);
    $text = $this->text($page);

    $this->assertStringContainsString('#' . $run->id(), $text, 'The lineage has the run crumb.');
    $this->assertStringContainsString('#' . $snapshot->id(), $text);
    $this->assertCount(1, $xpath->query('//a[contains(@class, "fd-run-card")]') ?: [], 'The run card links to the run.');
    $this->assertStringContainsString('Snapshot of', $text);
    $this->assertStringContainsString('Cron Test', $text);
    $card = $this->nodeTexts($xpath, '//a[contains(@class, "fd-run-card")]');
    $this->assertStringContainsString('Run #' . $run->id(), $card[0] ?? '', 'The card names the run, not the workflow again.');
    $this->assertStringContainsString('3 jobs', $text);
    $this->assertStringContainsString('Synchronous pipeline', $text);
    $this->assertStringContainsString('(stored label, site time)', $text);

    $links = $this->nodeTexts($xpath, '//a[contains(@class, "fd-node-state-list__job")]');
    $this->assertSame(array_map(static fn (FlowDropJobInterface $job): string => 'Job ' . $job->id(), $jobs), $links);
    $this->assertStringContainsString('No durations: the snapshot records none.', $text);
    $this->assertSame([], $this->nodeTexts($xpath, '//span[contains(@class, "fd-node-state-list__status")]'), 'Completed nodes carry no status text.');
    $this->assertSame([], $this->nodeTexts($xpath, '//dt[normalize-space() = "Loop"]'), 'No Loop fact without a loop.');
    $this->assertSame([], $this->nodeTexts($xpath, '//dt[normalize-space() = "Iteration count"]'));
    $this->assertSame(['3 all completed'], $this->nodeTexts($xpath, '//dt[normalize-space() = "Nodes"]/following-sibling::dd'));
    $this->assertSame(
      ['Initial input', 'Node states', 'Metadata'],
      $this->nodeTexts($xpath, '//button[contains(@class, "fd-inspector__tab")]'),
      'Input is first, and data == initial_input gives no Data tab.',
    );
    $this->assertStringContainsString('holds the same value, so it has no tab of its own.', $text);
    $this->assertStringNotContainsString("isn't linked to a run", $text);
  }

  /**
   * A StateGraph snapshot with no run: the callout, iteration groups, no jobs.
   */
  public function testStateGraphUnlinkedSnapshot(): void {
    $this->setUpCurrentUser([], self::VIEW_ALL);
    $this->saveWorkflow('react', 'ReAct');
    $snapshot = $this->createSnapshot('react', [
      'node_states' => $this->loopStates(),
      'metadata' => ['orchestrator_type' => 'flowdrop_stategraph'],
      'thread_id' => 'playground_session_1072',
      'current_node_id' => 'out.1',
      'iteration_count' => 3,
    ]);

    $page = $this->renderPage($snapshot);
    $xpath = $this->pageXpath($page);
    $text = $this->text($page);

    $this->assertStringContainsString("This snapshot isn't linked to a run.", $text);
    $this->assertSame(['playground_session_1072'], $this->nodeTexts($xpath, '//code[contains(@class, "fd-snapshot__thread")]'));
    $this->assertStringNotContainsString('Snapshot of', $text);
    $this->assertSame(
      ['Iteration 1 of 3', 'Iteration 2 of 3', 'Iteration 3 of 3', 'After the loop'],
      $this->nodeTexts($xpath, '//div[contains(@class, "fd-node-state-list__ghead")]/span[1]'),
    );
    $this->assertSame(['out.1'], $this->nodeTexts($xpath, '//div[contains(@class, "fd-node-state-list__row--current")]//code'));
    $this->assertSame(['stopped here'], $this->nodeTexts($xpath, '//span[contains(@class, "fd-node-state-list__chip--current")]'));
    $this->assertSame(['3 as stored'], $this->nodeTexts($xpath, '//dt[normalize-space() = "Iteration count"]/following-sibling::dd'));
    $this->assertSame(['3 iterations'], $this->nodeTexts($xpath, '//dt[normalize-space() = "Loop"]/following-sibling::dd'));
    $this->assertSame(['out.1'], $this->nodeTexts($xpath, '//dt[normalize-space() = "Stopped at"]/following-sibling::dd'));
    $this->assertSame(['StateGraph'], $this->nodeTexts($xpath, '//span[contains(@class, "fd-run-header__chip") and not(contains(@class, "mono"))]'));
    $this->assertSame([], $this->nodeTexts($xpath, '//a[contains(@class, "fd-node-state-list__job")]'));
    $this->assertCount(7, $this->nodeTexts($xpath, '//span[contains(@class, "fd-node-state-list__none")]'));
    // Without a run there is no label: each row is named by its key, once.
    $this->assertSame([], $this->nodeTexts($xpath, '//span[contains(@class, "fd-node-state-list__label")]'));
    $this->assertSame(['out.1'], $this->nodeTexts($xpath, '//div[contains(@class, "fd-node-state-list__row--current")]//code'));
  }

  /**
   * Optional tabs appear only when set; Data only when it differs.
   */
  public function testConditionalTabs(): void {
    $this->setUpCurrentUser([], self::VIEW_ALL);
    $plain = $this->createSnapshot('wf', ['data' => ['a' => 1], 'initial_input' => ['a' => 1]]);
    $this->assertSame(
      ['Initial input', 'Node states', 'Metadata'],
      $this->nodeTexts($this->pageXpath($this->renderPage($plain)), '//button[contains(@class, "fd-inspector__tab")]'),
    );

    $full = $this->createSnapshot('wf', [
      'data' => ['b' => 2],
      'initial_input' => ['a' => 1],
      'messages' => [['role' => 'user', 'content' => 'hi']],
      'iterator_state' => ['index' => 1],
      'error' => 'It broke',
    ]);
    $page = $this->renderPage($full);
    $this->assertSame(
      ['Initial input', 'Data', 'Node states', 'Metadata', 'Messages', 'Iterator state', 'Error'],
      $this->nodeTexts($this->pageXpath($page), '//button[contains(@class, "fd-inspector__tab")]'),
    );
    $this->assertStringNotContainsString('holds the same value', $page);
  }

  /**
   * The age note shows for a stale unfinished snapshot, and ages the cache.
   */
  public function testAgeNote(): void {
    $this->setUpCurrentUser([], self::VIEW_ALL);

    $stale = $this->createSnapshot('wf', ['status' => 'running']);
    $this->setChanged($stale, time() - 2 * 86400);
    $this->assertStringContainsString('Unchanged since', $this->text($this->renderPage($stale)));

    $done = $this->createSnapshot('wf', ['status' => 'completed']);
    $this->setChanged($done, time() - 2 * 86400);
    $this->assertStringNotContainsString('Unchanged since', $this->text($this->renderPage($done)));

    $fresh = $this->createSnapshot('wf', ['status' => 'running']);
    $this->setChanged($fresh, time() - 3600);
    $this->assertStringNotContainsString('Unchanged since', $this->text($this->renderPage($fresh)));
    $max_age = $this->renderedCacheability($fresh)->getCacheMaxAge();
    // 23 hours left, give or take the seconds the test itself takes.
    $this->assertGreaterThan(23 * 3600 - 60, $max_age);
    $this->assertLessThanOrEqual(23 * 3600 + 60, $max_age);

    $this->assertSame(-1, $this->renderedCacheability($done)->getCacheMaxAge(), 'A finished snapshot caches permanently.');
  }

  /**
   * The page is read-only: no forms, no buttons of its own, no action words.
   */
  public function testNoActionButtons(): void {
    $this->setUpCurrentUser([], self::VIEW_ALL);
    $this->saveWorkflow('cron_test', 'Cron Test');
    [$snapshot] = $this->createCronSnapshot();
    $page = $this->renderPage($snapshot);

    $this->assertStringNotContainsString('<form', $page);
    $this->assertSame([], $this->nodeTexts(
      $this->pageXpath($page),
      '//button[not(ancestor::*[contains(@class, "fd-inspector")])]',
    ));
    $this->assertDoesNotMatchRegularExpression('/\b(Resume|Cancel|Retry|Delete)\b/', $this->text($page));
  }

  /**
   * Stored values appear only escaped.
   */
  public function testEscaping(): void {
    $this->setUpCurrentUser([], self::VIEW_ALL);
    $this->saveWorkflow('xss', '<script>wf</script>');
    $snapshot = $this->createSnapshot('xss', [
      'node_states' => [
        '<script>key</script>' => [
          'status' => 'failed',
          'error' => '<script>err</script>',
          'executionOrder' => 1,
          'metadata' => [],
        ],
      ],
    ]);
    $page = $this->renderPage($snapshot);

    foreach (['wf', 'key', 'err'] as $payload) {
      $this->assertStringNotContainsString('<script>' . $payload, $page);
      $this->assertStringContainsString('&lt;script&gt;' . $payload . '&lt;/script&gt;', $page);
    }
    $this->assertSame(
      ['failed'],
      $this->nodeTexts($this->pageXpath($page), '//span[contains(@class, "fd-node-state-list__status")]'),
      'A status other than completed is also written out, not only coloured.',
    );
  }

  /**
   * View-own holders see their own snapshot only; links follow access.
   */
  public function testAccess(): void {
    $this->saveWorkflow('cron_test', 'Cron Test');
    $owner = $this->createUser(['view own flowdrop_workflow_snapshot']);
    $other = $this->createUser(['view own flowdrop_workflow_snapshot']);
    $any = $this->createUser(['view any flowdrop_workflow_snapshot']);
    [$snapshot] = $this->createCronSnapshot((int) $owner->id());

    $access = $this->container->get('access_manager');
    $parameters = ['flowdrop_workflow_snapshot' => $snapshot->id()];
    $route = 'entity.flowdrop_workflow_snapshot.canonical';
    $this->assertTrue($access->checkNamedRoute($route, $parameters, $owner));
    $this->assertFalse($access->checkNamedRoute($route, $parameters, $other), 'Another user gets 403.');
    $this->assertTrue($access->checkNamedRoute($route, $parameters, $any));

    // The snapshot is viewable, but the run and its jobs are not.
    $this->setCurrentUser($any);
    $page = $this->renderPage($snapshot);
    $xpath = $this->pageXpath($page);
    $this->assertSame([], $this->nodeTexts($xpath, '//a[contains(@class, "fd-run-card")]'), 'No run link without access to the run.');
    $this->assertSame([], $this->nodeTexts($xpath, '//a[contains(@class, "fd-node-state-list__job")]'), 'No job links without access to the jobs.');
    $this->assertCount(3, $this->nodeTexts($xpath, '//span[contains(@class, "fd-node-state-list__job")]'), 'The jobs are still named.');

    $this->setCurrentUser($this->createUser(self::VIEW_ALL));
    $xpath = $this->pageXpath($this->renderPage($snapshot));
    $this->assertCount(1, $xpath->query('//a[contains(@class, "fd-run-card")]') ?: []);
    $this->assertCount(3, $this->nodeTexts($xpath, '//a[contains(@class, "fd-node-state-list__job")]'));
  }

  /**
   * Node states of a loop: two body nodes over three iterations, then output.
   *
   * @return array<string, array<string, mixed>>
   *   State key => state.
   */
  private function loopStates(): array {
    $states = [];
    $keys = ['a.1', 'b.1', 'a.1:1', 'b.1:1', 'a.1:2', 'b.1:2', 'out.1'];
    foreach ($keys as $i => $key) {
      $states[$key] = [
        'nodeId' => $key,
        'status' => 'completed',
        'error' => NULL,
        'injected' => FALSE,
        'executionOrder' => $i + 1,
        'metadata' => [],
      ];
    }
    return $states;
  }

  /**
   * Creates snapshot 2768's shape: three jobs, a run, a linked snapshot.
   *
   * @return array{0: \Drupal\flowdrop_runtime\Entity\FlowDropWorkflowSnapshotInterface, 1: \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface, 2: list<\Drupal\flowdrop_job\FlowDropJobInterface>}
   *   The snapshot, its run and the run's jobs.
   */
  private function createCronSnapshot(int $owner = 0): array {
    $jobs = [];
    $states = [];
    foreach (['entity_trigger.1' => 'Cron', 'prompt_template.1' => 'Prompt Template', 'messenger.1' => 'Messenger'] as $node => $label) {
      $job = $this->container->get('entity_type.manager')->getStorage('flowdrop_job')->create([
        'bundle' => 'default',
        'label' => $label,
        'node_type_id' => 'text_output',
        'status' => 'completed',
        'metadata' => json_encode(['node_id' => $node]),
      ]);
      $this->assertInstanceOf(FlowDropJobInterface::class, $job);
      $job->save();
      $jobs[] = $job;
      $states[$node] = [
        'nodeId' => $node,
        'status' => 'completed',
        'error' => NULL,
        'injected' => FALSE,
        'executionOrder' => count($states) + 1,
        'metadata' => ['job_id' => (string) $job->id()],
      ];
    }
    $run = $this->container->get('entity_type.manager')->getStorage('flowdrop_pipeline')->create([
      'label' => 'Run',
      'bundle' => 'default',
      'status' => 'completed',
      'job_id' => array_map(static fn (FlowDropJobInterface $job) => $job->id(), $jobs),
    ]);
    $this->assertInstanceOf(FlowDropPipelineInterface::class, $run);
    $run->save();
    $snapshot = $this->createSnapshot('cron_test', [
      'node_states' => $states,
      'initial_input' => ['event_type' => 'cron.run'],
      'data' => ['event_type' => 'cron.run'],
      'metadata' => ['orchestrator_type' => 'synchronous', 'pipeline_id' => (string) $run->id()],
      'uid' => $owner,
    ]);
    $run->set('snapshot_id', $snapshot->id())->save();
    return [$snapshot, $run, $jobs];
  }

  /**
   * Creates and saves a workflow.
   */
  private function saveWorkflow(string $id, string $label): void {
    $this->container->get('entity_type.manager')->getStorage('flowdrop_workflow')->create([
      'id' => $id,
      'label' => $label,
      'nodes' => [],
      'edges' => [],
    ])->save();
  }

  /**
   * Creates and saves a snapshot.
   *
   * @param string $workflow_id
   *   The workflow machine name.
   * @param array{node_states?: array<string, array<string, mixed>>, initial_input?: array<string, mixed>, data?: array<string, mixed>, metadata?: array<string, mixed>, messages?: array<array<string, mixed>>, iterator_state?: array<string, mixed>, error?: string, thread_id?: string, current_node_id?: string, iteration_count?: int, status?: string, uid?: int} $values
   *   The fields to set; the rest are left empty.
   */
  private function createSnapshot(string $workflow_id, array $values = []): FlowDropWorkflowSnapshotInterface {
    $snapshot = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_workflow_snapshot')
      ->create([
        'label' => 'Stored snapshot label',
        'workflow_id' => $workflow_id,
        'workflow_version' => 'abc123',
        'snapshot_status' => $values['status'] ?? 'completed',
        'execution_id' => 'exec_page',
        'uid' => $values['uid'] ?? 0,
      ]);
    $this->assertInstanceOf(FlowDropWorkflowSnapshotInterface::class, $snapshot);
    $snapshot->setNodeStates($values['node_states'] ?? [])
      ->setInitialInput($values['initial_input'] ?? [])
      ->setData($values['data'] ?? [])
      ->setSnapshotMetadata($values['metadata'] ?? ['orchestrator_type' => 'synchronous'])
      ->setMessages($values['messages'] ?? [])
      ->setIteratorState($values['iterator_state'] ?? NULL)
      ->setError($values['error'] ?? NULL)
      ->setThreadId($values['thread_id'] ?? NULL)
      ->setCurrentNodeId($values['current_node_id'] ?? '')
      ->setIterationCount($values['iteration_count'] ?? 0);
    $snapshot->save();
    return $snapshot;
  }

  /**
   * Sets a saved snapshot's changed time.
   */
  private function setChanged(FlowDropWorkflowSnapshotInterface $snapshot, int $changed): void {
    $snapshot->set('changed', $changed)->save();
    $reloaded = $this->container->get('entity_type.manager')->getStorage('flowdrop_workflow_snapshot')->loadUnchanged((int) $snapshot->id());
    $this->assertInstanceOf(FlowDropWorkflowSnapshotInterface::class, $reloaded);
    $this->assertSame($changed, RunPresenter::intValue($reloaded->get('changed')->value), 'The changed time was kept.');
  }

  /**
   * Renders the full view.
   */
  private function renderPage(FlowDropWorkflowSnapshotInterface $snapshot): string {
    $build = $this->container->get('entity_type.manager')
      ->getViewBuilder('flowdrop_workflow_snapshot')
      ->view($snapshot, 'full');
    return (string) $this->container->get('renderer')->renderInIsolation($build);
  }

  /**
   * Renders the full view and returns the cacheability that bubbled up.
   */
  private function renderedCacheability(FlowDropWorkflowSnapshotInterface $snapshot): CacheableMetadata {
    $build = $this->container->get('entity_type.manager')
      ->getViewBuilder('flowdrop_workflow_snapshot')
      ->view($snapshot, 'full');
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
   * The collapsed text of every node an XPath query finds.
   *
   * @return list<string>
   *   The texts.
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
