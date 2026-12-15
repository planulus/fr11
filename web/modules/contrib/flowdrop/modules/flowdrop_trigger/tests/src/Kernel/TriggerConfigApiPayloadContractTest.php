<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_trigger\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\flowdrop\Controller\Api\ApiErrorCode;
use Drupal\flowdrop\EventSubscriber\FlowDropApiExceptionSubscriber;
use Drupal\flowdrop_trigger\Api\TriggerErrorCode;
use Drupal\flowdrop_trigger\Controller\TriggerConfigApiController;
use Drupal\flowdrop_trigger\Entity\FlowDropTriggerConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Pins the trigger-config API's error envelope contract (API-8).
 *
 * `TriggerConfigApiController` had no payload-contract test before this
 * one. It exists to pin the exact refusal key set on every `errorResponse()`
 * call site the controller reaches: `{success, error, error_code}` where a
 * code is now published — all four sites here, since neither refusal
 * resolves to the shared vocabulary. The controller's five thrown refusals
 * are coded too and asserted at the wire: the controller throws,
 * `FlowDropApiExceptionSubscriber` renders (see `assertThrownRefusal()`).
 *
 * Covers spec-registry: API-8 (this door's migrated `error_code`s — both
 * door-specific codes, `NOT_A_CRON_TRIGGER` and `CRON_STATE_UNAVAILABLE`,
 * each shared across the two endpoints, `history()` and `resetState()`,
 * that raise it for the same reason; plus the thrown refusals:
 * `INVALID_REQUEST_BODY` for a missing `workflow_id`/`node_id`,
 * `UNKNOWN_EVENT_TYPE` from create and update alike, and the subscriber's
 * `NOT_FOUND` for an unknown trigger id).
 *
 * @group flowdrop_trigger
 */
