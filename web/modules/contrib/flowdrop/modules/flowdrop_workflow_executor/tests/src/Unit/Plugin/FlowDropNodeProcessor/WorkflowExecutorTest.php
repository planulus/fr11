<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_workflow_executor\Unit\Plugin\FlowDropNodeProcessor;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Tests\flowdrop\Traits\FlowDropArrayAssertionsTrait;
use Drupal\flowdrop\DTO\ParameterBag;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use Drupal\flowdrop_workflow_executor\DTO\WorkflowExecutionResult;
use Drupal\flowdrop_workflow_executor\Enum\WorkflowExecutionMode;
use Drupal\flowdrop_workflow_executor\Enum\WorkflowExecutionStatus;
use Drupal\flowdrop_workflow_executor\Plugin\FlowDropNodeProcessor\WorkflowExecutor;
use Drupal\flowdrop_workflow_executor\Service\WorkflowExecutionServiceInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Tests the WorkflowExecutor node processor.
 *
 * WorkflowExecutor is the nested-workflow-execution entry point: it loads the
 * referenced `flowdrop_workflow` entity, forwards a parent-context (for
 * recursion tracking) through `__session_metadata`, and delegates the actual
 * execution to WorkflowExecutionServiceInterface — these tests mock that
 * boundary rather than exercising real nested execution, since the service
 * itself (and the orchestrator underneath it) already carries its own Kernel
 * coverage. A missing/wrong-type workflow entity degrades in-band to a
 * `success: FALSE` result rather than throwing, so there is no RuntimeException
 * path inside process() itself for that case. process() throws on exactly one
 * input: an unrecognised `execution_mode`, which it rejects with a
 * \RuntimeException so the node takes its error edge. A \RuntimeException
 * raised by the injected service is likewise not caught here — it is left to
 * propagate to NodeRuntimeService, which is what converts it to an error
 * Output per spec-registry ERR-1.
 *
 * @group flowdrop_workflow_executor
 */
#[Group('flowdrop_workflow_executor')]
#[CoversClass(WorkflowExecutor::class)]
class WorkflowExecutorTest extends TestCase {

  use FlowDropArrayAssertionsTrait;

  /**
   * Builds a WorkflowExecutor with mocked collaborators.
   *
   * @param \Drupal\flowdrop_workflow\WorkflowDefinitionInterface|null $workflow
   *   The workflow entity `getStorage('flowdrop_workflow')->load()` returns,
   *   or NULL to simulate "not found".
   *
   * @return array{0: WorkflowExecutor, 1: \Drupal\flowdrop_workflow_executor\Service\WorkflowExecutionServiceInterface&\PHPUnit\Framework\MockObject\MockObject, 2: \Drupal\Core\Entity\EntityTypeManagerInterface&\PHPUnit\Framework\MockObject\MockObject}
   *   The processor plus its execution service and entity type manager mocks.
   */
  private function createProcessor(?WorkflowDefinitionInterface $workflow = NULL): array {
    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method("load")->willReturn($workflow);
    $storage->method("loadMultiple")->willReturn($workflow === NULL ? [] : ["wf1" => $workflow]);

    $entityTypeManager = $this->createMock(EntityTypeManagerInterface::class);
    $entityTypeManager->method("getStorage")->with("flowdrop_workflow")->willReturn($storage);

    $service = $this->createMock(WorkflowExecutionServiceInterface::class);

    $processor = new WorkflowExecutor([], "workflow_executor", ["id" => "workflow_executor"], $entityTypeManager, $service);

    return [$processor, $service, $entityTypeManager];
  }

  /**
   * Builds a workflow entity mock with the given id/label.
   */
  private function createWorkflow(string $id = "wf1", string $label = "My Workflow"): WorkflowDefinitionInterface&MockObject {
    $workflow = $this->createMock(WorkflowDefinitionInterface::class);
    $workflow->method("id")->willReturn($id);
    $workflow->method("label")->willReturn($label);
    return $workflow;
  }

