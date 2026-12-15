<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_workflow\Unit\Controller\Api;

use Drupal\Component\Plugin\Exception\PluginNotFoundException;
use Drupal\Core\Cache\CacheableJsonResponse;
use Drupal\Core\Cache\Context\CacheContextsManager;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\flowdrop\Controller\Api\ApiErrorCode;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\FlowDropNodeProcessorInterface;
use Drupal\flowdrop\Service\FlowDropNodeProcessorPluginManager;
use Drupal\flowdrop_node_type\Service\NodeMetadataResolver;
use Drupal\flowdrop_workflow\Controller\Api\WorkflowSchemaController;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tests the GET /api/flowdrop/workflows/{id}/schema endpoint.
 *
 * Assertions bind to the exact payload shape (`schema_version` /
 * `parameter_schema` / `output_schema`, snake_case, verbatim) rather than
 * only the status code — the FlowDrop editor (a different repository with
 * its own release cadence) is the consumer, so a silently renamed or
 * re-shaped key breaks it with no local signal here.
 *
 * Covers spec-registry: MAN-5 (the stored snapshot is annotation-free by
 * default; `?annotated=1` is the only path that ever reattaches title /
 * description onto it) and MAN-6 (the reattachment is fill-if-absent —
 * an already-authored annotation always wins over the live plugin's)
 *
 * @group flowdrop_workflow
 */
#[Group('flowdrop_workflow')]
#[CoversClass(WorkflowSchemaController::class)]
class WorkflowSchemaControllerTest extends UnitTestCase {

  use ProphecyTrait;

  /**
   * The mocked node processor plugin manager.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<FlowDropNodeProcessorPluginManager>
   */
  private $pluginManager;

  /**
   * The mocked node metadata resolver.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<NodeMetadataResolver>
   */
  private $metadataResolver;

  /**
   * The mocked entity storage for flowdrop_workflow entities.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<EntityStorageInterface>
   */
  private $storage;

  /**
   * The controller under test.
   */
  private WorkflowSchemaController $controller;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->pluginManager = $this->prophesize(FlowDropNodeProcessorPluginManager::class);
    $this->metadataResolver = $this->prophesize(NodeMetadataResolver::class);

    $this->storage = $this->prophesize(EntityStorageInterface::class);
    $entityTypeManager = $this->prophesize(EntityTypeManagerInterface::class);
    $entityTypeManager->getStorage('flowdrop_workflow')->willReturn($this->storage->reveal());

    // CacheableMetadata::addCacheContexts() validates tokens against this
    // service; the controller always calls it, annotated or not.
    $cacheContextsManager = $this->prophesize(CacheContextsManager::class);
    $cacheContextsManager->assertValidTokens(Argument::any())->willReturn(TRUE);

    $container = new ContainerBuilder();
    $container->set('entity_type.manager', $entityTypeManager->reveal());
    $container->set('cache_contexts_manager', $cacheContextsManager->reveal());
    \Drupal::setContainer($container);

    $this->controller = new WorkflowSchemaController(
      $this->pluginManager->reveal(),
      $this->metadataResolver->reveal(),
    );
  }

  /**
   * Builds a minimal workflow entity mock.
   *
   * @param string $version
   *   The schema version.
   * @param array<string, mixed>|null $parameterSchema
   *   The stored parameter schema snapshot.
   * @param array<string, mixed>|null $outputSchema
   *   The stored output schema snapshot.
   * @param list<array<string, mixed>> $inputPorts
   *   Input exposure entries.
   * @param list<array<string, mixed>> $outputPorts
   *   Output exposure entries.
   * @param list<array<string, mixed>> $nodes
   *   Stored workflow nodes.
   *
   * @return \Drupal\flowdrop_workflow\WorkflowDefinitionInterface
   *   The revealed workflow mock.
   */
  private function buildWorkflow(
    string $version = '1.0.0',
    ?array $parameterSchema = NULL,
    ?array $outputSchema = NULL,
    array $inputPorts = [],
    array $outputPorts = [],
    array $nodes = [],
  ): WorkflowDefinitionInterface {
    $workflow = $this->prophesize(WorkflowDefinitionInterface::class);
    $workflow->getSchemaVersion()->willReturn($version);
    $workflow->getParameterSchema()->willReturn($parameterSchema);
    $workflow->getOutputSchema()->willReturn($outputSchema);
    $workflow->getInputPorts()->willReturn($inputPorts);
    $workflow->getOutputPorts()->willReturn($outputPorts);
    $workflow->getNodes()->willReturn($nodes);
    return $workflow->reveal();
  }

  /**
   * Builds a GET request against the schema endpoint.
   *
   * @param array<string, string> $query
   *   Query-string parameters.
   * @param string|null $ifNoneMatch
   *   An If-None-Match header value, if any.
   *
   * @return \Symfony\Component\HttpFoundation\Request
   *   The built request.
   */
  private function request(array $query = [], ?string $ifNoneMatch = NULL): Request {
    $request = Request::create('/api/flowdrop/workflows/wf-1/schema', 'GET', $query);
    if ($ifNoneMatch !== NULL) {
      $request->headers->set('If-None-Match', $ifNoneMatch);
    }
    return $request;
  }

  /**
   * Narrows a decoded `properties[$port]` fragment for a schema side.
   *
   * @param mixed $payload
   *   The decoded JSON payload.
   * @param string $schemaKey
   *   Either 'parameter_schema' or 'output_schema'.
   * @param string $portName
   *   The property name to extract.
   *
   * @return array<mixed>
   *   The narrowed fragment.
   */
  private function fragmentAt(mixed $payload, string $schemaKey, string $portName): array {
    $this->assertIsArray($payload);
    $schema = $payload[$schemaKey];
    $this->assertIsArray($schema);
    $properties = $schema['properties'];
    $this->assertIsArray($properties);
    $fragment = $properties[$portName];
    $this->assertIsArray($fragment);
    return $fragment;
  }

  /**
   * Narrows a decoded schema side's `properties` array.
   *
   * @param mixed $payload
   *   The decoded JSON payload.
   * @param string $schemaKey
   *   Either 'parameter_schema' or 'output_schema'.
   *
   * @return array<mixed>
   *   The narrowed properties array.
   */
  private function propertiesOf(mixed $payload, string $schemaKey): array {
    $this->assertIsArray($payload);
    $schema = $payload[$schemaKey];
    $this->assertIsArray($schema);
    $properties = $schema['properties'];
    $this->assertIsArray($properties);
    return $properties;
  }

  /**
   * A missing workflow answers 404 with the exact error envelope.
   *
   * This is a bare `{error: ...}` shape, NOT the `{success, error}` envelope
   * `ApiResponseTrait` gives every other controller — pinned explicitly so a
   * "helpful" future alignment doesn't silently change a key the editor reads.
   * API-8 adds `error_code` beside `error` and nothing else: no `success`, and
   * no `message` this door never had.
   *
   * Covers spec-registry: META-5 (the schema door's 404 is `{error,
   * error_code}`, trailing full stop included)
   * Covers spec-registry: API-8
   */
  public function testWorkflowNotFound(): void {
    $this->storage->load('wf-1')->willReturn(NULL);

    $response = $this->controller->getSchema('wf-1', $this->request());
    $payload = json_decode((string) $response->getContent(), TRUE);
    $this->assertIsArray($payload);

    $this->assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
    $this->assertSame([
      'error' => 'Workflow not found.',
      'error_code' => ApiErrorCode::NOT_FOUND,
    ], $payload);
  }

  /**
   * The default response carries exactly three snake_case top-level keys.
   *
   * The stored snapshots come through verbatim.
   *
   * Covers spec-registry: META-4 (the schema door publishes a bare document,
   * not the {success, data} envelope, and its keys are snake_case)
   */
  public function testDefaultResponseShape(): void {
    $parameterSchema = ['type' => 'object', 'properties' => ['name' => ['type' => 'string']]];
    $outputSchema = ['type' => 'object', 'properties' => ['result' => ['type' => 'string']]];
    $workflow = $this->buildWorkflow('2.1.0', $parameterSchema, $outputSchema);
    $this->storage->load('wf-1')->willReturn($workflow);

    $response = $this->controller->getSchema('wf-1', $this->request());
    $payload = json_decode((string) $response->getContent(), TRUE);
    $this->assertIsArray($payload);

    $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
    $this->assertSame(['schema_version', 'parameter_schema', 'output_schema'], array_keys($payload));
    $this->assertSame('2.1.0', $payload['schema_version']);
    $this->assertSame($parameterSchema, $payload['parameter_schema']);
    $this->assertSame($outputSchema, $payload['output_schema']);
  }

  /**
   * NULL parameter/output schemas round-trip as NULL.
   *
   * Not an empty array or an omitted key, when no ports are declared.
   *
   * Covers spec-registry: META-4 (an absent snapshot is published as null,
   * never omitted)
   */
  public function testNullSchemasRoundTripAsNull(): void {
    $workflow = $this->buildWorkflow('0.0.0', NULL, NULL);
    $this->storage->load('wf-1')->willReturn($workflow);

    $response = $this->controller->getSchema('wf-1', $this->request());
    $payload = json_decode((string) $response->getContent(), TRUE);
    $this->assertIsArray($payload);

    $this->assertArrayHasKey('parameter_schema', $payload);
    $this->assertNull($payload['parameter_schema']);
    $this->assertArrayHasKey('output_schema', $payload);
    $this->assertNull($payload['output_schema']);
  }

  /**
   * The ETag header is the schema version, quoted.
   *
   * Covers spec-registry: META-6 (the ETag is the quoted schema version)
   */
  public function testEtagIsQuotedSchemaVersion(): void {
    $workflow = $this->buildWorkflow('3.4.5');
    $this->storage->load('wf-1')->willReturn($workflow);

    $response = $this->controller->getSchema('wf-1', $this->request());

    $this->assertSame('"3.4.5"', $response->headers->get('ETag'));
  }

  /**
   * A matching If-None-Match short-circuits to an empty 304.
   *
   * Without ever calling the plugin manager (would only matter for
   * ?annotated=1, but the 304 branch returns before the annotated branch
   * is reached either way).
   *
   * Covers spec-registry: META-7 (a matching tag answers 304 with the tag and
   * a `{}` body)
   */
  public function testIfNoneMatchReturns304(): void {
    $workflow = $this->buildWorkflow('1.2.3');
    $this->storage->load('wf-1')->willReturn($workflow);
    $this->pluginManager->createInstance(Argument::any())->shouldNotBeCalled();

    $response = $this->controller->getSchema('wf-1', $this->request(ifNoneMatch: '"1.2.3"'));

    $this->assertSame(Response::HTTP_NOT_MODIFIED, $response->getStatusCode());
    $this->assertSame('"1.2.3"', $response->headers->get('ETag'));
    // JsonResponse(NULL, ...) coerces the missing data to an empty
    // ArrayObject before encoding, so the body is '{}', not truly empty.
    $this->assertSame('{}', $response->getContent());
  }

  /**
   * If-None-Match is compared by exact string equality, nothing more.
   *
   * The door implements neither the wildcard `*` nor a comma-separated tag
   * list nor weak (`W/`) comparison, all of which RFC 9110 defines for
   * If-None-Match. That is the contract rather than a gap: a caller sending
   * any of them gets a full 200, which is correct-but-unconditional, whereas
   * a partial implementation of the wildcard would 304 a client that has no
   * copy at all. Pinned so a later "let us be RFC-complete" change is a
   * deliberate contract change with a consumer conversation, not a silent one.
   *
   * Covers spec-registry: META-7 (a conditional request is answered against
   * its own variant)
   */
  public function testConditionalRequestIsExactMatchOnly(): void {
    $this->storage->load('wf-1')->willReturn($this->buildWorkflow('1.2.3'));

    foreach (['*', '"9.9.9", "1.2.3"', 'W/"1.2.3"', '1.2.3'] as $header) {
      $response = $this->controller->getSchema('wf-1', $this->request(ifNoneMatch: $header));
      $this->assertSame(
        Response::HTTP_OK,
        $response->getStatusCode(),
        sprintf('If-None-Match: %s must not short-circuit.', $header),
      );
    }
  }

  /**
   * The two body variants never share one entity tag.
   *
   * `?annotated=1` returns a different document from the same schema
   * version, so a tag keyed on the version alone made the plain and
   * annotated bodies indistinguishable to a conditional request.
   *
   * Covers spec-registry: META-6 (the ETag carries the variant, not
   * just the schema version)
   */
  public function testEtagCarriesTheAnnotatedVariant(): void {
    $workflow = $this->buildWorkflow('3.4.5');
    $this->storage->load('wf-1')->willReturn($workflow);

    $plain = $this->controller->getSchema('wf-1', $this->request());
    $annotated = $this->controller->getSchema('wf-1', $this->request(['annotated' => '1']));

    $this->assertSame('"3.4.5"', $plain->headers->get('ETag'));
    $this->assertSame('"3.4.5+annotated"', $annotated->headers->get('ETag'));
  }

  /**
   * A tag minted for one variant does not 304 the other.
   *
   * The regression this pins: a client that had fetched the plain body and
   * then asked for `?annotated=1` with its stored If-None-Match was told 304
   * and went on serving a body whose annotations were missing — and the
   * reverse, an annotated client asking for the plain body. Both directions
   * are asserted because the fix is symmetric and a half-fix would pass one.
   *
   * Covers spec-registry: META-7 (a conditional request is answered
   * against its own variant)
   */
  public function testCrossVariantConditionalRequestIsNotShortCircuited(): void {
    $this->storage->load('wf-1')->willReturn($this->buildWorkflow('1.2.3'));

    $annotatedAskedWithPlainTag = $this->controller->getSchema(
      'wf-1',
      $this->request(['annotated' => '1'], ifNoneMatch: '"1.2.3"'),
    );
    $plainAskedWithAnnotatedTag = $this->controller->getSchema(
      'wf-1',
      $this->request(ifNoneMatch: '"1.2.3+annotated"'),
    );

    $this->assertSame(Response::HTTP_OK, $annotatedAskedWithPlainTag->getStatusCode());
    $this->assertSame(Response::HTTP_OK, $plainAskedWithAnnotatedTag->getStatusCode());
  }

  /**
   * The annotated variant honours its own matching tag with a 304.
   *
   * The variant suffix must not cost the annotated caller its conditional
   * request — that would trade one bug for a permanent cache miss.
   *
   * Covers spec-registry: META-7 (a conditional request is answered
   * against its own variant)
   */
  public function testAnnotatedVariantStillGetsItsOwn304(): void {
    $this->storage->load('wf-1')->willReturn($this->buildWorkflow('1.2.3'));
    $this->pluginManager->createInstance(Argument::any())->shouldNotBeCalled();

    $response = $this->controller->getSchema(
      'wf-1',
      $this->request(['annotated' => '1'], ifNoneMatch: '"1.2.3+annotated"'),
    );

    $this->assertSame(Response::HTTP_NOT_MODIFIED, $response->getStatusCode());
    $this->assertSame('"1.2.3+annotated"', $response->headers->get('ETag'));
  }

  /**
   * A non-matching If-None-Match falls through to the normal 200 path.
   *
   * Covers spec-registry: META-7 (a conditional request is answered against
   * its own variant)
   */
  public function testIfNoneMatchMismatchFallsThroughTo200(): void {
    $workflow = $this->buildWorkflow('1.2.3');
    $this->storage->load('wf-1')->willReturn($workflow);

    $response = $this->controller->getSchema('wf-1', $this->request(ifNoneMatch: '"9.9.9"'));

    $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
  }

  /**
   * Default caching is public with a 60-second max-age.
   *
   * Covers spec-registry: META-8 (the Cache-Control split between the plain
   * and annotated variants)
   */
  public function testDefaultCacheControlIsPublicSixtySeconds(): void {
    $workflow = $this->buildWorkflow();
    $this->storage->load('wf-1')->willReturn($workflow);

    $response = $this->controller->getSchema('wf-1', $this->request());

    // ResponseHeaderBag re-serialises the directives it parsed, so assert on
    // the directives themselves rather than the header's exact string form.
    $this->assertTrue($response->headers->hasCacheControlDirective('public'));
    $this->assertSame('60', $response->headers->getCacheControlDirective('max-age'));
  }

  /**
   * Annotated responses are marked no-cache.
   *
   * The annotation depends on the interface language, not just the query
   * string.
   *
   * Covers spec-registry: META-8 (the Cache-Control split between the plain
   * and annotated variants)
   */
  public function testAnnotatedCacheControlIsNoCache(): void {
    $workflow = $this->buildWorkflow();
    $this->storage->load('wf-1')->willReturn($workflow);

    $response = $this->controller->getSchema('wf-1', $this->request(['annotated' => '1']));

    $this->assertTrue($response->headers->hasCacheControlDirective('no-cache'));
  }

  /**
   * Cache metadata always carries the config tag and query-arg context.
   *
   * The language context is added ONLY when annotated.
   *
   * Covers spec-registry: META-8 (the cache contexts and the single config
   * tag the door declares)
   */
  public function testCacheMetadataContextsAndTags(): void {
    $workflow = $this->buildWorkflow();
    $this->storage->load('wf-1')->willReturn($workflow);

    $plain = $this->controller->getSchema('wf-1', $this->request());
    $this->assertInstanceOf(CacheableJsonResponse::class, $plain);
    $plainMeta = $plain->getCacheableMetadata();
    $this->assertContains('config:flowdrop_workflow.flowdrop_workflow.wf-1', $plainMeta->getCacheTags());
    $this->assertContains('url.query_args:annotated', $plainMeta->getCacheContexts());
    $this->assertNotContains('languages:language_interface', $plainMeta->getCacheContexts());

    $annotated = $this->controller->getSchema('wf-1', $this->request(['annotated' => '1']));
    $this->assertInstanceOf(CacheableJsonResponse::class, $annotated);
    $annotatedMeta = $annotated->getCacheableMetadata();
    $this->assertContains('languages:language_interface', $annotatedMeta->getCacheContexts());
  }

  /**
   * Without ?annotated=1 the snapshot is returned completely untouched.
   *
   * The plugin manager and metadata resolver are never consulted.
   */
  public function testUnannotatedNeverConsultsPlugins(): void {
    $workflow = $this->buildWorkflow(
      parameterSchema: ['type' => 'object', 'properties' => ['name' => ['type' => 'string']]],
      inputPorts: [['name' => 'name', 'node_id' => 'n1', 'port' => 'value']],
      nodes: [['id' => 'n1', 'data' => ['metadata' => ['node_type_id' => 'text_input']]]],
    );
    $this->storage->load('wf-1')->willReturn($workflow);
    $this->metadataResolver->resolveExecutorPlugin(Argument::any())->shouldNotBeCalled();
    $this->pluginManager->createInstance(Argument::any())->shouldNotBeCalled();

    $this->controller->getSchema('wf-1', $this->request());
  }

  /**
   * The annotated flag fills a BLANK title/description from the plugin.
   *
   * Source is the live plugin's declared port schema.
   */
  public function testAnnotatedFillsBlankAnnotationFromPlugin(): void {
    $workflow = $this->buildWorkflow(
      parameterSchema: ['type' => 'object', 'properties' => ['name' => ['type' => 'string']]],
      inputPorts: [['name' => 'name', 'node_id' => 'n1', 'port' => 'value']],
      nodes: [['id' => 'n1', 'data' => ['metadata' => ['node_type_id' => 'text_input']]]],
    );
    $this->storage->load('wf-1')->willReturn($workflow);

    $this->metadataResolver->resolveExecutorPlugin('text_input')->willReturn('text_input_plugin');

    $plugin = $this->prophesize(FlowDropNodeProcessorInterface::class);
    $plugin->getParameterSchema()->willReturn([
      'type' => 'object',
      'properties' => ['value' => ['type' => 'string', 'title' => 'Text value', 'description' => 'A plain text field.']],
    ]);
    $this->pluginManager->createInstance('text_input_plugin')->willReturn($plugin->reveal());

    $response = $this->controller->getSchema('wf-1', $this->request(['annotated' => '1']));
    $payload = json_decode((string) $response->getContent(), TRUE);
    $fragment = $this->fragmentAt($payload, 'parameter_schema', 'name');

    $this->assertSame('Text value', $fragment['title']);
    $this->assertSame('A plain text field.', $fragment['description']);
    // The rest of the fragment survives untouched.
    $this->assertSame('string', $fragment['type']);
  }

  /**
   * The annotated flag does NOT overwrite an authored annotation.
   *
   * Author wins, fill-if-absent only, for an annotation the snapshot
   * already carries.
   *
   * Covers spec-registry: MAN-6 (author metadata wins over the plugin's).
   */
  public function testAnnotatedDoesNotOverwriteAuthoredAnnotation(): void {
    $workflow = $this->buildWorkflow(
      parameterSchema: [
        'type' => 'object',
        'properties' => ['name' => ['type' => 'string', 'title' => 'Author Title']],
      ],
      inputPorts: [['name' => 'name', 'node_id' => 'n1', 'port' => 'value']],
      nodes: [['id' => 'n1', 'data' => ['metadata' => ['node_type_id' => 'text_input']]]],
    );
    $this->storage->load('wf-1')->willReturn($workflow);

    $this->metadataResolver->resolveExecutorPlugin(Argument::any())->willReturn('text_input_plugin');
    $plugin = $this->prophesize(FlowDropNodeProcessorInterface::class);
    $plugin->getParameterSchema()->willReturn([
      'type' => 'object',
      'properties' => ['value' => ['type' => 'string', 'title' => 'Plugin Title']],
    ]);
    $this->pluginManager->createInstance(Argument::any())->willReturn($plugin->reveal());

    $response = $this->controller->getSchema('wf-1', $this->request(['annotated' => '1']));
    $payload = json_decode((string) $response->getContent(), TRUE);
    $fragment = $this->fragmentAt($payload, 'parameter_schema', 'name');

    $this->assertSame('Author Title', $fragment['title']);
  }

  /**
   * The annotated flag fills output from the plugin's OUTPUT schema.
   *
   * Not its parameter schema.
   */
  public function testAnnotatedFillsOutputFromPluginOutputSchema(): void {
    $workflow = $this->buildWorkflow(
      outputSchema: ['type' => 'object', 'properties' => ['result' => ['type' => 'string']]],
      outputPorts: [['name' => 'result', 'node_id' => 'n1', 'port' => 'value']],
      nodes: [['id' => 'n1', 'data' => ['metadata' => ['node_type_id' => 'text_input']]]],
    );
    $this->storage->load('wf-1')->willReturn($workflow);

    $this->metadataResolver->resolveExecutorPlugin(Argument::any())->willReturn('text_input_plugin');
    $plugin = $this->prophesize(FlowDropNodeProcessorInterface::class);
    // A parameter-schema title must NOT leak into the output annotation.
    $plugin->getParameterSchema()->willReturn([
      'type' => 'object',
      'properties' => ['value' => ['type' => 'string', 'title' => 'WRONG (parameter side)']],
    ]);
    $plugin->getOutputSchema()->willReturn([
      'type' => 'object',
      'properties' => ['value' => ['type' => 'string', 'title' => 'Output value']],
    ]);
    $this->pluginManager->createInstance(Argument::any())->willReturn($plugin->reveal());

    $response = $this->controller->getSchema('wf-1', $this->request(['annotated' => '1']));
    $payload = json_decode((string) $response->getContent(), TRUE);
    $fragment = $this->fragmentAt($payload, 'output_schema', 'result');

    $this->assertSame('Output value', $fragment['title']);
  }

  /**
   * An unresolvable node type leaves the annotation untouched.
   *
   * No executor plugin resolves; no exception, no crash.
   */
  public function testAnnotatedSkipsWhenPluginUnresolvable(): void {
    $workflow = $this->buildWorkflow(
      parameterSchema: ['type' => 'object', 'properties' => ['name' => ['type' => 'string']]],
      inputPorts: [['name' => 'name', 'node_id' => 'n1', 'port' => 'value']],
      nodes: [['id' => 'n1', 'data' => ['metadata' => ['node_type_id' => 'unknown_type']]]],
    );
    $this->storage->load('wf-1')->willReturn($workflow);
    $this->metadataResolver->resolveExecutorPlugin(Argument::any())->willReturn(NULL);
    $this->pluginManager->createInstance(Argument::any())->shouldNotBeCalled();

    $response = $this->controller->getSchema('wf-1', $this->request(['annotated' => '1']));
    $payload = json_decode((string) $response->getContent(), TRUE);
    $fragment = $this->fragmentAt($payload, 'parameter_schema', 'name');

    $this->assertArrayNotHasKey('title', $fragment);
  }

  /**
   * A PluginException from createInstance() is swallowed.
   *
   * The entry is skipped, not a 500.
   */
  public function testAnnotatedSkipsOnPluginException(): void {
    $workflow = $this->buildWorkflow(
      parameterSchema: ['type' => 'object', 'properties' => ['name' => ['type' => 'string']]],
      inputPorts: [['name' => 'name', 'node_id' => 'n1', 'port' => 'value']],
      nodes: [['id' => 'n1', 'data' => ['metadata' => ['node_type_id' => 'text_input']]]],
    );
    $this->storage->load('wf-1')->willReturn($workflow);
    $this->metadataResolver->resolveExecutorPlugin(Argument::any())->willReturn('missing_plugin');
    $this->pluginManager->createInstance('missing_plugin')->willThrow(new PluginNotFoundException('missing_plugin'));

    $response = $this->controller->getSchema('wf-1', $this->request(['annotated' => '1']));
    $payload = json_decode((string) $response->getContent(), TRUE);
    $fragment = $this->fragmentAt($payload, 'parameter_schema', 'name');

    $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
    $this->assertArrayNotHasKey('title', $fragment);
  }

  /**
   * An exposure entry outside the snapshot's properties is skipped.
   *
   * No error when its port name isn't in the snapshot.
   */
  public function testAnnotatedSkipsEntryNotInSnapshot(): void {
    $workflow = $this->buildWorkflow(
      parameterSchema: ['type' => 'object', 'properties' => []],
      inputPorts: [['name' => 'ghost', 'node_id' => 'n1', 'port' => 'value']],
      nodes: [['id' => 'n1', 'data' => ['metadata' => ['node_type_id' => 'text_input']]]],
    );
    $this->storage->load('wf-1')->willReturn($workflow);
    $this->pluginManager->createInstance(Argument::any())->shouldNotBeCalled();

    $response = $this->controller->getSchema('wf-1', $this->request(['annotated' => '1']));
    $payload = json_decode((string) $response->getContent(), TRUE);

    $this->assertSame([], $this->propertiesOf($payload, 'parameter_schema'));
  }

  /**
   * An exposure entry referencing an absent node is skipped.
   *
   * No error when the node is missing from the workflow's node list.
   */
  public function testAnnotatedSkipsEntryWithMissingNode(): void {
    $workflow = $this->buildWorkflow(
      parameterSchema: ['type' => 'object', 'properties' => ['name' => ['type' => 'string']]],
      inputPorts: [['name' => 'name', 'node_id' => 'ghost-node', 'port' => 'value']],
      nodes: [],
    );
    $this->storage->load('wf-1')->willReturn($workflow);
    $this->pluginManager->createInstance(Argument::any())->shouldNotBeCalled();

    $response = $this->controller->getSchema('wf-1', $this->request(['annotated' => '1']));
    $payload = json_decode((string) $response->getContent(), TRUE);
    $fragment = $this->fragmentAt($payload, 'parameter_schema', 'name');

    $this->assertArrayNotHasKey('title', $fragment);
  }

  /**
   * A NULL parameter/output schema with the annotated flag is a no-op.
   *
   * Returns NULL rather than throwing on the missing 'properties' key.
   */
  public function testAnnotatedWithNullSchemaStaysNull(): void {
    $workflow = $this->buildWorkflow(parameterSchema: NULL, outputSchema: NULL);
    $this->storage->load('wf-1')->willReturn($workflow);

    $response = $this->controller->getSchema('wf-1', $this->request(['annotated' => '1']));
    $payload = json_decode((string) $response->getContent(), TRUE);
    $this->assertIsArray($payload);

    $this->assertNull($payload['parameter_schema']);
    $this->assertNull($payload['output_schema']);
  }

}
