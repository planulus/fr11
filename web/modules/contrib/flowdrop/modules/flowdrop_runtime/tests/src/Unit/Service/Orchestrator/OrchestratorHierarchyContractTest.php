<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Unit\Service\Orchestrator;

use Drupal\flowdrop_orchestration\Service\Orchestrator\OrchestratorInterface;
use Drupal\flowdrop_runtime\Service\Orchestrator\AbstractOrchestratorBase;
use Drupal\flowdrop_runtime\Service\Orchestrator\AbstractOrchestratorCore;
use Drupal\flowdrop_runtime\Service\Orchestrator\AsynchronousOrchestrator;
use Drupal\flowdrop_runtime\Service\Orchestrator\PipelineAwareOrchestratorInterface;
use Drupal\flowdrop_runtime\Service\Orchestrator\SynchronousOrchestrator;
use Drupal\flowdrop_runtime\Service\Orchestrator\SynchronousPipelineOrchestrator;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * The strategies share one hierarchy, and that is structural, not incidental.
 *
 * A workflow must mean the same thing on every engine, which is only
 * achievable if the shared behaviour lives in one place. The shape is:
 *
 * - `AbstractOrchestratorCore` — job-free foundation: bundle-aware pipeline
 *   storage resolution, pipeline creation, interrupt handling, and the
 *   error-edge payload shape. EVERY strategy extends it, direct sync
 *   included; that is what stops direct sync from growing its own dialect.
 * - `AbstractOrchestratorBase` — the job spine on top: executeJob, retries,
 *   error routing, stop handling, signal polling, JobCompletedEvent,
 *   snapshots. Only the job/pipeline strategies extend it.
 *
 * Re-implementing any of those in a leaf class is the regression this test
 * exists to catch, so the shared members are asserted to be *inherited*
 * rather than merely callable.
 *
 * @group flowdrop_runtime
 */
#[Group('flowdrop_runtime')]
#[CoversClass(AbstractOrchestratorCore::class)]
class OrchestratorHierarchyContractTest extends UnitTestCase {

  /**
   * The stategraph strategy, named by string to avoid an upward dependency.
   */
  private const STATEGRAPH = 'Drupal\flowdrop_stategraph\Service\StateGraphOrchestrator';

  /**
   * Every strategy extends the job-free core.
   *
   * Covers spec-registry: ORC-6 (common contract in a shared hierarchy —
   * every strategy including direct sync extends AbstractOrchestratorCore).
   */
  public function testEveryStrategyExtendsTheCore(): void {
    $strategies = [
      SynchronousOrchestrator::class,
      SynchronousPipelineOrchestrator::class,
      AsynchronousOrchestrator::class,
      self::STATEGRAPH,
    ];

    foreach ($strategies as $strategy) {
      $this->assertTrue(
        class_exists($strategy),
        "The {$strategy} strategy exists.",
      );
      $this->assertTrue(
        is_subclass_of($strategy, AbstractOrchestratorCore::class),
        "{$strategy} extends the shared job-free core.",
      );
      $this->assertTrue(
        is_subclass_of($strategy, OrchestratorInterface::class),
        "{$strategy} is an orchestrator.",
      );
      $this->assertTrue(
        is_subclass_of($strategy, PipelineAwareOrchestratorInterface::class),
        "{$strategy} declares its preferred pipeline bundle.",
      );
    }
  }

  /**
   * The job strategies additionally share the job spine.
   *
   * Covers spec-registry: ORC-6 (the job strategies share
   * AbstractOrchestratorBase; direct sync deliberately does not, because it
   * never creates job entities).
   */
  public function testJobStrategiesShareTheJobSpine(): void {
    foreach ([
      SynchronousPipelineOrchestrator::class,
      AsynchronousOrchestrator::class,
      self::STATEGRAPH,
    ] as $strategy) {
      $this->assertTrue(
        is_subclass_of($strategy, AbstractOrchestratorBase::class),
        "{$strategy} shares the job execution spine.",
      );
    }

    // Direct sync stays job-free: it extends the core *directly*, so it never
    // inherits the job spine.
    $parent = (new \ReflectionClass(SynchronousOrchestrator::class))->getParentClass();
    $this->assertNotFalse($parent);
    $this->assertSame(AbstractOrchestratorCore::class, $parent->getName());
  }

  /**
   * The core's shared members are inherited, never re-implemented.
   *
   * Covers spec-registry: ORC-6 (pipeline storage resolution, pipeline
   * creation, interrupt handling and the error-edge payload shape come from
   * the core for every strategy).
   */
  public function testCoreMembersAreInheritedNotRedeclared(): void {
    $shared = [
      'getPipelineStorage',
      'createPipelineFromWorkflow',
      'handleInterruptException',
      'buildErrorEdgePayload',
    ];

    foreach ([
      SynchronousOrchestrator::class,
      SynchronousPipelineOrchestrator::class,
      AsynchronousOrchestrator::class,
      self::STATEGRAPH,
    ] as $strategy) {
      foreach ($shared as $member) {
        $method = new \ReflectionMethod($strategy, $member);
        $this->assertNotSame(
          $strategy,
          $method->getDeclaringClass()->getName(),
          "{$strategy} inherits {$member}() instead of re-implementing it.",
        );
      }
    }
  }

  /**
   * The job spine's shared members are inherited by the job strategies.
   *
   * Covers spec-registry: ORC-6 (NodeRuntimeService execution, retry, error
   * routing, signal polling, JobCompletedEvent and snapshots are shared by
   * the job strategies rather than reimplemented per engine).
   */
  public function testJobSpineMembersAreInheritedNotRedeclared(): void {
    $shared = [
      'executeJob',
      'executeNodeWithRetry',
      'routeNodeError',
      'pollPipelineSignal',
      'dispatchJobCompleted',
      'generateSnapshotFromPipeline',
      'markRemainingJobsAsSkipped',
      'hasUnhandledFailedJobs',
    ];

    foreach ([
      SynchronousPipelineOrchestrator::class,
      AsynchronousOrchestrator::class,
      self::STATEGRAPH,
    ] as $strategy) {
      foreach ($shared as $member) {
        $method = new \ReflectionMethod($strategy, $member);
        $this->assertNotSame(
          $strategy,
          $method->getDeclaringClass()->getName(),
          "{$strategy} inherits {$member}() instead of re-implementing it.",
        );
      }
    }
  }

}
