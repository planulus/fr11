<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Kernel\Conformance;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\flowdrop_orchestration\DTO\Orchestrator\OrchestrationRequest;
use Drupal\flowdrop_orchestration\DTO\Snapshot\NodeSnapshot;
use Drupal\flowdrop_runtime\Constants\ExecutionStatus;
use Drupal\flowdrop_runtime\Event\NodeSkippedEvent;
use Drupal\flowdrop_runtime\Event\WorkflowCompletedEvent;
use Drupal\flowdrop_runtime\Entity\FlowDropWorkflowSnapshotInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Replays topology-when-missing-skip.yml through the direct sync engine.
 *
 * The conformance harness launches through the workflow launcher, which runs
 * a `synchronous` workflow on the pipeline engine, so the direct
 * SynchronousOrchestrator (the trigger, presave and session doors) never sees
 * a fixture. This runs the same fixture through it, with the launch input
 * already resolved to node-keyed initial data as the launcher would, and
 * pins what the job engines' fixture run cannot see: the announcements and
 * the snapshot.
 *
 * Covers spec-registry: CFG-21, BR-7
 *
 * @group flowdrop_runtime
 */
#[Group('flowdrop_runtime')]
#[RunTestsInSeparateProcesses]
class WhenMissingSkipDirectSyncTest extends ConformanceTestBase {

  /**
   * The shared fixture.
   */
  private const FIXTURE = 'topology-when-missing-skip.yml';

  /**
   * {@inheritdoc}
   */
  protected static function fixtureDirectories(): array {
    return [dirname(__DIR__, 3) . '/fixtures/conformance'];
  }

