<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_interrupt\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\flowdrop_interrupt\Entity\FlowDropInterruptInterface;
use Drupal\flowdrop_interrupt\Enum\InterruptDirection;
use Drupal\flowdrop_interrupt\Enum\InterruptStatus;
use Drupal\flowdrop_interrupt\Enum\InterruptType;
use Drupal\flowdrop_interrupt\Service\ConfirmationGate;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface;
use Drupal\flowdrop_runtime\Event\PipelineCompletedEvent;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that an expired outward interrupt ends the run it was holding open.
 *
 * Before this subscriber existed the sweeper expired the interrupt and
 * stopped there: the pipeline stayed `paused` with its only resume key gone,
 * so it never reached a terminal status and was never announced.
 *
 * spec-registry: INT-18
 *
 * @group flowdrop
 * @group flowdrop_interrupt
 */
#[Group('flowdrop')]
#[Group('flowdrop_interrupt')]
class ExpiredInterruptPipelineReaperTest extends KernelTestBase {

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
   * Terminal announcements captured during the test.
   *
   * @var \Drupal\flowdrop_runtime\Event\PipelineCompletedEvent[]
   */
  private array $announced = [];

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

    $this->announced = [];
    $this->container->get('event_dispatcher')->addListener(
      PipelineCompletedEvent::NAME,
      function (PipelineCompletedEvent $event): void {
        $this->announced[] = $event;
      },
    );
  }

  /**
   * Tests the stranded pipeline is cancelled and announced.
   */
  public function testExpiredOutwardInterruptCancelsThePausedPipeline(): void {
    $pipeline = $this->createPipeline(PipelineStatus::Paused->value);
    $this->createInterrupt($pipeline, InterruptDirection::Outward);

    $this->assertSame(1, $this->sweep());

    $this->assertSame(
      PipelineStatus::Cancelled->value,
      $this->reload($pipeline)->getStatus(),
    );
    $this->assertCount(1, $this->announced);
    $this->assertSame(
      PipelineStatus::Cancelled->value,
      $this->announced[0]->getStatus(),
    );
    $this->assertSame(
      (string) $pipeline->id(),
      $this->announced[0]->getPipelineId(),
    );
  }

  /**
   * Tests an expired gate interrupt takes the same cancellation path.
   *
   * Gate interrupts are the one HITL flavor that always carries an expiry
   * (`gate_expiry` — see RT-GATE-1), so an abandoned gated run must end
   * here: cancelled and announced, not the gate's own decline path (that
   * one fires only on re-entry, which a paused run never performs).
   */
  public function testExpiredGateInterruptCancelsThePausedPipeline(): void {
    $pipeline = $this->createPipeline(PipelineStatus::Paused->value);
    $interrupt = $this->createInterrupt($pipeline, InterruptDirection::Outward);
    $interrupt->setContext([
      ConfirmationGate::CONTEXT_KEY => [
        'args_hash' => 'abc123',
        'consumed_at' => NULL,
      ],
    ]);
    $interrupt->save();

    $this->assertSame(1, $this->sweep());

    $this->assertSame(
      PipelineStatus::Cancelled->value,
      $this->reload($pipeline)->getStatus(),
    );
    $this->assertCount(1, $this->announced);
  }

  /**
   * Tests an expired inward signal leaves its target pipeline alone.
   *
   * An inward signal acts on a pipeline it does not own. A lapsed Cancel or
   * Pause request is a request that went unanswered, not a run that ended.
   */
  public function testExpiredInwardInterruptLeavesThePipelineRunning(): void {
    $pipeline = $this->createPipeline(PipelineStatus::Running->value);
    $this->createInterrupt($pipeline, InterruptDirection::Inward);

    $this->assertSame(1, $this->sweep());

    $this->assertSame(
      PipelineStatus::Running->value,
      $this->reload($pipeline)->getStatus(),
    );
    $this->assertSame([], $this->announced);
  }

  /**
   * Tests a run that already finished keeps the outcome it recorded.
   */
  public function testTerminalPipelineIsNotOverwritten(): void {
    $pipeline = $this->createPipeline(PipelineStatus::Completed->value);
    $this->createInterrupt($pipeline, InterruptDirection::Outward);

    $this->assertSame(1, $this->sweep());

    $this->assertSame(
      PipelineStatus::Completed->value,
      $this->reload($pipeline)->getStatus(),
    );
    $this->assertSame([], $this->announced);
  }

  /**
   * Runs the overdue-interrupt sweeper.
   *
   * @return int
   *   The number of interrupts expired.
   */
  private function sweep(): int {
    return $this->container->get('flowdrop_interrupt.manager')
      ->expireOverdueInterrupts();
  }

  /**
   * Creates a saved pipeline in the given status.
   */
  private function createPipeline(string $status): FlowDropPipelineRuntimeInterface {
    /** @var \Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface $pipeline */
    $pipeline = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_pipeline')
      ->create([
        'label' => 'expiry_test',
        'bundle' => 'default',
        'workflow_id' => 'expiry_workflow',
        'status' => $status,
        'started' => 1000,
      ]);
    $pipeline->save();
    return $pipeline;
  }

  /**
   * Creates a pending interrupt whose expiry is already in the past.
   */
  private function createInterrupt(
    FlowDropPipelineRuntimeInterface $pipeline,
    InterruptDirection $direction,
  ): FlowDropInterruptInterface {
    /** @var \Drupal\flowdrop_interrupt\Entity\FlowDropInterruptInterface $interrupt */
    $interrupt = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_interrupt')
      ->create([
        'workflow_id' => 'expiry_workflow',
        'node_id' => 'waiting_node',
        'type' => InterruptType::SchemaForm->value,
        'status' => InterruptStatus::Pending->value,
        'direction' => $direction->value,
        'message' => 'Waiting on an answer that never came',
      ]);
    $interrupt->setPipelineId((string) $pipeline->id());
    $interrupt->setExpires(time() - 60);
    $interrupt->save();
    return $interrupt;
  }

  /**
   * Reloads a pipeline fresh from storage.
   */
  private function reload(FlowDropPipelineRuntimeInterface $pipeline): FlowDropPipelineRuntimeInterface {
    $storage = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_pipeline');
    $id = $pipeline->id();
    $this->assertNotNull($id);
    $storage->resetCache([$id]);
    $reloaded = $storage->load($id);
    $this->assertInstanceOf(FlowDropPipelineRuntimeInterface::class, $reloaded);
    return $reloaded;
  }

}
