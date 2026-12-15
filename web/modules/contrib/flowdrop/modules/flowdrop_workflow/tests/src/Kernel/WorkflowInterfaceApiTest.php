<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_workflow\Kernel;

use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\KernelTests\Core\Entity\EntityKernelTestBase;
use Drupal\Tests\flowdrop\Kernel\FlowDropKernelTestTrait;
use Drupal\flowdrop_workflow\Controller\Api\WorkflowsController;
use Drupal\flowdrop_workflow\Entity\FlowDropWorkflow;
use Drupal\flowdrop_workflow\Utility\WorkflowInterfaceProjection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * Pins the write/read mapping between client `interface` and server ports.
 *
 * The client (fdnpm 2.1.0) serialises a workflow's public contract as
 * `interface: {inputs?, outputs?}`; the server's single source of truth
 * stays the port-exposure lists. `WorkflowsController` maps between the two
 * on create/update (write) and on every workflow-returning surface (read).
 *
 * Covers spec-registry: STORE-4 (`interface` absent on update preserves both
 * port lists; present rewrites both, an empty/missing side clears to NULL)
 * Covers spec-registry: STORE-14 (the conditional tenth `interface` key,
 * built by the same `buildWorkflowResponseData()` the other nine keys share)
 * Covers spec-registry: DYN-6, R4.d, MAN-8 (a port the instance defines in
 * its own `dynamicInputs` is exposable when the node type opts in)
 * Covers spec-registry: MAN-20 (the API mapping: client `id` <-> server
 * `name`, exactly one binding per entry, zero-binding drafts unstored,
 * `dataType`/`schema`/`defaultValue` ignored on write)
 *
 * @group flowdrop_workflow
 */
#[Group('flowdrop_workflow')]
#[RunTestsInSeparateProcesses]
#[CoversClass(WorkflowsController::class)]
class WorkflowInterfaceApiTest extends EntityKernelTestBase {

  use FlowDropKernelTestTrait;

  /**
   * A processor plugin id known to be provided by flowdrop_node_processor.
   */
  private const REAL_PLUGIN = 'flowdrop_node_processor:calculator';

  /**
   * A processor plugin whose ports declare a lane apart from their type.
   */
  private const MESSAGE_PLUGIN = 'flowdrop_node_processor:message_from_text';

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
   * A create carrying `interface` maps and round-trips both sides.
   *
   * Covers spec-registry: MAN-20 (the mapping itself); STORE-14 (`interface`
   * appended after `metadata`, byte-identical shape).
   */
  public function testCreateWithInterfaceMapsAndRoundTrips(): void {
    $response = $this->controller()->createWorkflow($this->jsonRequest([
      'id' => 'wf_iface',
      'name' => 'Interface WF',
      'nodes' => [$this->calculatorNode('calc1')],
      'interface' => [
        'inputs' => [
          [
            'id' => 'numbers',
            'name' => 'Numbers',
            'description' => 'Values to sum',
            'required' => TRUE,
            'examples' => [[1, 2, 3]],
            'dataType' => 'array',
            'bindings' => [['nodeId' => 'calc1', 'portId' => 'values']],
          ],
        ],
        'outputs' => [
          [
            'id' => 'sum',
            'bindings' => [['nodeId' => 'calc1', 'portId' => 'result']],
          ],
        ],
      ],
    ]));
    $this->assertSame(Response::HTTP_CREATED, $response->getStatusCode(), (string) $response->getContent());

    // Stored port lists carry the server shape, not the client one.
    $workflow = FlowDropWorkflow::load('wf_iface');
    $this->assertNotNull($workflow);
    $this->assertSame([
      [
        'name' => 'numbers',
        'node_id' => 'calc1',
        'port' => 'values',
        'title' => 'Numbers',
        'description' => 'Values to sum',
        'examples' => [[1, 2, 3]],
        'required' => TRUE,
      ],
    ], $workflow->getInputPorts());
    $this->assertSame([
      ['name' => 'sum', 'node_id' => 'calc1', 'port' => 'result'],
    ], $workflow->getOutputPorts());

    // The rebuild machinery (untouched by this change) fired: the version
    // bumped off its 0.0.0 default and the top-level `required` list landed
    // in the parameter schema snapshot.
    $this->assertNotSame('0.0.0', $workflow->getSchemaVersion());
    $parameterSchema = $workflow->getParameterSchema();
    $this->assertIsArray($parameterSchema);
    $this->assertSame(['numbers'], $parameterSchema['required'] ?? NULL);

    // The response round-trips `interface`, id<->name renamed both ways.
    $data = $this->successData($response);
    $this->assertSame([
      'inputs' => [
        [
          'id' => 'numbers',
          'name' => 'Numbers',
          'description' => 'Values to sum',
          'examples' => [[1, 2, 3]],
          'required' => TRUE,
          // MAN-21: `dataType` is the LANE, `schema` the JSON Schema
          // fragment. These two coincide for a plain array port; the
          // divergence is what testDeclaredLaneReachesTheContract() pins.
          'dataType' => 'array',
          'schema' => ['type' => 'array'],
          'bindings' => [['nodeId' => 'calc1', 'portId' => 'values']],
        ],
      ],
      'outputs' => [
        [
          'id' => 'sum',
          'dataType' => 'number',
          'schema' => ['type' => 'number'],
          'bindings' => [['nodeId' => 'calc1', 'portId' => 'result']],
        ],
      ],
    ], $data['interface'] ?? NULL);
  }