  /**
   * {@inheritdoc}
   *
   * Only the shared fixture: the full set already runs elsewhere.
   */
  public static function conformanceFixtureProvider(): \Generator {
    foreach (parent::conformanceFixtureProvider() as $name => $case) {
      if ($name === self::FIXTURE) {
        yield $name => $case;
      }
    }
  }

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    $container->getDefinition('flowdrop_runtime.real_time_manager')
      ->setClass(RecordingRealTimeManager::class);
  }

  /**
   * The direct sync engine skips, announces and records as BR-7 does.
   */
  public function testDirectSyncSkipsUnfiredNodeAndItsReader(): void {
    $fixture = ConformanceFixture::fromFile(dirname(__DIR__, 3) . '/fixtures/conformance/' . self::FIXTURE);
    $this->registerFixtureNodeTypes($fixture);
    $workflow = $this->createWorkflow(
      $fixture->workflowId(),
      $this->buildNodes($fixture),
      $this->buildEdges($fixture),
      static::orchestratorSettings(),
    );

    RecordingRealTimeManager::reset();
    /** @var list<\Drupal\flowdrop_runtime\Event\NodeSkippedEvent> $skipEvents */
    $skipEvents = [];
    $completed = NULL;
    $dispatcher = $this->container->get('event_dispatcher');
    $dispatcher->addListener(NodeSkippedEvent::NAME, static function (NodeSkippedEvent $event) use (&$skipEvents): void {
      $skipEvents[] = $event;
    });
    $dispatcher->addListener(WorkflowCompletedEvent::NAME, static function (WorkflowCompletedEvent $event) use (&$completed): void {
      $completed = $event;
    });

    $request = new OrchestrationRequest(
      workflowId: (string) $workflow->id(),
      pipelineId: 'pipeline_when_missing_skip',
      workflow: [
        'id' => $workflow->id(),
        'label' => $workflow->getLabel(),
        'nodes' => $workflow->getNodes(),
        'edges' => $workflow->getEdges(),
        'metadata' => $workflow->getMetadata(),
      ],
      // What the launcher makes of the fixture's `payload` input (MAN-11).
      initialData: ['fired' => ['event' => ['ref' => 'node/42']]],
      options: [],
    );
    $response = $this->container->get('flowdrop_runtime.synchronous_orchestrator')->orchestrate($request);

    $this->assertSame('completed', $response->getStatus());
    $skipped = $response->getMetadata()['skipped_node_ids'] ?? NULL;
    $this->assertIsArray($skipped);
    $this->assertEqualsCanonicalizing(['unfired', 'after_unfired'], $skipped);

    $this->assertInstanceOf(WorkflowCompletedEvent::class, $completed);
    $this->assertEqualsCanonicalizing(['fired', 'after_fired', 'standalone'], array_keys($completed->results));

    // One NodeSkippedEvent per skipped node, BR-7's reason on each.
    $this->assertCount(2, $skipEvents);
    foreach ($skipEvents as $event) {
      $this->assertSame('branch_not_active', $event->reason);
    }

    // One real-time SKIPPED per skipped node; the CFG-21 skip carries its
    // cause beside BR-7's reason, the swept reader does not.
    $skippedUpdates = RecordingRealTimeManager::updatesWithStatus(ExecutionStatus::SKIPPED);
    $this->assertEqualsCanonicalizing(['unfired', 'after_unfired'], array_keys($skippedUpdates));
    $this->assertCount(1, $skippedUpdates['unfired']);
    $this->assertCount(1, $skippedUpdates['after_unfired']);
    $this->assertSame('branch_not_active', $skippedUpdates['unfired'][0]['reason'] ?? NULL);
    $this->assertSame('input_missing', $skippedUpdates['unfired'][0]['skip_cause'] ?? NULL);
    $this->assertSame('event', $skippedUpdates['unfired'][0]['skip_parameter'] ?? NULL);
    $this->assertSame('branch_not_active', $skippedUpdates['after_unfired'][0]['reason'] ?? NULL);
    $this->assertArrayNotHasKey('skip_cause', $skippedUpdates['after_unfired'][0]);

    // The snapshot: both skipped with BR-7's reason, the finer cause only on
    // the node that had nothing to resolve.
    $snapshot = $completed->snapshot;
    $this->assertNotNull($snapshot);
    $unfired = $snapshot->nodeStates['unfired'] ?? NULL;
    $this->assertInstanceOf(NodeSnapshot::class, $unfired);
    $this->assertSame(NodeSnapshot::STATUS_SKIPPED, $unfired->status);
    $this->assertSame('branch_not_active', $unfired->metadata['skip_reason'] ?? NULL);
    $this->assertSame('input_missing', $unfired->metadata['skip_cause'] ?? NULL);
    $this->assertSame('event', $unfired->metadata['skip_parameter'] ?? NULL);
    $reader = $snapshot->nodeStates['after_unfired'] ?? NULL;
    $this->assertInstanceOf(NodeSnapshot::class, $reader);
    $this->assertSame(NodeSnapshot::STATUS_SKIPPED, $reader->status);
    $this->assertArrayNotHasKey('skip_cause', $reader->metadata);
  }

  /**
   * A job engine announces the skip once and records it on the snapshot.
   *
   * The reader the sweep skips is not announced: the job engines' sweep never
   * announced its skips, and this does not change that.
   */
  public function testPipelineEngineAnnouncesTheSkipOnce(): void {
    $fixture = ConformanceFixture::fromFile(dirname(__DIR__, 3) . '/fixtures/conformance/' . self::FIXTURE);
    $this->registerFixtureNodeTypes($fixture);
    $workflow = $this->createWorkflow(
      $fixture->workflowId(),
      $this->buildNodes($fixture),
      $this->buildEdges($fixture),
      static::orchestratorSettings(),
    );
    $this->applyExposureEntries($fixture, $workflow);

    RecordingRealTimeManager::reset();
    $skipEvents = [];
    $this->container->get('event_dispatcher')->addListener(NodeSkippedEvent::NAME, static function (NodeSkippedEvent $event) use (&$skipEvents): void {
      $skipEvents[] = $event->nodeData['id'] ?? NULL;
    });

    $result = $this->launchAndWait($workflow, $fixture->initialData());
    $this->assertSame('completed', $result->status);

    $this->assertSame(['unfired'], $skipEvents);
    $skippedUpdates = RecordingRealTimeManager::updatesWithStatus(ExecutionStatus::SKIPPED);
    $this->assertSame(['unfired'], array_keys($skippedUpdates));
    $this->assertCount(1, $skippedUpdates['unfired']);
    $this->assertSame('branch_not_active', $skippedUpdates['unfired'][0]['reason'] ?? NULL);
    $this->assertSame('input_missing', $skippedUpdates['unfired'][0]['skip_cause'] ?? NULL);

    $snapshotId = $this->loadPipeline($result->pipelineId)->getSnapshotId();
    $this->assertNotNull($snapshotId, 'The run links its snapshot.');
    $snapshotEntity = $this->container->get('entity_type.manager')->getStorage('flowdrop_workflow_snapshot')->load($snapshotId);
    $this->assertInstanceOf(FlowDropWorkflowSnapshotInterface::class, $snapshotEntity);
    $unfired = $snapshotEntity->getNodeStates()['unfired'] ?? NULL;
    $this->assertIsArray($unfired);
    $this->assertSame(NodeSnapshot::STATUS_SKIPPED, $unfired['status'] ?? NULL);
    $metadata = $unfired['metadata'] ?? NULL;
    $this->assertIsArray($metadata);
    $this->assertSame('branch_not_active', $metadata['skip_reason'] ?? NULL);
    $this->assertSame('input_missing', $metadata['skip_cause'] ?? NULL);
    $this->assertSame('event', $metadata['skip_parameter'] ?? NULL);
  }

}
