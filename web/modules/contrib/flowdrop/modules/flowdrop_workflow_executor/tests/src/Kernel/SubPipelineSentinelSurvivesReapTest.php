<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_workflow_executor\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\flowdrop_interrupt\Entity\FlowDropInterruptInterface;
use Drupal\flowdrop_interrupt\Enum\InterruptDirection;
use Drupal\flowdrop_interrupt\Enum\InterruptStatus;
use Drupal\flowdrop_interrupt\Enum\InterruptType;
use Drupal\flowdrop_interrupt\EventSubscriber\TerminalPipelineSignalReaper;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface;
use Drupal\flowdrop_runtime\Event\PipelineCompletedEvent;
use Drupal\flowdrop_workflow_executor\EventSubscriber\PipelineCompletionSubscriber;
use PHPUnit\Framework\Attributes\Group;

/**
 * Pins the sub-workflow handoff against the terminal interrupt reaper.
 *
 * Two subscribers act on the same `PipelineCompletedEvent` for the same
 * pipeline id, and they want opposite things from the same row:
 *
 * - {@see PipelineCompletionSubscriber} looks up the PipelineCompletion
 *   sentinel by the completing pipeline's own id and RESOLVES it, which
 *   cascades the outcome to the parent's WorkflowExecution interrupt;
 * - {@see TerminalPipelineSignalReaper} scans the same pipeline id for
 *   pending outward interrupts and CANCELS them.
 *
 * Nothing retries a pending sentinel — `recoverStuckSessions()` recovers
 * sessions, not sentinels — so a cancelled sentinel is a parent that can
 * never resume. Two independent guards keep that from happening: the
 * canceller skips `InterruptType::PipelineCompletion` outright, and the
 * reaper runs at a lower priority than the resolver. This test pins both,
 * because each alone would let a plausible refactor break sub-workflow
 * handoff with a green suite.
 *
 * @group flowdrop
 * @group flowdrop_workflow_executor
 */
#[Group('flowdrop')]
#[Group('flowdrop_workflow_executor')]
class SubPipelineSentinelSurvivesReapTest extends KernelTestBase {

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
    'flowdrop_workflow_executor',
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
   * Tests the completing sub-pipeline hands its outcome to the parent.
   */
  public function testSentinelResolvesAndCascadesInsteadOfBeingReaped(): void {
    $parent = $this->createPipeline(PipelineStatus::Paused->value);
    $sub = $this->createPipeline(PipelineStatus::Completed->value);

    $sentinel = $this->createInterrupt(
      (string) $sub->id(),
      InterruptType::PipelineCompletion,
    );
    $parentInterrupt = $this->createInterrupt(
      (string) $parent->id(),
      InterruptType::WorkflowExecution,
    );
    $parentInterrupt->setLinkedInterruptId((string) ($sentinel->uuid() ?? ''));
    $parentInterrupt->save();

    $this->announceCompletion($sub);

    $this->assertSame(
      InterruptStatus::Resolved->value,
      $this->reload($sentinel)->getStatus()->value,
      'The sentinel did not resolve — the reaper or an ordering change took it.',
    );
    $this->assertSame(
      InterruptStatus::Resolved->value,
      $this->reload($parentInterrupt)->getStatus()->value,
      'The parent never received the sub-workflow outcome.',
    );
  }

  /**
   * Tests the reaper is ordered after the sentinel resolver.
   *
   * The skip in OutwardInterruptCanceller already protects the sentinel;
   * this asserts the second, independent guard, so that removing either one
   * fails a test rather than passing silently.
   */
  public function testReaperRunsAfterTheSentinelResolver(): void {
    $this->assertLessThan(
      $this->priorityOf(PipelineCompletionSubscriber::getSubscribedEvents()),
      $this->priorityOf(TerminalPipelineSignalReaper::getSubscribedEvents()),
      'The reaper no longer runs after PipelineCompletionSubscriber.',
    );
  }

  /**
   * Extracts the PipelineCompletedEvent priority from a subscription array.
   *
   * @param array<string, mixed> $subscriptions
   *   The return value of a subscriber's getSubscribedEvents().
   */
  private function priorityOf(array $subscriptions): int {
    $subscription = $subscriptions[PipelineCompletedEvent::NAME] ?? NULL;
    $this->assertNotNull($subscription, 'Subscriber no longer listens to the completion event.');
    // Drupal accepts 'method', ['method', $priority] and a list of either.
    if (is_string($subscription)) {
      return 0;
    }
    $this->assertIsArray($subscription);
    if (isset($subscription[0]) && is_array($subscription[0])) {
      $subscription = $subscription[0];
    }
    $priority = $subscription[1] ?? 0;
    $this->assertIsInt($priority);
    return $priority;
  }

  /**
   * Announces the sub-pipeline's completion the way the orchestrators do.
   *
   * Both ids carry the pipeline entity id, which is what makes the two
   * subscribers collide on the same row in production.
   */
  private function announceCompletion(FlowDropPipelineRuntimeInterface $pipeline): void {
    $pipelineId = (string) $pipeline->id();
    $this->container->get('event_dispatcher')->dispatch(
      new PipelineCompletedEvent(
        pipelineContext: [],
        executionId: $pipelineId,
        status: PipelineStatus::Completed->value,
        executionTimeUs: 0,
        pipelineId: $pipelineId,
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
        'label' => 'sentinel_test',
        'bundle' => 'default',
        'workflow_id' => 'sentinel_workflow',
        'status' => $status,
        'started' => 1000,
      ]);
    $pipeline->save();
    return $pipeline;
  }

  /**
   * Creates a pending outward interrupt against a pipeline.
   */
  private function createInterrupt(string $pipelineId, InterruptType $type): FlowDropInterruptInterface {
    /** @var \Drupal\flowdrop_interrupt\Entity\FlowDropInterruptInterface $interrupt */
    $interrupt = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_interrupt')
      ->create([
        'workflow_id' => 'sentinel_workflow',
        'node_id' => 'workflow.1',
        'type' => $type->value,
        'status' => InterruptStatus::Pending->value,
        'direction' => InterruptDirection::Outward->value,
        'message' => 'Awaiting sub-workflow completion',
      ]);
    $interrupt->setPipelineId($pipelineId);
    $interrupt->save();
    return $interrupt;
  }

  /**
   * Reloads an interrupt fresh from storage.
   */
  private function reload(FlowDropInterruptInterface $interrupt): FlowDropInterruptInterface {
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