#[Group('flowdrop_trigger')]
#[CoversClass(TriggerConfigApiController::class)]
class TriggerConfigApiPayloadContractTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'flowdrop',
    'flowdrop_node_category',
    'flowdrop_node_type',
    'flowdrop_orchestration',
    'flowdrop_workflow',
    'flowdrop_runtime',
    'flowdrop_pipeline',
    'flowdrop_trigger',
  ];

  /**
   * The controller under test, built the way the router builds it.
   */
  protected TriggerConfigApiController $controller;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installConfig(['flowdrop_trigger']);
    $this->installEntitySchema('user');

    $this->controller = TriggerConfigApiController::create($this->container);
  }

  /**
   * Saves a trigger config entity with the given event type.
   */
  protected function saveTrigger(string $id, string $eventType): void {
    FlowDropTriggerConfig::create([
      'id' => $id,
      'label' => 'Test trigger',
      'workflow_id' => 'wf_test',
      'node_id' => 'n1',
      'event_type' => $eventType,
      'status' => TRUE,
    ])->save();
  }

  /**
   * Builds a controller instance with no cron state service configured.
   *
   * Mirrors the unit test's approach: the service is an optional
   * constructor argument, and the door reports its absence as a 503 rather
   * than crashing.
   */
  protected function controllerWithoutCronStateService(): TriggerConfigApiController {
    return new TriggerConfigApiController(
      $this->container->get('plugin.manager.flowdrop_event_type'),
      $this->container->get('flowdrop_trigger.schema_builder'),
      NULL,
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
   *   The expected stable `error_code` (API-8). Every refusal on this door
   *   is coded, so unlike the other contract tests there is no NULL branch
   *   here.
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
   * History on a non-cron trigger is a 400 with the door-specific code.
   */
  public function testHistoryNonCronTriggerIsRefused(): void {
    $this->saveTrigger('wf_test__n1', 'entity.insert');

    self::assertSame(
      'Execution history is only available for cron triggers',
      $this->assertErrorEnvelope(
        $this->controller->history('wf_test__n1'),
        Response::HTTP_BAD_REQUEST,
        TriggerErrorCode::NOT_A_CRON_TRIGGER
      )
    );
  }

  /**
   * History with no cron state service is a 503 with the door-specific code.
   */
  public function testHistoryNoCronStateServiceIsCronStateUnavailable(): void {
    $this->saveTrigger('wf_test__n1', 'cron.run');
    $controller = $this->controllerWithoutCronStateService();

    self::assertSame(
      'Cron state service not available',
      $this->assertErrorEnvelope(
        $controller->history('wf_test__n1'),
        Response::HTTP_SERVICE_UNAVAILABLE,
        TriggerErrorCode::CRON_STATE_UNAVAILABLE
      )
    );
  }

  /**
   * Reset-state on a non-cron trigger is a 400 with the same code history uses.
   *
   * One reason, shared by both endpoints.
   */
  public function testResetStateNonCronTriggerIsRefused(): void {
    $this->saveTrigger('wf_test__n1', 'entity.insert');

    self::assertSame(
      'State reset is only available for cron triggers',
      $this->assertErrorEnvelope(
        $this->controller->resetState('wf_test__n1'),
        Response::HTTP_BAD_REQUEST,
        TriggerErrorCode::NOT_A_CRON_TRIGGER
      )
    );
  }

  /**
   * Reset-state with no cron state service is a 503, same code as history.
   */
  public function testResetStateNoCronStateServiceIsCronStateUnavailable(): void {
    $this->saveTrigger('wf_test__n1', 'cron.run');
    $controller = $this->controllerWithoutCronStateService();

    self::assertSame(
      'Cron state service not available',
      $this->assertErrorEnvelope(
        $controller->resetState('wf_test__n1'),
        Response::HTTP_SERVICE_UNAVAILABLE,
        TriggerErrorCode::CRON_STATE_UNAVAILABLE
      )
    );
  }

  /**
   * Calls the closure, which must throw, and returns the wire body.
   *
   * The thrown refusals have no returning call site to carry a code, so the
   * exception carries it and `FlowDropApiExceptionSubscriber` stamps it.
   * Asserting on the exception alone would miss a subscriber that stopped
   * honouring it.
   *
   * @return array<string, mixed>
   *   The decoded JSON body the client would receive.
   */
  protected function assertThrownRefusal(callable $call, int $status): array {
    try {
      $call();
    }
    catch (\Throwable $exception) {
      $event = new ExceptionEvent(
        $this->container->get('http_kernel'),
        Request::create('/api/flowdrop/triggers'),
        HttpKernelInterface::MAIN_REQUEST,
        $exception,
      );
      (new FlowDropApiExceptionSubscriber())->onException($event);
      $response = $event->getResponse();
      self::assertNotNull($response, 'The subscriber answered the thrown refusal.');
      self::assertSame($status, $response->getStatusCode());
      $decoded = json_decode((string) $response->getContent(), TRUE, 512, JSON_THROW_ON_ERROR);
      self::assertIsArray($decoded);
      /** @var array<string, mixed> $decoded */
      return $decoded;
    }
    self::fail('The call must throw a refusal.');
  }

  /**
   * Builds a JSON request carrying the given payload.
   *
   * @param array<string, mixed> $payload
   *   The request body.
   * @param string $method
   *   The HTTP method.
   */
  protected function jsonRequest(array $payload, string $method = 'POST'): Request {
    return Request::create('/api/flowdrop/triggers', $method, [], [], [], ['CONTENT_TYPE' => 'application/json'], (string) json_encode($payload));
  }

  /**
   * A missing workflow_id or node_id is INVALID_REQUEST_BODY on the wire.
   */
  public function testMissingRequiredFieldIsInvalidRequestBody(): void {
    $body = $this->assertThrownRefusal(
      fn () => $this->controller->createTriggerConfig($this->jsonRequest(['node_id' => 'n1'])),
      Response::HTTP_BAD_REQUEST,
    );
    self::assertSame(['error', 'message', 'error_code'], array_keys($body));
    self::assertSame('workflow_id is required', $body['message']);
    self::assertSame(ApiErrorCode::INVALID_REQUEST_BODY, $body['error_code']);

    $body = $this->assertThrownRefusal(
      fn () => $this->controller->createTriggerConfig($this->jsonRequest(['workflow_id' => 'wf_test'])),
      Response::HTTP_BAD_REQUEST,
    );
    self::assertSame('node_id is required', $body['message']);
    self::assertSame(ApiErrorCode::INVALID_REQUEST_BODY, $body['error_code']);
  }

  /**
   * An unknown event type is UNKNOWN_EVENT_TYPE from create and update alike.
   */
  public function testUnknownEventTypeIsCodedOnCreateAndUpdate(): void {
    $body = $this->assertThrownRefusal(
      fn () => $this->controller->createTriggerConfig($this->jsonRequest([
        'workflow_id' => 'wf_test',
        'node_id' => 'n1',
        'event_type' => 'no.such.event',
      ])),
      Response::HTTP_BAD_REQUEST,
    );
    self::assertSame('Unknown event type: no.such.event', $body['message']);
    self::assertSame(TriggerErrorCode::UNKNOWN_EVENT_TYPE, $body['error_code']);

    $this->saveTrigger('wf_test__n1', 'entity.insert');
    $body = $this->assertThrownRefusal(
      fn () => $this->controller->update('wf_test__n1', $this->jsonRequest(['event_type' => 'no.such.event'], 'PATCH')),
      Response::HTTP_BAD_REQUEST,
    );
    self::assertSame('Unknown event type: no.such.event', $body['message']);
    self::assertSame(TriggerErrorCode::UNKNOWN_EVENT_TYPE, $body['error_code']);
  }

  /**
   * An unknown trigger id reaches the wire as the shared NOT_FOUND.
   *
   * Relayed, not minted: `loadEntity()` throws a plain 404 and the
   * subscriber maps it.
   */
  public function testUnknownTriggerIsNotFound(): void {
    $body = $this->assertThrownRefusal(
      fn () => $this->controller->get('ghost__node'),
      Response::HTTP_NOT_FOUND,
    );
    self::assertSame(ApiErrorCode::NOT_FOUND, $body['error_code']);
  }

}