  /**
   * Tests a successful synchronous execution round-trips the DTO shape.
   */
  public function testSuccessfulExecutionReturnsResultArray(): void {
    $workflow = $this->createWorkflow();
    [$processor, $service] = $this->createProcessor($workflow);

    $result = WorkflowExecutionResult::success("session-1", ["out" => 1], 120, "job-1", "pipeline-1");
    $service->expects($this->once())
      ->method("execute")
      ->with(
        $workflow,
        ["input_data" => "value"],
        WorkflowExecutionMode::Job,
        300,
        2000,
        [],
      )
      ->willReturn($result);

    $output = $processor->process(new ParameterBag([
      "workflow_id" => "wf1",
      "input_data" => ["input_data" => "value"],
    ]));

    $this->assertTrue($output["success"]);
    $this->assertSame(WorkflowExecutionStatus::Completed->value, $output["status"]);
    $this->assertSame("session-1", $output["session_id"]);
    $this->assertSame("job-1", $output["job_id"]);
    $this->assertSame(["out" => 1], $output["outputs"]);
    $this->assertSame("", $output["error_message"]);
    $this->assertSame(120, $output["execution_time_ms"]);
  }

  /**
   * Tests input_data keys are normalised to strings before forwarding.
   */
  public function testInputDataKeysAreCastToStrings(): void {
    $workflow = $this->createWorkflow();
    [$processor, $service] = $this->createProcessor($workflow);

    $service->expects($this->once())
      ->method("execute")
      ->with($workflow, ["0" => "first", "name" => "value"])
      ->willReturn(WorkflowExecutionResult::success("s"));

    $processor->process(new ParameterBag([
      "workflow_id" => "wf1",
      "input_data" => [0 => "first", "name" => "value"],
    ]));
  }

  /**
   * Tests a missing workflow degrades in-band, without invoking the service.
   */
  public function testWorkflowNotFoundReturnsFailureWithoutCallingService(): void {
    [$processor, $service] = $this->createProcessor(NULL);
    $service->expects($this->never())->method("execute");

    $result = $processor->process(new ParameterBag(["workflow_id" => "missing"]));

    $this->assertFalse($result["success"]);
    $this->assertSame(WorkflowExecutionStatus::Failed->value, $result["status"]);
    $errorMessage = $result["error_message"];
    $this->assertIsString($errorMessage);
    $this->assertStringContainsString("missing", $errorMessage);
    $this->assertSame("", $result["session_id"]);
    $this->assertSame("", $result["job_id"]);
    $this->assertSame([], $result["outputs"]);
    $this->assertSame(0, $result["execution_time_ms"]);
  }

  /**
   * Tests the parent context is extracted from `__session_metadata`.
   */
  public function testParentContextExtractedFromSessionMetadata(): void {
    $workflow = $this->createWorkflow();
    [$processor, $service] = $this->createProcessor($workflow);

    $service->expects($this->once())
      ->method("execute")
      ->with(
        $workflow,
        [],
        WorkflowExecutionMode::Job,
        300,
        2000,
        ["depth" => 2, "root_session" => "abc"],
      )
      ->willReturn(WorkflowExecutionResult::success("s"));

    $processor->process(new ParameterBag([
      "workflow_id" => "wf1",
      "__session_metadata" => [
        "workflow_executor_parent_context" => [
          "depth" => 2,
          "root_session" => "abc",
        ],
      ],
    ]));
  }

  /**
   * Tests a non-array parent context degrades to an empty array.
   */
  public function testNonArrayParentContextDegradesToEmptyArray(): void {
    $workflow = $this->createWorkflow();
    [$processor, $service] = $this->createProcessor($workflow);

    $service->expects($this->once())
      ->method("execute")
      ->with($workflow, [], WorkflowExecutionMode::Job, 300, 2000, [])
      ->willReturn(WorkflowExecutionResult::success("s"));

    $processor->process(new ParameterBag([
      "workflow_id" => "wf1",
      "__session_metadata" => [
        "workflow_executor_parent_context" => "not-an-array",
      ],
    ]));
  }

