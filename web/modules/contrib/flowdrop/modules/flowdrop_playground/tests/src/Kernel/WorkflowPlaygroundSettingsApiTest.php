<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_playground\Kernel;

use Drupal\Core\Config\ConfigCrudEvent;
use Drupal\Core\Config\ConfigEvents;
use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\flowdrop_playground\EventSubscriber\PlaygroundWorkflowSubscriber;
use Drupal\flowdrop_playground\Settings\PlaygroundChatChecker;
use Drupal\flowdrop_playground\Settings\PlaygroundChatSettings;
use Drupal\flowdrop_workflow\Controller\Api\WorkflowsController;
use Drupal\flowdrop_workflow\Controller\WorkflowController;
use Drupal\flowdrop_workflow\Entity\FlowDropWorkflow;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A workflow's Playground settings are read and saved with the workflow.
 *
 * The workflow API carries a `playground` key (`{chat, resolved, source}`)
 * when flowdrop_playground is installed, and a save with `playground.chat`
 * stores it in the same single save (F9, Q16 b).
 *
 * @group flowdrop_playground
 */
#[Group('flowdrop_playground')]
#[RunTestsInSeparateProcesses]
#[CoversClass(PlaygroundWorkflowSubscriber::class)]
#[CoversClass(PlaygroundChatSettings::class)]
#[CoversClass(WorkflowsController::class)]
final class WorkflowPlaygroundSettingsApiTest extends WorkflowExecutionTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['flowdrop_playground'];

  /**
   * The settings a valid save carries.
   */
  private const CHAT = [
    'message' => 'message',
    'history' => NULL,
    'session_id' => NULL,
    'message_id' => NULL,
    'replies' => [['node_id' => 'chat_output.1', 'port' => 'message']],
    'sub_workflow_replies' => FALSE,
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->createUser();
    $this->installConfig(['system', 'flowdrop_playground']);
    $this->setCurrentUser($this->createUser());
  }

  /**
   * A workflow nobody set up: `playground` is there, no chat, source none.
   */
  public function testPayloadOfWorkflowWithoutChat(): void {
    $this->chatWorkflow('pg_none');

    $playground = $this->playground($this->read('pg_none'));

    $this->assertSame([
      'chat' => NULL,
      'resolved' => [
        'message' => NULL,
        'history' => NULL,
        'session_id' => NULL,
        'message_id' => NULL,
        'replies' => [],
        'sub_workflow_replies' => FALSE,
      ],
      'source' => 'none',
    ], $playground);
  }

  /**
   * The deprecated interface `turn` shows as the resolved binding.
   */
  public function testPayloadFromInterfaceTurn(): void {
    $workflow = $this->chatWorkflow('pg_turn');
    $workflow
      ->setInputPorts([['name' => 'message', 'node_id' => 'chat_input.1', 'port' => 'message', 'turn' => 'message']])
      ->setOutputPorts([['name' => 'reply', 'node_id' => 'chat_output.1', 'port' => 'message', 'turn' => 'reply']])
      ->save();

    $playground = $this->playground($this->read('pg_turn'));

    $this->assertNull($playground['chat']);
    $this->assertSame('interface_turn', $playground['source']);
    $this->assertSame('message', $playground['resolved']['message']);
    $this->assertSame([['node_id' => 'chat_output.1', 'port' => 'message']], $playground['resolved']['replies']);
    $this->assertArrayNotHasKey('source', $playground['resolved']);
  }

  /**
   * Stored settings win and show as `chat` and as the resolved binding.
   */
  public function testPayloadFromSettings(): void {
    $this->chatWorkflow('pg_set');
    $this->save('pg_set', ['playground' => ['chat' => self::CHAT]]);

    $playground = $this->playground($this->read('pg_set'));

    $this->assertSame(self::CHAT, $playground['chat']);
    $this->assertSame('settings', $playground['source']);
    $this->assertSame('message', $playground['resolved']['message']);
    $this->assertSame(self::CHAT['replies'], $playground['resolved']['replies']);
  }

  /**
   * The editor page carries the same key as the API.
   */
  public function testEditorPageCarriesTheKey(): void {
    $this->chatWorkflow('pg_pages');
    $this->save('pg_pages', ['playground' => ['chat' => self::CHAT]]);
    $workflow = FlowDropWorkflow::load('pg_pages');
    $this->assertInstanceOf(FlowDropWorkflow::class, $workflow);

    $expected = $this->playground($this->read('pg_pages'));

    $editor = WorkflowController::create($this->container);
    $response = $editor->openWorkflowEntity($workflow);
    $this->assertSame($expected, $this->playground($this->pageWorkflowData($response)), 'Editor page.');
  }

  /**
   * A save with `playground.chat` stores it, in one save of the workflow.
   */
  public function testSaveStoresChatInOneSave(): void {
    $this->chatWorkflow('pg_save');
    $saves = 0;
    $this->container->get('event_dispatcher')->addListener(ConfigEvents::SAVE, static function (ConfigCrudEvent $event) use (&$saves): void {
      if ($event->getConfig()->getName() === 'flowdrop_workflow.flowdrop_workflow.pg_save') {
        $saves++;
      }
    });

    $response = $this->save('pg_save', ['playground' => ['chat' => self::CHAT]]);

    $this->assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
    $this->assertSame(1, $saves, 'One config save, so one version.');
    $workflow = FlowDropWorkflow::load('pg_save');
    $this->assertInstanceOf(WorkflowDefinitionInterface::class, $workflow);
    $this->assertSame(self::CHAT, $this->container->get(PlaygroundChatSettings::class)->get($workflow));
    $this->assertSame(self::CHAT, $this->playground($this->data($response))['chat'], 'The save response carries it back.');
  }

  /**
   * A binding that names a missing input is refused; nothing is saved.
   */
  public function testInvalidChatIsRefusedAndNothingSaved(): void {
    $this->chatWorkflow('pg_bad');
    $this->save('pg_bad', ['playground' => ['chat' => self::CHAT]]);
    $before = FlowDropWorkflow::load('pg_bad')?->getThirdPartySettings('flowdrop_playground');

    $response = $this->save('pg_bad', [
      'description' => 'Changed',
      'playground' => ['chat' => ['message' => 'nope'] + self::CHAT],
    ]);

    $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode(), (string) $response->getContent());
    $body = json_decode((string) $response->getContent(), TRUE);
    $this->assertIsArray($body);
    $this->assertFalse($body['success']);
    $this->assertSame('Workflow validation failed', $body['error']);
    $this->assertIsArray($body['details']);
    $problem = $body['details'][0];
    $this->assertIsArray($problem);
    $this->assertSame('invalid_playground_chat', $problem['code']);
    $this->assertSame('playground.chat', $problem['locator']);
    $this->assertIsString($problem['message']);
    $this->assertStringContainsString('nope', $problem['message']);
    $stored = FlowDropWorkflow::load('pg_bad');
    $this->assertSame($before, $stored?->getThirdPartySettings('flowdrop_playground'));
    $this->assertNotSame('Changed', $stored?->getDescription(), 'The rest of the save was refused with it.');
  }

  /**
   * A `playground` that is not an object is refused.
   */
  public function testMalformedPlaygroundKeyIsRefused(): void {
    $this->chatWorkflow('pg_shape');

    $response = $this->save('pg_shape', ['playground' => 'chat']);

    $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode());
  }

  /**
   * A null `playground.chat` clears the stored settings.
   */
  public function testNullChatClears(): void {
    $this->chatWorkflow('pg_clear');
    $this->save('pg_clear', ['playground' => ['chat' => self::CHAT]]);

    $response = $this->save('pg_clear', ['playground' => ['chat' => NULL]]);

    $this->assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
    $workflow = FlowDropWorkflow::load('pg_clear');
    $this->assertInstanceOf(WorkflowDefinitionInterface::class, $workflow);
    $this->assertNull($this->container->get(PlaygroundChatSettings::class)->get($workflow));
    $this->assertNull($this->playground($this->data($response))['chat']);
  }

  /**
   * A save without the key, or with `playground: {}`, keeps the settings.
   */
  public function testSaveWithoutTheKeyKeepsSettings(): void {
    $this->chatWorkflow('pg_keep');
    $this->save('pg_keep', ['playground' => ['chat' => self::CHAT]]);

    $this->save('pg_keep', ['description' => 'Renamed']);
    $this->save('pg_keep', ['playground' => new \stdClass()]);

    $workflow = FlowDropWorkflow::load('pg_keep');
    $this->assertInstanceOf(WorkflowDefinitionInterface::class, $workflow);
    $this->assertSame('Renamed', $workflow->getDescription());
    $this->assertSame(self::CHAT, $this->container->get(PlaygroundChatSettings::class)->get($workflow));
  }

  /**
   * Creating a workflow with `playground.chat` stores it as well.
   */
  public function testCreateStoresChat(): void {
    $this->chatWorkflow('pg_src');
    $source = FlowDropWorkflow::load('pg_src');
    $this->assertInstanceOf(WorkflowDefinitionInterface::class, $source);

    $response = WorkflowsController::create($this->container)->createWorkflow($this->request([
      'id' => 'pg_new',
      'name' => 'New',
      'nodes' => $source->getNodes(),
      'edges' => $source->getEdges(),
      'interface' => [
        'inputs' => [['id' => 'message', 'bindings' => [['nodeId' => 'chat_input.1', 'portId' => 'message']]]],
        'outputs' => [['id' => 'reply', 'bindings' => [['nodeId' => 'chat_output.1', 'portId' => 'message']]]],
      ],
      'playground' => ['chat' => self::CHAT],
    ]));

    $this->assertSame(Response::HTTP_CREATED, $response->getStatusCode(), (string) $response->getContent());
    $this->assertSame(self::CHAT, $this->playground($this->data($response))['chat']);
  }

  /**
   * Deleting the reply node while the settings still print it is refused.
   *
   * Sending a cleared (or corrected) `playground.chat` with the same save
   * lets it through.
   */
  public function testSaveThatDropsTheReplyNodeIsRefused(): void {
    $this->chatWorkflow('pg_drop');
    $this->save('pg_drop', ['playground' => ['chat' => self::CHAT]]);
    $withoutReply = [
      'nodes' => array_values(array_filter(
        FlowDropWorkflow::load('pg_drop')?->getNodes() ?? [],
        static fn(array $node): bool => ($node['id'] ?? NULL) !== 'chat_output.1',
      )),
      'edges' => [],
      'interface' => [
        'inputs' => [['id' => 'message', 'bindings' => [['nodeId' => 'chat_input.1', 'portId' => 'message']]]],
        'outputs' => [],
      ],
    ];

    $response = $this->save('pg_drop', $withoutReply);

    $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode(), (string) $response->getContent());
    $body = json_decode((string) $response->getContent(), TRUE);
    $this->assertIsArray($body);
    $this->assertIsArray($body['details']);
    $codes = array_column($body['details'], 'code', 'locator');
    $this->assertSame(PlaygroundChatChecker::CODE_REPLY_NODE_MISSING, $codes['playground.reply.chat_output.1.message'] ?? NULL, (string) $response->getContent());
    $this->assertNotNull($this->nodeIn('pg_drop', 'chat_output.1'), 'Nothing was saved.');

    $response = $this->save('pg_drop', $withoutReply + ['playground' => ['chat' => NULL]]);

    $this->assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
    $this->assertNull($this->nodeIn('pg_drop', 'chat_output.1'));
  }

  /**
   * A reply naming a port its node does not have is refused on save.
   */
  public function testSaveThatPointsAtMissingPortIsRefused(): void {
    $this->chatWorkflow('pg_port');
    $chat = self::CHAT;
    $chat['replies'] = [['node_id' => 'chat_output.1', 'port' => 'no_such_port']];

    $response = $this->save('pg_port', ['playground' => ['chat' => $chat]]);

    $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode(), (string) $response->getContent());
    $workflow = FlowDropWorkflow::load('pg_port');
    $this->assertInstanceOf(WorkflowDefinitionInterface::class, $workflow);
    $this->assertNull($this->container->get(PlaygroundChatSettings::class)->get($workflow), 'Nothing was stored.');
  }

  /**
   * Settings that dangled before the save do not lock the workflow.
   *
   * The doctor reports them; a save that changes something else goes ahead.
   */
  public function testSettingsThatAlreadyDangledDoNotBlockSave(): void {
    $this->chatWorkflow('pg_stale');
    $workflow = FlowDropWorkflow::load('pg_stale');
    $this->assertInstanceOf(FlowDropWorkflow::class, $workflow);
    $stale = self::CHAT;
    $stale['replies'] = [['node_id' => 'gone.1', 'port' => 'message']];
    $workflow->setThirdPartySetting('flowdrop_playground', PlaygroundChatSettings::KEY, $stale);
    $workflow->save();

    $response = $this->save('pg_stale', ['description' => 'Still editable']);

    $this->assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
    $this->assertSame('Still editable', FlowDropWorkflow::load('pg_stale')?->getDescription());
  }

  /**
   * A stored node of a workflow, or NULL.
   *
   * @return array<string, mixed>|null
   *   The node.
   */
  private function nodeIn(string $id, string $nodeId): ?array {
    foreach (FlowDropWorkflow::load($id)?->getNodes() ?? [] as $node) {
      if (($node['id'] ?? NULL) === $nodeId) {
        return $node;
      }
    }
    return NULL;
  }

  /**
   * Creates a chat-shaped workflow with an interface of one input, one output.
   */
  private function chatWorkflow(string $id): WorkflowDefinitionInterface {
    $workflow = $this->createStateGraphWorkflow($id, [
      $this->node('chat_input.1', 'chat_input', [], ['name' => 'Chat Input', 'category' => 'input']),
      $this->node('chat_output.1', 'chat_output', [], ['name' => 'Chat Output', 'category' => 'output']),
    ], [
      $this->edge('chat_input.1', 'message', 'chat_output.1', 'message'),
    ]);
    $workflow
      ->setInputPorts([['name' => 'message', 'node_id' => 'chat_input.1', 'port' => 'message']])
      ->setOutputPorts([['name' => 'reply', 'node_id' => 'chat_output.1', 'port' => 'message']])
      ->save();
    return $workflow;
  }

  /**
   * Reads a workflow through the API.
   *
   * @param string $id
   *   The workflow id.
   *
   * @return array<string, mixed>
   *   The response data.
   */
  private function read(string $id): array {
    return $this->data(WorkflowsController::create($this->container)->getWorkflow(Request::create('/'), $id));
  }

  /**
   * Updates a workflow through the API, keeping its name.
   *
   * @param string $id
   *   The workflow id.
   * @param array<string, mixed> $body
   *   The keys to send besides the name.
   */
  private function save(string $id, array $body): JsonResponse {
    return WorkflowsController::create($this->container)->updateWorkflow($this->request(['name' => 'WF ' . $id] + $body), $id);
  }

  /**
   * Builds a JSON request.
   *
   * @param array<string, mixed> $payload
   *   The body.
   */
  private function request(array $payload): Request {
    return Request::create('/', 'PUT', [], [], [], ['CONTENT_TYPE' => 'application/json'], (string) json_encode($payload));
  }

  /**
   * The `data` of a success response.
   *
   * @return array<string, mixed>
   *   The data.
   */
  private function data(JsonResponse $response): array {
    $body = json_decode((string) $response->getContent(), TRUE);
    $this->assertIsArray($body);
    $this->assertTrue($body['success'] ?? FALSE, (string) $response->getContent());
    $this->assertIsArray($body['data']);
    /** @var array<string, mixed> $data */
    $data = $body['data'];
    return $data;
  }

  /**
   * The `playground` key of a workflow payload.
   *
   * @param array<string, mixed> $payload
   *   The workflow payload.
   *
   * @return array{chat: array<string, mixed>|null, resolved: array<string, mixed>, source: string}
   *   The key.
   */
  private function playground(array $payload): array {
    $this->assertArrayHasKey('playground', $payload);
    /** @var array{chat: array<string, mixed>|null, resolved: array<string, mixed>, source: string} $playground */
    $playground = $payload['playground'];
    $this->assertSame(['chat', 'resolved', 'source'], array_keys($playground));
    return $playground;
  }

  /**
   * The workflow object an editor page hands the client.
   *
   * @return array<string, mixed>
   *   The workflow data.
   */
  private function pageWorkflowData(Response $response): array {
    $this->assertSame(1, preg_match('/data-workflow="([^"]*)"/', (string) $response->getContent(), $m), 'The page carries data-workflow.');
    $decoded = json_decode(html_entity_decode($m[1]), TRUE);
    $this->assertIsArray($decoded);
    /** @var array<string, mixed> $decoded */
    return $decoded;
  }

}
