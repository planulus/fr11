<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_orchestration_connector\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\flowdrop_orchestration_connector\EventSubscriber\PollEventSubscriber;
use Drupal\flowdrop_orchestration_connector\Service\InvokeTriggerService;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\orchestration\Event\PollEventId;
use Drupal\orchestration\Event\PollEventTimestamp;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that polling is paginated without losing or repeating runs.
 *
 * Both handlers used to select every terminal pipeline the site had ever run
 * and loadMultiple() the lot before discarding most of it in PHP -- an OOM on
 * any site with history, not merely a slow query. They now page, which is only
 * correct if the caller can always walk the pages to the end.
 *
 * spec-registry: OCX-9
 *
 * @group flowdrop
 */
#[Group('flowdrop')]
class PollPaginationTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'options',
    'text',
    'orchestration',
    'flowdrop',
    'flowdrop_node_category',
    'flowdrop_node_type',
    'flowdrop_orchestration',
    'flowdrop_workflow',
    'flowdrop_job',
    'flowdrop_pipeline',
    'flowdrop_runtime',
    'flowdrop_trigger',
    'flowdrop_orchestration_connector',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('flowdrop_pipeline');
    $this->installEntitySchema('flowdrop_job');
    $this->installConfig(['flowdrop_pipeline']);
  }

  /**
   * Creates one terminal pipeline.
   *
   * @param string $workflowId
   *   The workflow id to stamp on the pipeline, used as its identity here.
   * @param int $completed
   *   The completion timestamp.
   * @param bool $external
   *   Whether to write the externally-invoked marker.
   *
   * @return int
   *   The pipeline entity id.
   */
  private function createPipeline(string $workflowId, int $completed, bool $external): int {
    $inputData = ['trigger_config_id' => $workflowId . '__trigger_1'];
    if ($external) {
      $inputData['source'] = InvokeTriggerService::SOURCE;
    }

    /** @var \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface $pipeline */
    $pipeline = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_pipeline')
      ->create([
        'label' => $workflowId,
        'bundle' => 'default',
        'workflow_id' => $workflowId,
        'status' => PipelineStatus::Completed->value,
        'started' => 1,
        'completed' => $completed,
      ]);
    // input_data / output_data are JSON-encoded on the way in; the setters own
    // that, so do not hand raw arrays to create().
    $pipeline->setInputData($inputData);
    $pipeline->setOutputData(['result' => 'value']);
    $pipeline->save();

    return (int) $pipeline->id();
  }

  /**
   * Fires one timestamp poll.
   *
   * @param int $timestamp
   *   The caller's cursor.
   *
   * @return array<int, array{timestamp: int, workflow_id: string}>
   *   The exposed items, in response order.
   */
  private function pollByTimestamp(int $timestamp): array {
    $event = new PollEventTimestamp(PollEventSubscriber::POLL_NAME, $timestamp);
    $this->container->get('event_dispatcher')
      ->dispatch($event, 'orchestration_poll.timestamp');

    $items = [];
    foreach ($event->getOutput() as $item) {
      $this->assertIsArray($item);
      $timestamp = $item['timestamp'] ?? NULL;
      $this->assertIsInt($timestamp);
      $data = $item['data'] ?? NULL;
      $this->assertIsArray($data);
      $workflowId = $data['workflow_id'] ?? NULL;
      $this->assertIsString($workflowId);
      $items[] = [
        'timestamp' => $timestamp,
        'workflow_id' => $workflowId,
      ];
    }
    return $items;
  }

  /**
   * Fires one id poll.
   *
   * @param string $id
   *   The caller's cursor, "" on a first poll.
   *
   * @return array<int, array{id: string, workflow_id: string}>
   *   The exposed items, in response order.
   */
  private function pollById(string $id): array {
    $event = new PollEventId(PollEventSubscriber::POLL_NAME, $id);
    $this->container->get('event_dispatcher')
      ->dispatch($event, 'orchestration_poll.id');

    $items = [];
    foreach ($event->getOutput() as $item) {
      $this->assertIsArray($item);
      $itemId = $item['id'] ?? NULL;
      $this->assertIsString($itemId);
      $data = $item['data'] ?? NULL;
      $this->assertIsArray($data);
      $workflowId = $data['workflow_id'] ?? NULL;
      $this->assertIsString($workflowId);
      $items[] = [
        'id' => $itemId,
        'workflow_id' => $workflowId,
      ];
    }
    return $items;
  }

  /**
   * Tests a timestamp caller drains a multi-page backlog exactly once.
   */
  public function testTimestampPollPagesWithoutSkippingOrRepeating(): void {
    $expected = [];
    for ($i = 0; $i < 120; $i++) {
      $name = sprintf('wf_%03d', $i);
      $this->createPipeline($name, 1000 + $i, TRUE);
      $expected[] = $name;
    }

    $seen = [];
    $cursor = 0;
    $polls = 0;
    while (($items = $this->pollByTimestamp($cursor)) !== []) {
      $this->assertLessThan(10, ++$polls, 'The caller drains the backlog in a sane number of polls.');
      // No page may exceed the bound (no page here shares a timestamp).
      $this->assertLessThanOrEqual(50, count($items));
      foreach ($items as $item) {
        $seen[] = $item['workflow_id'];
      }
      $cursor = (int) end($items)['timestamp'];
    }

    $this->assertSame($expected, $seen);
    $this->assertSame(3, $polls, 'A 120-run backlog drains in three pages of 50/50/20.');
  }

  /**
   * Tests a "completed" group is never split across a page boundary.
   *
   * The cursor a timestamp caller sends back is a timestamp, not a row. If a
   * page ends halfway through a set of runs that finished in the same second,
   * the caller's next request ("completed > t") skips the remainder for good.
   */
  public function testSharedCompletedTimestampAtPageBoundaryIsNotSplit(): void {
    $expected = [];
    // 40 runs with distinct timestamps, then 30 sharing one -- the 50-row
    // boundary falls in the middle of the shared group.
    for ($i = 0; $i < 40; $i++) {
      $name = sprintf('distinct_%03d', $i);
      $this->createPipeline($name, 1000 + $i, TRUE);
      $expected[] = $name;
    }
    for ($i = 0; $i < 30; $i++) {
      $name = sprintf('shared_%03d', $i);
      $this->createPipeline($name, 9000, TRUE);
      $expected[] = $name;
    }

    $first = $this->pollByTimestamp(0);
    $this->assertCount(70, $first, 'The page is extended to cover the whole trailing group.');
    $this->assertSame($expected, array_column($first, 'workflow_id'));

    // The caller advances to the group's timestamp and is then done -- no run
    // is left stranded behind the cursor.
    $this->assertSame([], $this->pollByTimestamp((int) end($first)['timestamp']));
  }

  /**
   * Tests a page of purely internal runs still lets the caller advance.
   *
   * The externally-invoked marker lives inside a JSON-encoded column, so it
   * cannot be a query condition and a whole page can filter down to nothing.
   * Answering that page empty would read to the caller as "nothing new": it
   * would leave its cursor where it is and re-ask the same question forever,
   * never reaching the external run sitting behind the internal ones.
   */
  public function testPageOfOnlyInternalRunsDoesNotStallTheCaller(): void {
    // More internal runs than fit in one page, then the run we want.
    for ($i = 0; $i < 130; $i++) {
      $this->createPipeline(sprintf('internal_%03d', $i), 1000 + $i, FALSE);
    }
    $this->createPipeline('external', 9000, TRUE);

    $items = $this->pollByTimestamp(0);
    $this->assertSame(['external'], array_column($items, 'workflow_id'));

    $byId = $this->pollById('');
    $this->assertSame(['external'], array_column($byId, 'workflow_id'));
  }

  /**
   * Tests an id caller drains a multi-page backlog exactly once.
   */
  public function testIdPollPagesWithoutSkippingOrRepeating(): void {
    $expected = [];
    for ($i = 0; $i < 120; $i++) {
      $name = sprintf('wf_%03d', $i);
      $this->createPipeline($name, 1000 + $i, TRUE);
      $expected[] = $name;
    }

    $seen = [];
    $cursor = '';
    $polls = 0;
    while (($items = $this->pollById($cursor)) !== []) {
      $this->assertLessThan(10, ++$polls, 'The caller drains the backlog in a sane number of polls.');
      $this->assertLessThanOrEqual(50, count($items));
      foreach ($items as $item) {
        $seen[] = $item['workflow_id'];
      }
      $cursor = (string) end($items)['id'];
    }

    $this->assertSame($expected, $seen);
    $this->assertSame(3, $polls, 'A 120-run backlog drains in three pages of 50/50/20.');
  }

  /**
   * Tests a non-numeric id cursor is treated as a first poll, not a full scan.
   */
  public function testNonNumericIdCursorStartsFromTheFirstPage(): void {
    for ($i = 0; $i < 60; $i++) {
      $this->createPipeline(sprintf('wf_%03d', $i), 1000 + $i, TRUE);
    }

    $items = $this->pollById('not-a-number');
    $this->assertCount(50, $items);
    $this->assertSame('wf_000', $items[0]['workflow_id']);
  }

}
