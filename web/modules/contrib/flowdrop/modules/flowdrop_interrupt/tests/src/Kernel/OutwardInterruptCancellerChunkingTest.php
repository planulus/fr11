<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_interrupt\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\flowdrop_interrupt\Entity\FlowDropInterruptInterface;
use Drupal\flowdrop_interrupt\Enum\InterruptDirection;
use Drupal\flowdrop_interrupt\Enum\InterruptStatus;
use Drupal\flowdrop_interrupt\Enum\InterruptType;
use Drupal\flowdrop_interrupt\Service\InterruptManager;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface;
use Drupal\flowdrop_runtime\Event\PipelineCompletedEvent;
use PHPUnit\Framework\Attributes\Group;

/**
 * Pins that the terminal outward reap crosses a chunk boundary correctly.
 *
 * `OutwardInterruptCanceller::cancelForPipeline()` chunks itself in
 * `InterruptManager::SWEEPER_DEFAULT_LIMIT`-sized passes, because the `@api`
 * `getPendingInterruptsForPipeline()` it fetches from takes no range. A
 * pipeline with strictly more pending outward interrupts than one chunk is
 * the case that would silently under-cancel if the loop were dropped, or an
 * off-by-one crept into the boundary — a single-pass count under the limit
 * would not catch either.
 *
 * @group flowdrop
 * @group flowdrop_interrupt
 */
#[Group('flowdrop')]
#[Group('flowdrop_interrupt')]
class OutwardInterruptCancellerChunkingTest extends KernelTestBase {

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
    'flowdrop_node_category',
    'flowdrop_node_type',
    'flowdrop_orchestration',
    'flowdrop_workflow',
    'flowdrop_job',
    'flowdrop_pipeline',
    'flowdrop_runtime',
    'flowdrop_session',
    'flowdrop_interrupt',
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
    $this->installEntitySchema('flowdrop_session');
    $this->installEntitySchema('flowdrop_session_message');
    $this->installEntitySchema('flowdrop_interrupt');
    $this->installConfig(['flowdrop_pipeline']);
  }

  /**
   * Tests a backlog one row over the chunk limit is cancelled in full.
   *
   * `SWEEPER_DEFAULT_LIMIT` is 500. 501 pending outward interrupts force a
   * second pass; a `PipelineCompletion` sentinel is interleaved among them
   * to also confirm the exempt-row skip survives the chunking.
   */
  public function testBacklogPastTheChunkLimitIsFullyCancelled(): void {
    $pipeline = $this->createPipeline(PipelineStatus::Completed->value);

    $total = InterruptManager::SWEEPER_DEFAULT_LIMIT + 1;
    $sentinelAt = intdiv(InterruptManager::SWEEPER_DEFAULT_LIMIT, 2);

    $interrupts = [];
    $sentinel = NULL;
    for ($i = 0; $i < $total; $i++) {
      $interrupts[] = $this->createInterrupt($pipeline, InterruptType::Confirmation);
      // Interleave the sentinel roughly mid-backlog so it sits inside the
      // first chunk rather than trailing after it.
      if ($i === $sentinelAt) {
        $sentinel = $this->createInterrupt($pipeline, InterruptType::PipelineCompletion);
      }
    }

    $this->announce($pipeline, PipelineStatus::Completed->value);

    foreach ($interrupts as $index => $interrupt) {
      $this->assertSame(
        InterruptStatus::Cancelled->value,
        $this->reloadInterrupt($interrupt)->getStatus()->value,
        sprintf('Interrupt #%d survived the chunked reap.', $index),
      );
    }
    $this->assertInstanceOf(FlowDropInterruptInterface::class, $sentinel);
    $this->assertSame(
      InterruptStatus::Pending->value,
      $this->reloadInterrupt($sentinel)->getStatus()->value,
      'The PipelineCompletion sentinel was cancelled by the chunked reap.',
    );
  }

  /**
   * Announces a pipeline outcome the way the out-of-band routes do.
   */
  private function announce(FlowDropPipelineRuntimeInterface $pipeline, string $status): void {
    $this->container->get('event_dispatcher')->dispatch(
      new PipelineCompletedEvent(
        pipelineContext: [],
        executionId: 'chunk-test-' . $pipeline->id(),
        status: $status,
        executionTimeUs: 0,
        pipelineId: (string) $pipeline->id(),
      ),
      PipelineCompletedEvent::NAME,
    );
  }

  /**
   * Creates a saved pipeline in the given status.
   */
  private function createPipeline(string $status): FlowDropPipelineRuntimeInterface {
    /** @var \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface $pipeline */
    $pipeline = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_pipeline')
      ->create([
        'label' => 'chunk_test',
        'bundle' => 'default',
        'workflow_id' => 'chunk_workflow',
        'status' => $status,
        'started' => 1000,
      ]);
    $pipeline->save();
    return $pipeline;
  }

  /**
   * Creates a pending outward interrupt with no expiry — the default shape.
   */
  private function createInterrupt(
    FlowDropPipelineRuntimeInterface $pipeline,
    InterruptType $type,
  ): FlowDropInterruptInterface {
    /** @var \Drupal\flowdrop_interrupt\Entity\FlowDropInterruptInterface $interrupt */
    $interrupt = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_interrupt')
      ->create([
        'workflow_id' => 'chunk_workflow',
        'node_id' => 'waiting_node',
        'type' => $type->value,
        'status' => InterruptStatus::Pending->value,
        'direction' => InterruptDirection::Outward->value,
        'message' => 'Waiting on an answer that never came',
      ]);
    $interrupt->setPipelineId((string) $pipeline->id());
    $interrupt->save();
    return $interrupt;
  }

  /**
   * Reloads an interrupt fresh from storage.
   */
  private function reloadInterrupt(FlowDropInterruptInterface $interrupt): FlowDropInterruptInterface {
    $storage = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_interrupt');
    $id = $interrupt->id();
    $this->assertNotNull($id);
    $storage->resetCache([$id]);
    $reloaded = $storage->load($id);
    $this->assertInstanceOf(FlowDropInterruptInterface::class, $reloaded);
    return $reloaded;
  }

}