  /**
   * The lane reaches the contract, and it is not the JSON Schema type.
   *
   * Covers spec-registry: MAN-21. Both divergences ride one node:
   * `messages` DECLARES `x-data-type: messages` over a JSON Schema `array`,
   * and `message` declares nothing over an `object`, which the vocabulary
   * derives to the `json` lane. Before this, both entries answered with the
   * JSON Schema word and the editor's lane chip contradicted the port it was
   * bound to.
   */
  public function testDeclaredLaneReachesTheContract(): void {
    $this->createMessageNodeType();

    $response = $this->controller()->createWorkflow($this->jsonRequest([
      'id' => 'wf_lane',
      'name' => 'Lane WF',
      'nodes' => [$this->messageNode('msg1')],
      'interface' => [
        'outputs' => [
          ['id' => 'out_list', 'bindings' => [['nodeId' => 'msg1', 'portId' => 'messages']]],
          ['id' => 'out_one', 'bindings' => [['nodeId' => 'msg1', 'portId' => 'message']]],
        ],
      ],
    ]));
    $this->assertSame(Response::HTTP_CREATED, $response->getStatusCode(), (string) $response->getContent());

    $this->assertSame([
      'outputs' => [
        [
          'id' => 'out_list',
          'dataType' => 'messages',
          'schema' => ['type' => 'array'],
          'bindings' => [['nodeId' => 'msg1', 'portId' => 'messages']],
        ],
        [
          'id' => 'out_one',
          'dataType' => 'json',
          'schema' => ['type' => 'object'],
          'bindings' => [['nodeId' => 'msg1', 'portId' => 'message']],
        ],
      ],
    ], $this->successData($response)['interface'] ?? NULL);

    // The lane is PINNED into the snapshot, not re-derived per read: the
    // projection has no vocabulary to resolve a declaration against, so a
    // snapshot that did not carry it could only answer with the derived half.
    $workflow = FlowDropWorkflow::load('wf_lane');
    $this->assertNotNull($workflow);
    $outputSchema = $workflow->getOutputSchema();
    $this->assertIsArray($outputSchema);
    $properties = $outputSchema['properties'];
    $this->assertIsArray($properties);
    $listFragment = $properties['out_list'];
    $oneFragment = $properties['out_one'];
    $this->assertIsArray($listFragment);
    $this->assertIsArray($oneFragment);
    $this->assertSame('messages', $listFragment['x-data-type'] ?? NULL);
    $this->assertSame('json', $oneFragment['x-data-type'] ?? NULL);
  }

  /**
   * A pre-MAN-21 snapshot answers with the derived lane, never a wider one.
   *
   * The stamp landed with MAN-21, so every workflow stored before it has
   * fragments without `x-data-type` and no rebuild is forced to fetch one
   * (MAN-18 rebuilds on a port-list difference, not a fragment one). Such an
   * entry falls back to the JSON Schema type alone — `json` for this object
   * port rather than a declaration it cannot see — which is narrower than
   * the truth and never wider, and self-corrects on the next rebuild.
   */
  public function testLegacySnapshotFallsBackToTheDerivedLane(): void {
    $this->createMessageNodeType();

    $response = $this->controller()->createWorkflow($this->jsonRequest([
      'id' => 'wf_legacy',
      'name' => 'Legacy WF',
      'nodes' => [$this->messageNode('msg1')],
      'interface' => [
        'outputs' => [
          ['id' => 'out_list', 'bindings' => [['nodeId' => 'msg1', 'portId' => 'messages']]],
        ],
      ],
    ]));
    $this->assertSame(Response::HTTP_CREATED, $response->getStatusCode(), (string) $response->getContent());

    // Age the snapshot by hand: drop the stamp the builder now writes.
    $workflow = FlowDropWorkflow::load('wf_legacy');
    $this->assertNotNull($workflow);
    $outputSchema = $workflow->getOutputSchema();
    $this->assertIsArray($outputSchema);
    $properties = $outputSchema['properties'];
    $this->assertIsArray($properties);
    $fragment = $properties['out_list'];
    $this->assertIsArray($fragment);
    unset($fragment['x-data-type']);
    $properties['out_list'] = $fragment;
    $outputSchema['properties'] = $properties;
    $workflow->set('output_schema', $outputSchema)->save();

    $aged = FlowDropWorkflow::load('wf_legacy');
    $this->assertNotNull($aged);
    $interface = WorkflowInterfaceProjection::fromWorkflow($aged);
    $this->assertIsArray($interface);
    $outputs = $interface['outputs'];
    $this->assertIsArray($outputs);
    $first = $outputs[0];
    $this->assertIsArray($first);
    $this->assertSame('array', $first['dataType'] ?? NULL);
    $this->assertSame(['type' => 'array'], $first['schema'] ?? NULL);
  }

