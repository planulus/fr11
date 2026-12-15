<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_workflow_executor\Unit\Plugin\FlowDropNodeProcessor;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Tests\flowdrop\Traits\FlowDropArrayAssertionsTrait;
use Drupal\flowdrop\DTO\ParameterBag;
use Drupal\flowdrop_workflow_executor\DTO\WorkflowExecutionResult;
use Drupal\flowdrop_workflow_executor\Enum\WorkflowExecutionStatus;
use Drupal\flowdrop_workflow_executor\Plugin\FlowDropNodeProcessor\WorkflowResultsRetriever;
use Drupal\flowdrop_workflow_executor\Service\WorkflowExecutionServiceInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Tests the WorkflowResultsRetriever node processor.
 *
 * WorkflowResultsRetriever is the async counterpart to WorkflowExecutor's
 * `job_async` mode: it takes the session id that mode hands back and polls
 * WorkflowExecutionServiceInterface::getResults() for the nested workflow's
 * eventual outcome. Its process() body is a pure pass-through — read four
 * parameters, forward them to the service, reshape the returned DTO — so the
 * service boundary is mocked rather than exercising real polling, matching
 * the WorkflowExecutor unit tests in this directory. A \RuntimeException
 * from the service is not caught inside process(); it is left to propagate to
 * NodeRuntimeService, which is what converts it to an error Output per
 * spec-registry ERR-1.
 *
 * @group flowdrop_workflow_executor
 */
#[Group('flowdrop_workflow_executor')]
#[CoversClass(WorkflowResultsRetriever::class)]
class WorkflowResultsRetrieverTest extends TestCase {

  use FlowDropArrayAssertionsTrait;

  /**
   * Builds a WorkflowResultsRetriever with a mocked execution service.
   *
   * @return array{0: WorkflowResultsRetriever, 1: \Drupal\flowdrop_workflow_executor\Service\WorkflowExecutionServiceInterface&\PHPUnit\Framework\MockObject\MockObject}
   *   The processor plus its execution service mock.
   */
  private function createProcessor(): array {
    $service = $this->createMock(WorkflowExecutionServiceInterface::class);
    $processor = new WorkflowResultsRetriever([], "workflow_results_retriever", ["id" => "workflow_results_retriever"], $service);
    return [$processor, $service];
  }

  /**
   * Tests defaults are applied and forwarded to the service.
   */
  public function testDefaultsForwardedToService(): void {
    [$processor, $service] = $this->createProcessor();

    $service->expects($this->once())
      ->method("getResults")
      ->with("session-1", TRUE, 300, 2000)
      ->willReturn(WorkflowExecutionResult::success("session-1", ["out" => 1], 250));

    $result = $processor->process(new ParameterBag(["session_id" => "session-1"]));

    $this->assertTrue($result["success"]);
    $this->assertSame(WorkflowExecutionStatus::Completed->value, $result["status"]);
    $this->assertSame(["out" => 1], $result["outputs"]);
    $this->assertSame("", $result["error_message"]);
    $this->assertSame(250, $result["wait_time_ms"]);
  }

  /**
   * Tests custom wait/timeout/poll-interval parameters are forwarded.
   */
  public function testCustomParametersForwardedToService(): void {
    [$processor, $service] = $this->createProcessor();

    $service->expects($this->once())
      ->method("getResults")
      ->with("session-2", FALSE, 60, 500)
      ->willReturn(WorkflowExecutionResult::running("session-2"));

    $result = $processor->process(new ParameterBag([
      "session_id" => "session-2",
      "wait_for_completion" => FALSE,
      "timeout" => 60,
      "poll_interval_ms" => 500,
    ]));

    $this->assertTrue($result["success"]);
    $this->assertSame(WorkflowExecutionStatus::Running->value, $result["status"]);
  }

