<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_playground\Kernel;

use Drupal\Tests\flowdrop\Kernel\WorkflowExecutionTestBase;
use Drupal\flowdrop_playground\Diagnostic\PlaygroundChatDiagnostic;
use Drupal\flowdrop_playground\Settings\PlaygroundChatChecker;
use Drupal\flowdrop_workflow\Diagnostic\Finding;
use Drupal\flowdrop_workflow\Diagnostic\RemedySelection;
use Drupal\flowdrop_workflow\Diagnostic\Severity;
use Drupal\flowdrop_workflow\FlowDropWorkflowInterface;
use Drupal\flowdrop_workflow\Service\WorkflowDoctorInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The workflow doctor's view of the Playground chat setup.
 *
 * @group flowdrop_playground
 */
#[Group('flowdrop_playground')]
#[RunTestsInSeparateProcesses]
class PlaygroundChatDiagnosticTest extends WorkflowExecutionTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['flowdrop_playground'];

  /**
   * A workflow that still declares `turn` is told, and the remedy moves it.
   *
   * Covers spec-registry: TURN-5 (the doctor reports the chat setup and can
   * move a declared `turn` into the Playground settings).
   */
  public function testDeclaredTurnIsReportedAndMoved(): void {
    $workflow = $this->store('wf_declared', [
      self::chatNode('chat_input.1', 'chat_input'),
      self::chatNode('chat_output.1', 'chat_output'),
    ], [
      ['name' => 'question', 'node_id' => 'chat_input.1', 'port' => 'message', 'turn' => 'message'],
    ], [
      ['name' => 'answer', 'node_id' => 'chat_output.1', 'port' => 'message', 'turn' => 'reply'],
    ]);

    $findings = $this->findings($workflow);
    $this->assertSame([PlaygroundChatDiagnostic::CODE_TURN_DECLARED], $this->codes($findings));
    $this->assertSame(Severity::Warning, $findings[0]->severity);
    $this->assertStringContainsString('deprecated', $findings[0]->summary);

    $this->doctor()->applyRemedies($workflow, [new RemedySelection($findings[0]->id(), 'move_to_playground_settings')]);

    $stored = $this->reload('wf_declared');
    $this->assertSame([
      'message' => 'question',
      'history' => NULL,
      'session_id' => NULL,
      'message_id' => NULL,
      'replies' => [['node_id' => 'chat_output.1', 'port' => 'message']],
      'sub_workflow_replies' => FALSE,
    ], $stored->getThirdPartySetting('flowdrop_playground', 'chat'));
    $this->assertSame([['name' => 'question', 'node_id' => 'chat_input.1', 'port' => 'message']], $stored->getInputPorts());
    $this->assertSame([['name' => 'answer', 'node_id' => 'chat_output.1', 'port' => 'message']], $stored->getOutputPorts());
    $this->assertSame([], $this->findings($stored), 'Nothing is left to report.');
  }

  /**
   * The editor's Doctor reaches the same remedy on a draft, as operations.
   *
   * The draft declares `turn` in its interface; the saved workflow does not.
   * Moving it answers an interface operation (without `turn`) and a payload
   * operation carrying the new Playground settings, and saves nothing.
   */
  public function testDraftTurnIsMovedAsOperations(): void {
    $this->store('wf_draft', [
      self::chatNode('chat_input.1', 'chat_input'),
      self::chatNode('chat_output.1', 'chat_output'),
    ]);
    $draft = [
      'name' => 'wf_draft',
      'nodes' => [
        self::chatNode('chat_input.1', 'chat_input'),
        self::chatNode('chat_output.1', 'chat_output'),
      ],
      'edges' => [],
      'interface' => [
        'inputs' => [
          [
            'id' => 'question',
            'bindings' => [['nodeId' => 'chat_input.1', 'portId' => 'message']],
            'turn' => 'message',
          ],
        ],
        'outputs' => [
          [
            'id' => 'answer',
            'bindings' => [['nodeId' => 'chat_output.1', 'portId' => 'message']],
            'turn' => 'reply',
          ],
        ],
      ],
    ];

    $doctor = $this->container->get('flowdrop_workflow.draft_doctor');
    $problems = $doctor->diagnose('wf_draft', $draft);
    $declared = array_values(array_filter($problems, static fn (array $p): bool => $p['code'] === PlaygroundChatDiagnostic::CODE_TURN_DECLARED));
    $this->assertCount(1, $declared);
    $this->assertSame('warning', $declared[0]['severity']);

    $target = $declared[0]['id'];
    $this->assertIsString($target);
    $operations = $doctor->remedy('wf_draft', $draft, PlaygroundChatDiagnostic::CODE_TURN_DECLARED, 'move_to_playground_settings', $target);
    $this->assertNotNull($operations);
    $byOp = [];
    foreach ($operations as $operation) {
      $name = $operation['op'];
      $this->assertIsString($name);
      $byOp[$name] = $operation;
    }
    $this->assertSame(['setInterface', 'setWorkflowPayload'], array_keys($byOp));

    $interface = $byOp['setInterface']['interface'];
    $this->assertIsArray($interface);
    foreach (['inputs', 'outputs'] as $side) {
      $entries = $interface[$side];
      $this->assertIsArray($entries);
      $this->assertCount(1, $entries);
      $entry = $entries[0];
      $this->assertIsArray($entry);
      $this->assertArrayNotHasKey('turn', $entry);
    }

    $this->assertSame('playground', $byOp['setWorkflowPayload']['key']);
    $payload = $byOp['setWorkflowPayload']['value'];
    $this->assertIsArray($payload);
    $this->assertArrayHasKey('chat', $payload);

    // Nothing was saved: the stored workflow has no settings and no ports.
    $stored = $this->reload('wf_draft');
    $this->assertNull($stored->getThirdPartySetting('flowdrop_playground', 'chat'));
    $this->assertSame([], $stored->getInputPorts());
  }

  /**
   * With settings already stored, the remedy only drops the leftover `turn`.
   */
  public function testLeftoverTurnNextToSettingsIsJustCleared(): void {
    $chat = [
      'message' => 'question',
      'history' => NULL,
      'session_id' => NULL,
      'message_id' => NULL,
      'replies' => [['node_id' => 'chat_output.1', 'port' => 'message']],
      'sub_workflow_replies' => TRUE,
    ];
    $workflow = $this->store('wf_both', [
      self::chatNode('chat_input.1', 'chat_input'),
      self::chatNode('chat_output.1', 'chat_output'),
    ], [
      ['name' => 'question', 'node_id' => 'chat_input.1', 'port' => 'message', 'turn' => 'message'],
    ], NULL, $chat);

    $findings = $this->findings($workflow);
    $this->assertSame([PlaygroundChatDiagnostic::CODE_TURN_DECLARED], $this->codes($findings));
    $this->doctor()->applyRemedies($workflow, [new RemedySelection($findings[0]->id(), 'move_to_playground_settings')]);

    $stored = $this->reload('wf_both');
    $this->assertSame($chat, $stored->getThirdPartySetting('flowdrop_playground', 'chat'), 'The settings win and stay as they were.');
    $this->assertSame([['name' => 'question', 'node_id' => 'chat_input.1', 'port' => 'message']], $stored->getInputPorts());
  }

  /**
   * A message with nowhere to print is reported, with no automatic fix.
   *
   * Covers spec-registry: TURN-5 (half-set Playground settings).
   */
  public function testHalfSetSettingsWarn(): void {
    $workflow = $this->store('wf_half', [self::chatNode('chat_input.1', 'chat_input')], [
      ['name' => 'question', 'node_id' => 'chat_input.1', 'port' => 'message'],
    ], NULL, [
      'message' => 'question',
      'history' => NULL,
      'session_id' => NULL,
      'message_id' => NULL,
      'replies' => [],
      'sub_workflow_replies' => FALSE,
    ]);

    $findings = $this->findings($workflow);

    $this->assertSame([PlaygroundChatDiagnostic::CODE_HALF_SET], $this->codes($findings));
    $this->assertSame(Severity::Warning, $findings[0]->severity);
    $this->assertSame([], $findings[0]->remedies);
  }

  /**
   * Chat-shaped nodes without settings are information, never a warning.
   *
   * Q12: a workflow has no chat until somebody sets it up, and that is a
   * valid state. Chat nodes are enough to offer the setup; text nodes only
   * point at the Playground tab.
   *
   * Covers spec-registry: TURN-5 (chat-shaped nodes, no settings: info).
   */
  public function testChatShapedNodesWithoutSettingsAreInfo(): void {
    $chat = $this->store('wf_chat', [
      self::chatNode('chat_input.1', 'chat_input'),
      self::chatNode('chat_output.1', 'chat_output'),
    ]);
    $findings = $this->findings($chat);
    $this->assertSame([PlaygroundChatDiagnostic::CODE_NOT_SET_UP], $this->codes($findings));
    $this->assertSame(Severity::Info, $findings[0]->severity);
    $this->assertStringContainsString('Playground tab', $findings[0]->summary);
    $this->assertStringContainsString('chat_input, chat_output', $findings[0]->summary);
    $this->assertCount(1, $findings[0]->remedies);

    $this->doctor()->applyRemedies($chat, [new RemedySelection($findings[0]->id(), 'move_to_playground_settings')]);
    $stored = $this->reload('wf_chat');
    $storedChat = $stored->getThirdPartySetting('flowdrop_playground', 'chat');
    $this->assertIsArray($storedChat);
    $this->assertSame('message', $storedChat['message'] ?? NULL);
    $this->assertSame([], $this->findings($stored));

    $text = $this->store('wf_text', [
      self::chatNode('text_input.1', 'text_input'),
      self::chatNode('text_output.1', 'text_output'),
    ]);
    $findings = $this->findings($text);
    $this->assertSame([PlaygroundChatDiagnostic::CODE_NOT_SET_UP], $this->codes($findings));
    $this->assertSame(Severity::Info, $findings[0]->severity);
    $this->assertSame([], $findings[0]->remedies, 'Text nodes are not enough to guess a setup from.');

    $plain = $this->store('wf_plain', [self::chatNode('calc', 'calculator')]);
    $this->assertSame([], $this->findings($plain), 'No chat-shaped nodes, nothing to say.');
  }

  /**
   * References to an input, node or port that is gone are warnings with a fix.
   *
   * Covers spec-registry: TURN-5 (a reply points at something that is gone).
   */
  public function testStaleReferencesAreReportedAndCanBeDropped(): void {
    $chat = [
      'message' => 'question',
      'history' => ['input' => 'past', 'limit' => 10],
      'session_id' => NULL,
      'message_id' => NULL,
      'replies' => [
        ['node_id' => 'chat_output.1', 'port' => 'message'],
        ['node_id' => 'chat_output.1', 'port' => 'nope'],
        ['node_id' => 'deleted', 'port' => 'message'],
      ],
      'sub_workflow_replies' => FALSE,
    ];
    $workflow = $this->store('wf_stale', [
      self::chatNode('chat_input.1', 'chat_input'),
      self::chatNode('chat_output.1', 'chat_output'),
    ], [
      ['name' => 'question', 'node_id' => 'chat_input.1', 'port' => 'message'],
    ], NULL, $chat);

    $findings = $this->findings($workflow);
    $this->assertEqualsCanonicalizing([
      PlaygroundChatChecker::CODE_INPUT_MISSING,
      PlaygroundChatChecker::CODE_REPLY_PORT_MISSING,
      PlaygroundChatChecker::CODE_REPLY_NODE_MISSING,
    ], $this->codes($findings));
    foreach ($findings as $finding) {
      $this->assertSame(Severity::Warning, $finding->severity);
      $this->assertCount(1, $finding->remedies);
    }

    $this->doctor()->applyRemedies($workflow, array_map(
      static fn(Finding $finding): RemedySelection => new RemedySelection($finding->id(), $finding->remedies[0]->id),
      $findings,
    ));

    $stored = $this->reload('wf_stale');
    $this->assertSame([
      'message' => 'question',
      'history' => NULL,
      'session_id' => NULL,
      'message_id' => NULL,
      'replies' => [['node_id' => 'chat_output.1', 'port' => 'message']],
      'sub_workflow_replies' => FALSE,
    ], $stored->getThirdPartySetting('flowdrop_playground', 'chat'));
    $this->assertSame([], $this->findings($stored));
  }

  /**
   * The findings of this diagnostic for a workflow.
   *
   * @return list<\Drupal\flowdrop_workflow\Diagnostic\Finding>
   *   The Playground chat findings.
   */
  private function findings(FlowDropWorkflowInterface $workflow): array {
    return array_values(array_filter(
      $this->doctor()->diagnose($workflow)->findings(),
      static fn(Finding $finding): bool => $finding->diagnosticId === 'playground_chat',
    ));
  }

  /**
   * The finding codes, in order.
   *
   * @param list<\Drupal\flowdrop_workflow\Diagnostic\Finding> $findings
   *   The findings.
   *
   * @return list<string>
   *   The codes.
   */
  private function codes(array $findings): array {
    return array_map(static fn(Finding $finding): string => $finding->code, $findings);
  }

  /**
   * The doctor service.
   */
  private function doctor(): WorkflowDoctorInterface {
    $doctor = $this->container->get('flowdrop_workflow.doctor');
    $this->assertInstanceOf(WorkflowDoctorInterface::class, $doctor);
    return $doctor;
  }

  /**
   * Creates and saves a workflow.
   *
   * @param string $id
   *   The id (also the label).
   * @param list<array<string, mixed>> $nodes
   *   The nodes.
   * @param list<array<string, mixed>>|null $inputs
   *   The input exposure entries.
   * @param list<array<string, mixed>>|null $outputs
   *   The output exposure entries.
   * @param array<string, mixed>|null $chat
   *   Stored Playground chat settings.
   */
  private function store(string $id, array $nodes, ?array $inputs = NULL, ?array $outputs = NULL, ?array $chat = NULL): FlowDropWorkflowInterface {
    $values = [
      'id' => $id,
      'label' => $id,
      'nodes' => $nodes,
      'edges' => [],
      'input_ports' => $inputs,
      'output_ports' => $outputs,
    ];
    if ($chat !== NULL) {
      $values['third_party_settings'] = ['flowdrop_playground' => ['chat' => $chat]];
    }
    $workflow = $this->container->get('entity_type.manager')->getStorage('flowdrop_workflow')->create($values);
    $this->assertInstanceOf(FlowDropWorkflowInterface::class, $workflow);
    $workflow->save();
    return $workflow;
  }

  /**
   * Loads a workflow afresh.
   */
  private function reload(string $id): FlowDropWorkflowInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('flowdrop_workflow');
    $storage->resetCache([$id]);
    $workflow = $storage->load($id);
    $this->assertInstanceOf(FlowDropWorkflowInterface::class, $workflow);
    return $workflow;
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

}
