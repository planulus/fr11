<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_workflow\Kernel;

use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\KernelTests\Core\Entity\EntityKernelTestBase;
use Drupal\Tests\flowdrop\Kernel\FlowDropKernelTestTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\flowdrop\Entity\FlowDropTrustedPublisher;
use Drupal\flowdrop\Service\Bundle\BundleCanonicalizer;
use Drupal\flowdrop\Service\Bundle\BundleSigner;
use Drupal\flowdrop\Service\Bundle\BundleVerifier;
use Drupal\flowdrop\Controller\Api\ApiErrorCode;
use Drupal\flowdrop\EventSubscriber\FlowDropApiExceptionSubscriber;
use Drupal\flowdrop_workflow\Api\WorkflowErrorCode;
use Drupal\flowdrop_workflow\Controller\Api\WorkflowsController;
use Drupal\flowdrop_workflow\Entity\FlowDropWorkflow;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Pins the wire shape of the workflow REST endpoints, key by key.
 *
 * `WorkflowStorageApiTest` pins the ingress *rules* (STORE-2/3/4/8) and
 * `BundleImporterTest` pins the import *gates* (STORE-9) plus three of the
 * seven status→HTTP mappings. What neither pins is the response shape the
 * editor decodes: the eleven-key workflow object, the pagination block, the
 * `{success, data}` / `{success, error}` envelope split, and the four import
 * outcomes nothing drives through the door at all (unsupported format,
 * missing capability, dry-run preflight, applied).
 *
 * That matters for the same reason the pipeline payloads do — fdnpm lives in
 * another repo on another release cadence, so a renamed or dropped key here
 * has no failing test on this side. The read endpoints are consistently
 * camel-free: `created`, `changed`, `uid`, `has_more`. Asserting the whole
 * ordered key list rather than a handful of `assertArrayHasKey` calls is what
 * makes an *added* key fail too.
 *
 * Covers spec-registry: STORE-4 (the response envelope is not the stored
 * value for `metadata` — `getClientMetadata()` folds the markers back in on
 * every read path, not only on create)
 * Covers spec-registry: STORE-9 (the four status→HTTP mappings of
 * `importResponse()` that no test drove through the door)
 * Covers spec-registry: STORE-14 (the eleven-key workflow object, asserted
 * across all four hand-copied literals at once)
 * Covers spec-registry: STORE-15 (config-entity `CONTAINS` search: literal,
 * case-insensitive, and applied to the count query too)
 * Covers spec-registry: API-5 (the third envelope and its snake_case
 * `has_more`)
 * Covers spec-registry: API-6 (silent 1..100 clamping, reported back, with
 * `total` counted before pagination)
 * Covers spec-registry: API-8 (the thrown refusals, asserted at the wire
 * through `FlowDropApiExceptionSubscriber`: `INVALID_REQUEST_BODY` for every
 * body-shape 400, `NOT_FOUND` relayed for the unknown-id 404s)
 * Covers spec-registry: API-7 (the search success arm, and the non-scalar
 * `?search[]=` / `?limit[]=` / `?offset[]=` refusals, which the blanket
 * `catch (\Exception)` backstop had hidden as a permanent 500)
 *
 * @group flowdrop_workflow
 */
#[Group('flowdrop_workflow')]
#[RunTestsInSeparateProcesses]
#[CoversClass(WorkflowsController::class)]
class WorkflowsApiPayloadContractTest extends EntityKernelTestBase {

  use FlowDropKernelTestTrait;
  use UserCreationTrait;

  /**
   * A processor plugin id known to be provided by flowdrop_node_processor.
   */
  private const REAL_PLUGIN = 'flowdrop_node_processor:calculator';

  /**
   * The eleven keys every workflow object on this surface always publishes.
   *
   * A twelfth key, `interface`, is appended after `can` only when the
   * workflow declares at least one input or output port (STORE-14, MAN-20).
   */
  private const WORKFLOW_KEYS = [
    'id',
    'name',
    'description',
    'nodes',
    'edges',
    'metadata',
    'created',
    'changed',
    'uid',
    'revision',
    'can',
  ];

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
   * The raw Ed25519 secret key used to sign test bundles.
   */
  private string $secretKey;

  /**
   * The raw Ed25519 public key registered as a trusted publisher.
   */
  private string $publicKey;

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

    // Burn uid 1 (it bypasses access), then run as a user who may read
    // workflows, so the list endpoint's accessCheck(TRUE) query behaves the
    // way it does behind the route's own permission requirement.
    $this->createUser();
    $this->setCurrentUser($this->createUser(['view flowdrop_workflow']));

    $this->createCalculatorNodeType();