  /**
   * Tests execution_mode/timeout/poll_interval_ms forward the async mode.
   */
  public function testAsyncModeAndCustomTimingForwarded(): void {
    $workflow = $this->createWorkflow();
    [$processor, $service] = $this->createProcessor($workflow);

    $service->expects($this->once())
      ->method("execute")
      ->with(
        $workflow,
        [],
        WorkflowExecutionMode::JobAsync,
        45,
        500,
        [],
      )
      ->willReturn(WorkflowExecutionResult::pending("session-async"));

    $result = $processor->process(new ParameterBag([
      "workflow_id" => "wf1",
      "execution_mode" => "job_async",
      "timeout" => 45,
      "poll_interval_ms" => 500,
    ]));

    $this->assertSame(WorkflowExecutionStatus::Pending->value, $result["status"]);
    $this->assertSame("session-async", $result["session_id"]);
  }

  /**
   * Tests fire-and-forget mode is accepted and forwarded.
   */
  public function testFireAndForgetModeForwarded(): void {
    $workflow = $this->createWorkflow();
    [$processor, $service] = $this->createProcessor($workflow);

    $service->expects($this->once())
      ->method("execute")
      ->with($workflow, [], WorkflowExecutionMode::JobFireForget, 300, 2000, [])
      ->willReturn(WorkflowExecutionResult::running("session-ff"));

    $result = $processor->process(new ParameterBag([
      "workflow_id" => "wf1",
      "execution_mode" => "job_fire_forget",
    ]));

    $this->assertSame(WorkflowExecutionStatus::Running->value, $result["status"]);
  }

  /**
   * Tests an unknown execution_mode takes the error edge, not down the run.
   *
   * `WorkflowExecutionMode::from()` is a native backed-enum lookup and throws
   * \ValueError for an unknown case. Because NodeRuntimeService only catches
   * \RuntimeException around process() (spec-registry ERR-1), that was never
   * converted to an error-edge Output — it propagated as an uncaught fatal
   * and failed the whole run (ERR-3) for a mistyped config string. process()
   * now resolves the mode with tryFrom() and rejects an unknown one with the
   * \RuntimeException the error-edge channel routes on.
   *
   * Note this deliberately does NOT mirror the sibling `WorkflowNode`, which
   * falls back to the synchronous default for an unknown mode: the mode
   * decides whether the caller waits for a result, so a silent fallback runs
   * the workflow in a mode the author did not ask for.
   *
   * spec-registry: ERR-1
   */
  public function testUnknownExecutionModeThrowsRuntimeException(): void {
    $workflow = $this->createWorkflow();
    [$processor] = $this->createProcessor($workflow);

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessageMatches('/not_a_real_mode/');

    $processor->process(new ParameterBag([
      "workflow_id" => "wf1",
      "execution_mode" => "not_a_real_mode",
    ]));
  }

  /**
   * Tests a \RuntimeException from the execution service is not swallowed.
   *
   * Covers spec-registry: ERR-1 (RuntimeException from a processor is
   * caught by NodeRuntimeService and converted to an error-status Output —
   * a contract that only holds if the processor itself does not catch it
   * first, which this test confirms for WorkflowExecutor).
   */
  public function testRuntimeExceptionFromServicePropagates(): void {
    $workflow = $this->createWorkflow();
    [$processor, $service] = $this->createProcessor($workflow);

    $service->method("execute")->willThrowException(new \RuntimeException("nested execution failed"));

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage("nested execution failed");

    $processor->process(new ParameterBag(["workflow_id" => "wf1"]));
  }

  /**
   * Tests getConfigEdit() returns the workflow-editor external link.
   */
  public function testGetConfigEdit(): void {
    [$processor] = $this->createProcessor();

    $configEdit = $processor->getConfigEdit();

    $this->assertTrue($configEdit->hasExternalEditLink());
    $link = $configEdit->externalEditLink;
    $this->assertNotNull($link);
    $this->assertSame("/admin/flowdrop/workflows/{workflow_id}/editor", $link->url);
    $this->assertSame(["workflow_id" => "config.workflow_id"], $link->parameterMapping);
    $this->assertTrue($link->openInNewTab);
  }

