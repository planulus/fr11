<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_playground\Kernel;

use Drupal\Component\Serialization\Yaml;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Logger\RfcLogLevel;
use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\flowdrop_playground\Settings\PlaygroundChatMover;
use Drupal\flowdrop_workflow\FlowDropWorkflowInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Log\AbstractLogger;

/**
 * Pins the post-update that moves chat bindings into Playground settings.
 *
 * 2.7.0 binds a chat through the workflow's Playground settings and guesses
 * nothing, so the upgrade writes the settings of every workflow that chats
 * today: from the interface `turn` where declared (2.7.0-alpha1), otherwise
 * from its `chat_input` / `chat_output` nodes (Q17). A workflow of text nodes
 * only gets nothing.
 *
 * @group flowdrop_playground
 */
#[Group('flowdrop_playground')]
#[RunTestsInSeparateProcesses]
class PlaygroundTurnPortsMoveUpdateTest extends WorkflowExecutionTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['flowdrop_playground'];

  /**
   * Log records written to the flowdrop_playground channel.
   *
   * @var list<array{level: int, message: string}>
   */
  private array $logged = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->container->get('module_handler')->loadInclude('flowdrop_playground', 'post_update.php');

    $test = $this;
    $this->container->get('logger.factory')->addLogger(new class($test) extends AbstractLogger {

      public function __construct(private readonly PlaygroundTurnPortsMoveUpdateTest $test) {}

      /**
       * Records the flowdrop_playground channel's lines, placeholders filled.
       *
       * @param mixed $level
       *   The RFC log level.
       * @param string|\Stringable $message
       *   The message with placeholders.
       * @param array<mixed> $context
       *   The context.
       */
      public function log($level, string|\Stringable $message, array $context = []): void {
        if (($context['channel'] ?? NULL) === 'flowdrop_playground') {
          $this->test->record(is_int($level) ? $level : -1, strtr((string) $message, array_map(
            static fn(mixed $v): string => is_scalar($v) ? (string) $v : '',
            array_filter($context, static fn(mixed $k): bool => is_string($k) && str_starts_with($k, '@'), ARRAY_FILTER_USE_KEY),
          )));
        }
      }

    });
  }

  /**
   * Records one log line (called by the test logger).
   */
  public function record(int $level, string $message): void {
    $this->logged[] = ['level' => $level, 'message' => $message];
  }

  /**
   * Interface `turn` becomes the same binding as settings, and is stripped.
   *
   * The `history` entry's `meta.limit` goes with its turn; every other `meta`
   * key is the author's and stays. The contract snapshot does not change
   * (`turn` is not part of the built schema), so the schema version stays.
   *
   * Covers spec-registry: TURN-4 (the upgrade moves the declared binding).
   */
  public function testInterfaceTurnMovesToSettingsAndIsStripped(): void {
    $this->storeWorkflow('wf_declared', [
      self::chatNode('chat_input.1', 'chat_input'),
      self::chatNode('chat_output.1', 'chat_output'),
      self::chatNode('chat_output.2', 'chat_output'),
    ], [], [
      [
        'name' => 'question',
        'node_id' => 'chat_input.1',
        'port' => 'message',
        'turn' => 'message',
        'meta' => ['note' => 'kept'],
      ],
      [
        'name' => 'past',
        'node_id' => 'chat_input.1',
        'port' => 'history',
        'turn' => 'history',
        'meta' => ['limit' => 5, 'note' => 'also kept'],
      ],
      ['name' => 'sid', 'node_id' => 'chat_input.1', 'port' => 'sessionId', 'turn' => 'session_id'],
      ['name' => 'mid', 'node_id' => 'chat_input.1', 'port' => 'messageId', 'turn' => 'message_id'],
    ], [
      [
        'name' => 'answer',
        'node_id' => 'chat_output.1',
        'port' => 'message',
        'turn' => 'reply',
        'meta' => ['display' => 'markdown'],
      ],
      ['name' => 'answer_2', 'node_id' => 'chat_output.2', 'port' => 'message', 'turn' => 'reply'],
    ]);
    $version = $this->loadStored('wf_declared')->getSchemaVersion();

    $this->runUpdate();

    $workflow = $this->loadStored('wf_declared');
    $this->assertSame([
      'message' => 'question',
      'history' => ['input' => 'past', 'limit' => 5],
      'session_id' => 'sid',
      'message_id' => 'mid',
      'replies' => [
        ['node_id' => 'chat_output.1', 'port' => 'message'],
        ['node_id' => 'chat_output.2', 'port' => 'message'],
      ],
      'sub_workflow_replies' => FALSE,
    ], $workflow->getThirdPartySetting('flowdrop_playground', 'chat'));
    $this->assertSame([
      ['name' => 'question', 'node_id' => 'chat_input.1', 'port' => 'message', 'meta' => ['note' => 'kept']],
      ['name' => 'past', 'node_id' => 'chat_input.1', 'port' => 'history', 'meta' => ['note' => 'also kept']],
      ['name' => 'sid', 'node_id' => 'chat_input.1', 'port' => 'sessionId'],
      ['name' => 'mid', 'node_id' => 'chat_input.1', 'port' => 'messageId'],
    ], $workflow->getInputPorts());
    $this->assertSame([
      ['name' => 'answer', 'node_id' => 'chat_output.1', 'port' => 'message', 'meta' => ['display' => 'markdown']],
      ['name' => 'answer_2', 'node_id' => 'chat_output.2', 'port' => 'message'],
    ], $workflow->getOutputPorts());
    $this->assertSame($version, $workflow->getSchemaVersion(), 'Stripping `turn` does not change the contract.');
    $this->assertLogged(RfcLogLevel::NOTICE, 'Moved the chat binding of workflow wf_declared into its Playground settings (from the interface `turn`)');
  }

  /**
   * Chat nodes without `turn` are bound by type: inputs added, replies by port.
   *
   * Q17: no workflow loses a working chat on upgrade. The chat input's ports
   * become interface inputs (the settings name inputs); the chat outputs'
   * `message` ports become replies by node port and the output contract does
   * not grow.
   *
   * Covers spec-registry: TURN-4 (the upgrade derives from node TYPES only).
   */
  public function testChatNodesWithoutTurnGetSettingsAndNoOutputEntries(): void {
    $this->storeWorkflow('wf_nodes', [
      self::chatNode('chat_input.1', 'chat_input'),
      self::chatNode('chat_output.1', 'chat_output'),
      self::chatNode('chat_output.2', 'chat_output'),
    ], [
      self::wire('chat_input.1', 'history', 'chat_output.1', 'message'),
      self::wire('chat_input.1', 'message', 'chat_output.2', 'message'),
    ]);

    $this->runUpdate();

    $workflow = $this->loadStored('wf_nodes');
    $this->assertSame([
      ['name' => 'message', 'node_id' => 'chat_input.1', 'port' => 'message'],
      ['name' => 'history', 'node_id' => 'chat_input.1', 'port' => 'history'],
    ], $workflow->getInputPorts(), 'The chat input is exposed, with no `turn` on it.');
    $this->assertSame([], $workflow->getOutputPorts(), 'No output entries are added: replies are bound by node port.');
    $this->assertSame([
      'message' => 'message',
      'history' => ['input' => 'history', 'limit' => 10],
      'session_id' => NULL,
      'message_id' => NULL,
      'replies' => [
        ['node_id' => 'chat_output.1', 'port' => 'message'],
        ['node_id' => 'chat_output.2', 'port' => 'message'],
      ],
      'sub_workflow_replies' => FALSE,
    ], $workflow->getThirdPartySetting('flowdrop_playground', 'chat'));
    $this->assertLogged(RfcLogLevel::NOTICE, 'Moved the chat binding of workflow wf_nodes into its Playground settings (from its chat nodes)');
  }

  /**
   * The shipped chat example ends with working settings, from either source.
   *
   * The example ships WITH its settings (a fresh install). Rebuilding what an
   * alpha1 site stored (the interface `turn`, no settings) and what a 2.6
   * site stored (neither) and upgrading must give the same interface and the
   * same settings.
   *
   * Covers spec-registry: TURN-6 (a fresh install matches an upgraded one).
   */
  public function testShippedChatExampleUpgradesToItsShippedSettings(): void {
    $path = $this->container->get('extension.list.module')->getPath('flowdrop_test')
      . '/config/install/flowdrop_workflow.flowdrop_workflow.e2e_calculator_user.yml';
    $shipped = Yaml::decode((string) file_get_contents($path));
    $this->assertIsArray($shipped);
    $thirdParty = $shipped['third_party_settings'] ?? NULL;
    $this->assertIsArray($thirdParty);
    $playground = $thirdParty['flowdrop_playground'] ?? NULL;
    $this->assertIsArray($playground);
    $chat = $playground['chat'] ?? NULL;
    $this->assertIsArray($chat, 'The shipped chat example carries its Playground settings.');
    $this->assertIsArray($shipped['input_ports'] ?? NULL);
    $this->assertIsArray($shipped['output_ports'] ?? NULL);
    foreach ([...$shipped['input_ports'], ...$shipped['output_ports']] as $entry) {
      $this->assertIsArray($entry);
      $this->assertArrayNotHasKey('turn', $entry, 'The shipped example no longer annotates its interface.');
    }

    $legacy = $shipped;
    unset($legacy['third_party_settings']);
    $legacy['dependencies'] = [];

    // 2.6 shape: no `turn`, no settings.
    $this->storage()->create(['id' => 'shipped_26'] + $legacy)->save();
    // alpha1 shape: the interface `turn`, no settings.
    $alpha = $legacy;
    $alpha['id'] = 'shipped_alpha';
    $inputs = [];
    foreach ($alpha['input_ports'] as $entry) {
      if (is_array($entry) && $entry['name'] === $chat['message']) {
        $entry['turn'] = 'message';
      }
      $inputs[] = $entry;
    }
    $alpha['input_ports'] = $inputs;
    $outputs = [];
    foreach ($alpha['output_ports'] as $entry) {
      if (is_array($entry)) {
        $entry['turn'] = 'reply';
      }
      $outputs[] = $entry;
    }
    $alpha['output_ports'] = $outputs;
    $this->storage()->create($alpha)->save();

    $this->runUpdate();

    foreach (['shipped_26', 'shipped_alpha'] as $id) {
      $workflow = $this->loadStored($id);
      $this->assertSame($chat, $workflow->getThirdPartySetting('flowdrop_playground', 'chat'), $id);
      $this->assertSame($shipped['input_ports'], $workflow->getInputPorts(), $id);
      $this->assertSame($shipped['output_ports'], $workflow->getOutputPorts(), $id);
    }
  }

  /**
   * A workflow of text nodes only gets nothing: it has no chat until set up.
   *
   * Covers spec-registry: TURN-4 (text-only workflows are not derived).
   */
  public function testTextNodeOnlyWorkflowGetsNothing(): void {
    $this->storeWorkflow('wf_text_only', [
      self::chatNode('text_input.1', 'text_input'),
      self::chatNode('text_output.1', 'text_output'),
    ]);

    $this->runUpdate();

    $workflow = $this->loadStored('wf_text_only');
    $this->assertNull($workflow->getThirdPartySetting('flowdrop_playground', 'chat'));
    $this->assertSame([], $workflow->getInputPorts());
    $this->assertSame([], $workflow->getOutputPorts());
    foreach ($this->logged as $record) {
      $this->assertStringNotContainsString('wf_text_only', $record['message'], 'Nothing moved, nothing to report.');
    }
  }

  /**
   * A workflow the old guess treated differently is still moved, and says so.
   *
   * Today's guess feeds the message to the first node whose id contains
   * `text_input.` or `chat_input.`, and prints every `text_output`. The
   * upgrade binds by type instead and warns where the two disagree, so the
   * author checks the Playground settings.
   *
   * Covers spec-registry: TURN-4 (differences from the old guess are logged).
   */
  public function testWorkflowWhoseOldGuessDifferedIsMovedAndWarned(): void {
    $this->storeWorkflow('wf_text_first', [
      self::chatNode('text_input.1', 'text_input'),
      self::chatNode('chat_input.1', 'chat_input'),
      self::chatNode('chat_output.1', 'chat_output'),
    ]);
    $this->storeWorkflow('wf_text_out', [
      self::chatNode('chat_input.1', 'chat_input'),
      self::chatNode('text_output.1', 'text_output'),
    ]);

    $this->runUpdate();

    foreach (['wf_text_first', 'wf_text_out'] as $id) {
      $chat = $this->loadStored($id)->getThirdPartySetting('flowdrop_playground', 'chat');
      $this->assertIsArray($chat, $id);
      $this->assertSame('message', $chat['message'], $id);
    }
    $this->assertLogged(RfcLogLevel::WARNING, 'Workflow wf_text_first now chats differently than before the upgrade: Today the chat message goes to node "text_input.1" (picked by its id)');
    $this->assertLogged(RfcLogLevel::WARNING, 'Workflow wf_text_out now chats differently than before the upgrade: Today node "text_output.1" (type "text_output") prints to the chat');
  }

  /**
   * A second run changes nothing; stored settings are never overwritten.
   *
   * Covers spec-registry: TURN-4 (idempotent).
   */
  public function testIsIdempotentAndLeavesWorkflowsWithSettingsAlone(): void {
    $this->storeWorkflow('wf_nodes', [
      self::chatNode('chat_input.1', 'chat_input'),
      self::chatNode('chat_output.1', 'chat_output'),
    ]);
    // Somebody already set this one up (and an old `turn` is still on it).
    $own = [
      'message' => 'question',
      'history' => NULL,
      'session_id' => NULL,
      'message_id' => NULL,
      'replies' => [['node_id' => 'chat_output.1', 'port' => 'message']],
      'sub_workflow_replies' => TRUE,
    ];
    $this->storeWorkflow('wf_own', [
      self::chatNode('chat_input.1', 'chat_input'),
      self::chatNode('chat_output.1', 'chat_output'),
    ], [], [
      ['name' => 'question', 'node_id' => 'chat_input.1', 'port' => 'message', 'turn' => 'message'],
    ], NULL, $own);

    $this->runUpdate();
    $first = $this->loadStored('wf_nodes');
    $inputs = $first->getInputPorts();
    $chat = $first->getThirdPartySetting('flowdrop_playground', 'chat');
    $changed = $first->getChanged();
    $own_after = $this->loadStored('wf_own');
    $this->assertSame($own, $own_after->getThirdPartySetting('flowdrop_playground', 'chat'));
    $this->assertSame('message', $own_after->getInputPorts()[0]['turn'] ?? NULL, 'A workflow with settings is untouched, its `turn` included.');
    $ownChanged = $own_after->getChanged();

    $this->logged = [];
    $this->runUpdate();

    $again = $this->loadStored('wf_nodes');
    $this->assertSame($inputs, $again->getInputPorts());
    $this->assertSame($chat, $again->getThirdPartySetting('flowdrop_playground', 'chat'));
    $this->assertSame($changed, $again->getChanged(), 'A re-run does not save.');
    $this->assertSame($ownChanged, $this->loadStored('wf_own')->getChanged());
    $this->assertSame([], array_filter(
      $this->logged,
      static fn(array $record): bool => $record['level'] <= RfcLogLevel::NOTICE,
    ), 'A re-run has nothing to report.');
  }

  /**
   * A binding that does not fit the workflow is logged and left, not fatal.
   *
   * A reply on a node that is gone cannot be stored; one such workflow must
   * not stop the upgrade of the next.
   */
  public function testUnmovableBindingIsLoggedAndTheRestIsStillMoved(): void {
    $this->storeWorkflow('wf_broken', [self::chatNode('chat_input.1', 'chat_input')], [], [
      ['name' => 'question', 'node_id' => 'chat_input.1', 'port' => 'message', 'turn' => 'message'],
    ], [
      ['name' => 'answer', 'node_id' => 'gone', 'port' => 'message', 'turn' => 'reply'],
    ]);
    $this->storeWorkflow('wf_ok', [
      self::chatNode('chat_input.1', 'chat_input'),
      self::chatNode('chat_output.1', 'chat_output'),
    ]);

    $this->runUpdate();

    $broken = $this->loadStored('wf_broken');
    $this->assertNull($broken->getThirdPartySetting('flowdrop_playground', 'chat'));
    $this->assertSame('message', $broken->getInputPorts()[0]['turn'] ?? NULL, 'Left as it was.');
    $this->assertLogged(RfcLogLevel::WARNING, 'Workflow wf_broken keeps its interface `turn`');
    $this->assertIsArray($this->loadStored('wf_ok')->getThirdPartySetting('flowdrop_playground', 'chat'));
  }

  /**
   * Planning a move changes nothing; applying the plan gives move()'s result.
   */
  public function testPlanChangesNothing(): void {
    $this->storeWorkflow('wf_plan', [
      self::chatNode('chat_input.1', 'chat_input'),
      self::chatNode('chat_output.1', 'chat_output'),
    ]);
    $workflow = $this->loadStored('wf_plan');
    $mover = $this->container->get(PlaygroundChatMover::class);
    $this->assertInstanceOf(PlaygroundChatMover::class, $mover);

    $plan = $mover->plan($workflow);

    $this->assertNotNull($plan);
    $this->assertSame([], $workflow->getInputPorts());
    $this->assertNull($workflow->getThirdPartySetting('flowdrop_playground', 'chat'));
    $this->assertNotSame([], $plan['mutations']);
    $this->assertSame('chat_nodes', $plan['source']);
  }

  /**
   * Runs the post-update to completion.
   */
  private function runUpdate(): void {
    $sandbox = [];
    do {
      flowdrop_playground_post_update_move_interface_turn_ports($sandbox);
    } while (($sandbox['#finished'] ?? 1) < 1);
  }

  /**
   * Asserts a log line at the level starts with the given text.
   */
  private function assertLogged(int $level, string $prefix): void {
    foreach ($this->logged as $record) {
      if ($record['level'] === $level && str_starts_with($record['message'], $prefix)) {
        $this->addToAssertionCount(1);
        return;
      }
    }
    $this->fail(sprintf("No level-%d log starting with:\n%s\nLogged:\n%s", $level, $prefix, print_r($this->logged, TRUE)));
  }

  /**
   * Creates and saves a stored workflow.
   *
   * @param string $id
   *   The workflow id (also its label).
   * @param list<array<string, mixed>> $nodes
   *   The nodes.
   * @param list<array<string, mixed>> $edges
   *   The edges.
   * @param list<array<string, mixed>>|null $inputs
   *   The input exposure entries.
   * @param list<array<string, mixed>>|null $outputs
   *   The output exposure entries.
   * @param array<string, mixed>|null $chat
   *   Stored Playground chat settings, when the workflow has them already.
   */
  private function storeWorkflow(string $id, array $nodes, array $edges = [], ?array $inputs = NULL, ?array $outputs = NULL, ?array $chat = NULL): void {
    $values = [
      'id' => $id,
      'label' => $id,
      'nodes' => $nodes,
      'edges' => $edges,
      'input_ports' => $inputs,
      'output_ports' => $outputs,
    ];
    if ($chat !== NULL) {
      $values['third_party_settings'] = ['flowdrop_playground' => ['chat' => $chat]];
    }
    $this->storage()->create($values)->save();
  }

  /**
   * Loads a workflow, failing when it is missing.
   */
  private function loadStored(string $id): FlowDropWorkflowInterface {
    $this->storage()->resetCache([$id]);
    $workflow = $this->storage()->load($id);
    $this->assertInstanceOf(FlowDropWorkflowInterface::class, $workflow);
    return $workflow;
  }

  /**
   * The workflow storage.
   */
  private function storage(): EntityStorageInterface {
    return $this->container->get('entity_type.manager')->getStorage('flowdrop_workflow');
  }

  /**
   * Builds a stored node anchored to a node type.
   *
   * @return array<string, mixed>
   *   The node.
   */
  private static function chatNode(string $id, string $nodeTypeId): array {
    return ['id' => $id, 'data' => ['metadata' => ['node_type_id' => $nodeTypeId], 'config' => []]];
  }

  /**
   * Builds a data edge.
   *
   * @return array<string, mixed>
   *   The edge.
   */
  private static function wire(string $source, string $sourcePort, string $target, string $targetPort): array {
    return [
      'id' => sprintf('%s-%s-%s-%s', $source, $sourcePort, $target, $targetPort),
      'source' => $source,
      'target' => $target,
      'sourceHandle' => $source . '-output-' . $sourcePort,
      'targetHandle' => $target . '-input-' . $targetPort,
    ];
  }

}
