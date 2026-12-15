<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_workflow\Kernel;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\flowdrop_workflow\Controller\Api\WorkflowsController;
use Drupal\flowdrop_workflow\Entity\FlowDropWorkflow;
use Drupal\KernelTests\Core\Entity\EntityKernelTestBase;
use Drupal\Tests\flowdrop\Kernel\FlowDropKernelTestTrait;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * Tests the workflow REST storage contract (name, id collisions, defaults).
 *
 * These are the ingress rules the editor depends on: a name is mandatory and
 * bounded, a client-supplied id never silently overwrites an existing
 * workflow, and the three graph collections have well-defined behaviour when
 * absent — defaulted on create, left alone on update.
 *
 * The controller raises BadRequestHttpException for the 400 cases rather than
 * returning a response; Symfony's exception listener renders it as an HTTP 400
 * at the real boundary, so the tests assert the exception's status code.
 *
 * @group flowdrop_workflow
 */
#[Group('flowdrop_workflow')]
#[RunTestsInSeparateProcesses]
class WorkflowStorageApiTest extends EntityKernelTestBase {

  use FlowDropKernelTestTrait;

  /**
   * A processor plugin id known to be provided by flowdrop_node_processor.
   */
  private const REAL_PLUGIN = 'flowdrop_node_processor:calculator';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'entity_test',
    'flowdrop_node_category',
    'flowdrop_node_type',
    'flowdrop_node_processor',
    'flowdrop_workflow',
    'flowdrop',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['system']);
    $this->installEntitySchema('flowdrop_node_category');
    $this->installEntitySchema('flowdrop_node_type');
    $this->installEntitySchema('flowdrop_workflow');
    $this->config('system.logging')->set('error_level', 'hide')->save();
    $this->createCalculatorNodeType();
  }

  /**
   * A create without a usable name is refused with a 400.
   *
   * The check is `empty()`, so it also refuses the falsy-but-present names
   * '0' and '' — a workflow cannot be called "0" through this endpoint.
   *
   * Covers spec-registry: STORE-2 (name required on create)
   */
  public function testNameIsRequiredOnCreate(): void {
    foreach ([[], ['name' => ''], ['name' => '0']] as $payload) {
      $this->assertBadRequest(
        fn () => $this->controller()->createWorkflow($this->jsonRequest($payload)),
        'Workflow name is required',
      );
    }
    $this->assertSame([], $this->storage()->loadMultiple());
  }

  /**
   * A name longer than 255 is refused; exactly 255 is accepted.
   *
   * The bound is measured with strlen(), i.e. in *bytes*: a 200-character
   * multibyte name is refused even though it is well under 255 characters.
   *
   * Covers spec-registry: STORE-2 (255 cap on create)
   */
  public function testNameLengthIsCappedOnCreate(): void {
    $this->assertBadRequest(
      fn () => $this->controller()->createWorkflow(
        $this->jsonRequest(['id' => 'too_long', 'name' => str_repeat('a', 256)]),
      ),
      'Workflow name too long (max 255 characters)',
    );
    $this->assertNull(FlowDropWorkflow::load('too_long'));

    $response = $this->controller()->createWorkflow(
      $this->jsonRequest(['id' => 'at_cap', 'name' => str_repeat('a', 255)]),
    );
    $this->assertSame(Response::HTTP_CREATED, $response->getStatusCode(), (string) $response->getContent());

    // Byte-measured, not character-measured: 200 multibyte characters is 400
    // bytes and therefore over the cap.
    $this->assertBadRequest(
      fn () => $this->controller()->createWorkflow(
        $this->jsonRequest(['id' => 'multibyte', 'name' => str_repeat('ü', 200)]),
      ),
      'Workflow name too long (max 255 characters)',
    );
    $this->assertNull(FlowDropWorkflow::load('multibyte'));
  }

  /**
   * The same name rules apply to update, and nothing is written when they fail.
   *
   * Because the name is required on update too, a "partial" PUT must always
   * carry the name — there is no name-omitted update.
   *
   * Covers spec-registry: STORE-2 (name required and capped on update)
   */
  public function testNameRulesApplyToUpdate(): void {
    $this->createWorkflowEntity('upd_wf', 'Original');

    $this->assertBadRequest(
      fn () => $this->controller()->updateWorkflow($this->jsonRequest(['description' => 'x']), 'upd_wf'),
      'Workflow name is required',
    );
    $this->assertBadRequest(
      fn () => $this->controller()->updateWorkflow(
        $this->jsonRequest(['name' => str_repeat('b', 256)]),
        'upd_wf',
      ),
      'Workflow name too long (max 255 characters)',
    );

    $reloaded = $this->storage()->loadUnchanged('upd_wf');
    $this->assertInstanceOf(FlowDropWorkflow::class, $reloaded);
    $this->assertSame('Original', $reloaded->label());
    $this->assertSame('', $reloaded->getDescription());
  }

  /**
   * A client-supplied id that already exists yields 409 and never overwrites.
   *
   * Covers spec-registry: STORE-3 (duplicate client id conflicts)
   */
  public function testDuplicateClientIdConflictsWithoutOverwriting(): void {
    $this->createWorkflowEntity('taken', 'The incumbent');

    $response = $this->controller()->createWorkflow($this->jsonRequest([
      'id' => 'taken',
      'name' => 'The impostor',
      'description' => 'Should never land',
    ]));

    $this->assertSame(Response::HTTP_CONFLICT, $response->getStatusCode());
    $body = $this->getJsonArray($response);
    $this->assertFalse($body['success']);
    $this->assertSame('A workflow with this ID already exists', $body['error']);

    // The incumbent is untouched.
    $reloaded = $this->storage()->loadUnchanged('taken');
    $this->assertInstanceOf(FlowDropWorkflow::class, $reloaded);
    $this->assertSame('The incumbent', $reloaded->label());
    $this->assertSame('', $reloaded->getDescription());
  }

  /**
   * Absent nodes/edges/metadata become empty arrays on create.
   *
   * What is *stored* is [] for all three. The response envelope is not the
   * stored value for metadata: getClientMetadata() folds the format and
   * schemaVersion markers in on read, since preSave strips that editor
   * bookkeeping rather than persisting it.
   *
   * Covers spec-registry: STORE-4 (absent collections default to [])
   */
  public function testAbsentCollectionsDefaultToEmptyArraysOnCreate(): void {
    $response = $this->controller()->createWorkflow(
      $this->jsonRequest(['id' => 'bare_wf', 'name' => 'Bare']),
    );

    $this->assertSame(Response::HTTP_CREATED, $response->getStatusCode(), (string) $response->getContent());
    $body = $this->getJsonArray($response);
    $data = $this->assertArrayPathArray($body, 'data');
    $this->assertSame([], $data['nodes']);
    $this->assertSame([], $data['edges']);
    $this->assertSame(
      ['format' => 'flowdrop', 'schemaVersion' => '1.0.0'],
      $data['metadata'],
    );

    $stored = $this->storage()->loadUnchanged('bare_wf');
    $this->assertInstanceOf(FlowDropWorkflow::class, $stored);
    $this->assertSame([], $stored->getNodes());
    $this->assertSame([], $stored->getEdges());
    $this->assertSame([], $stored->getMetadata());
  }

  /**
   * An update only touches the collections the payload actually carries.
   *
   * Covers spec-registry: STORE-4 (partial PUT preserves untouched collections)
   */
  public function testPartialUpdatePreservesUntouchedCollections(): void {
    $created = $this->controller()->createWorkflow($this->jsonRequest([
      'id' => 'partial_wf',
      'name' => 'Partial',
      'nodes' => $this->twoCalculatorNodes(),
      'edges' => [$this->connectingEdge()],
      'metadata' => ['tags' => ['alpha']],
    ]));
    $this->assertSame(Response::HTTP_CREATED, $created->getStatusCode(), (string) $created->getContent());

    // A PUT carrying only name + nodes must leave edges and metadata alone —
    // even though the pruned node list would make them stale.
    $response = $this->controller()->updateWorkflow(
      $this->jsonRequest(['name' => 'Partial renamed', 'nodes' => $this->twoCalculatorNodes()]),
      'partial_wf',
    );
    $this->assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());

    $stored = $this->storage()->loadUnchanged('partial_wf');
    $this->assertInstanceOf(FlowDropWorkflow::class, $stored);
    $this->assertSame('Partial renamed', $stored->label());
    $this->assertCount(1, $stored->getEdges());
    $this->assertSame(['tags' => ['alpha']], $stored->getMetadata());
  }

  /**
   * The stored `schema_version` is constrained to semver by config validation.
   *
   * The config schema declares a Regex constraint, which only bites when the
   * config object is validated — plain schema conformance would accept any
   * string. Note the one hole a Regex constraint always leaves: the empty
   * string is exempt (Symfony's Regex validator skips '' and NULL), so an
   * absent-but-present version is not caught here — the entity's own '0.0.0'
   * default is what keeps it semver in practice.
   *
   * Covers spec-registry: STORE-8 (schema_version is semver)
   */
  public function testSchemaVersionMustBeSemver(): void {
    foreach (['1.2', 'v1.2.3', '1.2.3-beta', 'latest'] as $invalid) {
      $this->assertNotEmpty(
        $this->schemaVersionViolations($invalid),
        sprintf('Expected "%s" to violate the semver constraint.', $invalid),
      );
    }

    foreach (['0.0.0', '1.0.1', '10.20.30', ''] as $valid) {
      $this->assertSame(
        [],
        $this->schemaVersionViolations($valid),
        sprintf('Expected "%s" to satisfy the semver constraint.', $valid),
      );
    }
  }

  /**
   * Returns the constraint violation messages for a schema_version value.
   *
   * @param string $version
   *   The candidate version string.
   *
   * @return array<int, string>
   *   The violation messages recorded against the schema_version property.
   */
  private function schemaVersionViolations(string $version): array {
    $typed = \Drupal::service('config.typed')->createFromNameAndData(
      'flowdrop_workflow.flowdrop_workflow.semver_wf',
      [
        'id' => 'semver_wf',
        'label' => 'Semver WF',
        'schema_version' => $version,
      ],
    );

    $messages = [];
    foreach ($typed->validate() as $violation) {
      if ($violation->getPropertyPath() === 'schema_version') {
        $messages[] = (string) $violation->getMessage();
      }
    }

    return $messages;
  }

  /**
   * Asserts a controller call is refused with an HTTP 400 and given message.
   *
   * @param callable $call
   *   The controller invocation.
   * @param string $message
   *   The expected exception message.
   */
  private function assertBadRequest(callable $call, string $message): void {
    try {
      $call();
      $this->fail('Expected a bad-request rejection: ' . $message);
    }
    catch (BadRequestHttpException $e) {
      $this->assertSame($message, $e->getMessage());
      $this->assertSame(Response::HTTP_BAD_REQUEST, $e->getStatusCode());
    }
  }

  /**
   * Builds a JSON request carrying the given payload.
   *
   * @param array<string, mixed> $payload
   *   The request body.
   *
   * @return \Symfony\Component\HttpFoundation\Request
   *   The request.
   */
  private function jsonRequest(array $payload): Request {
    return Request::create(
      '/api/flowdrop/workflows',
      'POST',
      [],
      [],
      [],
      ['CONTENT_TYPE' => 'application/json'],
      (string) json_encode($payload),
    );
  }

  /**
   * Returns a fresh controller instance.
   */
  private function controller(): WorkflowsController {
    return WorkflowsController::create($this->container);
  }

  /**
   * Returns the workflow storage handler.
   *
   * @return \Drupal\Core\Entity\EntityStorageInterface
   *   The storage handler.
   */
  private function storage(): EntityStorageInterface {
    return $this->entityTypeManager->getStorage('flowdrop_workflow');
  }

  /**
   * Persists a minimal workflow directly through storage.
   *
   * @param string $id
   *   The workflow id.
   * @param string $label
   *   The workflow label.
   */
  private function createWorkflowEntity(string $id, string $label): void {
    $this->storage()->create(['id' => $id, 'label' => $label])->save();
  }

  /**
   * Returns two valid calculator nodes.
   *
   * @return array<int, array<string, mixed>>
   *   The node list.
   */
  private function twoCalculatorNodes(): array {
    return [
      [
        'id' => 'calc1',
        'data' => ['metadata' => ['node_type_id' => 'calculator', 'executor_plugin' => self::REAL_PLUGIN]],
      ],
      [
        'id' => 'calc2',
        'data' => ['metadata' => ['node_type_id' => 'calculator', 'executor_plugin' => self::REAL_PLUGIN]],
      ],
    ];
  }

  /**
   * Returns a valid edge between the two calculator nodes.
   *
   * @return array<string, mixed>
   *   The edge.
   */
  private function connectingEdge(): array {
    return [
      'id' => 'e1',
      'source' => 'calc1',
      'target' => 'calc2',
      'sourceHandle' => 'calc1-output-values',
      'targetHandle' => 'calc2-input-values',
    ];
  }

  /**
   * Creates a 'calculator' node type with configurable operation + precision.
   */
  private function createCalculatorNodeType(): void {
    $this->entityTypeManager->getStorage('flowdrop_node_type')->create([
      'id' => 'calculator',
      'label' => 'Calculator',
      'enabled' => TRUE,
      'executor_plugin' => self::REAL_PLUGIN,
      'parameters' => [
        'operation' => ['configurable' => TRUE],
        'precision' => ['configurable' => TRUE],
      ],
    ])->save();
  }

}
