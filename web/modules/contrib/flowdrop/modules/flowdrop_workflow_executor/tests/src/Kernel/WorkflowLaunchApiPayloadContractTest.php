<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_workflow_executor\Kernel;

use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\flowdrop\Controller\Api\ApiErrorCode;
use Drupal\flowdrop_workflow\FlowDropWorkflowInterface;
use Drupal\flowdrop_workflow_executor\Controller\WorkflowLaunchApiController;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pins the workflow-launch API's error envelope contract (API-8).
 *
 * `WorkflowLaunchApiController` had no payload-contract test before this
 * one — `WorkflowLaunchApiAccessTest` covers the HTTP boundary (permissions,
 * CSRF, body bounds, the 422 validation envelope) but never asserts the
 * exact refusal key set. This test exists to pin that: every refusal is
 * `{success, error, error_code}`. The 422 for an invalid stored definition
 * additionally carries `details[]` and is pinned at the wire, with its
 * `VALIDATION_FAILED` code, by
 * `WorkflowLaunchApiAccessTest::testInvalidDefinitionIsRejectedWith422()`.
 *
 * Covers spec-registry: API-8 (this door's migrated `error_code`s — the
 * shared `INVALID_REQUEST_BODY` and `INVALID_INPUTS` codes, the latter also
 * published by `SessionTurnApiController`'s twin refusal since
 * `InvalidLaunchInputException` and `InvalidTurnInputException` both name
 * the same condition).
 *
 * @group flowdrop_workflow_executor
 */
#[Group('flowdrop_workflow_executor')]
#[RunTestsInSeparateProcesses]
#[CoversClass(WorkflowLaunchApiController::class)]
class WorkflowLaunchApiPayloadContractTest extends WorkflowExecutionTestBase {

  use UserCreationTrait;

  /**
   * The controller under test.
   */
  protected WorkflowLaunchApiController $controller;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // Burn uid 1: the superuser bypasses all access checks.
    $this->createUser();

    $this->controller = WorkflowLaunchApiController::create($this->container);
  }

  /**
   * Creates a chat-shaped StateGraph workflow declaring one input port.
   *
   * Mirrors the session-turn contract test's fixture: a single declared
   * `greeting` input, so "declared" and "undeclared" bodies are both
   * expressible against it.
   *
   * `createStateGraphWorkflow()` returns the narrower
   * `WorkflowDefinitionInterface`; the launch controller's route parameter
   * is typed to the config-entity `FlowDropWorkflowInterface` it actually
   * resolves to at runtime, so the fixture is narrowed here.
   */
  protected function createLaunchWorkflow(string $id): FlowDropWorkflowInterface {
    $workflow = $this->createStateGraphWorkflow($id, [
      $this->node('chat_input.1', 'chat_input', [], [
        'name' => 'Chat Input',
        'category' => 'input',
      ]),
      $this->node('chat_output.1', 'chat_output', [], [
        'name' => 'Chat Output',
        'category' => 'output',
      ]),
    ], [
      $this->edge('chat_input.1', 'message', 'chat_output.1', 'message'),
    ]);
    $workflow->setInputPorts([
      [
        'name' => 'greeting',
        'node_id' => 'chat_input.1',
        'port' => 'message',
      ],
    ]);
    $workflow->save();
    self::assertInstanceOf(FlowDropWorkflowInterface::class, $workflow);
    return $workflow;
  }

  /**
   * Builds a JSON POST request for the launch route.
   */
  protected function jsonRequest(string $body): Request {
    return Request::create(
      '/api/flowdrop/workflow/x/run',
      'POST',
      [],
      [],
      [],
      ['CONTENT_TYPE' => 'application/json'],
      $body
    );
  }

  /**
   * Decodes a JSON response body into an array.
   *
   * @return array<string, mixed>
   *   The decoded envelope.
   */
  protected function decode(JsonResponse $response): array {
    $content = $response->getContent();
    self::assertIsString($content);
    $decoded = json_decode($content, TRUE, 512, JSON_THROW_ON_ERROR);
    self::assertIsArray($decoded);
    /** @var array<string, mixed> $decoded */
    return $decoded;
  }

  /**
   * Asserts an error envelope with the given status, returning the message.
   *
   * @param \Symfony\Component\HttpFoundation\JsonResponse $response
   *   The refusal response.
   * @param int $status
   *   The expected HTTP status code.
   * @param string $errorCode
   *   The expected stable `error_code` (API-8).
   */
  protected function assertErrorEnvelope(JsonResponse $response, int $status, string $errorCode): string {
    self::assertSame($status, $response->getStatusCode());
    $decoded = $this->decode($response);
    self::assertSame(['success', 'error', 'error_code'], array_keys($decoded));
    self::assertSame($errorCode, $decoded['error_code']);
    self::assertFalse($decoded['success']);
    self::assertArrayNotHasKey('data', $decoded);
    $error = $decoded['error'];
    self::assertIsString($error);
    return $error;
  }

  /**
   * A malformed JSON body is a 400 with the shared INVALID_REQUEST_BODY.
   *
   * The shared decoder throws `ApiBadRequestException`, which carries the
   * code itself (`RefusalCodeInterface`); the controller relays it rather
   * than leaving it uncoded.
   */
  public function testMalformedBodyIsInvalidRequestBody(): void {
    $workflow = $this->createLaunchWorkflow('launch_malformed');

    $this->assertErrorEnvelope(
      $this->controller->runWorkflow($workflow, $this->jsonRequest('not json')),
      Response::HTTP_BAD_REQUEST,
      ApiErrorCode::INVALID_REQUEST_BODY
    );
  }

  /**
   * A non-object "inputs" is a 400 with the shared INVALID_REQUEST_BODY.
   */
  public function testScalarInputsIsInvalidRequestBody(): void {
    $workflow = $this->createLaunchWorkflow('launch_scalar_inputs');

    self::assertSame(
      '"inputs" must be an object',
      $this->assertErrorEnvelope(
        $this->controller->runWorkflow($workflow, $this->jsonRequest('{"inputs": "scalar"}')),
        Response::HTTP_BAD_REQUEST,
        ApiErrorCode::INVALID_REQUEST_BODY
      )
    );
  }

  /**
   * An undeclared input is a 400 with the door-specific code.
   */
  public function testUndeclaredInputIsInvalidLaunchInputs(): void {
    $workflow = $this->createLaunchWorkflow('launch_undeclared_input');

    $error = $this->assertErrorEnvelope(
      $this->controller->runWorkflow(
        $workflow,
        $this->jsonRequest('{"inputs": {"not_a_declared_input": "x"}}')
      ),
      Response::HTTP_BAD_REQUEST,
      ApiErrorCode::INVALID_INPUTS
    );
    self::assertStringContainsString('not_a_declared_input', $error);
  }

}
