<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_interrupt\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\flowdrop_interrupt\Entity\FlowDropInterruptInterface;
use Drupal\flowdrop_interrupt\Enum\InterruptDirection;
use Drupal\flowdrop_interrupt\Enum\InterruptStatus;
use Drupal\flowdrop_interrupt\Enum\InterruptType;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface;
use Drupal\flowdrop_runtime\Event\PipelineCompletedEvent;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that a finished run does not leave its outward interrupts pending.
 *
 * Only the in-loop signal cancel path used to clean these up. Every
 * out-of-band route to terminal — the interaction form, trigger overlap
 * policies, session stop, account cancellation, the expired-interrupt
 * reaper — left them `pending` against a dead pipeline, and nothing could
 * ever remove them: the cron sweep's predicate is `status <> 'pending'`, and
 * an interrupt carries no expiry by default, so the overdue sweep never sees
 * them either.
 *
 * The paused arm is the one that matters most. `PipelineCompletedEvent`
 * fires for `paused` too, and on a paused run the outward interrupt is the
 * resume key — reaping it would strand the run exactly the way an expired
 * one does.
 *
 * @group flowdrop
 * @group flowdrop_interrupt
 */
#[Group('flowdrop')]
#[Group('flowdrop_interrupt')]
class TerminalPipelineOutwardInterruptReapTest extends KernelTestBase {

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
   * Tests every terminal outcome reaps the outward interrupts left open.
   */
  public function testTerminalOutcomeCancelsPendingOutwardInterrupts(): void {
    foreach ([
      PipelineStatus::Completed->value,
      PipelineStatus::Failed->value,
      PipelineStatus::Cancelled->value,
    ] as $status) {
      $pipeline = $this->createPipeline($status);
      $interrupt = $this->createInterrupt($pipeline, InterruptDirection::Outward);

      $this->announce($pipeline, $status);

      $this->assertSame(
        InterruptStatus::Cancelled->value,
        $this->reloadInterrupt($interrupt)->getStatus()->value,
        sprintf('An outward interrupt survived the %s outcome.', $status),
      );
    }
  }

  /**
   * Tests a paused run keeps the outward interrupt that can resume it.
   */
  public function testPausedOutcomeLeavesTheResumeKeyAlone(): void {
    $pipeline = $this->createPipeline(PipelineStatus::Paused->value);
    $interrupt = $this->createInterrupt($pipeline, InterruptDirection::Outward);

    $this->announce($pipeline, PipelineStatus::Paused->value);

    $this->assertSame(
      InterruptStatus::Pending->value,
      $this->reloadInterrupt($interrupt)->getStatus()->value,
      'A paused run lost the outward interrupt that was its resume key.',
    );
  }

  /**
   * Tests the sub-workflow completion sentinel survives the reap.
   *
   * A PipelineCompletion sentinel carries the finished pipeline's id but is
   * owned by the parent waiting on it, and is the only thing that hands the
   * terminal outcome over. Nothing retries a pending sentinel, so reaping it
   * turns a resolver failure an operator could still fix by hand into a
   * parent that can never resume.
   */
  public function testPipelineCompletionSentinelSurvivesTheReap(): void {
    $pipeline = $this->createPipeline(PipelineStatus::Completed->value);
    $sentinel = $this->createInterrupt(
      $pipeline,
      InterruptDirection::Outward,
      InterruptType::PipelineCompletion,
    );

    $this->announce($pipeline, PipelineStatus::Completed->value);

    $this->assertSame(
      InterruptStatus::Pending->value,
      $this->reloadInterrupt($sentinel)->getStatus()->value,
      'The reaper cancelled the sentinel that carries the outcome to the parent.',
    );
  }

  /**
   * Tests an interrupt owned by another pipeline is never touched.
   */
  public function testAnotherPipelinesInterruptIsLeftAlone(): void {
    $finished = $this->createPipeline(PipelineStatus::Completed->value);
    $live = $this->createPipeline(PipelineStatus::Running->value);
    $theirs = $this->createInterrupt($live, InterruptDirection::Outward);

    $this->announce($finished, PipelineStatus::Completed->value);

    $this->assertSame(
      InterruptStatus::Pending->value,
      $this->reloadInterrupt($theirs)->getStatus()->value,
    );
  }

  /**
   * Announces a pipeline outcome the way the out-of-band routes do.
   */
  private function announce(FlowDropPipelineRuntimeInterface $pipeline, string $status): void {
    $this->container->get('event_dispatcher')->dispatch(
      new PipelineCompletedEvent(
        pipelineContext: [],
        executionId: 'reap-test-' . $pipeline->id(),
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
        'label' => 'reap_test',
        'bundle' => 'default',
        'workflow_id' => 'reap_workflow',
        'status' => $status,
        'started' => 1000,
      ]);
    $pipeline->save();
    return $pipeline;
  }

  /**
   * Creates a pending interrupt with no expiry — the default shape.
   */
  private function createInterrupt(
    FlowDropPipelineRuntimeInterface $pipeline,
    InterruptDirection $direction,
    InterruptType $type = InterruptType::SchemaForm,
  ): FlowDropInterruptInterface {
    /** @var \Drupal\flowdrop_interrupt\Entity\FlowDropInterruptInterface $interrupt */
    $interrupt = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_interrupt')
      ->create([
        'workflow_id' => 'reap_workflow',
        'node_id' => 'waiting_node',
        'type' => $type->value,
        'status' => InterruptStatus::Pending->value,
        'direction' => $direction->value,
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
