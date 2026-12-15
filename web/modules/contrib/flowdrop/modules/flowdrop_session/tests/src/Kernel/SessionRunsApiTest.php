<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_session\Kernel;

use Drupal\Core\Session\AccountInterface;
use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\Tests\flowdrop_session\Traits\DeclaresChatTurnPortsTrait;
use Drupal\Tests\flowdrop_session\Traits\SessionHttpTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\flowdrop_pipeline\Entity\FlowDropPipelineRuntimeInterface;
use Drupal\flowdrop_pipeline\Service\WorkflowStamp;
use Drupal\flowdrop_session\Controller\SessionApiController;
use Drupal\flowdrop_session\DTO\TurnOptions;
use Drupal\flowdrop_session\Entity\FlowDropSession;
use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use Drupal\flowdrop_session\Run\SessionRunReader;
use Drupal\flowdrop_session\Run\SessionRunReaderInterface;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The session's run read model: the runs endpoint and the detail reader.
 *
 * A run is stamped with the workflow version when the session starts it. The
 * endpoint publishes each run with its version and bounded named inputs next
 * to the session's current version; the reader gives the Assistant one run in
 * detail and one node's data. Access is the session's `view`.
 *
 * Covers spec-registry: PLAY-6 (the session surface and its access).
 * Covers spec-registry: PLAY-8 (the run read model).
 *
 * @group flowdrop_session
 */
