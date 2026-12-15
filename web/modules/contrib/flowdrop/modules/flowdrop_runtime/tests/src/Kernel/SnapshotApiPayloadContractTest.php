<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_runtime\Kernel;

use Drupal\Core\Session\AccountInterface;
use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\flowdrop\Controller\Api\ApiErrorCode;
use Drupal\flowdrop_runtime\Controller\Api\SnapshotApiController;
use Drupal\flowdrop_runtime\Entity\FlowDropWorkflowSnapshotInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pins the snapshot API's error envelope contract (API-8).
 *
 * `SnapshotApiController` had no payload-contract test before this one. It
 * exists to pin the exact refusal key set on every `errorResponse()` call
 * site the controller reaches: `{success, error, error_code}` where a code
 * is now published, `{success, error}` where none is. The success envelope
 * shapes are intentionally out of scope here — this test is about the
 * refusal contract API-8 governs, not the snapshot payload's own key set.
 *
 * Covers spec-registry: API-8 (this door's migrated `error_code`s — all
 * seven refusals resolve to the shared vocabulary, `NOT_FOUND` /
 * `ACCESS_DENIED` / `INTERNAL_ERROR`, no door-specific code needed).
 *
 * @group flowdrop_runtime
 */
#[Group('flowdrop_runtime')]
#[RunTestsInSeparateProcesses]
#[CoversClass(SnapshotApiController::class)]
class SnapshotApiPayloadContractTest extends WorkflowExecutionTestBase {

  use UserCreationTrait;

  /**
   * The controller under test.
   */
  protected SnapshotApiController $controller;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // Burn uid 1: the superuser bypasses all access checks.
    $this->createUser();

