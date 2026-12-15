<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_workflow\Kernel;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Drupal\KernelTests\Core\Entity\EntityKernelTestBase;
use Drupal\flowdrop\Entity\FlowDropTrustedPublisher;
use Drupal\flowdrop\Service\Bundle\BundleCanonicalizer;
use Drupal\flowdrop\Service\Bundle\BundleSigner;
use Drupal\flowdrop\Service\Bundle\BundleVerifier;
use Drupal\flowdrop_workflow\Controller\Api\WorkflowsController;
use Drupal\flowdrop_workflow\DTO\BundleImportResult;
use Drupal\Tests\flowdrop\Traits\FlowDropArrayAssertionsTrait;
use Drupal\flowdrop\DTO\ValidationWarning;
use Drupal\flowdrop_workflow\Service\BundleImporter;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tests the end-to-end bundle import orchestration.
 *
 * Covers spec-registry: STORE-9 (import guards, the status→HTTP mapping, the
 * unconditional exposure coercion, and the itemised flow-id refusal).
 *
 * @group flowdrop_workflow
 */
#[Group('flowdrop_workflow')]
#[RunTestsInSeparateProcesses]
#[CoversClass(BundleImporter::class)]
class BundleImporterTest extends EntityKernelTestBase {

  use FlowDropArrayAssertionsTrait;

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