    $keypair = sodium_crypto_sign_keypair();
    $this->publicKey = sodium_crypto_sign_publickey($keypair);
    $this->secretKey = sodium_crypto_sign_secretkey($keypair);
  }

  // ---------------------------------------------------------------------
  // Read endpoints.
  // ---------------------------------------------------------------------

  /**
   * The list endpoint's envelope: data + a four-key pagination block.
   *
   * `paginatedResponse()` is a THIRD envelope alongside `{success, data}` and
   * `{success, error}` — the list route is the only workflow endpoint that
   * emits it, so the extra top-level `pagination` key is asserted here or
   * nowhere.
   */
  public function testListEnvelopeAndPaginationBlock(): void {
    $this->createWorkflowEntity('wf_a', 'Alpha');
    $this->createWorkflowEntity('wf_b', 'Beta');

    $response = $this->controller()->getWorkflows($this->getRequest());
    $this->assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());

    $payload = $this->getJsonArray($response);
    $this->assertSame(['success', 'data', 'pagination'], array_keys($payload));
    $this->assertTrue($payload['success']);

    $pagination = $this->assertArrayPathArray($payload, 'pagination');
    $this->assertSame(['total', 'limit', 'offset', 'has_more'], array_keys($pagination));
    $this->assertSame(2, $pagination['total']);
    $this->assertSame(50, $pagination['limit'], 'limit defaults to 50');
    $this->assertSame(0, $pagination['offset']);
    $this->assertFalse($pagination['has_more']);

    $rows = $this->assertArrayPathList($payload, 'data');
    $this->assertCount(2, $rows);
    foreach ($rows as $row) {
      $this->assertSame(self::WORKFLOW_KEYS, array_keys($row));
    }
  }

  /**
   * Every workflow-returning endpoint publishes the same keys, in order.
   *
   * The twelfth key, `interface`, is present iff the workflow declares ports.
   * One private builder (`buildWorkflowResponseData()`) now backs all four
   * surfaces (list, create, read, update), so a key added to one surface and
   * forgotten in another cannot happen by construction — this test still
   * compares them against one another rather than trusting that.
   */
  public function testEveryWorkflowSurfaceSharesOneKeySet(): void {
    $created = $this->controller()->createWorkflow($this->jsonRequest([
      'id' => 'wf_shape',
      'name' => 'Shape',
      'description' => 'A described workflow',
      'nodes' => $this->twoCalculatorNodes(),
      'edges' => [$this->connectingEdge()],
      'metadata' => ['tags' => ['alpha']],
    ]));
    $this->assertSame(Response::HTTP_CREATED, $created->getStatusCode(), (string) $created->getContent());

    $read = $this->controller()->getWorkflow($this->getRequest(), 'wf_shape');
    $updated = $this->controller()->updateWorkflow(
      $this->jsonRequest(['name' => 'Shape renamed']),
      'wf_shape',
    );
    $this->assertSame(Response::HTTP_OK, $updated->getStatusCode(), (string) $updated->getContent());

    $listRow = $this->assertArrayPathList($this->getJsonArray(
      $this->controller()->getWorkflows($this->getRequest()),
    ), 'data')[0];

    $surfaces = [
      'createWorkflow' => $this->successData($created),
      'getWorkflow' => $this->successData($read),
      'updateWorkflow' => $this->successData($updated),
      'getWorkflows[0]' => $listRow,
    ];
    foreach ($surfaces as $name => $object) {
      $this->assertSame(self::WORKFLOW_KEYS, array_keys($object), $name . ' publishes the workflow key set.');
      $this->assertIsString($object['id']);
      $this->assertIsString($object['name']);
      $this->assertIsString($object['description']);
      $this->assertIsArray($object['nodes']);
      $this->assertIsArray($object['edges']);
      $this->assertIsArray($object['metadata']);
      $this->assertIsInt($object['created']);
      $this->assertIsInt($object['changed']);
      $this->assertIsInt($object['uid']);
      $this->assertIsString($object['revision']);
      $can = $this->assertArrayPathArray($object, 'can');
      $this->assertSame(['save', 'run'], array_keys($can));
      $this->assertIsBool($can['save']);
      $this->assertIsBool($can['run']);
    }

    // `metadata` is the read-side value, not the stored one: the editor
    // bookkeeping preSave strips is folded back in on every one of the four.
    foreach ($surfaces as $name => $object) {
      $metadata = $this->assertArrayPathArray($object, 'metadata');
      $this->assertSame('flowdrop', $metadata['format'] ?? NULL, $name);
      $this->assertSame('1.0.0', $metadata['schemaVersion'] ?? NULL, $name);
      $this->assertSame(['alpha'], $metadata['tags'] ?? NULL, $name);
    }

    // Nodes come back enriched (the resolver re-injects the canvas type),
    // which is why the response `nodes` is not byte-equal to what was stored.
    $nodes = $this->assertArrayPathList($surfaces['getWorkflow'], 'nodes');
    $this->assertCount(2, $nodes);
    $this->assertSame('universalNode', $nodes[0]['type'] ?? NULL);

    // A workflow that DOES declare ports publishes the twelfth key
    // (`interface`) uniformly across the same four surfaces.
    $createdWithPorts = $this->controller()->createWorkflow($this->jsonRequest([
      'id' => 'wf_shape_iface',
      'name' => 'Shape with interface',
      'nodes' => $this->twoCalculatorNodes(),
      'interface' => [
        'inputs' => [
          ['id' => 'numbers', 'bindings' => [['nodeId' => 'calc1', 'portId' => 'values']]],
        ],
      ],
    ]));
    $this->assertSame(Response::HTTP_CREATED, $createdWithPorts->getStatusCode(), (string) $createdWithPorts->getContent());

    $readWithPorts = $this->controller()->getWorkflow($this->getRequest(), 'wf_shape_iface');
    $updatedWithPorts = $this->controller()->updateWorkflow(
      $this->jsonRequest(['name' => 'Shape with interface renamed']),
      'wf_shape_iface',
    );
    $this->assertSame(Response::HTTP_OK, $updatedWithPorts->getStatusCode(), (string) $updatedWithPorts->getContent());

    $listRowWithPorts = NULL;
    foreach ($this->assertArrayPathList($this->getJsonArray(
      $this->controller()->getWorkflows($this->getRequest()),
    ), 'data') as $row) {
      if (($row['id'] ?? NULL) === 'wf_shape_iface') {
        $listRowWithPorts = $row;
      }
    }
    $this->assertIsArray($listRowWithPorts);

    $surfacesWithPorts = [
      'createWorkflow' => $this->successData($createdWithPorts),
      'getWorkflow' => $this->successData($readWithPorts),
      'updateWorkflow' => $this->successData($updatedWithPorts),
      'getWorkflows[]' => $listRowWithPorts,
    ];
    $expectedKeysWithInterface = [...self::WORKFLOW_KEYS, 'interface'];
    foreach ($surfacesWithPorts as $name => $object) {
      $this->assertIsArray($object, $name . ' is an array.');
      $this->assertSame($expectedKeysWithInterface, array_keys($object), $name . ' publishes the workflow key set plus interface.');
      $this->assertArrayHasKey('inputs', $this->assertArrayPathArray($object, 'interface'));
    }
  }

  /**
   * A PUT carrying the current `revision` succeeds and reports the new one.
   */
  public function testUpdateWithCurrentRevisionSucceedsAndReturnsNewRevision(): void {
    $created = $this->controller()->createWorkflow($this->jsonRequest([
      'id' => 'wf_rev_ok',
      'name' => 'Revisioned',
    ]));
    $revision = $this->successData($created)['revision'];
    $this->assertIsString($revision);

    $updated = $this->controller()->updateWorkflow(
      $this->jsonRequest(['name' => 'Revisioned renamed', 'revision' => $revision]),
      'wf_rev_ok',
    );
    $this->assertSame(Response::HTTP_OK, $updated->getStatusCode(), (string) $updated->getContent());
    $data = $this->successData($updated);
    $this->assertSame('Revisioned renamed', $data['name']);
    $this->assertIsString($data['revision']);
  }

  /**
   * A PUT carrying a stale `revision` is refused with 409 CONFLICT.
   *
   * The entity is untouched: neither the label nor the changed timestamp
   * moves, so the caller can safely reload and retry.
   */
  public function testUpdateWithStaleRevisionIsRefusedWithConflict(): void {
    $created = $this->controller()->createWorkflow($this->jsonRequest([
      'id' => 'wf_rev_stale',
      'name' => 'Original',
    ]));
    $originalData = $this->successData($created);
    $originalChanged = $originalData['changed'];

    $response = $this->controller()->updateWorkflow(
      $this->jsonRequest(['name' => 'Attempted rename', 'revision' => 'not-the-real-stamp']),
      'wf_rev_stale',
    );
    $this->assertSame(Response::HTTP_CONFLICT, $response->getStatusCode());

    $payload = $this->getJsonArray($response);
    $this->assertSame(['success', 'error', 'error_code', 'details'], array_keys($payload));
    $this->assertFalse($payload['success']);
    $this->assertSame(WorkflowErrorCode::CONFLICT, $payload['error_code']);
    $details = $this->assertArrayPathArray($payload, 'details');
    $this->assertSame(['current', 'sent'], array_keys($details));
    $this->assertSame('not-the-real-stamp', $details['sent']);

    // The entity is genuinely untouched.
    $reloaded = $this->storage()->loadUnchanged('wf_rev_stale');
    $this->assertInstanceOf(FlowDropWorkflow::class, $reloaded);
    $this->assertSame('Original', $reloaded->label());
    $this->assertSame($originalChanged, $reloaded->getChanged());
  }

  /**
   * A PUT with no `revision` at all still succeeds (last-write-wins).
   */
  public function testUpdateWithoutRevisionStillSucceeds(): void {
    $this->controller()->createWorkflow($this->jsonRequest([
      'id' => 'wf_no_rev',
      'name' => 'No revision sent',
    ]));

    $response = $this->controller()->updateWorkflow(
      $this->jsonRequest(['name' => 'Renamed without revision']),
      'wf_no_rev',
    );
    $this->assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
    $this->assertSame('Renamed without revision', $this->successData($response)['name']);
  }

  /**
   * The `can.save`/`can.run` keys reflect the current user's permissions.
   *
   * `execute flowdrop_workflow` is defined by flowdrop_workflow.permissions.yml
   * itself (see flowdrop_workflow.routing.yml's run route requirement), so no
   * extra module is needed in $modules to exercise it.
   */
  public function testCanSaveAndCanRunReflectPermissions(): void {
    $this->controller()->createWorkflow($this->jsonRequest([
      'id' => 'wf_can',
      'name' => 'Can-gated',
    ]));

    // The setUp user has only `view flowdrop_workflow`.
    $viewOnly = $this->successData($this->controller()->getWorkflow($this->getRequest(), 'wf_can'));
    $viewOnlyCan = $this->assertArrayPathArray($viewOnly, 'can');
    $this->assertFalse($viewOnlyCan['save']);
    $this->assertFalse($viewOnlyCan['run']);

    // A user with edit + execute gets both TRUE.
    $this->setCurrentUser($this->createUser([
      'view flowdrop_workflow',
      'edit flowdrop_workflow',
      'execute flowdrop_workflow',
    ]));
    $editor = $this->successData($this->controller()->getWorkflow($this->getRequest(), 'wf_can'));
    $editorCan = $this->assertArrayPathArray($editor, 'can');
    $this->assertTrue($editorCan['save']);
    $this->assertTrue($editorCan['run']);
  }

  /**
   * The `limit` is clamped to 1..100 and `offset` to >= 0, silently.
   *
   * Out-of-range paging is corrected rather than refused, so the clamped
   * values must be what the pagination block reports — a client that asked
   * for 1000 and is served 100 has to be told 100 or its "has_more"
   * arithmetic is wrong.
   */
  public function testPagingParametersAreClampedAndReported(): void {
    $this->createWorkflowEntity('wf_p1', 'One');
    $this->createWorkflowEntity('wf_p2', 'Two');
    $this->createWorkflowEntity('wf_p3', 'Three');

    $cases = [
      // Requested limit/offset => reported limit/offset.
      ['1000', '0', 100, 0],
      ['0', '0', 1, 0],
      ['-5', '-5', 1, 0],
      ['2', '1', 2, 1],
    ];
    foreach ($cases as [$limit, $offset, $expectedLimit, $expectedOffset]) {
      $payload = $this->getJsonArray(
        $this->controller()->getWorkflows($this->getRequest(['limit' => $limit, 'offset' => $offset])),
      );
      $pagination = $this->assertArrayPathArray($payload, 'pagination');
      $this->assertSame($expectedLimit, $pagination['limit'], 'limit=' . $limit);
      $this->assertSame($expectedOffset, $pagination['offset'], 'offset=' . $offset);
      $this->assertSame(3, $pagination['total'], 'total is the unpaginated count');
    }

    // `total` is counted before pagination, so `has_more` is meaningful: a
    // page of 1 out of 3 rows must not report itself as the last page.
    $payload = $this->getJsonArray(
      $this->controller()->getWorkflows($this->getRequest(['limit' => '1'])),
    );
    $this->assertCount(1, $this->assertArrayPathList($payload, 'data'));
    $this->assertTrue($this->assertArrayPath($payload, 'pagination.has_more'));
  }

  /**
   * A `search` term filters the list, the count and the pagination together.
   *
   * `flowdrop_workflow` is a CONFIG entity, so this is a config entity query,
   * and `Drupal\Core\Config\Entity\Query\Condition` implements a closed
   * operator set — `=`, `<>`, `<`, `>`, `<=`, `>=`, `IN`, `NOT IN`,
   * `STARTS_WITH`, `CONTAINS`, `ENDS_WITH`. `LIKE` is not in it, which is why
   * `->condition('label', '%term%', 'LIKE')` used to raise
   * `QueryException: Invalid condition operator` from the *count* query, get
   * swallowed by the method's `catch (\Exception)` backstop, and answer
   * `500 Failed to fetch workflows` for every non-empty term.
   *
   * `CONTAINS` compiles to `str_contains()` over values both sides of which
   * `Condition` has already lowercased, so matching is case-insensitive and
   * the term is a LITERAL substring: no LIKE escaping and no `%…%` wrapping,
   * both of which were SQL-query idioms this storage never ran. The `%` and
   * `_` cases below are what prove the escaping removal was a correction and
   * not merely tidying — under the old operand they would have been wildcards.
   *
   * The same condition is applied to the count query and to the result query,
   * so `pagination.total` describes the filtered set, not the whole table.
   */
  public function testSearchFiltersTheListCaseInsensitivelyAndLiterally(): void {
    $this->createWorkflowEntity('wf_s1', 'Invoice pipeline');
    $this->createWorkflowEntity('wf_s2', 'Newsletter');
    $this->createWorkflowEntity('wf_s3', 'Invoice archive');
    $this->createWorkflowEntity('wf_s4', '100% coverage');
    $this->createWorkflowEntity('wf_s5', 'snake_case report');

    // A term matching exactly one workflow returns exactly that one.
    $this->assertSearchMatches('Newsletter', ['wf_s2']);
    // A term matching several returns all of them.
    $this->assertSearchMatches('Invoice', ['wf_s1', 'wf_s3']);
    // Substring, not prefix: CONTAINS matches mid-label too.
    $this->assertSearchMatches('pipeline', ['wf_s1']);

    // Observed, not assumed: `Condition` lowercases both the stored value and
    // the term before `str_contains()`, so every casing of a term matches.
    $this->assertSearchMatches('invoice', ['wf_s1', 'wf_s3']);
    $this->assertSearchMatches('INVOICE', ['wf_s1', 'wf_s3']);
    $this->assertSearchMatches('iNvOiCe', ['wf_s1', 'wf_s3']);

    // `%` and `_` are literal characters, not wildcards: each matches only the
    // label that really contains it, and neither matches everything.
    $this->assertSearchMatches('%', ['wf_s4']);
    $this->assertSearchMatches('100%', ['wf_s4']);
    $this->assertSearchMatches('_', ['wf_s5']);
    $this->assertSearchMatches('snake_case', ['wf_s5']);
    // A wildcard reading of '_nvoice' would match 'Invoice'; a literal one
    // matches nothing.
    $this->assertSearchMatches('_nvoice', []);

    // A non-matching term is an empty list with a coherent pagination block,
    // not a 404 and not an error envelope.
    $payload = $this->assertSearchMatches('nothing here', []);
    $pagination = $this->assertArrayPathArray($payload, 'pagination');
    $this->assertSame(['total', 'limit', 'offset', 'has_more'], array_keys($pagination));
    $this->assertSame(0, $pagination['total']);
    $this->assertSame(50, $pagination['limit']);
    $this->assertSame(0, $pagination['offset']);
    $this->assertFalse($pagination['has_more']);

    // An array-valued `?search[]=` never reaches the query: the door reads it
    // through the scalar accessor and names the refusal itself. API-7 — a
    // failure the door can classify is answered as that classification, so
    // this is a 400 in the door's own envelope, not the generic 500 the
    // `catch (\Exception)` backstop used to produce. `limit` and `offset` are
    // read the same way and refuse the same way.
    foreach (['search', 'limit', 'offset'] as $parameter) {
      $response = $this->controller()->getWorkflows(
        Request::create('/api/flowdrop/workflows', 'GET', [$parameter => ['a']]),
      );
      $this->assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode(), $parameter);
      $payload = $this->getJsonArray($response);
      $this->assertSame(['success', 'error', 'error_code'], array_keys($payload), $parameter);
      $this->assertFalse($payload['success'], $parameter);
      $this->assertSame(ApiErrorCode::INVALID_QUERY_PARAMETER, $payload['error_code'], $parameter);
      $this->assertSame(
        sprintf('The "%s" query parameter must be a single value.', $parameter),
        $payload['error'],
      );
    }

    // A falsy search term is not a search: `if ($search)` skips the condition
    // for '' and for the literal '0', so those still serve the full list.
    foreach (['', '0'] as $falsy) {
      $payload = $this->getJsonArray(
        $this->controller()->getWorkflows($this->getRequest(['search' => $falsy])),
      );
      $this->assertSame(5, $this->assertArrayPath($payload, 'pagination.total'), 'search=' . var_export($falsy, TRUE));
      $this->assertCount(5, $this->assertArrayPathList($payload, 'data'), 'search=' . var_export($falsy, TRUE));
    }
  }

  /**
   * An unknown id is a NotFoundHttpException on read, update and export.
   *
   * These three raise rather than return, so Symfony renders the 404 at the
   * real boundary; a `catch (\Exception)` backstop that swallowed them into a
   * 500 would be invisible to a returning-response assertion.
   */
  public function testUnknownWorkflowRaisesNotFoundOnEveryRoute(): void {
    $request = $this->getRequest();
    $calls = [
      'getWorkflow' => fn () => $this->controller()->getWorkflow($request, 'ghost'),
      'updateWorkflow' => fn () => $this->controller()->updateWorkflow($this->jsonRequest(['name' => 'x']), 'ghost'),
      'deleteWorkflow' => fn () => $this->controller()->deleteWorkflow($request, 'ghost'),
      'exportWorkflow' => fn () => $this->controller()->exportWorkflow($request, 'ghost'),
    ];

    foreach ($calls as $name => $call) {
      try {
        $call();
        $this->fail($name . ' must raise a 404 for an unknown id.');
      }
      catch (NotFoundHttpException $e) {
        $this->assertSame('Workflow not found', $e->getMessage(), $name);
        $this->assertSame(Response::HTTP_NOT_FOUND, $e->getStatusCode(), $name);
      }
    }
  }

  /**
   * Runs a thrown refusal through the API subscriber and returns the wire body.
   *
   * @return array<string, mixed>
   *   The decoded JSON body the client would receive.
   */
  private function wireBodyFor(\Throwable $exception, int $status): array {
    $event = new ExceptionEvent(
      $this->container->get('http_kernel'),
      Request::create('/api/flowdrop/workflows'),
      HttpKernelInterface::MAIN_REQUEST,
      $exception,
    );
    (new FlowDropApiExceptionSubscriber())->onException($event);
    $response = $event->getResponse();
    $this->assertNotNull($response, 'The subscriber answered the thrown refusal.');
    $this->assertSame($status, $response->getStatusCode());
    $decoded = json_decode((string) $response->getContent(), TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertIsArray($decoded);
    /** @var array<string, mixed> $decoded */
    return $decoded;
  }

  /**
   * Calls the closure, which must throw, and returns the wire body.
   *
   * @return array<string, mixed>
   *   The decoded JSON body the client would receive.
   */
  private function thrownRefusal(callable $call, int $status): array {
    try {
      $call();
    }
    catch (\Throwable $exception) {
      return $this->wireBodyFor($exception, $status);
    }
    $this->fail('The call must throw a refusal.');
  }

  /**
   * Every thrown body-shape 400 reaches the wire as INVALID_REQUEST_BODY.
   *
   * One code for all of them: the body decoded but cannot be acted on, and
   * the fix is in the body (VALIDATION_FAILED is a 422 with `details[]`,
   * which these never are). The message stays the per-case text.
   *
   * @param string $method
   *   Either "create" or "update".
   * @param array<string, mixed> $payload
   *   The request body.
   * @param string $message
   *   The expected refusal message.
   */
  #[DataProvider('thrownBadRequests')]
  public function testThrownBadRequestsCarryInvalidRequestBody(string $method, array $payload, string $message): void {
    $this->createWorkflowEntity('wf_exists', 'Existing');
    $body = $this->thrownRefusal(
      fn () => $method === 'create'
        ? $this->controller()->createWorkflow($this->jsonRequest($payload))
        : $this->controller()->updateWorkflow($this->jsonRequest($payload), 'wf_exists'),
      Response::HTTP_BAD_REQUEST,
    );
    $this->assertSame(['error', 'message', 'error_code'], array_keys($body));
    $this->assertSame($message, $body['message']);
    $this->assertSame(ApiErrorCode::INVALID_REQUEST_BODY, $body['error_code']);
  }

  /**
   * Data provider: one row per thrown 400 on the workflow door.
   *
   * @return array<string, array{0: string, 1: array<string, mixed>, 2: string}>
   *   Method (create|update), body, expected message.
   */
  public static function thrownBadRequests(): array {
    $two = [['nodeId' => 'n', 'portId' => 'p'], ['nodeId' => 'n', 'portId' => 'q']];
    $cases = [
      'name missing' => [[], 'Workflow name is required'],
      'name too long' => [
        ['name' => str_repeat('a', 256)],
        'Workflow name too long (max 255 characters)',
      ],
      'interface not an object' => [
        ['interface' => 'nope'],
        'interface must be an object',
      ],
      'inputs not an array' => [
        ['interface' => ['inputs' => 'nope']],
        'interface.inputs must be an array',
      ],
      'outputs not an array' => [
        ['interface' => ['outputs' => 'nope']],
        'interface.outputs must be an array',
      ],
      'input entry not an object' => [
        ['interface' => ['inputs' => ['nope']]],
        'interface.inputs[0] must be an object',
      ],
      'output entry not an object' => [
        ['interface' => ['outputs' => ['nope']]],
        'interface.outputs[0] must be an object',
      ],
      'entry id missing' => [
        ['interface' => ['inputs' => [['bindings' => []]]]],
        'interface.inputs[0].id is required',
      ],
      'bindings not an array' => [
        ['interface' => ['inputs' => [['id' => 'a', 'bindings' => 'nope']]]],
        'interface.inputs[0].bindings must be an array',
      ],
      'two bindings' => [
        ['interface' => ['inputs' => [['id' => 'a', 'bindings' => $two]]]],
        'interface.inputs[0] declares more than one binding; v1 accepts exactly one binding per entry',
      ],
      'binding incomplete' => [
        ['interface' => ['outputs' => [['id' => 'a', 'bindings' => [['nodeId' => 'n']]]]]],
        'interface.outputs[0].bindings[0] must include nodeId and portId',
      ],
    ];
    $rows = [];
    foreach (['create', 'update'] as $method) {
      foreach ($cases as $label => [$payload, $message]) {
        // Every case but the first two needs a valid name to get past it.
        if ($label !== 'name missing' && $label !== 'name too long') {
          $payload = ['name' => 'x'] + $payload;
        }
        $rows[$method . ': ' . $label] = [$method, $payload, $message];
      }
    }
    return $rows;
  }

  /**
   * The unknown-id 404s are relayed as NOT_FOUND, not minted by the door.
   *
   * `getWorkflow`, `updateWorkflow`, `deleteWorkflow` and `exportWorkflow`
   * throw a plain NotFoundHttpException; the subscriber maps it.
   */
  public function testUnknownWorkflowReachesTheWireAsNotFound(): void {
    $request = $this->getRequest();
    $calls = [
      'getWorkflow' => fn () => $this->controller()->getWorkflow($request, 'ghost'),
      'updateWorkflow' => fn () => $this->controller()->updateWorkflow($this->jsonRequest(['name' => 'x']), 'ghost'),
      'deleteWorkflow' => fn () => $this->controller()->deleteWorkflow($request, 'ghost'),
      'exportWorkflow' => fn () => $this->controller()->exportWorkflow($request, 'ghost'),
    ];
    foreach ($calls as $name => $call) {
      $body = $this->thrownRefusal($call, Response::HTTP_NOT_FOUND);
      $this->assertSame(ApiErrorCode::NOT_FOUND, $body['error_code'], $name);
    }
  }

  /**
   * Delete answers `{success: true, data: null}` and really removes the row.
   *
   * The null `data` is the shape, not an oversight: the envelope is uniform
   * across the surface, so a client parses the same two keys on every 2xx.
   */
  public function testDeleteAnswersTheNullDataEnvelope(): void {
    $this->createWorkflowEntity('wf_del', 'Doomed');

    $response = $this->controller()->deleteWorkflow($this->getRequest(), 'wf_del');

    $this->assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
    $payload = $this->getJsonArray($response);
    $this->assertSame(['success', 'data'], array_keys($payload));
    $this->assertTrue($payload['success']);
    $this->assertNull($payload['data']);

    $this->assertNull($this->storage()->loadUnchanged('wf_del'));
  }

  /**
   * Export answers an unsigned envelope inside the success wrapper.
   *
   * `signature` is present and NULL, not absent: signing is an off-site
   * publisher operation, and an absent key would read as "unknown" rather
   * than "deliberately unsigned".
   */
  public function testExportAnswersAnUnsignedBundleEnvelope(): void {
    $created = $this->controller()->createWorkflow($this->jsonRequest([
      'id' => 'wf_export',
      'name' => 'Exportable',
      'nodes' => $this->twoCalculatorNodes(),
      'edges' => [$this->connectingEdge()],
    ]));
    $this->assertSame(Response::HTTP_CREATED, $created->getStatusCode(), (string) $created->getContent());

    $data = $this->successData($this->controller()->exportWorkflow($this->getRequest(), 'wf_export'));

    $this->assertSame(['format', 'payload', 'signature'], array_keys($data));
    $this->assertSame(BundleVerifier::FORMAT, $data['format']);
    $this->assertNull($data['signature']);

    $payload = $this->assertArrayPathArray($data, 'payload');
    $this->assertSame(['publisher', 'requires', 'flow'], array_keys($payload));
    $this->assertSame('', $payload['publisher']);
    $this->assertSame([self::REAL_PLUGIN], $payload['requires']);

    $flow = $this->assertArrayPathArray($payload, 'flow');
    $this->assertSame(
      ['id', 'label', 'description', 'nodes', 'edges', 'input_ports', 'output_ports', 'metadata'],
      array_keys($flow),
    );
    $this->assertSame('wf_export', $flow['id']);
    $this->assertSame('Exportable', $flow['label']);
  }

  // ---------------------------------------------------------------------
  // Import outcome mapping (STORE-9), through the real door.
  // ---------------------------------------------------------------------

  /**
   * An applied import answers 201 with the id, signature and manifest.
   */
  public function testAppliedImportAnswers201WithTheAppliedShape(): void {
    $this->trustPublisher('acme');
    $response = $this->importThroughHttpDoor($this->sign($this->payload([$this->ghostFreeNode()], 'acme')));

    $this->assertSame(Response::HTTP_CREATED, $response->getStatusCode(), (string) $response->getContent());
    $data = $this->successData($response);

    $this->assertSame(['id', 'signature', 'generated_node_types', 'manifest'], array_keys($data));
    $this->assertSame('imported_flow', $data['id']);
    $this->assertIsArray($data['generated_node_types']);
    $this->assertIsArray($data['manifest']);
    $this->assertSignatureBlock($data);

    $this->assertInstanceOf(FlowDropWorkflow::class, $this->storage()->load('imported_flow'));
  }

  /**
   * A dry run answers 200 with `dry_run`/`can_apply` and writes nothing.
   *
   * Both spellings of the flag are honoured — in the body and as a query
   * parameter — and the query parameter wins when both are present, which is
   * the branch a `?dry_run=1` link exercises.
   */
  public function testDryRunPreflightAnswersTheCanApplyShape(): void {
    $this->trustPublisher('acme');
    $bundle = $this->sign($this->payload([$this->ghostFreeNode()], 'acme'));

    // Flag in the body.
    $data = $this->successData($this->importThroughHttpDoor($bundle + ['dry_run' => TRUE]));
    $this->assertSame(['dry_run', 'can_apply', 'signature', 'manifest'], array_keys($data));
    $this->assertTrue($data['dry_run']);
    $this->assertTrue($data['can_apply']);
    $this->assertIsArray($data['manifest']);
    $this->assertSignatureBlock($data);
    $this->assertNull($this->storage()->load('imported_flow'), 'A dry run writes nothing.');

    // Flag in the query string, with the body saying otherwise: the query
    // parameter is consulted first, so this is still a preflight.
    $data = $this->successData(
      $this->importThroughHttpDoor($bundle + ['dry_run' => FALSE], ['dry_run' => 'true']),
    );
    $this->assertTrue($data['dry_run']);
    $this->assertNull($this->storage()->load('imported_flow'));
  }

  /**
   * An unsupported envelope format is 422, with no signature block.
   *
   * The refusal happens before verification, so this arm answers the plain
   * `{success, error}` envelope rather than the signature-carrying one — the
   * two 422s on this endpoint are NOT the same shape.
   */
  public function testUnsupportedFormatAnswersUnprocessableWithoutSignature(): void {
    $response = $this->importThroughHttpDoor(['payload' => $this->payload([$this->ghostFreeNode()])]);

    $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode());
    $payload = $this->getJsonArray($response);
    $this->assertSame(['success', 'error', 'error_code'], array_keys($payload));
    $this->assertFalse($payload['success']);
    $this->assertSame('Unsupported bundle format', $payload['error']);
    $this->assertSame(WorkflowErrorCode::BUNDLE_FORMAT_UNSUPPORTED, $payload['error_code']);
  }

  /**
   * A bundle needing an uninstalled module is 422 carrying the manifest.
   *
   * Reported *before* validation, so the caller learns "install this module"
   * rather than a pile of structural errors caused by the absence.
   */
  public function testMissingCapabilityAnswers422WithTheManifest(): void {
    $this->trustPublisher('acme');
    $ghost = [
      'id' => 'g.1',
      'data' => ['metadata' => ['node_type_id' => 'ghost', 'executor_plugin' => 'ghost_module:ghost']],
    ];
    $response = $this->importThroughHttpDoor($this->sign($this->payload([$ghost], 'acme')));

    $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode());
    $payload = $this->getJsonArray($response);
    $this->assertSame(['success', 'error', 'error_code', 'signature', 'manifest'], array_keys($payload));
    $this->assertFalse($payload['success']);
    $this->assertSame('Required processors are not installed', $payload['error']);
    $this->assertSame(WorkflowErrorCode::BUNDLE_CAPABILITY_MISSING, $payload['error_code']);
    $this->assertSignatureBlock($payload);
    $this->assertIsArray($payload['manifest']);

    $this->assertNull($this->storage()->load('imported_flow'));
  }

  // ---------------------------------------------------------------------
  // Helpers.
  // ---------------------------------------------------------------------

  /**
   * Asserts which workflow ids a search term serves, and its reported total.
   *
   * @param string $term
   *   The search term.
   * @param array<int, string> $expectedIds
   *   The ids the term must serve, in any order.
   *
   * @return array<string, mixed>
   *   The decoded response payload, for further assertions.
   */
  private function assertSearchMatches(string $term, array $expectedIds): array {
    $response = $this->controller()->getWorkflows($this->getRequest(['search' => $term]));
    $this->assertSame(
      Response::HTTP_OK,
      $response->getStatusCode(),
      'search=' . $term . ' => ' . (string) $response->getContent(),
    );

    $payload = $this->getJsonArray($response);
    $rows = $this->assertArrayPathList($payload, 'data');
    $ids = [];
    foreach ($rows as $row) {
      $id = $row['id'] ?? NULL;
      $this->assertIsString($id);
      $ids[] = $id;
    }
    sort($ids);
    $sortedExpected = $expectedIds;
    sort($sortedExpected);

    $this->assertSame($sortedExpected, $ids, 'search=' . $term . ' serves the matching workflows.');
    $this->assertSame(
      count($expectedIds),
      $this->assertArrayPath($payload, 'pagination.total'),
      'search=' . $term . ' counts the filtered set, not the whole table.',
    );

    return $payload;
  }

  /**
   * Asserts the three-key signature block every verified arm carries.
   *
   * @param array<string, mixed> $payload
   *   The decoded body (or `data` section) carrying the block.
   */
  private function assertSignatureBlock(array $payload): void {
    $signature = $this->assertArrayPathArray($payload, 'signature');
    $this->assertSame(['status', 'key_id', 'reason'], array_keys($signature));
    $this->assertIsString($signature['status']);
  }

  /**
   * Asserts the success envelope and returns the `data` section.
   *
   * @return array<string, mixed>
   *   The decoded `data` section.
   */
  private function successData(JsonResponse $response): array {
    $payload = $this->getJsonArray($response);
    $this->assertSame(['success', 'data'], array_keys($payload));
    $this->assertTrue($payload['success']);

    return $this->assertArrayPathArray($payload, 'data');
  }

  /**
   * Builds a GET request carrying the given query parameters.
   *
   * @param array<string, string> $query
   *   The query parameters.
   */
  private function getRequest(array $query = []): Request {
    return Request::create('/api/flowdrop/workflows', 'GET', $query);
  }

  /**
   * Builds a JSON request carrying the given payload.
   *
   * @param array<string, mixed> $payload
   *   The request body.
   * @param array<string, string> $query
   *   The query parameters.
   */
  private function jsonRequest(array $payload, array $query = []): Request {
    // The query string has to ride in the URI: Symfony's Request::create()
    // routes its $parameters argument into the *request* bag for a POST, so a
    // parameter passed there would never reach `$request->query`.
    $uri = '/api/flowdrop/workflows' . ($query === [] ? '' : '?' . http_build_query($query));

    return Request::create(
      $uri,
      'POST',
      [],
      [],
      [],
      ['CONTENT_TYPE' => 'application/json'],
      (string) json_encode($payload),
    );
  }

  /**
   * Runs a bundle through the real import endpoint.
   *
   * @param array<string, mixed> $bundle
   *   The bundle envelope.
   * @param array<string, string> $query
   *   The query parameters.
   */
  private function importThroughHttpDoor(array $bundle, array $query = []): JsonResponse {
    return $this->controller()->importWorkflow($this->jsonRequest($bundle, $query));
  }

  /**
   * Returns a fresh controller instance, built the way the router builds it.
   */
  private function controller(): WorkflowsController {
    return WorkflowsController::create($this->container);
  }

  /**
   * Returns the workflow storage handler.
   */
  private function storage(): EntityStorageInterface {
    return $this->entityTypeManager->getStorage('flowdrop_workflow');
  }

  /**
   * Persists a minimal workflow directly through storage.
   */
  private function createWorkflowEntity(string $id, string $label): void {
    $this->storage()->create(['id' => $id, 'label' => $label])->save();
  }

  /**
   * Registers the test key as an enabled trusted publisher.
   */
  private function trustPublisher(string $keyId): void {
    FlowDropTrustedPublisher::create([
      'id' => $keyId,
      'label' => ucfirst($keyId),
      'public_key' => base64_encode($this->publicKey),
      'enabled' => TRUE,
    ])->save();
  }

  /**
   * Signs a payload into a trusted bundle.
   *
   * @param array<string, mixed> $payload
   *   The payload.
   *
   * @return array<string, mixed>
   *   The signed bundle envelope.
   */
  private function sign(array $payload): array {
    $signer = new BundleSigner(new BundleCanonicalizer());
    $publisher = $payload['publisher'] ?? '';

    return $signer->sign($payload, is_scalar($publisher) ? (string) $publisher : '', $this->secretKey);
  }

  /**
   * Builds a flow payload around the given nodes.
   *
   * @param array<int, array<string, mixed>> $nodes
   *   The workflow nodes.
   * @param string $publisher
   *   The publisher key id to stamp into the payload.
   *
   * @return array<string, mixed>
   *   The bundle payload.
   */
  private function payload(array $nodes, string $publisher = ''): array {
    return [
      'publisher' => $publisher,
      'flow' => [
        'id' => 'imported_flow',
        'label' => 'Imported Flow',
        'nodes' => $nodes,
        'edges' => [],
      ],
    ];
  }

  /**
   * A calculator node with full metadata (lets node-type generation succeed).
   *
   * @return array<string, mixed>
   *   The node.
   */
  private function ghostFreeNode(): array {
    return [
      'id' => 'calc.1',
      'data' => [
        'metadata' => [
          'node_type_id' => 'calculator',
          'executor_plugin' => self::REAL_PLUGIN,
          'name' => 'Calculator',
          'inputs' => [['id' => 'values', 'name' => 'Values', 'dataType' => 'array']],
          'configSchema' => [
            'type' => 'object',
            'properties' => [
              'operation' => ['type' => 'string', 'default' => 'add'],
              'precision' => ['type' => 'integer', 'default' => 2],
            ],
            'required' => [],
          ],
          'config' => ['operation' => 'add', 'precision' => 2],
          'outputs' => [['id' => 'result', 'name' => 'Result', 'dataType' => 'number']],
        ],
      ],
    ];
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