    $this->controller = SnapshotApiController::create($this->container);
  }

  /**
   * Switches the current user.
   */
  protected function actAs(AccountInterface $account): void {
    $this->container->get('current_user')->setAccount($account);
  }

  /**
   * Creates and saves a snapshot entity owned by the given user id.
   *
   * Mirrors `SnapshotAccessTest::createSnapshot()`: the fixture shape the
   * entity's own required fields impose.
   *
   * @param string $executionId
   *   The execution id.
   * @param int $ownerId
   *   The owning user id.
   *
   * @return \Drupal\flowdrop_runtime\Entity\FlowDropWorkflowSnapshotInterface
   *   The saved snapshot entity.
   */
  protected function createSnapshot(string $executionId, int $ownerId): FlowDropWorkflowSnapshotInterface {
    /** @var \Drupal\flowdrop_runtime\Entity\FlowDropWorkflowSnapshotInterface $snapshot */
    $snapshot = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_workflow_snapshot')
      ->create([
        'label' => 'Snapshot ' . $executionId,
        'workflow_id' => 'test_workflow',
        'workflow_version' => '1.0',
        'snapshot_status' => 'completed',
        'execution_id' => $executionId,
        'uid' => $ownerId,
      ]);
    $snapshot->save();
    return $snapshot;
  }

  /**
   * Builds a JSON POST request for the save route.
   */
  protected function jsonRequest(string $body): Request {
    return Request::create(
      '/api/flowdrop/snapshot',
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
   * @param string|null $errorCode
   *   The expected stable `error_code` (API-8), or NULL when this refusal is
   *   deliberately left uncoded — the envelope then carries exactly
   *   `{success, error}`, no `error_code` key at all.
   */
  protected function assertErrorEnvelope(JsonResponse $response, int $status, ?string $errorCode): string {
    self::assertSame($status, $response->getStatusCode());
    $decoded = $this->decode($response);
    if ($errorCode === NULL) {
      self::assertSame(['success', 'error'], array_keys($decoded));
    }
    else {
      self::assertSame(['success', 'error', 'error_code'], array_keys($decoded));
      self::assertSame($errorCode, $decoded['error_code']);
    }
    self::assertFalse($decoded['success']);
    self::assertArrayNotHasKey('data', $decoded);
    $error = $decoded['error'];
    self::assertIsString($error);
    return $error;
  }

  /**
   * GET on an unknown execution id is a 404 error envelope.
   *
   * Covers the door's first `errorResponse()` call site (the entity lookup
   * that gates access).
   */
  public function testGetSnapshotNotFound(): void {
    $this->actAs($this->createUser(['view any flowdrop_workflow_snapshot']));

    self::assertSame(
      'Snapshot not found',
      $this->assertErrorEnvelope(
        $this->controller->get('does-not-exist'),
        Response::HTTP_NOT_FOUND,
        ApiErrorCode::NOT_FOUND
      )
    );
  }

  /**
   * GET without view access is a 403, not a 404.
   */
  public function testGetSnapshotAccessDenied(): void {
    $owner = $this->createUser([]);
    $this->createSnapshot('exec-denied', (int) $owner->id());

    $this->actAs($this->createUser(['view own flowdrop_workflow_snapshot']));

    self::assertSame(
      'Access denied',
      $this->assertErrorEnvelope(
        $this->controller->get('exec-denied'),
        Response::HTTP_FORBIDDEN,
        ApiErrorCode::ACCESS_DENIED
      )
    );
  }

  /**
   * A malformed save body that fails DTO construction is a 500.
   *
   * `WorkflowSnapshot::fromArray()` narrows most fields defensively, but its
   * constructor still throws `\InvalidArgumentException` for a `status`
   * outside the fixed vocabulary — the one way to reach the controller's
   * `catch (\Exception)` arm without mocking a storage failure.
   */
  public function testSaveSnapshotInternalErrorOnInvalidStatus(): void {
    $this->actAs($this->createUser(['administer flowdrop_workflow_snapshot']));

    self::assertSame(
      'Failed to save snapshot',
      $this->assertErrorEnvelope(
        $this->controller->save($this->jsonRequest('{"status": "not_a_real_status"}')),
        Response::HTTP_INTERNAL_SERVER_ERROR,
        ApiErrorCode::INTERNAL_ERROR
      )
    );
  }

  /**
   * DELETE on an unknown execution id is a 404 error envelope.
   */
  public function testDeleteSnapshotNotFound(): void {
    $this->actAs($this->createUser(['delete any flowdrop_workflow_snapshot']));

    self::assertSame(
      'Snapshot not found',
      $this->assertErrorEnvelope(
        $this->controller->delete('does-not-exist'),
        Response::HTTP_NOT_FOUND,
        ApiErrorCode::NOT_FOUND
      )
    );
  }

  /**
   * DELETE without delete access is a 403, not a 404.
   */
  public function testDeleteSnapshotAccessDenied(): void {
    $owner = $this->createUser([]);
    $this->createSnapshot('exec-delete-denied', (int) $owner->id());

    $this->actAs($this->createUser(['delete own flowdrop_workflow_snapshot']));

    self::assertSame(
      'Access denied',
      $this->assertErrorEnvelope(
        $this->controller->delete('exec-delete-denied'),
        Response::HTTP_FORBIDDEN,
        ApiErrorCode::ACCESS_DENIED
      )
    );
  }

  /**
   * A successful DELETE still answers `{success, data}`.
   *
   * Not an envelope change — confirms the refusal-only scope of this test
   * doesn't mask a regression on the door's one non-refusal path exercised
   * here.
   */
  public function testDeleteSnapshotSucceedsForTheOwner(): void {
    $owner = $this->createUser(['delete own flowdrop_workflow_snapshot']);
    $this->createSnapshot('exec-delete-ok', (int) $owner->id());
    $this->actAs($owner);

    $response = $this->controller->delete('exec-delete-ok');
    self::assertSame(Response::HTTP_OK, $response->getStatusCode());
    $decoded = $this->decode($response);
    self::assertSame(['success', 'data'], array_keys($decoded));
    self::assertTrue($decoded['success']);
  }

}
