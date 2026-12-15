<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_session\Kernel;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\flowdrop_node_type\ConfirmationSettings;
use Drupal\flowdrop_node_type\FlowDropNodeTypeInterface;
use Drupal\flowdrop_session\Constants\SessionStatus;
use Drupal\flowdrop_session\DTO\TurnOptions;
use Drupal\flowdrop_session\DTO\TurnResult;
use Drupal\flowdrop_session\Entity\FlowDropSession;
use Drupal\flowdrop_session\Entity\FlowDropSessionInterface;
use Drupal\flowdrop_workflow\WorkflowDefinitionInterface;
use Drupal\Tests\flowdrop_session\Traits\DeclaresChatTurnPortsTrait;

/**
 * Pins the owner uid's trip from a session turn into per-user memory.
 *
 * The hop chain is: SessionExecutionService stamps `playground.user_id`
 * from the session OWNER → the orchestrator copies it into the node's
 * execution-context metadata → ScopeResolutionTrait turns it into the
 * `user` memory scope id. Unit tests cover each hop's ends; only an
 * executed turn proves the chain holds, and only an executed turn proves
 * the negative arm — an anonymous-owned session writes into NO user
 * bucket rather than into the one every anonymous visitor shares.
 *
 * @group flowdrop_session
 */
#[Group('flowdrop_session')]
#[RunTestsInSeparateProcesses]
class SessionMemoryUserScopeTest extends WorkflowExecutionTestBase {

  use DeclaresChatTurnPortsTrait;

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['flowdrop_memory'];