#[Group('flowdrop_session')]
#[RunTestsInSeparateProcesses]
#[CoversClass(SessionApiController::class)]
#[CoversClass(SessionRunReader::class)]
class SessionRunsApiTest extends WorkflowExecutionTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['flowdrop_session_test'];

  use DeclaresChatTurnPortsTrait;
  use SessionHttpTrait;
  use UserCreationTrait;

  /**
   * The workflow sessions are bound to.
   */
  private WorkflowDefinitionInterface $workflow;

  /**
   * The session owner.
   */
  private AccountInterface $owner;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // Burn uid 1: the superuser bypasses every access check.
    $this->createUser();

    $this->workflow = $this->createStateGraphWorkflow('session_runs', [
      $this->node('chat_input.1', 'chat_input', [], ['name' => 'Chat Input', 'category' => 'input']),
      $this->node('chat_output.1', 'chat_output', [], ['name' => 'Chat Output', 'category' => 'output']),
      $this->node('text_input.1', 'text_input', [], ['name' => 'Tone']),
    ], [
      $this->edge('chat_input.1', 'message', 'chat_output.1', 'message'),
    ]);
    $this->workflow->setInputPorts([['name' => 'tone', 'node_id' => 'text_input.1', 'port' => 'data']]);
    $this->declareChatTurn($this->workflow, withIds: FALSE);

    $this->owner = $this->createUser(['view own flowdrop_session', 'execute session workflow']);
  }

  /**
   * Creates a session owned by the given account.
   */
  private function sessionOf(AccountInterface $owner): FlowDropSessionInterface {
    $session = FlowDropSession::create([
      'workflow_id' => $this->workflow->id(),
      'name' => 'Runs fixture',
      'status' => 'idle',
      'uid' => (int) $owner->id(),
      'metadata' => '{}',
    ]);
    $session->save();
    return $session;
  }

  /**
   * Takes a waited turn and returns the run's pipeline id.
   *
   * @param \Drupal\flowdrop_session\Entity\FlowDropSessionInterface $session
   *   The session.
   * @param string $content
   *   The message.
   * @param array<string, mixed> $inputs
   *   The named inputs.
   */
  private function takeTurn(FlowDropSessionInterface $session, string $content, array $inputs = []): string {
    $result = $this->container->get('flowdrop_session.turn_service')
      ->executeTurn((string) $session->id(), $content, new TurnOptions(inputs: $inputs, wait: TRUE));
    $this->assertNotNull($result->pipelineId);
    return $result->pipelineId;
  }

  /**
   * Reads the runs endpoint as the owner.
   *
   * @return array{workflowVersion: string|null, runs: list<array<string, mixed>>}
   *   The data object.
   */
  private function runs(FlowDropSessionInterface $session, string $query = ''): array {
    $response = $this->callSessionApi('GET', '/api/flowdrop/sessions/' . $session->uuid() . '/runs' . $query, $this->owner);
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    $body = $this->decodeSessionApi($response);
    $this->assertSame(['success', 'data'], array_keys($body));
    $this->assertIsArray($body['data']);
    $this->assertSame(['workflowVersion', 'runs'], array_keys($body['data']));
    /** @var array{workflowVersion: string|null, runs: list<array<string, mixed>>} $data */
    $data = $body['data'];
    return $data;
  }

  /**
   * Narrows a decoded value to a string-keyed array.
   *
   * @return array<string, mixed>
   *   The array.
   */
  private function asMap(mixed $value): array {
    $this->assertIsArray($value);
    /** @var array<string, mixed> $value */
    return $value;
  }

  /**
   * Narrows a value to a list of string-keyed arrays.
   *
   * @return list<array<string, mixed>>
   *   The list.
   */
  private function asList(mixed $value): array {
    $this->assertIsArray($value);
    /** @var list<array<string, mixed>> $value */
    return $value;
  }

  /**
   * Narrows a value to a string.
   */
  private function asString(mixed $value): string {
    $this->assertIsString($value);
    return $value;
  }

  /**
   * Loads a run's pipeline.
   */
  private function pipeline(string $id): FlowDropPipelineRuntimeInterface {
    $pipeline = $this->container->get('entity_type.manager')->getStorage('flowdrop_pipeline')->load($id);
    $this->assertInstanceOf(FlowDropPipelineRuntimeInterface::class, $pipeline);
    return $pipeline;
  }

  /**
   * Each run carries the version it ran and its inputs.
   *
   * Edits do not rewrite it.
   */
  public function testRunsCarryTheVersionTheyRan(): void {
    $session = $this->sessionOf($this->owner);
    $this->assertSame([], $this->runs($session)['runs']);

    $first = $this->takeTurn($session, 'hello', ['tone' => 'dry']);
    $ranVersion = WorkflowStamp::of($this->workflow)['version'];

    $data = $this->runs($session);
    $this->assertSame($ranVersion, $data['workflowVersion']);
    $this->assertCount(1, $data['runs']);
    $run = $this->asMap($data['runs'][0]);
    $this->assertSame(
      ['id', 'startedAt', 'completedAt', 'status', 'workflowVersion', 'message', 'inputs', 'inputsTruncated'],
      array_keys($run),
    );
    $this->assertSame($first, $run['id']);
    $this->assertSame($ranVersion, $run['workflowVersion']);
    $this->assertSame('hello', $run['message']);
    $this->assertSame(['tone' => 'dry'], $run['inputs']);
    $this->assertFalse($run['inputsTruncated']);
    $this->assertSame('completed', $run['status']);

    // Edit a node's config: the next run is a new version, the first keeps its.
    $nodes = $this->workflow->getNodes();
    $nodes[2]['data']['config']['defaultValue'] = 'changed';
    $this->workflow->setNodes($nodes)->save();
    $second = $this->takeTurn($session, 'again');

    $data = $this->runs($session);
    $this->assertSame([$first, $second], array_column($data['runs'], 'id'));
    $this->assertSame($ranVersion, $data['runs'][0]['workflowVersion']);
    $this->assertNotSame($ranVersion, $data['runs'][1]['workflowVersion']);
    $this->assertSame($data['runs'][1]['workflowVersion'], $data['workflowVersion']);
    $this->assertSame([], $data['runs'][1]['inputs'], 'No named inputs: an empty object, decoded as an empty array.');

    // The limit keeps the newest.
    $this->assertSame([$second], array_column($this->runs($session, '?limit=1')['runs'], 'id'));
  }

  /**
   * Inputs are cut and the cut is marked.
   */
  public function testInputsAreBounded(): void {
    $session = $this->sessionOf($this->owner);
    $this->takeTurn($session, 'x', ['tone' => str_repeat('long ', 2000)]);
    $run = $this->runs($session)['runs'][0];
    $this->assertTrue($run['inputsTruncated']);
    $this->assertLessThan(SessionRunReader::INPUTS_BYTES + 200, strlen((string) json_encode($run['inputs'])));
    $tone = $this->asMap($run['inputs'])['tone'];
    $this->assertIsString($tone);
    $this->assertStringContainsString('more characters', $tone);
  }

  /**
   * The runs endpoint is the session's.
   *
   * Owner and "view any" read; others do not.
   */
  public function testAccess(): void {
    $session = $this->sessionOf($this->owner);
    $path = '/api/flowdrop/sessions/' . $session->uuid() . '/runs';
    $observer = $this->createUser(['view any flowdrop_session']);
    $stranger = $this->createUser(['view own flowdrop_session']);
    $this->assertSame(200, $this->callSessionApi('GET', $path, $this->owner)->getStatusCode());
    $this->assertSame(200, $this->callSessionApi('GET', $path, $observer)->getStatusCode());
    $this->assertSame(403, $this->callSessionApi('GET', $path, $stranger)->getStatusCode());
    $this->assertSame(403, $this->callSessionApi('GET', $path, NULL)->getStatusCode());
  }

  /**
   * The detail reader: version, edits since, nodes, outputs, chat turns.
   */
  public function testDetailAndNodeRun(): void {
    $session = $this->sessionOf($this->owner);
    $id = $this->takeTurn($session, 'hello');
    $reader = $this->container->get(SessionRunReaderInterface::class);
    $pipeline = $this->pipeline($id);

    $detail = $reader->detail($pipeline, $this->workflow);
    $this->assertSame($id, $detail['id']);
    $this->assertSame('session_runs', $detail['workflowId']);
    $this->assertSame($detail['workflowVersion'], $detail['currentWorkflowVersion']);
    $this->assertSame(['known' => TRUE, 'edited' => [], 'added' => [], 'removed' => []], $detail['changedSince']);
    $this->assertNull($detail['failingNode']);
    $this->assertFalse($detail['nodesTruncated']);
    $this->assertContains('chat_output.1', array_column($this->asList($detail['nodes']), 'nodeId'));
    $turn = $this->asMap($this->asList($detail['turns'])[0] ?? NULL);
    $this->assertSame('user', $turn['role']);
    $this->assertSame('hello', $turn['content']);

    // After an edit, the node is named.
    $nodes = $this->workflow->getNodes();
    $nodes[1]['data']['config']['note'] = 'edited';
    $this->workflow->setNodes($nodes)->save();
    $detail = $reader->detail($pipeline, $this->workflow);
    $this->assertSame(['chat_output.1'], $this->asMap($detail['changedSince'])['edited']);
    $this->assertNotSame($detail['workflowVersion'], $detail['currentWorkflowVersion']);

    // A run with no stamp (started before 2.7.0) says it does not know.
    $context = $pipeline->getExecutionContext();
    unset($context[WorkflowStamp::CONTEXT_KEY]);
    $pipeline->setExecutionContext($context);
    $legacy = $reader->detail($pipeline, $this->workflow);
    $this->assertNull($legacy['workflowVersion']);
    $this->assertFalse($this->asMap($legacy['changedSince'])['known']);

    $node = $reader->nodeRun($pipeline, 'chat_output.1');
    $this->assertNotNull($node);
    $this->assertSame('chat_output.1', $node['nodeId']);
    $this->assertSame(1, $node['occurrences']);
    $this->assertNull($reader->nodeRun($pipeline, 'nope.1'));
  }

  /**
   * A failed run names the failing node, its type and the error.
   */
  public function testFailedRunNamesTheFailingNode(): void {
    $this->container->get('entity_type.manager')->getStorage('flowdrop_node_type')->create([
      'id' => 'exploding_node',
      'label' => 'Exploding Node',
      'category' => 'data',
      'enabled' => TRUE,
      'parameters' => [],
      'outputs' => ['ok' => ['exposed' => TRUE]],
      'executor_plugin' => 'flowdrop_session_test:exploding_node',
    ])->save();
    $workflow = $this->createStateGraphWorkflow('session_runs_boom', [
      $this->node('chat_input.1', 'chat_input', [], ['name' => 'Chat Input', 'category' => 'input']),
      $this->node('boom', 'exploding_node', [], ['name' => 'Boom']),
      $this->node('chat_output.1', 'chat_output', [], ['name' => 'Chat Output', 'category' => 'output']),
    ], [
      ['id' => 'e1', 'source' => 'chat_input.1', 'target' => 'boom'],
      ['id' => 'e2', 'source' => 'boom', 'target' => 'chat_output.1'],
    ]);
    $this->declareChatTurn($workflow, withIds: FALSE);
    $session = FlowDropSession::create([
      'workflow_id' => $workflow->id(),
      'name' => 'Boom',
      'status' => 'idle',
      'uid' => (int) $this->owner->id(),
      'metadata' => '{}',
    ]);
    $session->save();
    try {
      $this->container->get('flowdrop_session.turn_service')
        ->executeTurn((string) $session->id(), 'go', new TurnOptions(wait: TRUE));
    }
    catch (\Throwable) {
      // The failure itself is what this test reads back.
    }

    $runs = $this->runs($session)['runs'];
    $this->assertSame('failed', $runs[0]['status']);

    $pipeline = $this->pipeline($this->asString($runs[0]['id']));
    $reader = $this->container->get(SessionRunReaderInterface::class);
    $detail = $reader->detail($pipeline, $workflow);
    $failing = $this->asMap($detail['failingNode']);
    $this->assertSame('boom', $failing['nodeId']);
    $this->assertSame('exploding_node', $failing['nodeType']);
    $this->assertStringContainsString('always fails', $this->asString($failing['error']));
    $this->assertStringContainsString('always fails', $this->asString($detail['error']));

    $node = $reader->nodeRun($pipeline, 'boom');
    $this->assertIsArray($node);
    $this->assertSame('failed', $node['status']);
    $this->assertStringContainsString('always fails', $this->asString($node['error']));
  }

}
