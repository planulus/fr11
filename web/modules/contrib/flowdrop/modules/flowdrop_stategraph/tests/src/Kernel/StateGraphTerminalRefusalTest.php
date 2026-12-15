<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_stategraph\Kernel;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\flowdrop_job\Constants\JobStatus;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface;
use Drupal\flowdrop_runtime\Event\JobCompletedEvent;
use Drupal\flowdrop_runtime\Event\PipelineCompletedEvent;
use Drupal\flowdrop_runtime\Exception\OrchestrationException;
use Drupal\flowdrop_runtime\Service\Runtime\PipelineCancellationAnnouncer;
use Drupal\flowdrop_stategraph\Service\StateGraphOrchestrator;

/**
 * The StateGraph engine refuses to re-enter a finished run.
 *
 * The synchronous engine already throws for a terminal pipeline (INT-11);
 * StateGraph used to run whatever was still ready, so a cancelled run that a
 * late resume reached (a resolved interrupt, a Playground reply) could be
 * driven on to completed and announced again.
 *
 * @group flowdrop_stategraph
 */
#[Group('flowdrop_stategraph')]
#[RunTestsInSeparateProcesses]
class StateGraphTerminalRefusalTest extends WorkflowExecutionTestBase {

  /**
   * Statuses announced through PipelineCompletedEvent, in order.
   *
   * @var list<string>
   */
  protected array $announced = [];

  /**
   * A cancelled run is refused and left exactly as it was.
   *
   * Covers spec-registry: INT-11 (a terminal pipeline refuses re-entry, on
   * every pipeline-backed engine).
   */
  public function testCancelledRunIsRefusedAndUntouched(): void {
    $workflow = $this->createStateGraphWorkflow('sg_terminal_refusal', [
      $this->loggerNode('first', 'one'),
      $this->loggerNode('second', 'two'),
      $this->loggerNode('third', 'three'),
    ], [
      $this->edge('first', 'trigger', 'second', 'trigger'),
      $this->edge('second', 'trigger', 'third', 'trigger'),
    ]);

    $dispatcher = $this->container->get('event_dispatcher');
    $cancelled = FALSE;
    $dispatcher->addListener(JobCompletedEvent::NAME, function (JobCompletedEvent $event) use (&$cancelled): void {
      if ($cancelled) {
        return;
      }
      $cancelled = TRUE;
      $storage = $this->container->get('entity_type.manager')->getStorage('flowdrop_pipeline');
      $copy = $storage->loadUnchanged((string) $event->getJob()->getPipelineId());
      $this->assertInstanceOf(FlowDropPipelineInterface::class, $copy);
      $copy->markAsCancelled();
      $copy->save();
      $this->container->get(PipelineCancellationAnnouncer::class)->announce($copy);
    });

    $result = $this->launchAndWait($workflow);
    $pipeline = $this->loadPipeline($result->pipelineId);
    $this->assertSame(PipelineStatus::Cancelled->value, $pipeline->getStatus(), $this->jobTrail($pipeline));
    $trail = $this->jobTrail($pipeline);

    // A late resume reaches the engine with the finished run.
    $dispatcher->addListener(PipelineCompletedEvent::NAME, function (PipelineCompletedEvent $event): void {
      $this->announced[] = $event->getStatus();
    }, -1000);
    $engine = $this->container->get('flowdrop_stategraph.orchestrator');
    $this->assertInstanceOf(StateGraphOrchestrator::class, $engine);
    try {
      $engine->executePipeline($pipeline);
      $this->fail('A terminal run must be refused.');
    }
    catch (OrchestrationException $e) {
      $this->assertStringContainsString('terminal', $e->getMessage());
    }

    $after = $this->loadPipeline($result->pipelineId);
    $this->assertSame(PipelineStatus::Cancelled->value, $after->getStatus());
    $this->assertSame($trail, $this->jobTrail($after), 'The refused run is untouched.');
    $this->assertNotSame(JobStatus::Completed->value, $this->jobStatusForNode($after, 'third'));
    $this->assertSame([], $this->announced, 'A refusal announces nothing.');
  }

}