  /**
   * The memory key the fixture's memory_write node writes.
   */
  private const MEMORY_KEY = 'last_message';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    // Burn uid 1 so the owner is an ordinary account.
    $this->createUser();
    $this->registerUserScopedMemoryWriteNodeType();
  }

  /**
   * Registers a memory_write node type whose scope/key are configurable.
   *
   * The shipped `memory_write` node type declares `key` as connectable
   * only, which would need a second source node in the fixture; this
   * test-local node type binds the same processor with static config
   * instead. `value` stays connectable so the node is wired into the chat
   * flow and therefore executed by the turn.
   */
  private function registerUserScopedMemoryWriteNodeType(): void {
    $type = $this->container->get('entity_type.manager')
      ->getStorage('flowdrop_node_type')
      ->create([
        'id' => 'memory_write_user',
        'label' => 'Memory Write (user scope)',
        'category' => 'memory',
        'enabled' => TRUE,
        'parameters' => [
          'key' => ['configurable' => TRUE, 'connectable' => FALSE, 'required' => TRUE],
          'scope' => ['configurable' => TRUE, 'connectable' => FALSE, 'required' => FALSE],
          'backend' => ['configurable' => TRUE, 'connectable' => FALSE, 'required' => FALSE],
          'ttl' => ['configurable' => TRUE, 'connectable' => FALSE, 'required' => FALSE],
          'value' => ['configurable' => FALSE, 'connectable' => TRUE, 'required' => TRUE],
        ],
        'outputs' => [
          'success' => ['exposed' => TRUE],
        ],
        'executor_plugin' => 'flowdrop_memory:memory_write',
      ]);
    $this->assertInstanceOf(FlowDropNodeTypeInterface::class, $type);
    // MemoryWrite declares HasSideEffectsInterface, so the confirmation
    // gate would derive an "approve?" interrupt and park the turn before
    // the processor ever runs. The gate is not what this test is about.
    $type->setConfirmation(new ConfirmationSettings(ConfirmationSettings::POLICY_SKIP, [], []));
    $type->save();
  }

  /**
   * A chat workflow whose turn writes the message into `user`-scoped memory.
   */
  private function createUserMemoryChatWorkflow(string $id): WorkflowDefinitionInterface {
    return $this->createStateGraphWorkflow($id, [
      $this->node('chat_input.1', 'chat_input', [], [
        'name' => 'Chat Input',
        'category' => 'input',
      ]),
      $this->node('chat_output.1', 'chat_output', [], [
        'name' => 'Chat Output',
        'category' => 'output',
      ]),
      $this->node('remember.1', 'memory_write_user', [
        'key' => self::MEMORY_KEY,
        'scope' => 'user',
        'backend' => 'static',
      ], ['name' => 'Remember']),
    ], [
      $this->edge('chat_input.1', 'message', 'chat_output.1', 'message'),
      $this->edge('chat_input.1', 'message', 'remember.1', 'value'),
    ]);
  }

  /**
   * Creates an idle session owned by the given uid.
   */
  private function createSessionOwnedBy(WorkflowDefinitionInterface $workflow, int $uid): FlowDropSessionInterface {
    $session = FlowDropSession::create([
      'workflow_id' => $workflow->id(),
      'name' => 'User scope fixture',
      'status' => SessionStatus::Idle->value,
      'uid' => $uid,
      'metadata' => '{}',
    ]);
    $session->save();
    return $session;
  }

  /**
   * Runs one waited turn on the session.
   */
  private function executeTurn(FlowDropSessionInterface $session, string $content): TurnResult {
    return $this->container->get('flowdrop_session.turn_service')
      ->executeTurn((string) $session->id(), $content, new TurnOptions(wait: TRUE));
  }

  /**
   * The owner's uid reaches the `user` memory scope, end to end.
   *
   * Covers spec-registry: MEM-8 (only a real owner uid is stamped).
   */
  public function testOwnerUidReachesUserScopedMemory(): void {
    $owner = $this->createUser();
    $ownerUid = (int) $owner->id();
    $this->assertGreaterThan(1, $ownerUid);

    $workflow = $this->createUserMemoryChatWorkflow('user_scope_owner');
    $session = $this->createSessionOwnedBy($workflow, $ownerUid);

    $result = $this->executeTurn($session, 'Remember me');
    $pipeline = $this->loadPipeline((string) $result->pipelineId);
    $this->assertSame(TurnResult::STATUS_COMPLETED, $result->status, $this->jobTrail($pipeline));

    $memory = $this->container->get('flowdrop_memory.manager');

    // The write landed in the OWNER's bucket ….
    $this->assertTrue(
      $memory->has('user', (string) $ownerUid, self::MEMORY_KEY, 'static'),
      'The turn wrote into the session owner\'s user-scoped memory bucket.',
    );

    // … and in neither the shared nor the anonymous one.
    $this->assertFalse(
      $memory->has('user', '', self::MEMORY_KEY, 'static'),
      'Nothing was written into the shared (empty scope id) bucket.',
    );
    $this->assertFalse(
      $memory->has('user', '0', self::MEMORY_KEY, 'static'),
      'Nothing was written into the anonymous user:0 bucket.',
    );
  }

  /**
   * An anonymous-owned session writes into no user bucket at all.
   *
   * The refusal is the whole point: with a uid-0 fallback every anonymous
   * visitor's turn would read and overwrite the same `user:0` memory.
   *
   * Covers spec-registry: MEM-7 (refusal is honoured by every consumer).
   */
  public function testAnonymousOwnedSessionWritesNoUserMemory(): void {
    $workflow = $this->createUserMemoryChatWorkflow('user_scope_anon');
    $session = $this->createSessionOwnedBy($workflow, 0);

    $result = $this->executeTurn($session, 'Remember me');
    $pipeline = $this->loadPipeline((string) $result->pipelineId);
    $this->assertSame(TurnResult::STATUS_COMPLETED, $result->status, $this->jobTrail($pipeline));

    $memory = $this->container->get('flowdrop_memory.manager');
    $this->assertFalse(
      $memory->has('user', '0', self::MEMORY_KEY, 'static'),
      'An anonymous-owned session writes into no user:0 bucket.',
    );
    $this->assertFalse(
      $memory->has('user', '', self::MEMORY_KEY, 'static'),
      'An anonymous-owned session writes into no shared bucket either.',
    );
  }

  /**
   * {@inheritdoc}
   *
   * Every chat fixture is bound through the deprecated interface `turn`.
   */
  protected function createStateGraphWorkflow(string $id, array $nodes, array $edges, array $orchestratorSettings = []): WorkflowDefinitionInterface {
    return $this->declareChatTurnIfChat(parent::createStateGraphWorkflow($id, $nodes, $edges, $orchestratorSettings), $nodes);
  }

}
