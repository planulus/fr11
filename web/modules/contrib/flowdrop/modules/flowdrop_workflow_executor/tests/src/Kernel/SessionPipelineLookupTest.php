<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_workflow_executor\Kernel;

use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\flowdrop_pipeline\Constants\PipelineStatus;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineInterface;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface;
use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use Drupal\flowdrop_session\Room\RoomRepositoryInterface;
use Drupal\flowdrop_session\Room\RoomSpec;
use Drupal\flowdrop_workflow_executor\Service\WorkflowExecutionService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * A session's latest pipeline is found by the typed session_id column.
 *
 * It used to be a LIKE probe on the serialized execution context, which
 * matched any pipeline whose JSON happened to contain the session id under
 * `session_id`, typed column or not.
 *
 * @group flowdrop_workflow_executor
 */
#[Group('flowdrop_workflow_executor')]
#[RunTestsInSeparateProcesses]
#[CoversClass(WorkflowExecutionService::class)]
class SessionPipelineLookupTest extends WorkflowExecutionTestBase {

  /**
   * The newest pipeline with the column wins; a context-only match does not.
   */
  public function testLookupReadsTheTypedColumn(): void {
    $workflow = $this->createWorkflow('pipeline_lookup', [], []);
    $repository = $this->container->get(RoomRepositoryInterface::class);
    $room = $repository->create(RoomSpec::forWorkflow($workflow));
    $other = $repository->create(RoomSpec::forWorkflow($workflow));

    $older = $this->createPipeline($workflow->id(), (string) $room->id(), []);
    $newer = $this->createPipeline($workflow->id(), (string) $room->id(), ['session' => ['session_id' => (string) $room->id()]]);
    // Newest of all, and its context names the room, but it belongs to
    // another session by its column: the probe used to pick this one.
    $this->createPipeline($workflow->id(), (string) $other->id(), ['session' => ['session_id' => (string) $room->id()]]);

    $this->assertSame((string) $newer->id(), (string) $this->find($room)?->id());
    $this->assertNotSame((string) $older->id(), (string) $this->find($room)?->id());

    $empty = $repository->create(RoomSpec::forWorkflow($workflow));
    $this->assertNull($this->find($empty));
  }

  /**
   * Calls the protected lookup.
   */
  private function find(FlowDropSessionInterface $session): ?FlowDropPipelineInterface {
    $service = $this->container->get('flowdrop_workflow_executor.service');
    $this->assertInstanceOf(WorkflowExecutionService::class, $service);
    $result = (new \ReflectionMethod(WorkflowExecutionService::class, 'findPipelineForSession'))->invoke($service, $session);
    $this->assertTrue($result === NULL || $result instanceof FlowDropPipelineInterface);
    return $result;
  }

  /**
   * Creates a pipeline in a session.
   *
   * @param string|int|null $workflowId
   *   The workflow id.
   * @param string $sessionId
   *   The session the typed column names.
   * @param array<string, mixed> $context
   *   The execution context.
   */
  private function createPipeline(string|int|null $workflowId, string $sessionId, array $context): FlowDropPipelineInterface {
    $pipeline = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_pipeline')
      ->create([
        'label' => 'Lookup pipeline',
        'bundle' => 'default',
        'workflow_id' => $workflowId,
        'status' => PipelineStatus::Completed->value,
        'session_id' => $sessionId,
      ]);
    $this->assertInstanceOf(FlowDropPipelineInterface::class, $pipeline);
    $this->assertInstanceOf(FlowDropPipelineRuntimeInterface::class, $pipeline);
    if ($context !== []) {
      $pipeline->setExecutionContext($context);
    }
    $pipeline->save();
    return $pipeline;
  }

}