  /**
   * Tests getParameterSchema() lists loadable workflows as oneOf options.
   */
  public function testGetParameterSchemaListsWorkflowOptions(): void {
    $workflow = $this->createWorkflow("wf1", "My Workflow");
    [$processor] = $this->createProcessor($workflow);

    $schema = $processor->getParameterSchema();

    $this->assertSame("object", $this->assertArrayPath($schema, "type"));
    $this->assertSame(["workflow_id"], $this->assertArrayPath($schema, "required"));
    $oneOf = $this->assertArrayPathList($schema, "properties.workflow_id.oneOf");
    $this->assertSame([["const" => "wf1", "title" => "My Workflow"]], $oneOf);
    $properties = $this->assertArrayPathArray($schema, "properties");
    $this->assertArrayHasKey("input_data", $properties);
    $this->assertArrayHasKey("execution_mode", $properties);
    $this->assertArrayHasKey("timeout", $properties);
    $this->assertArrayHasKey("poll_interval_ms", $properties);
    $this->assertSame("job", $this->assertArrayPath($schema, "properties.execution_mode.default"));
  }

  /**
   * Tests getParameterSchema() falls back when loadMultiple() throws.
   */
  public function testGetParameterSchemaFallsBackOnLoadMultipleFailure(): void {
    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method("loadMultiple")->willThrowException(new \RuntimeException("storage unavailable"));

    $entityTypeManager = $this->createMock(EntityTypeManagerInterface::class);
    $entityTypeManager->method("getStorage")->with("flowdrop_workflow")->willReturn($storage);

    $service = $this->createMock(WorkflowExecutionServiceInterface::class);
    $processor = new WorkflowExecutor([], "workflow_executor", ["id" => "workflow_executor"], $entityTypeManager, $service);

    $schema = $processor->getParameterSchema();

    $this->assertSame([], $this->assertArrayPath($schema, "properties.workflow_id.oneOf"));
  }

  /**
   * Tests a workflow with no label falls back to its id for the option.
   */
  public function testGetParameterSchemaFallsBackToIdWhenLabelIsNull(): void {
    $workflow = $this->createMock(WorkflowDefinitionInterface::class);
    $workflow->method("id")->willReturn("wf-no-label");
    $workflow->method("label")->willReturn(NULL);
    [$processor] = $this->createProcessor($workflow);

    $schema = $processor->getParameterSchema();
    $oneOf = $this->assertArrayPathList($schema, "properties.workflow_id.oneOf");

    $this->assertSame([["const" => "wf-no-label", "title" => "wf-no-label"]], $oneOf);
  }

  /**
   * Tests getOutputSchema() shape.
   */
  public function testGetOutputSchema(): void {
    [$processor] = $this->createProcessor();

    $schema = $processor->getOutputSchema();

    $this->assertSame("object", $this->assertArrayPath($schema, "type"));
    $properties = $this->assertArrayPathArray($schema, "properties");
    foreach (["success", "status", "session_id", "job_id", "outputs", "error_message", "execution_time_ms"] as $key) {
      $this->assertArrayHasKey($key, $properties);
    }
    $statusEnum = $this->assertArrayPath($schema, "properties.status.enum");
    $this->assertIsArray($statusEnum);
    $this->assertContains(WorkflowExecutionStatus::Completed->value, $statusEnum);
    $this->assertContains(WorkflowExecutionStatus::Timeout->value, $statusEnum);
  }

  /**
   * Tests create() wires services from the container.
   */
  public function testCreateWiresServicesFromContainer(): void {
    $entityTypeManager = $this->createMock(EntityTypeManagerInterface::class);
    $service = $this->createMock(WorkflowExecutionServiceInterface::class);

    $container = $this->createMock(ContainerInterface::class);
    $container->method("get")->willReturnMap([
      ["entity_type.manager", $entityTypeManager],
      ["flowdrop_workflow_executor.service", $service],
    ]);

    $processor = WorkflowExecutor::create($container, [], "workflow_executor", ["id" => "workflow_executor"]);

    $this->assertInstanceOf(WorkflowExecutor::class, $processor);
  }

}