  /**
   * An entry declaring more than one binding is a 400, nothing stored.
   *
   * Covers spec-registry: MAN-20 (exactly one binding per entry in v1).
   */
  public function testOverBoundEntryIsRejected(): void {
    $this->assertBadRequest(
      fn () => $this->controller()->createWorkflow($this->jsonRequest([
        'id' => 'wf_over_bound',
        'name' => 'Over-bound',
        'nodes' => [$this->calculatorNode('calc1')],
        'interface' => [
          'inputs' => [
            [
              'id' => 'numbers',
              'bindings' => [
                ['nodeId' => 'calc1', 'portId' => 'values'],
                ['nodeId' => 'calc1', 'portId' => 'values'],
              ],
            ],
          ],
        ],
      ])),
    );
    $this->assertNull(FlowDropWorkflow::load('wf_over_bound'));
  }

  /**
   * A zero-binding entry is a client-side draft: skipped, not an error.
   *
   * Covers spec-registry: MAN-20 (zero-binding drafts are not stored).
   */
  public function testZeroBindingDraftEntryIsSkipped(): void {
    $response = $this->controller()->createWorkflow($this->jsonRequest([
      'id' => 'wf_draft',
      'name' => 'Draft entry',
      'nodes' => [$this->calculatorNode('calc1')],
      'interface' => [
        'inputs' => [
          ['id' => 'draft', 'bindings' => []],
          ['id' => 'numbers', 'bindings' => [['nodeId' => 'calc1', 'portId' => 'values']]],
        ],
      ],
    ]));
    $this->assertSame(Response::HTTP_CREATED, $response->getStatusCode(), (string) $response->getContent());

    $workflow = FlowDropWorkflow::load('wf_draft');
    $this->assertNotNull($workflow);
    $this->assertSame([
      ['name' => 'numbers', 'node_id' => 'calc1', 'port' => 'values'],
    ], $workflow->getInputPorts());

    $data = $this->successData($response);
    $inputs = $this->assertArrayPathList($data, 'interface.inputs');
    $this->assertSame(['numbers'], array_column($inputs, 'id'));
  }

  /**
   * An update with no `interface` key leaves the stored port lists alone.
   *
   * Covers spec-registry: STORE-4 (absent `interface` preserves, symmetric
   * with `nodes`/`edges`).
   */
  public function testUpdateWithoutInterfacePreservesPortLists(): void {
    $created = $this->controller()->createWorkflow($this->jsonRequest([
      'id' => 'wf_preserve',
      'name' => 'Preserve',
      'nodes' => [$this->calculatorNode('calc1')],
      'interface' => [
        'inputs' => [
          ['id' => 'numbers', 'bindings' => [['nodeId' => 'calc1', 'portId' => 'values']]],
        ],
      ],
    ]));
    $this->assertSame(Response::HTTP_CREATED, $created->getStatusCode(), (string) $created->getContent());

    $response = $this->controller()->updateWorkflow(
      $this->jsonRequest(['name' => 'Preserve renamed']),
      'wf_preserve',
    );
    $this->assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());

    $workflow = FlowDropWorkflow::load('wf_preserve');
    $this->assertNotNull($workflow);
    $this->assertSame([
      ['name' => 'numbers', 'node_id' => 'calc1', 'port' => 'values'],
    ], $workflow->getInputPorts());

