<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_workflow\Kernel;

use Drupal\KernelTests\Core\Entity\EntityKernelTestBase;
use Drupal\Tests\flowdrop\Traits\FlowDropArrayAssertionsTrait;
use Drupal\flowdrop\Exception\ApiBadRequestException;
use Drupal\flowdrop_workflow\Controller\Api\WorkflowDoctorApiController;
use Drupal\flowdrop_workflow\Entity\FlowDropWorkflow;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The Doctor for the editor: diagnose a draft, answer a remedy as operations.
 *
 * The draft is the editor's unsaved state. Nothing is saved: the stored
 * workflow is checked unchanged after every call.
 */
#[Group('flowdrop_workflow')]
#[CoversClass(WorkflowDoctorApiController::class)]
#[RunTestsInSeparateProcesses]
class WorkflowDraftDoctorApiTest extends EntityKernelTestBase {

  use FlowDropArrayAssertionsTrait;

  private const REAL_PLUGIN = 'flowdrop_node_processor:calculator';

  private const WORKFLOW = 'doc_wf';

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

    $types = $this->entityTypeManager->getStorage('flowdrop_node_type');
    $types->create([
      'id' => 'calculator',
      'label' => 'Calculator',
      'enabled' => TRUE,
      'executor_plugin' => self::REAL_PLUGIN,
      'parameters' => [
        'operation' => ['configurable' => TRUE],
        'precision' => ['configurable' => TRUE],
      ],
    ])->save();
    $types->create([
      'id' => 'ghost_type',
      'label' => 'Ghost',
      'enabled' => TRUE,
      'executor_plugin' => 'flowdrop_node_processor:does_not_exist',
    ])->save();