    $keypair = sodium_crypto_sign_keypair();
    $this->publicKey = sodium_crypto_sign_publickey($keypair);
    $this->secretKey = sodium_crypto_sign_secretkey($keypair);
  }

  /**
   * Returns the importer service.
   */
  private function importer(): BundleImporter {
    return $this->container->get('flowdrop_workflow.bundle_importer');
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
   * Builds a flow payload around the given nodes.
   *
   * @param array<int, array<string, mixed>> $nodes
   *   The workflow nodes.
   * @param string $publisher
   *   The publisher key id to stamp into the payload.
   *
   * @return array{publisher: string, flow: array{id: string, label: string, nodes: array<int, array<string, mixed>>, edges: array<mixed>, ...<string, mixed>}}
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
   * Signs a payload into a trusted bundle.
   *
   * @param array<string, mixed> $payload
   *   The payload.
   *
   * @return array<string, mixed>
   *   The signed bundle.
   */
  private function sign(array $payload): array {
    $signer = new BundleSigner(new BundleCanonicalizer());
    $publisher = $payload['publisher'] ?? '';
    return $signer->sign($payload, is_scalar($publisher) ? (string) $publisher : '', $this->secretKey);
  }

  /**
   * Wraps a payload into an unsigned bundle envelope with a valid format.
   *
   * A real exported bundle always carries the format discriminator; the
   * importer now rejects envelopes that omit it, so even the unsigned-path
   * fixtures must include it.
   *
   * @param array<string, mixed> $payload
   *   The payload.
   *
   * @return array<string, mixed>
   *   The unsigned bundle.
   */
  private function unsigned(array $payload): array {
    return ['format' => BundleVerifier::FORMAT, 'payload' => $payload];
  }

  /**
   * A calculator node with full metadata (lets node-type generation succeed).
   *
   * @return array<string, mixed>
   *   The node.
   */
  private function calculatorNode(): array {
    return [
      'id' => 'calc.1',
      'data' => [
        'metadata' => [
          'node_type_id' => 'calculator',
          'executor_plugin' => 'flowdrop_node_processor:calculator',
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
   * A trusted bundle is imported: workflow saved, node type generated.
   *
   * The bundle's nodes reference a node type ("calculator") that does not
   * exist until the import itself generates it, so this passing pins the
   * generation-before-validation ordering: with validation first, R9 would
   * reject every bundle that provisions its own types.
   *
   * Covers spec-registry: R9 (bundle import generates node types before
   * validation).
   */
  public function testTrustedBundleIsApplied(): void {
    $this->trustPublisher('acme');
    $bundle = $this->sign($this->payload([$this->calculatorNode()], 'acme'));

    $result = $this->importer()->import($bundle, FALSE, FALSE);

    $this->assertSame(BundleImportResult::APPLIED, $result->getStatus());
    $this->assertSame('imported_flow', $result->getWorkflowId());
    $this->assertSame(['calculator'], $result->getGeneratedNodeTypes());
    $this->assertNotNull($this->container->get('entity_type.manager')->getStorage('flowdrop_workflow')->load('imported_flow'));
    $this->assertNotNull($this->container->get('entity_type.manager')->getStorage('flowdrop_node_type')->load('calculator'));
  }

  /**
   * An untrusted bundle is blocked when the override is not granted.
   */
  public function testUntrustedBundleBlocked(): void {
    // Unsigned bundle (no publisher trusted).
    $bundle = $this->unsigned($this->payload([$this->calculatorNode()]));

    $result = $this->importer()->import($bundle, FALSE, FALSE);

    $this->assertSame(BundleImportResult::UNTRUSTED_BLOCKED, $result->getStatus());
    $this->assertNull($this->container->get('entity_type.manager')->getStorage('flowdrop_workflow')->load('imported_flow'));
  }

  /**
   * An untrusted bundle is applied when the override is granted.
   */
  public function testUntrustedBundleAppliedWithOverride(): void {
    $bundle = $this->unsigned($this->payload([$this->calculatorNode()]));

    $result = $this->importer()->import($bundle, FALSE, TRUE);

    $this->assertSame(BundleImportResult::APPLIED, $result->getStatus());
  }

  /**
   * A dry run previews without writing anything.
   *
   * The preflight must not fail R9 for node types the import would generate:
   * a dry run writes nothing, so those types don't exist while the validator
   * runs, and the importer discounts exactly those errors via the manifest's
   * generatable bucket.
   *
   * Covers spec-registry: R9 (dry run discounts generatable node types).
   */
  public function testDryRunWritesNothing(): void {
    $this->trustPublisher('acme');
    $bundle = $this->sign($this->payload([$this->calculatorNode()], 'acme'));

    $result = $this->importer()->import($bundle, TRUE, FALSE);

    $this->assertSame(BundleImportResult::PREFLIGHT_OK, $result->getStatus());
    $this->assertNull($this->container->get('entity_type.manager')->getStorage('flowdrop_workflow')->load('imported_flow'));
    $this->assertNull($this->container->get('entity_type.manager')->getStorage('flowdrop_node_type')->load('calculator'));
  }

  /**
   * Import refuses nothing over chat, and says once that there is none yet.
   *
   * A workflow chats only when its Playground settings say so, and a bundle
   * carries none: one notice, never a refusal, never one per node.
   *
   * Covers spec-registry: TURN-5 (import notices, never refuses).
   */
  public function testChatShapedNodesGetOneNoticeAndNoChat(): void {
    $this->installConfig(['flowdrop_node_processor']);
    $chat = static fn(string $id, string $type): array => [
      'id' => $id,
      'data' => ['metadata' => ['node_type_id' => $type, 'executor_plugin' => 'flowdrop_node_processor:' . $type]],
    ];
    $payload = $this->payload([
      $chat('chat_input.1', 'chat_input'),
      $chat('chat_output.1', 'chat_output'),
      $chat('chat_output.2', 'chat_output'),
    ]);

    foreach ([TRUE => BundleImportResult::PREFLIGHT_OK, FALSE => BundleImportResult::APPLIED] as $dryRun => $status) {
      $result = $this->importer()->import($this->unsigned($payload), (bool) $dryRun, TRUE);
      $this->assertSame($status, $result->getStatus());
      $validation = $result->getValidation();
      $this->assertNotNull($validation);
      $warnings = $validation->getWarnings();
      $this->assertCount(1, $warnings, 'One notice for the workflow, not one per node.');
      $this->assertSame('workflow', $warnings[0]->getParameter());
      $this->assertSame(BundleImporter::CODE_CHAT_NOT_SET_UP, $warnings[0]->getCode());
      $this->assertStringContainsString('chat_input, chat_output', $warnings[0]->getMessage());
      $this->assertStringContainsString('Playground tab', $warnings[0]->getMessage());
    }

    // The import stores what the bundle said, and guesses no chat from it.
    $stored = $this->container->get('entity_type.manager')->getStorage('flowdrop_workflow')->load('imported_flow');
    $this->assertInstanceOf(WorkflowDefinitionInterface::class, $stored);
    $this->assertSame([], $stored->getInputPorts());
    $this->assertSame([], $stored->getOutputPorts());
  }

  /**
   * A bundle that carries chat settings imports with them, and no chat notice.
   *
   * The flow's third-party settings are restored generically; the notice
   * fires only when `flowdrop_playground.chat` is absent.
   *
   * Covers spec-registry: TURN-5 (import notices only when there is no chat).
   */
  public function testBundleCarryingChatSettingsGetsNoNoticeAndKeepsThem(): void {
    $this->installConfig(['flowdrop_node_processor']);
    $chat = static fn(string $id, string $type): array => [
      'id' => $id,
      'data' => ['metadata' => ['node_type_id' => $type, 'executor_plugin' => 'flowdrop_node_processor:' . $type]],
    ];
    $payload = $this->payload([$chat('chat_input.1', 'chat_input'), $chat('chat_output.1', 'chat_output')]);
    $settings = ['flowdrop_playground' => ['chat' => ['message' => 'message']]];
    $payload['flow']['third_party_settings'] = $settings;

    $result = $this->importer()->import($this->unsigned($payload), TRUE, TRUE);
    $this->assertSame(BundleImportResult::PREFLIGHT_OK, $result->getStatus());
    // flowdrop_playground is not installed here: its settings are kept, and
    // that is the only notice (Q19).
    $this->assertSame([BundleImporter::CODE_THIRD_PARTY_PROVIDER_MISSING], $this->warningCodes($result));

    // Other providers' settings are restored all the same (generically).
    $payload['flow']['third_party_settings'] = ['some_module' => ['key' => 'value']];
    $result = $this->importer()->import($this->unsigned($payload), TRUE, TRUE);
    $this->assertSame([BundleImporter::CODE_CHAT_NOT_SET_UP, BundleImporter::CODE_THIRD_PARTY_PROVIDER_MISSING], $this->warningCodes($result));
    $warnings = $result->getValidation()?->getWarnings() ?? [];
    $this->assertStringContainsString('some_module', $warnings[1]->getMessage());

    // An installed provider is no notice.
    $payload['flow']['third_party_settings'] = ['flowdrop' => ['key' => 'value']];
    $result = $this->importer()->import($this->unsigned($payload), TRUE, TRUE);
    $this->assertSame([BundleImporter::CODE_CHAT_NOT_SET_UP], $this->warningCodes($result));
  }

  /**
   * The codes of an import's warnings, in order.
   *
   * @return list<string>
   *   The codes.
   */
  private function warningCodes(BundleImportResult $result): array {
    return array_map(
      static fn(ValidationWarning $warning): string => (string) $warning->getCode(),
      array_values($result->getValidation()?->getWarnings() ?? []),
    );
  }

  /**
   * Text nodes count; a workflow without chat-shaped nodes gets none.
   *
   * Covers spec-registry: TURN-5 (import notices, never refuses).
   */
  public function testTextNodesGetTheNoticeAndOtherWorkflowsGetNone(): void {
    $this->installConfig(['flowdrop_node_processor']);
    $node = static fn(string $id, string $type): array => [
      'id' => $id,
      'data' => ['metadata' => ['node_type_id' => $type, 'executor_plugin' => 'flowdrop_node_processor:' . $type]],
    ];

    $result = $this->importer()->import($this->unsigned($this->payload([$node('text_input.1', 'text_input')])), TRUE, TRUE);
    $this->assertSame(BundleImportResult::PREFLIGHT_OK, $result->getStatus());
    $warnings = $result->getValidation()?->getWarnings() ?? [];
    $this->assertCount(1, $warnings);
    $this->assertStringContainsString('text_input', $warnings[0]->getMessage());

    $result = $this->importer()->import($this->unsigned($this->payload([$node('calc', 'calculator')])), TRUE, TRUE);
    $this->assertSame(BundleImportResult::PREFLIGHT_OK, $result->getStatus());
    $this->assertSame([], $result->getValidation()?->getWarnings());
  }

  /**
   * A bundle needing an uninstalled processor is blocked on capability.
   */
  public function testMissingCapabilityBlocked(): void {
    $ghost = [
      'id' => 'g.1',
      'data' => ['metadata' => ['node_type_id' => 'ghost', 'executor_plugin' => 'ghost_module:ghost']],
    ];
    $result = $this->importer()->import($this->unsigned($this->payload([$ghost])), FALSE, TRUE);

    $this->assertSame(BundleImportResult::MISSING_CAPABILITY, $result->getStatus());
    $this->assertSame(['ghost_module'], $result->getManifest()?->missingModules());
  }

  /**
   * Importing onto an existing id never overwrites.
   */
  public function testConflictDoesNotOverwrite(): void {
    $this->container->get('entity_type.manager')->getStorage('flowdrop_workflow')->create([
      'id' => 'imported_flow',
      'label' => 'Pre-existing',
    ])->save();

    $result = $this->importer()->import($this->unsigned($this->payload([$this->calculatorNode()])), FALSE, TRUE);

    $this->assertSame(BundleImportResult::CONFLICT, $result->getStatus());
  }

  /**
   * A bundle whose envelope omits or misdeclares the format is rejected.
   */
  public function testUnsupportedFormatRejected(): void {
    // No format key at all.
    $missing = ['payload' => $this->payload([$this->calculatorNode()])];
    $this->assertSame(
      BundleImportResult::UNSUPPORTED_FORMAT,
      $this->importer()->import($missing, FALSE, TRUE)->getStatus(),
    );

    // A future/garbage format string.
    $wrong = ['format' => 'flowdrop.bundle/v2', 'payload' => $this->payload([$this->calculatorNode()])];
    $this->assertSame(
      BundleImportResult::UNSUPPORTED_FORMAT,
      $this->importer()->import($wrong, FALSE, TRUE)->getStatus(),
    );

    $this->assertNull($this->container->get('entity_type.manager')->getStorage('flowdrop_workflow')->load('imported_flow'));
  }

  /**
   * An untrusted flow id that isn't a valid machine name is rejected.
   *
   * Generation runs before validation, so by the time the flow id is refused
   * the "calculator" node type has already been created — a refused import
   * must roll it back and leave the site untouched.
   *
   * STORE-9: the refusal must itemise its cause. The gate builds a dedicated
   * ValidationResult for the flow id (rather than reusing the passing
   * structural $validation), so the returned result carries exactly one
   * error naming the id as the cause, locating itself at `flow.id`.
   */
  public function testInvalidFlowIdRejected(): void {
    $payload = $this->payload([$this->calculatorNode()]);
    $payload['flow']['id'] = 'evil.config.name';

    $result = $this->importer()->import($this->unsigned($payload), FALSE, TRUE);

    $this->assertSame(BundleImportResult::INVALID, $result->getStatus());
    $this->assertNull($this->container->get('entity_type.manager')->getStorage('flowdrop_node_type')->load('calculator'));

    $validation = $result->getValidation();
    $this->assertNotNull($validation);
    $this->assertFalse($validation->isValid());
    $errors = $validation->toArray()['errors'];
    $this->assertCount(1, $errors, 'The bad flow id is itemised as a single error (STORE-9).');
    $this->assertSame('flow.id', $errors[0]['parameter']);
    $this->assertSame(BundleImporter::CODE_FLOW_ID_INVALID, $errors[0]['code']);
  }

  /**
   * The bad flow id reaches the HTTP door as a 422 with an itemised detail.
   *
   * STORE-9: a flow-id refusal locates itself at `flow.id`. Observed where it
   * actually hurts: at the API boundary, where the controller maps the
   * validation error onto the `details` list the caller reads.
   */
  public function testInvalidFlowIdSurfacesAsAnItemisedUnprocessableEntity(): void {
    $this->trustPublisher('acme');
    $payload = $this->payload([$this->calculatorNode()], 'acme');
    $payload['flow']['id'] = 'evil.config.name';

    $response = $this->importThroughHttpDoor($this->sign($payload));

    $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode());
    $body = $this->getJsonArray($response);
    $this->assertFalse($body['success']);
    $this->assertSame('Workflow validation failed', $body['error']);
    $details = $this->assertArrayPathList($body, 'details');
    $this->assertCount(1, $details);
    $this->assertSame('flow.id', $details[0]['locator']);
    $this->assertSame(BundleImporter::CODE_FLOW_ID_INVALID, $details[0]['code']);
  }

  /**
   * A flow id with a trailing newline is refused, not silently trimmed.
   *
   * `$` in ID_PATTERN used to also match just before a trailing "\n", so
   * "good_id\n" would have passed as if it were the valid id "good_id" and
   * then reached storage as a config entity id.
   *
   * Covers spec-registry: STORE-9
   */
  public function testFlowIdTrailingNewlineIsRejected(): void {
    $this->trustPublisher('acme');
    $payload = $this->payload([$this->calculatorNode()], 'acme');
    $payload['flow']['id'] = "good_id\n";

    $response = $this->importThroughHttpDoor($this->sign($payload));

    $this->assertSame(
      Response::HTTP_UNPROCESSABLE_ENTITY,
      $response->getStatusCode(),
    );
    $body = $this->getJsonArray($response);
    $this->assertFalse($body['success']);
    $this->assertSame('Workflow validation failed', $body['error']);
    $details = $this->assertArrayPathList($body, 'details');
    $this->assertCount(1, $details);
    $this->assertSame('flow.id', $details[0]['locator']);
    $this->assertSame(
      BundleImporter::CODE_FLOW_ID_INVALID,
      $details[0]['code'],
    );
  }

  /**
   * The import door maps an untrusted bundle to 403 with the signature block.
   *
   * The importer returns a status constant and never an HTTP code; the
   * controller's importResponse() is the only mapper, so the status→code
   * contract has to be asserted through the door.
   */
  public function testUntrustedBundleIsForbiddenAtTheHttpDoor(): void {
    $response = $this->importThroughHttpDoor($this->unsigned($this->payload([$this->calculatorNode()])));

    $this->assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
    $body = $this->getJsonArray($response);
    $this->assertFalse($body['success']);
    $this->assertSame('Bundle publisher is not trusted', $body['error']);
    $this->assertArrayHasKey('signature', $body);
    $this->assertArrayHasKey('hint', $body);
  }

  /**
   * The import door maps an id collision to 409, never overwriting.
   */
  public function testIdCollisionIsRefusedWithConflictAtTheHttpDoor(): void {
    $this->container->get('entity_type.manager')->getStorage('flowdrop_workflow')->create([
      'id' => 'imported_flow',
      'label' => 'Pre-existing',
    ])->save();
    $this->trustPublisher('acme');

    $response = $this->importThroughHttpDoor($this->sign($this->payload([$this->calculatorNode()], 'acme')));

    $this->assertSame(Response::HTTP_CONFLICT, $response->getStatusCode());
    $this->assertSame(
      'Pre-existing',
      $this->container->get('entity_type.manager')->getStorage('flowdrop_workflow')->load('imported_flow')?->label(),
    );
  }

  /**
   * Exposure entries are coerced for EVERY bundle, index-preserving.
   *
   * The coercion is unconditional — trust decides whether the bundle may be
   * imported at all, not whether its exposure entries are safe to hand the
   * validator. Each entry keeps only scalar `name`/`node_id`/`port`; a wholly
   * malformed entry becomes `[]` but KEEPS ITS INDEX, so the validator reports
   * it against its own position instead of shifting every later locator.
   */
  public function testMalformedExposureEntriesAreCoercedWithoutShiftingLocators(): void {
    $this->trustPublisher('acme');
    $payload = $this->payload([$this->calculatorNode()], 'acme');
    // Entry 0: an array `name` — casting it to string would fatal, so the key
    // is dropped and the entry reports as a name-format failure at index 0.
    $payload['flow']['input_ports'] = [
      ['name' => ['not', 'a', 'string'], 'node_id' => 'calc.1', 'port' => 'values'],
      // Entry 1: not an array at all — becomes [], still at index 1.
      'total nonsense',
    ];

    $result = $this->importer()->import($this->sign($payload), FALSE, FALSE);

    $this->assertSame(BundleImportResult::INVALID, $result->getStatus());
    $locators = array_map(
      static fn ($error) => $error->getParameter(),
      $result->getValidation()?->getErrors() ?? [],
    );
    $this->assertContains('schema.input.0', $locators);
    $this->assertContains('schema.input.1', $locators);
  }

  /**
   * The entity stores the ORIGINAL entries, so author metadata survives.
   *
   * Coercion exists to protect the validator's string casts; it is not a
   * storage filter. An accepted bundle persists the entries as authored,
   * including the title/description/examples an author attached to an input.
   */
  public function testAcceptedImportPersistsTheOriginalExposureEntries(): void {
    $this->trustPublisher('acme');
    $payload = $this->payload([$this->calculatorNode()], 'acme');
    $entry = [
      'name' => 'values',
      'node_id' => 'calc.1',
      'port' => 'values',
      'title' => 'The numbers',
      'description' => 'What to add up.',
      'examples' => [[1, 2, 3]],
    ];
    $payload['flow']['input_ports'] = [$entry];

    $result = $this->importer()->import($this->sign($payload), FALSE, FALSE);

    $this->assertSame(BundleImportResult::APPLIED, $result->getStatus(), (string) json_encode($result->getValidation()?->toArray()));
    $workflow = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_workflow')
      ->load('imported_flow');
    $this->assertInstanceOf(WorkflowDefinitionInterface::class, $workflow);
    $this->assertSame([$entry], $workflow->getInputPorts());
  }

  /**
   * Runs a bundle through the real import endpoint.
   *
   * @param array<string, mixed> $bundle
   *   The bundle envelope.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   The controller's response.
   */
  private function importThroughHttpDoor(array $bundle): JsonResponse {
    $request = Request::create(
      '/api/flowdrop/workflows/import',
      'POST',
      [],
      [],
      [],
      ['CONTENT_TYPE' => 'application/json'],
      (string) json_encode($bundle),
    );

    return WorkflowsController::create($this->container)->importWorkflow($request);
  }

  /**
   * A structurally invalid bundle rolls back the node types it generated.
   *
   * Covers spec-registry: R9 (refused import rolls generated types back).
   */
  public function testInvalidBundleRollsBackGeneratedNodeTypes(): void {
    // A second node whose plugin is installed (so the manifest lets the
    // import proceed) but whose metadata is too incomplete to generate a node
    // type from: generation rejects it, so validation fails R9 — after the
    // calculator type has already been generated.
    $orphan = [
      'id' => 'orphan.1',
      'data' => [
        'metadata' => [
          'node_type_id' => 'never_generated',
          'executor_plugin' => 'flowdrop_node_processor:calculator',
        ],
      ],
    ];
    $bundle = $this->unsigned($this->payload([$this->calculatorNode(), $orphan]));

    $result = $this->importer()->import($bundle, FALSE, TRUE);

    $this->assertSame(BundleImportResult::INVALID, $result->getStatus());
    $codes = array_map(static fn ($e) => $e->getCode(), $result->getValidation()?->getErrors() ?? []);
    $this->assertContains('R9_NODE_TYPE_UNKNOWN', $codes);
    $storage = $this->container->get('entity_type.manager')->getStorage('flowdrop_node_type');
    $this->assertNull($storage->load('calculator'), 'The generated type is rolled back when the import is refused.');
    $this->assertNull($this->container->get('entity_type.manager')->getStorage('flowdrop_workflow')->load('imported_flow'));
  }

}