    $data = $this->successData($response);
    $this->assertArrayHasKey('interface', $data);
  }

  /**
   * An update with an empty `interface` clears both sides to NULL.
   *
   * Covers spec-registry: STORE-4 (present `interface` rewrites both sides;
   * an empty side clears to NULL, matching the admin form's convention).
   */
  public function testUpdateWithEmptyInterfaceClearsBothSides(): void {
    $created = $this->controller()->createWorkflow($this->jsonRequest([
      'id' => 'wf_clear',
      'name' => 'Clear',
      'nodes' => [$this->calculatorNode('calc1')],
      'interface' => [
        'inputs' => [
          ['id' => 'numbers', 'bindings' => [['nodeId' => 'calc1', 'portId' => 'values']]],
        ],
        'outputs' => [
          ['id' => 'sum', 'bindings' => [['nodeId' => 'calc1', 'portId' => 'result']]],
        ],
      ],
    ]));
    $this->assertSame(Response::HTTP_CREATED, $created->getStatusCode(), (string) $created->getContent());

    $response = $this->controller()->updateWorkflow(
      $this->jsonRequest(['name' => 'Clear', 'interface' => []]),
      'wf_clear',
    );
    $this->assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());

    $workflow = FlowDropWorkflow::load('wf_clear');
    $this->assertNotNull($workflow);
    $this->assertSame([], $workflow->getInputPorts());
    $this->assertSame([], $workflow->getOutputPorts());

    $data = $this->successData($response);
    $this->assertArrayNotHasKey('interface', $data);
  }

  /**
   * An interface entry naming an unknown node id is refused by the validator.
   *
   * The refusal is R4.c's, and the stored row is left untouched.
   *
   * Mirrors WorkflowStructuralValidationTest::
   * testUpdatePathRejectsWithoutTouchingTheStoredRow.
   *
   * Covers spec-registry: MAN-20 (structural 400s stop at shape; the
   * validator still owns whether the mapped ports reference something real).
   */
  public function testInterfaceEntryWithUnknownNodeIdIs422(): void {
    $this->storage()->create([
      'id' => 'wf_ghost',
      'label' => 'Ghost',
      'nodes' => [$this->calculatorNode('calc1')],
    ])->save();

    $response = $this->controller()->updateWorkflow($this->jsonRequest([
      'name' => 'Ghost',
      'interface' => [
        'inputs' => [
          ['id' => 'numbers', 'bindings' => [['nodeId' => 'ghost_node', 'portId' => 'values']]],
        ],
      ],
    ]), 'wf_ghost');

    $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode());
    $body = $this->getJsonArray($response);
    $this->assertSame('Workflow validation failed', $body['error']);

    $workflow = FlowDropWorkflow::load('wf_ghost');
    $this->assertNotNull($workflow);
    $this->assertSame([], $workflow->getInputPorts());
  }

  /**
   * A reserved exposure name reaches the validator's R4.e via the API door.
   *
   * Integration proof that interface-mapped ports run through the same
   * validator as a directly-stored port list.
   *
   * Covers spec-registry: MAN-20; GR-VAL R4.e.
   */
  public function testReservedNameIsRejectedByTheValidator(): void {
    $response = $this->controller()->createWorkflow($this->jsonRequest([
      'id' => 'wf_reserved',
      'name' => 'Reserved',
      'nodes' => [$this->calculatorNode('calc1')],
      'interface' => [
        'inputs' => [
          ['id' => '__interrupt_id__', 'bindings' => [['nodeId' => 'calc1', 'portId' => 'values']]],
        ],
      ],
    ]));

    $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode());
    $body = $this->getJsonArray($response);
    $codes = array_column($this->assertArrayPathList($body, 'details'), 'code');
    $this->assertContains('R4_NAME_RESERVED', $codes);
    $this->assertNull(FlowDropWorkflow::load('wf_reserved'));
  }

  /**
   * A workflow with no declared ports publishes no `interface` key at all.
   *
   * Covers spec-registry: STORE-14 (the conditional tenth key is absent, not
   * empty, when the workflow declares no interface).
   */
  public function testNoPortsWorkflowOmitsInterfaceKey(): void {
    $response = $this->controller()->createWorkflow($this->jsonRequest([
      'id' => 'wf_no_ports',
      'name' => 'No ports',
    ]));
    $this->assertSame(Response::HTTP_CREATED, $response->getStatusCode(), (string) $response->getContent());

    $data = $this->successData($response);
    $this->assertArrayNotHasKey('interface', $data);

    $read = $this->controller()->getWorkflow($this->getRequest(), 'wf_no_ports');
    $this->assertArrayNotHasKey('interface', $this->successData($read));
  }

  /**
   * Turn and meta round-trip on both sides; absent keys stay absent.
   *
   * Covers spec-registry: MAN-24 (stored verbatim, projected verbatim, the
   * entry without them gains neither).
   */
  public function testTurnAndMetaRoundTrip(): void {
    $this->createChatNodeTypes();
    $response = $this->controller()->createWorkflow($this->jsonRequest([
      'id' => 'wf_turns',
      'name' => 'Turns',
      'nodes' => [
        $this->chatNode('chat_in', 'chat_input'),
        $this->chatNode('chat_out', 'chat_output'),
        $this->calculatorNode('calc1'),
      ],
      'interface' => [
        'inputs' => [
          [
            'id' => 'message',
            'turn' => 'message',
            'bindings' => [['nodeId' => 'chat_in', 'portId' => 'message']],
          ],
          [
            'id' => 'history',
            'turn' => 'history',
            'meta' => ['limit' => 4, 'note' => 'kept'],
            'bindings' => [['nodeId' => 'chat_in', 'portId' => 'history']],
          ],
          ['id' => 'numbers', 'meta' => [], 'bindings' => [['nodeId' => 'calc1', 'portId' => 'values']]],
        ],
        'outputs' => [
          [
            'id' => 'reply',
            'turn' => 'reply',
            'meta' => ['shown' => TRUE],
            'bindings' => [['nodeId' => 'chat_out', 'portId' => 'message']],
          ],
          ['id' => 'sum', 'bindings' => [['nodeId' => 'calc1', 'portId' => 'result']]],
        ],
      ],
    ]));
    $this->assertSame(Response::HTTP_CREATED, $response->getStatusCode(), (string) $response->getContent());

    $workflow = FlowDropWorkflow::load('wf_turns');
    $this->assertNotNull($workflow);
    $this->assertSame([
      ['name' => 'message', 'node_id' => 'chat_in', 'port' => 'message', 'turn' => 'message'],
      [
        'name' => 'history',
        'node_id' => 'chat_in',
        'port' => 'history',
        'turn' => 'history',
        'meta' => ['limit' => 4, 'note' => 'kept'],
      ],
      ['name' => 'numbers', 'node_id' => 'calc1', 'port' => 'values'],
    ], $workflow->getInputPorts());
    $this->assertSame([
      [
        'name' => 'reply',
        'node_id' => 'chat_out',
        'port' => 'message',
        'turn' => 'reply',
        'meta' => ['shown' => TRUE],
      ],
      ['name' => 'sum', 'node_id' => 'calc1', 'port' => 'result'],
    ], $workflow->getOutputPorts());

    // Read back through every surface's shared projection.
    $read = $this->successData($this->controller()->getWorkflow($this->getRequest(), 'wf_turns'));
    $interface = $read['interface'] ?? NULL;
    $this->assertIsArray($interface);
    $inputs = $this->interfaceEntries($interface, 'inputs');
    $outputs = $this->interfaceEntries($interface, 'outputs');
    $this->assertSame('message', $inputs[0]['turn'] ?? NULL);
    $this->assertArrayNotHasKey('meta', $inputs[0]);
    $this->assertSame('history', $inputs[1]['turn'] ?? NULL);
    $this->assertSame(['limit' => 4, 'note' => 'kept'], $inputs[1]['meta'] ?? NULL);
    $this->assertArrayNotHasKey('turn', $inputs[2]);
    $this->assertArrayNotHasKey('meta', $inputs[2]);
    $this->assertSame('reply', $outputs[0]['turn'] ?? NULL);
    $this->assertSame(['shown' => TRUE], $outputs[0]['meta'] ?? NULL);
    $this->assertArrayNotHasKey('turn', $outputs[1]);
    $this->assertSame(
      WorkflowInterfaceProjection::fromWorkflow($workflow),
      $interface,
      'The API and the editor embed share one projection.',
    );

    // A PUT that drops the turn removes the key rather than storing NULL.
    $update = $this->controller()->updateWorkflow($this->jsonRequest([
      'name' => 'Turns',
      'interface' => [
        'inputs' => [['id' => 'message', 'bindings' => [['nodeId' => 'chat_in', 'portId' => 'message']]]],
      ],
    ]), 'wf_turns');
    $this->assertSame(Response::HTTP_OK, $update->getStatusCode(), (string) $update->getContent());
    $workflow = FlowDropWorkflow::load('wf_turns');
    $this->assertNotNull($workflow);
    $this->assertSame([['name' => 'message', 'node_id' => 'chat_in', 'port' => 'message']], $workflow->getInputPorts());
  }

  /**
   * A `turn` outside the vocabulary reaches the validator as a 422.
   *
   * Covers spec-registry: MAN-24 (the controller refuses shape only; R15
   * owns the value).
   */
  public function testUnknownTurnIsRejectedByTheValidator(): void {
    $this->createChatNodeTypes();
    $response = $this->controller()->createWorkflow($this->jsonRequest([
      'id' => 'wf_bad_turn',
      'name' => 'Bad turn',
      'nodes' => [$this->chatNode('chat_in', 'chat_input')],
      'interface' => [
        'inputs' => [
          [
            'id' => 'message',
            'turn' => 'greeting',
            'bindings' => [['nodeId' => 'chat_in', 'portId' => 'message']],
          ],
        ],
      ],
    ]));

    $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode());
    $codes = array_column($this->assertArrayPathList($this->getJsonArray($response), 'details'), 'code');
    $this->assertContains('R15_TURN_UNKNOWN', $codes);
    $this->assertNull(FlowDropWorkflow::load('wf_bad_turn'));
  }

  /**
   * A `turn` that is not a string, or a `meta` that is a list, is a 400.
   *
   * Covers spec-registry: MAN-24 (shape refusals).
   */
  public function testMalformedTurnOrMetaIsBadRequest(): void {
    $this->assertBadRequest(fn() => $this->controller()->createWorkflow($this->jsonRequest([
      'id' => 'wf_turn_shape',
      'name' => 'Shape',
      'nodes' => [$this->calculatorNode('calc1')],
      'interface' => [
        'inputs' => [
          ['id' => 'numbers', 'turn' => 7, 'bindings' => [['nodeId' => 'calc1', 'portId' => 'values']]],
        ],
      ],
    ])));
    $this->assertBadRequest(fn() => $this->controller()->createWorkflow($this->jsonRequest([
      'id' => 'wf_meta_shape',
      'name' => 'Shape',
      'nodes' => [$this->calculatorNode('calc1')],
      'interface' => [
        'outputs' => [
          ['id' => 'sum', 'meta' => ['a', 'b'], 'bindings' => [['nodeId' => 'calc1', 'portId' => 'result']]],
        ],
      ],
    ])));
    $this->assertNull(FlowDropWorkflow::load('wf_turn_shape'));
    $this->assertNull(FlowDropWorkflow::load('wf_meta_shape'));
  }

  /**
   * Narrows one side of a projected `interface` to a list of entry arrays.
   *
   * @param array<mixed> $interface
   *   The projected interface.
   * @param string $side
   *   Either 'inputs' or 'outputs'.
   *
   * @return list<array<mixed>>
   *   The entries.
   */
  private function interfaceEntries(array $interface, string $side): array {
    $raw = $interface[$side] ?? NULL;
    $this->assertIsArray($raw);
    $entries = [];
    foreach ($raw as $entry) {
      $this->assertIsArray($entry);
      $entries[] = $entry;
    }
    return $entries;
  }

  /**
   * A dynamic input the instance defines is exposable and snapshots its lane.
   *
   * Covers spec-registry: DYN-6 (dynamic port exposable at the boundary);
   * R4.d (the declaration check accepts it); MAN-8 (the snapshot keeps it).
   */
  public function testDynamicInputIsExposableAndSnapshotsItsLane(): void {
    $this->createPromptNodeTypes();

    $response = $this->controller()->createWorkflow($this->jsonRequest($this->dynamicPayload(
      'wf_dyn',
      $this->promptNode('p1', 'prompt_dyn', [
        ['name' => 'topic', 'label' => 'Topic', 'dataType' => 'number'],
      ]),
      'inputs',
      'topic',
    )));
    $this->assertSame(Response::HTTP_CREATED, $response->getStatusCode(), (string) $response->getContent());

    $workflow = FlowDropWorkflow::load('wf_dyn');
    $this->assertNotNull($workflow);
    $inputSchema = $workflow->getParameterSchema();
    $this->assertIsArray($inputSchema);
    $properties = $inputSchema['properties'];
    $this->assertIsArray($properties);
    $fragment = $properties['exposed'];
    $this->assertIsArray($fragment);
    $this->assertSame('number', $fragment['x-data-type'] ?? NULL);
    $this->assertArrayNotHasKey('type', $fragment);
  }

  /**
   * A name the instance does not define as a dynamic port stays refused.
   *
   * Covers spec-registry: R4.d (undeclared port is PORT_MISSING).
   */
  public function testUnknownDynamicNameIsRefused(): void {
    $this->createPromptNodeTypes();

    $this->assertPortMissing($this->dynamicPayload(
      'wf_dyn_unknown',
      $this->promptNode('p1', 'prompt_dyn', [['name' => 'topic', 'label' => 'Topic', 'dataType' => 'string']]),
      'inputs',
      'other',
    ));
  }

  /**
   * Directions are separate: an input definition is not an output port.
   *
   * Covers spec-registry: DYN-6 (per-side definitions).
   */
  public function testDynamicInputIsNotAnOutputPort(): void {
    $this->createPromptNodeTypes();

    $this->assertPortMissing($this->dynamicPayload(
      'wf_dyn_direction',
      $this->promptNode('p1', 'prompt_dyn', [['name' => 'topic', 'label' => 'Topic', 'dataType' => 'string']]),
      'outputs',
      'topic',
    ));
  }

  /**
   * A node type that does not opt in to dynamic ports gets no exposure.
   *
   * Covers spec-registry: DYN-6, DYN-7 (opt-in gates the exposure).
   */
  public function testDynamicInputWithoutOptInIsRefused(): void {
    $this->createPromptNodeTypes();

    $this->assertPortMissing($this->dynamicPayload(
      'wf_dyn_optout',
      $this->promptNode('p1', 'prompt_plain', [['name' => 'topic', 'label' => 'Topic', 'dataType' => 'string']]),
      'inputs',
      'topic',
    ));
  }

  /**
   * Malformed definitions are a 422, never a server error.
   *
   * Covers spec-registry: R4.d (a malformed definition is no declaration).
   */
  public function testMalformedDynamicDefinitionsAreRefused(): void {
    $this->createPromptNodeTypes();

    $cases = [
      'wrapper not a list' => 'topic',
      'items not mappings' => ['topic', 7, NULL],
      'name not a string' => [['name' => 7, 'label' => 'Topic']],
      'name empty' => [['name' => '', 'label' => 'Topic']],
    ];
    foreach ($cases as $label => $defs) {
      $node = $this->promptNode('p1', 'prompt_dyn', $defs);
      $this->assertPortMissing($this->dynamicPayload('wf_dyn_bad', $node, 'inputs', 'topic'), $label);
    }
  }

  /**
   * A declared port beats a dynamic one of the same name (DYN-5).
   *
   * Covers spec-registry: DYN-5; R4.d (the plugin's fragment is the one kept).
   */
  public function testDeclaredPortWinsOverDynamicPortOfSameName(): void {
    $this->createPromptNodeTypes();

    $response = $this->controller()->createWorkflow($this->jsonRequest($this->dynamicPayload(
      'wf_dyn_collision',
      $this->promptNode('p1', 'prompt_dyn', [['name' => 'template', 'label' => 'Shadow', 'dataType' => 'number']]),
      'inputs',
      'template',
    )));
    $this->assertSame(Response::HTTP_CREATED, $response->getStatusCode(), (string) $response->getContent());

    $workflow = FlowDropWorkflow::load('wf_dyn_collision');
    $this->assertNotNull($workflow);
    $inputSchema = $workflow->getParameterSchema();
    $this->assertIsArray($inputSchema);
    $properties = $inputSchema['properties'];
    $this->assertIsArray($properties);
    $fragment = $properties['exposed'];
    $this->assertIsArray($fragment);
    $this->assertSame('string', $fragment['type'] ?? NULL);
    $this->assertSame('template', $fragment['format'] ?? NULL);
    $this->assertNotSame('number', $fragment['x-data-type'] ?? NULL);
  }

  /**
   * Builds a create payload exposing one port of one node.
   *
   * @param string $id
   *   The workflow id.
   * @param array<string, mixed> $node
   *   The node (id `p1`).
   * @param string $side
   *   Either 'inputs' or 'outputs'.
   * @param string $port
   *   The port to expose, under the name `exposed`.
   *
   * @return array<string, mixed>
   *   The request payload.
   */
  private function dynamicPayload(string $id, array $node, string $side, string $port): array {
    return [
      'id' => $id,
      'name' => $id,
      'nodes' => [$node],
      'interface' => [
        $side => [
          ['id' => 'exposed', 'bindings' => [['nodeId' => 'p1', 'portId' => $port]]],
        ],
      ],
    ];
  }

  /**
   * Asserts a payload is refused 422 with R4_PORT_MISSING and nothing stored.
   *
   * @param array<string, mixed> $payload
   *   The create payload.
   * @param string $message
   *   Failure context.
   */
  private function assertPortMissing(array $payload, string $message = ''): void {
    $response = $this->controller()->createWorkflow($this->jsonRequest($payload));
    $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode(), $message);
    $codes = array_column($this->assertArrayPathList($this->getJsonArray($response), 'details'), 'code');
    $this->assertContains('R4_PORT_MISSING', $codes, $message);
    $id = $payload['id'];
    $this->assertIsString($id);
    $this->assertNull(FlowDropWorkflow::load($id), $message);
  }

  /**
   * Returns a Prompt Template node carrying dynamic input definitions.
   *
   * @param string $id
   *   The node id.
   * @param string $nodeTypeId
   *   The node type id.
   * @param mixed $dynamicInputs
   *   The instance's raw `dynamicInputs` value.
   *
   * @return array<string, mixed>
   *   The node.
   */
  private function promptNode(string $id, string $nodeTypeId, mixed $dynamicInputs): array {
    return [
      'id' => $id,
      'data' => [
        'metadata' => ['node_type_id' => $nodeTypeId, 'executor_plugin' => 'flowdrop_node_processor:prompt_template'],
        'config' => ['dynamicInputs' => $dynamicInputs],
      ],
    ];
  }

  /**
   * Creates Prompt Template types: one opting in to dynamic inputs, one not.
   */
  private function createPromptNodeTypes(): void {
    $storage = $this->entityTypeManager->getStorage('flowdrop_node_type');
    $storage->create([
      'id' => 'prompt_dyn',
      'label' => 'Prompt Template',
      'enabled' => TRUE,
      'executor_plugin' => 'flowdrop_node_processor:prompt_template',
      'parameters' => ['dynamicInputs' => ['configurable' => TRUE]],
    ])->save();
    $storage->create([
      'id' => 'prompt_plain',
      'label' => 'Prompt Template (fixed)',
      'enabled' => TRUE,
      'executor_plugin' => 'flowdrop_node_processor:prompt_template',
    ])->save();
  }

  /**
   * Returns a minimal chat node fixture.
   *
   * @return array<string, mixed>
   *   The node.
   */
  private function chatNode(string $id, string $nodeTypeId): array {
    return [
      'id' => $id,
      'data' => [
        'metadata' => [
          'node_type_id' => $nodeTypeId,
          'executor_plugin' => 'flowdrop_node_processor:' . $nodeTypeId,
        ],
      ],
    ];
  }

  /**
   * Creates `chat_input` and `chat_output` node types over the real plugins.
   */
  private function createChatNodeTypes(): void {
    foreach (['chat_input' => 'Chat Input', 'chat_output' => 'Chat Output'] as $id => $label) {
      $this->entityTypeManager->getStorage('flowdrop_node_type')->create([
        'id' => $id,
        'label' => $label,
        'enabled' => TRUE,
        'executor_plugin' => 'flowdrop_node_processor:' . $id,
      ])->save();
    }
  }

  /**
   * Returns a minimal calculator node fixture.
   *
   * @return array<string, mixed>
   *   The node.
   */
  private function calculatorNode(string $id): array {
    return [
      'id' => $id,
      'data' => ['metadata' => ['node_type_id' => 'calculator', 'executor_plugin' => self::REAL_PLUGIN]],
    ];
  }

  /**
   * Returns a minimal message_from_text node fixture.
   *
   * @return array<string, mixed>
   *   The node.
   */
  private function messageNode(string $id): array {
    return [
      'id' => $id,
      'data' => ['metadata' => ['node_type_id' => 'message', 'executor_plugin' => self::MESSAGE_PLUGIN]],
    ];
  }

  /**
   * Creates a 'message' node type over the real message_from_text plugin.
   *
   * Chosen because its two output ports carry both lane divergences at once:
   * a declared `messages` over an `array`, and a derived `json` over an
   * `object`.
   */
  private function createMessageNodeType(): void {
    $this->entityTypeManager->getStorage('flowdrop_node_type')->create([
      'id' => 'message',
      'label' => 'Message From Text',
      'enabled' => TRUE,
      'executor_plugin' => self::MESSAGE_PLUGIN,
    ])->save();
  }

  /**
   * Creates a 'calculator' node type matching the real plugin's ports.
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

  /**
   * Asserts a controller call is refused with an HTTP 400.
   *
   * @param callable $call
   *   The controller invocation.
   */
  private function assertBadRequest(callable $call): void {
    try {
      $call();
      $this->fail('Expected a bad-request rejection.');
    }
    catch (BadRequestHttpException $e) {
      $this->assertSame(Response::HTTP_BAD_REQUEST, $e->getStatusCode());
    }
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
   * Builds a JSON request carrying the given payload.
   *
   * @param array<string, mixed> $payload
   *   The request body.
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
   * Builds a GET request against the workflows endpoint.
   */
  private function getRequest(): Request {
    return Request::create('/api/flowdrop/workflows', 'GET');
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

}