  /**
   * Tests a failed underlying execution is reshaped, not thrown.
   */
  public function testFailedExecutionResultIsReshaped(): void {
    [$processor, $service] = $this->createProcessor();

    $service->method("getResults")->willReturn(WorkflowExecutionResult::failure("boom", "session-3"));

    $result = $processor->process(new ParameterBag(["session_id" => "session-3"]));

    $this->assertFalse($result["success"]);
    $this->assertSame(WorkflowExecutionStatus::Failed->value, $result["status"]);
    $this->assertSame("boom", $result["error_message"]);
    $this->assertSame([], $result["outputs"]);
    $this->assertSame(0, $result["wait_time_ms"]);
  }

  /**
   * Tests a timeout result is reshaped with its non-zero wait time.
   */
  public function testTimeoutResultIsReshaped(): void {
    [$processor, $service] = $this->createProcessor();

    $service->method("getResults")->willReturn(WorkflowExecutionResult::timeout("session-4", 30000));

    $result = $processor->process(new ParameterBag(["session_id" => "session-4"]));

    $this->assertFalse($result["success"]);
    $this->assertSame(WorkflowExecutionStatus::Timeout->value, $result["status"]);
    $this->assertSame("Workflow execution timed out", $result["error_message"]);
    $this->assertSame(30000, $result["wait_time_ms"]);
  }

  /**
   * Tests a \RuntimeException from the execution service is not swallowed.
   *
   * Covers spec-registry: ERR-1 (RuntimeException from a processor is
   * caught by NodeRuntimeService and converted to an error-status Output —
   * a contract that only holds if the processor itself does not catch it
   * first, which this test confirms for WorkflowResultsRetriever).
   */
  public function testRuntimeExceptionFromServicePropagates(): void {
    [$processor, $service] = $this->createProcessor();

    $service->method("getResults")->willThrowException(new \RuntimeException("session lookup failed"));

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage("session lookup failed");

    $processor->process(new ParameterBag(["session_id" => "session-5"]));
  }

  /**
   * Tests getParameterSchema() shape.
   */
  public function testGetParameterSchema(): void {
    [$processor] = $this->createProcessor();

    $schema = $processor->getParameterSchema();

    $this->assertSame("object", $this->assertArrayPath($schema, "type"));
    $this->assertSame(["session_id"], $this->assertArrayPath($schema, "required"));
    $properties = $this->assertArrayPathArray($schema, "properties");
    $this->assertArrayHasKey("session_id", $properties);
    $this->assertArrayHasKey("wait_for_completion", $properties);
    $this->assertArrayHasKey("timeout", $properties);
    $this->assertArrayHasKey("poll_interval_ms", $properties);
    $this->assertTrue($this->assertArrayPath($schema, "properties.wait_for_completion.default"));
    $this->assertSame(300, $this->assertArrayPath($schema, "properties.timeout.default"));
    $this->assertSame(2000, $this->assertArrayPath($schema, "properties.poll_interval_ms.default"));
  }

  /**
   * Tests getOutputSchema() shape.
   */
  public function testGetOutputSchema(): void {
    [$processor] = $this->createProcessor();

    $schema = $processor->getOutputSchema();

    $this->assertSame("object", $this->assertArrayPath($schema, "type"));
    $properties = $this->assertArrayPathArray($schema, "properties");
    foreach (["success", "status", "outputs", "error_message", "wait_time_ms"] as $key) {
      $this->assertArrayHasKey($key, $properties);
    }
    $statusEnum = $this->assertArrayPath($schema, "properties.status.enum");
    $this->assertIsArray($statusEnum);
    $this->assertContains(WorkflowExecutionStatus::Completed->value, $statusEnum);
    $this->assertContains(WorkflowExecutionStatus::Timeout->value, $statusEnum);
  }

  /**
   * Tests create() wires the execution service from the container.
   */
  public function testCreateWiresServiceFromContainer(): void {
    $service = $this->createMock(WorkflowExecutionServiceInterface::class);

    $container = $this->createMock(ContainerInterface::class);
    $container->method("get")->with("flowdrop_workflow_executor.service")->willReturn($service);

    $processor = WorkflowResultsRetriever::create($container, [], "workflow_results_retriever", ["id" => "workflow_results_retriever"]);

    $this->assertInstanceOf(WorkflowResultsRetriever::class, $processor);
  }

}