    // The SAVED workflow is healthy and stays that way: only drafts are sick.
    $this->entityTypeManager->getStorage('flowdrop_workflow')->create([
      'id' => self::WORKFLOW,
      'label' => 'Saved',
      'nodes' => [$this->calc('calc1', ['operation' => 'add'])],
      'edges' => [],
    ])->save();
  }

  /**
   * A calculator node.
   *
   * @param string $id
   *   The node id.
   * @param array<string, mixed> $config
   *   The node config.
   *
   * @return array<string, mixed>
   *   The raw node.
   */
  private function calc(string $id, array $config): array {
    return [
      'id' => $id,
      'data' => [
        'metadata' => ['node_type_id' => 'calculator', 'executor_plugin' => self::REAL_PLUGIN],
        'config' => $config,
      ],
    ];
  }

  /**
   * A draft with four defects the saved workflow does not have.
   *
   * @return array<string, mixed>
   *   The draft.
   */
  private function sickDraft(): array {
    return [
      'name' => 'Saved',
      'nodes' => [
        // W_CONFIG_UNKNOWN: a key the node type does not know.
        $this->calc('calc1', ['operation' => 'add', 'mystery' => 'x']),
        // R6_CONFIG_INVALID: a value outside the enum.
        $this->calc('calc2', ['operation' => 'not_an_operation']),
        // R1_PLUGIN_MISSING: the node type's plugin is gone.
        ['id' => 'ghost', 'data' => ['metadata' => ['node_type_id' => 'ghost_type']]],
      ],
      'edges' => [
        // R8: the target is not in the draft.
        ['id' => 'e_dangling', 'source' => 'calc1', 'target' => 'nowhere'],
        // An edge into the ghost node, which goes when the ghost does.
        ['id' => 'e_ghost', 'source' => 'calc1', 'target' => 'ghost'],
      ],
    ];
  }

  /**
   * Calls a route's controller method with a JSON body.
   *
   * @param string $method
   *   The controller method.
   * @param array<string, mixed> $body
   *   The body.
   * @param string $id
   *   The workflow id.
   */
  private function call(string $method, array $body, string $id = self::WORKFLOW): Response {
    $controller = WorkflowDoctorApiController::create($this->container);
    $request = Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], (string) json_encode($body));
    $response = $controller->{$method}($request, $id);
    $this->assertInstanceOf(Response::class, $response);
    return $response;
  }

  /**
   * The problems the draft has, keyed by code (the first of each).
   *
   * @return array<string, array<string, mixed>>
   *   The problems.
   */
  private function problems(): array {
    $response = $this->call('diagnose', $this->sickDraft());
    $this->assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
    $data = $this->assertArrayPathArray($this->getJsonArray($response), 'data');
    $this->assertSame(['problems'], array_keys($data));
    $byCode = [];
    foreach ($this->assertArrayPathList($data, 'problems') as $problem) {
      $this->assertIsArray($problem);
      $code = $problem['code'];
      $this->assertIsString($code);
      $byCode += [$code => $problem];
    }
    return $byCode;
  }

  /**
   * Asserts the stored workflow is exactly what setUp() saved.
   */
  private function assertStoredUntouched(): void {
    $this->entityTypeManager->getStorage('flowdrop_workflow')->resetCache([self::WORKFLOW]);
    $stored = FlowDropWorkflow::load(self::WORKFLOW);
    $this->assertInstanceOf(FlowDropWorkflow::class, $stored);
    // The storage slims the node identity, so compare what matters: the same
    // one node with the same config, and no edge.
    $nodes = $stored->getNodes();
    $this->assertCount(1, $nodes);
    $this->assertSame(['calc1'], array_column($nodes, 'id'));
    $this->assertSame(['operation' => 'add'], $nodes[0]['data']['config'] ?? NULL);
    $this->assertSame([], $stored->getEdges());
    $this->assertSame('Saved', $stored->label());
  }

  /**
   * Diagnose finds the draft's problems, with where they are and what helps.
   */
  public function testDiagnoseReportsTheDraftsProblems(): void {
    $problems = $this->problems();

    foreach (['W_CONFIG_UNKNOWN', 'R6_CONFIG_INVALID', 'R1_PLUGIN_MISSING', 'R8_EDGE_TARGET_MISSING'] as $code) {
      $this->assertArrayHasKey($code, $problems, 'Missing ' . $code . '; got ' . implode(', ', array_keys($problems)));
    }

    $unknown = $problems['W_CONFIG_UNKNOWN'];
    $this->assertSame('warning', $unknown['severity']);
    $this->assertSame('calc1', $unknown['node']);
    $this->assertNotSame('', $unknown['message']);
    $this->assertIsString($unknown['id']);
    $this->assertSame(['remove_config_key'], array_column($this->assertArrayPathList($unknown, 'remedies'), 'id'));

    $invalid = $problems['R6_CONFIG_INVALID'];
    $this->assertSame('error', $invalid['severity']);
    $this->assertSame('calc2', $invalid['node']);

    $ghost = $problems['R1_PLUGIN_MISSING'];
    $this->assertSame('ghost', $ghost['node']);
    $this->assertContains('remove_node', array_column($this->assertArrayPathList($ghost, 'remedies'), 'id'));

    $dangling = $problems['R8_EDGE_TARGET_MISSING'];
    $this->assertSame('e_dangling', $dangling['edge']);
    $remedy = $this->assertArrayPathArray($dangling, 'remedies.0');
    $this->assertSame('remove_edge', $remedy['id']);
    $this->assertArrayHasKey('label', $remedy);
    $this->assertTrue($remedy['destructive']);

    // Errors come before warnings.
    $this->assertSame('warning', end($problems)['severity']);

    $this->assertStoredUntouched();
  }

  /**
   * The saved workflow is healthy: it is the draft that is diagnosed.
   */
  public function testDiagnoseJudgesTheDraftNotTheSavedWorkflow(): void {
    $response = $this->call('diagnose', [
      'name' => 'Saved',
      'nodes' => [$this->calc('calc1', ['operation' => 'add'])],
      'edges' => [],
    ]);
    $data = $this->assertArrayPathArray($this->getJsonArray($response), 'data');
    $this->assertSame([], $data['problems']);
  }

  /**
   * Removing an edge answers one operation.
   */
  public function testRemedyRemoveEdge(): void {
    $problem = $this->problems()['R8_EDGE_TARGET_MISSING'];
    $operations = $this->remedyOperations($problem, 'remove_edge');
    $this->assertSame([['op' => 'removeEdge', 'edgeId' => 'e_dangling']], $operations);
    $this->assertStoredUntouched();
  }

  /**
   * Removing a node removes its edges first, then the node.
   */
  public function testRemedyRemoveNodeAnswersEdgesThenNode(): void {
    $problem = $this->problems()['R1_PLUGIN_MISSING'];
    $operations = $this->remedyOperations($problem, 'remove_node');
    $this->assertSame([
      ['op' => 'removeEdge', 'edgeId' => 'e_ghost'],
      ['op' => 'removeNode', 'nodeId' => 'ghost'],
    ], $operations);
    $this->assertStoredUntouched();
  }

  /**
   * Removing an unknown config key answers a node config update.
   */
  public function testRemedyRemoveConfigKey(): void {
    $problem = $this->problems()['W_CONFIG_UNKNOWN'];
    $operations = $this->remedyOperations($problem, 'remove_config_key');
    $this->assertSame([
      ['op' => 'updateNodeConfig', 'nodeId' => 'calc1', 'patch' => [], 'unset' => ['mystery']],
    ], $operations);
    $this->assertStoredUntouched();
  }

  /**
   * Re-anchoring a node answers a node data update.
   */
  public function testRemedyReplaceNodeType(): void {
    $problem = $this->problems()['R1_PLUGIN_MISSING'];
    $operations = $this->remedyOperations($problem, 'replace_node_type', ['node_type_id' => 'calculator']);
    $this->assertCount(1, $operations);
    $this->assertSame('updateNodeData', $operations[0]['op']);
    $this->assertSame('ghost', $operations[0]['nodeId']);
    $patch = $operations[0]['patch'];
    $this->assertIsArray($patch);
    $metadata = $patch['metadata'];
    $this->assertIsArray($metadata);
    $this->assertSame('calculator', $metadata['node_type_id']);
    $this->assertStoredUntouched();
  }

  /**
   * A remedy for a problem the draft no longer has is a 409, not a guess.
   */
  public function testRemedyForVanishedProblemConflicts(): void {
    $problem = $this->problems()['R8_EDGE_TARGET_MISSING'];
    $draft = $this->sickDraft();
    $draft['edges'] = [];
    $response = $this->call('remedy', [
      'draft' => $draft,
      'code' => $problem['code'],
      'target' => $problem['id'],
      'remedy' => 'remove_edge',
    ]);
    $this->assertSame(Response::HTTP_CONFLICT, $response->getStatusCode());
  }

  /**
   * An unknown remedy, a missing field and an unknown workflow are refused.
   */
  public function testRefusals(): void {
    $problem = $this->problems()['R8_EDGE_TARGET_MISSING'];
    try {
      $this->call('remedy', [
        'draft' => $this->sickDraft(),
        'code' => $problem['code'],
        'target' => $problem['id'],
        'remedy' => 'make_it_so',
      ]);
      $this->fail('An unknown remedy must be refused.');
    }
    catch (ApiBadRequestException $e) {
      $this->assertStringContainsString('make_it_so', $e->getMessage());
    }

    try {
      $this->call('remedy', ['draft' => $this->sickDraft(), 'code' => 'X']);
      $this->fail('A missing target must be refused.');
    }
    catch (ApiBadRequestException $e) {
      $this->assertStringContainsString('remedy is required', $e->getMessage());
    }

    $this->expectException(NotFoundHttpException::class);
    $this->call('diagnose', $this->sickDraft(), 'no_such_workflow');
  }

  /**
   * Both routes carry the update route's permission and CSRF requirements.
   */
  public function testRoutesAreGuardedLikeTheUpdateRoute(): void {
    $provider = $this->container->get('router.route_provider');
    $update = $provider->getRouteByName('flowdrop_workflow.api.workflows.update');
    $routes = [
      'flowdrop_workflow.api.workflows.diagnose' => '/diagnose',
      'flowdrop_workflow.api.workflows.remedy' => '/remedy',
    ];
    foreach ($routes as $name => $suffix) {
      $route = $provider->getRouteByName($name);
      $this->assertSame('/api/flowdrop/workflow/{id}' . $suffix, $route->getPath());
      $this->assertSame(['POST'], $route->getMethods());
      $this->assertSame($update->getRequirement('_permission'), $route->getRequirement('_permission'));
      $this->assertSame('TRUE', $route->getRequirement('_csrf_request_header_token'));
    }
  }

  /**
   * Asks for a remedy and returns the operations of the 200 answer.
   *
   * @param array<string, mixed> $problem
   *   The problem, as diagnose answered it.
   * @param string $remedy
   *   The remedy id.
   * @param array<string, mixed> $params
   *   The remedy params.
   *
   * @return list<array<string, mixed>>
   *   The operations, decoded.
   */
  private function remedyOperations(array $problem, string $remedy, array $params = []): array {
    $response = $this->call('remedy', [
      'draft' => $this->sickDraft(),
      'code' => $problem['code'],
      'target' => $problem['id'],
      'remedy' => $remedy,
      'params' => $params,
    ]);
    $this->assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
    $data = $this->assertArrayPathArray($this->getJsonArray($response), 'data');
    $this->assertSame(['operations'], array_keys($data));
    $operations = $this->assertArrayPathList($data, 'operations');
    $typed = [];
    foreach ($operations as $operation) {
      $this->assertIsArray($operation);
      $typed[] = $operation;
    }
    return $typed;
  }

}
