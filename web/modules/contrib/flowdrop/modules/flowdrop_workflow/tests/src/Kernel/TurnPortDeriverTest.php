<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_workflow\Kernel;

use Drupal\KernelTests\Core\Entity\EntityKernelTestBase;
use Drupal\flowdrop_workflow\FlowDropWorkflowInterface;
use Drupal\flowdrop_workflow\Service\TurnPortDeriver;
use Drupal\flowdrop_workflow\Service\WorkflowMutatorInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * What the chat derivation reads from a workflow, and how it explains itself.
 *
 * The derivation is no longer a runtime path (a workflow chats through its
 * Playground settings); it is the helper the 2.7.0 upgrade and the
 * Playground's "set up the chat" remedy move a workflow's chat nodes by.
 *
 * @group flowdrop_workflow
 */
#[Group('flowdrop_workflow')]
#[RunTestsInSeparateProcesses]
class TurnPortDeriverTest extends EntityKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'flowdrop',
    'flowdrop_node_category',
    'flowdrop_node_type',
    'flowdrop_node_processor',
    'flowdrop_workflow',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('flowdrop_node_type');
    $this->installEntitySchema('flowdrop_workflow');
    $this->installConfig(['flowdrop_node_processor']);
  }

  /**
   * History and the ids are declared when read out; a second input is not.
   *
   * Covers spec-registry: TURN-4 (what is derived, by type only).
   */
  public function testDerivesFromNodeTypesOnly(): void {
    $workflow = $this->workflow([
      self::node('chat_input.1', 'chat_input'),
      self::node('chat_input.2', 'chat_input'),
      self::node('chat_output.1', 'chat_output'),
      self::node('sink', 'chat_output'),
    ], [
      self::edge('chat_input.1', 'history', 'sink', 'message'),
      self::edge('chat_input.1', 'sessionId', 'sink', 'message'),
      self::edge('chat_input.1', 'message', 'chat_output.1', 'message'),
    ]);

    $this->apply($workflow);

    $this->assertSame([
      ['name' => 'message', 'node_id' => 'chat_input.1', 'port' => 'message', 'turn' => 'message'],
      [
        'name' => 'history',
        'node_id' => 'chat_input.1',
        'port' => 'history',
        'turn' => 'history',
        'meta' => ['limit' => 10],
      ],
      ['name' => 'session_id', 'node_id' => 'chat_input.1', 'port' => 'sessionId', 'turn' => 'session_id'],
      // The second chat input is exposed, without the turn the first holds.
      ['name' => 'message_2', 'node_id' => 'chat_input.2', 'port' => 'message'],
    ], $workflow->getInputPorts());
    $this->assertSame([
      ['name' => 'reply', 'node_id' => 'chat_output.1', 'port' => 'message', 'turn' => 'reply'],
      ['name' => 'reply_2', 'node_id' => 'sink', 'port' => 'message', 'turn' => 'reply'],
    ], $workflow->getOutputPorts());
  }

  /**
   * An author's entries survive; one binding the port gains only the turn.
   *
   * Covers spec-registry: TURN-4 (never overwrite; idempotent).
   */
  public function testNeverOverwritesAndIsIdempotent(): void {
    $workflow = $this->workflow([
      self::node('chat_input.1', 'chat_input'),
      self::node('chat_output.1', 'chat_output'),
      self::node('chat_output.2', 'chat_output'),
    ], [], [
      ['name' => 'question', 'node_id' => 'chat_input.1', 'port' => 'message'],
    ], [
      // The author already chose: this one is a reply, under their name.
      ['name' => 'answer', 'node_id' => 'chat_output.1', 'port' => 'message', 'turn' => 'reply', 'meta' => ['x' => 1]],
    ]);

    $this->apply($workflow);

    $this->assertSame([['name' => 'question', 'node_id' => 'chat_input.1', 'port' => 'message', 'turn' => 'message']], $workflow->getInputPorts());
    $this->assertSame([
      ['name' => 'answer', 'node_id' => 'chat_output.1', 'port' => 'message', 'turn' => 'reply', 'meta' => ['x' => 1]],
      ['name' => 'reply', 'node_id' => 'chat_output.2', 'port' => 'message', 'turn' => 'reply'],
    ], $workflow->getOutputPorts());
    $this->assertTrue($this->deriver()->derive($workflow)->isEmpty(), 'A second run finds nothing to declare.');
  }

  /**
   * A derivation that would change today's guess says so, and where to fix it.
   *
   * Today's guess feeds the message to the first node whose id contains
   * `text_input.` or `chat_input.`, and prints every `text_output`. The
   * sentences name the fix as the workflow's Playground settings, not a hand
   * edit of the interface. Text-only chat is not derived at all.
   *
   * Covers spec-registry: TURN-4 (ambiguous derivations are reported).
   */
  public function testProblemsNameThePlaygroundSettingsAsTheFix(): void {
    $textFirst = $this->deriver()->derive($this->workflow([
      self::node('text_input.1', 'text_input'),
      self::node('chat_input.1', 'chat_input'),
      self::node('chat_output.1', 'chat_output'),
    ]));
    $this->assertCount(1, $textFirst->problems);
    $this->assertStringContainsString('Today the chat message goes to node "text_input.1" (picked by its id), not to chat input node "chat_input.1"', $textFirst->problems[0]);
    $this->assertStringContainsString("Playground settings", $textFirst->problems[0]);
    $this->assertStringNotContainsString('by hand on the node', $textFirst->problems[0]);

    $textOut = $this->deriver()->derive($this->workflow([
      self::node('chat_input.1', 'chat_input'),
      self::node('text_output.1', 'text_output'),
    ]));
    $this->assertCount(1, $textOut->problems);
    $this->assertStringContainsString('Today node "text_output.1" (type "text_output") prints to the chat', $textOut->problems[0]);
    $this->assertStringContainsString("Playground settings", $textOut->problems[0]);

    $textOnly = $this->deriver()->derive($this->workflow([
      self::node('text_input.1', 'text_input'),
      self::node('text_output.1', 'text_output'),
    ]));
    $this->assertTrue($textOnly->isEmpty());
    $this->assertSame([], $textOnly->problems);
  }

  /**
   * Applies the derivation's edits to the workflow (not saved).
   */
  private function apply(FlowDropWorkflowInterface $workflow): void {
    $mutator = $this->container->get('flowdrop_workflow.mutator');
    $this->assertInstanceOf(WorkflowMutatorInterface::class, $mutator);
    $mutator->apply($workflow, $this->deriver()->derive($workflow)->mutations());
  }

  /**
   * The deriver service.
   */
  private function deriver(): TurnPortDeriver {
    $deriver = $this->container->get('flowdrop_workflow.turn_port_deriver');
    $this->assertInstanceOf(TurnPortDeriver::class, $deriver);
    return $deriver;
  }

  /**
   * Creates an unsaved workflow.
   *
   * @param list<array<string, mixed>> $nodes
   *   The nodes.
   * @param list<array<string, mixed>> $edges
   *   The edges.
   * @param list<array<string, mixed>>|null $inputs
   *   The input exposure entries.
   * @param list<array<string, mixed>>|null $outputs
   *   The output exposure entries.
   */
  private function workflow(array $nodes, array $edges = [], ?array $inputs = NULL, ?array $outputs = NULL): FlowDropWorkflowInterface {
    $workflow = $this->container->get('entity_type.manager')->getStorage('flowdrop_workflow')->create([
      'id' => 'wf',
      'label' => 'wf',
      'nodes' => $nodes,
      'edges' => $edges,
      'input_ports' => $inputs,
      'output_ports' => $outputs,
    ]);
    $this->assertInstanceOf(FlowDropWorkflowInterface::class, $workflow);
    return $workflow;
  }

  /**
   * Builds a stored node anchored to a node type.
   *
   * @return array<string, mixed>
   *   The node.
   */
  private static function node(string $id, string $nodeTypeId): array {
    return ['id' => $id, 'data' => ['metadata' => ['node_type_id' => $nodeTypeId], 'config' => []]];
  }

  /**
   * Builds a data edge.
   *
   * @return array<string, mixed>
   *   The edge.
   */
  private static function edge(string $source, string $sourcePort, string $target, string $targetPort): array {
    return [
      'id' => sprintf('%s-%s-%s-%s', $source, $sourcePort, $target, $targetPort),
      'source' => $source,
      'target' => $target,
      'sourceHandle' => $source . '-output-' . $sourcePort,
      'targetHandle' => $target . '-input-' . $targetPort,
    ];
  }

}
