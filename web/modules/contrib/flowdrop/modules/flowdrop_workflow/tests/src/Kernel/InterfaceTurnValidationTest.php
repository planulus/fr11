<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_workflow\Kernel;

use Drupal\KernelTests\Core\Entity\EntityKernelTestBase;
use Drupal\flowdrop\DTO\ValidationError;
use Drupal\flowdrop\DTO\ValidationResult;
use Drupal\flowdrop\DTO\ValidationWarning;
use Drupal\flowdrop_workflow\Diagnostic\Finding;
use Drupal\flowdrop_workflow\FlowDropWorkflowInterface;
use Drupal\flowdrop_workflow\Service\WorkflowDoctorInterface;
use Drupal\flowdrop_workflow\Enum\InterfaceTurn;
use Drupal\flowdrop_workflow\Service\WorkflowValidatorInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The chat-turn vocabulary on the exposure map (R15), against real plugins.
 *
 * Runs the shared validator over real `chat_input` / `chat_output` /
 * `calculator` node types and processor plugins, so the R15.d lane check is
 * judged against the lanes the editor actually shows, not prophecies.
 *
 * @group flowdrop_workflow
 */
#[Group('flowdrop_workflow')]
#[RunTestsInSeparateProcesses]
class InterfaceTurnValidationTest extends EntityKernelTestBase {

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
   * Every value on its own side, with `reply` on two outputs, is valid.
   *
   * Covers spec-registry: TURN-1 (the vocabulary and its sides).
   * Covers spec-registry: TURN-2 (reply is unbounded).
   */
  public function testFullVocabularyOnTheRightSidesIsValid(): void {
    $result = $this->validate(
      [
        $this->entry('message', 'chat_in', 'message', 'message'),
        $this->entry('history', 'chat_in', 'history', 'history', ['limit' => 5, 'note' => 'kept']),
        $this->entry('session_id', 'chat_in', 'sessionId', 'session_id'),
        $this->entry('message_id', 'chat_in', 'messageId', 'message_id'),
        // A port without a turn plays no part in one, and is fine.
        $this->entry('numbers', 'calc', 'values'),
      ],
      [
        $this->entry('reply', 'chat_out', 'message', 'reply'),
        $this->entry('reply_2', 'chat_out_2', 'message', 'reply'),
      ],
    );

    $this->assertSame([], $this->codes($result), 'A full, well-placed vocabulary raises nothing.');
    $this->assertSame(['input', 'input', 'input', 'input', 'output'], array_map(
      static fn(InterfaceTurn $turn): string => $turn->side(),
      InterfaceTurn::cases(),
    ));
  }

  /**
   * A value outside the vocabulary is refused (R15.a).
   *
   * Covers spec-registry: R15.a (the value is in the vocabulary).
   */
  public function testUnknownTurnIsRejected(): void {
    $result = $this->validate([$this->entry('message', 'chat_in', 'message', 'greeting')], []);
    $this->assertSame(['R15_TURN_UNKNOWN'], $this->codes($result));
    $this->assertSame('schema.input.0', $result->getErrors()[0]->getParameter());
    $this->assertStringContainsString('message, history, session_id, message_id', $result->getErrors()[0]->getMessage());
  }

  /**
   * A value on the wrong side is refused, in both directions (R15.b).
   *
   * Covers spec-registry: R15.b (the value is on its side).
   */
  public function testTurnOnTheWrongSideIsRejected(): void {
    $result = $this->validate(
      [$this->entry('answer', 'chat_in', 'message', 'reply')],
      [$this->entry('question', 'chat_out', 'message', 'message')],
    );
    $this->assertSame(['R15_TURN_DIRECTION', 'R15_TURN_DIRECTION'], $this->codes($result));
    $this->assertSame(['schema.input.0', 'schema.output.0'], array_map(
      static fn(ValidationError $error): string => $error->getParameter(),
      $result->getErrors(),
    ));
  }

  /**
   * A second input holding an input value is charged; the first keeps it.
   *
   * Covers spec-registry: R15.c (one input per value).
   */
  public function testSecondInputWithTheSameTurnIsRejected(): void {
    $result = $this->validate(
      [
        $this->entry('message', 'chat_in', 'message', 'message'),
        $this->entry('message_2', 'chat_in_2', 'message', 'message'),
      ],
      [],
    );
    $this->assertSame(['R15_TURN_DUPLICATE'], $this->codes($result));
    $this->assertSame('schema.input.1', $result->getErrors()[0]->getParameter());
    $this->assertStringContainsString('"message"', $result->getErrors()[0]->getMessage());
  }

  /**
   * A port whose lane cannot carry the value is refused (R15.d).
   *
   * `history` wants a list, and the chat input's `message` is a string; the
   * ids want a string or number, and the calculator's `values` is an array.
   *
   * Covers spec-registry: R15.d (the lane can carry the value).
   */
  public function testTurnOnPortThatCannotCarryItIsRejected(): void {
    $result = $this->validate(
      [
        $this->entry('history', 'chat_in', 'message', 'history'),
        $this->entry('session_id', 'calc', 'values', 'session_id'),
      ],
      [],
    );
    $this->assertSame(['R15_TURN_TYPE', 'R15_TURN_TYPE'], $this->codes($result));
    $this->assertStringContainsString('carries "string" data', $result->getErrors()[0]->getMessage());
  }

  /**
   * A history limit must be a positive integer, and meta a mapping (R15.e).
   *
   * Covers spec-registry: R15.e (meta and the history limit).
   */
  public function testInvalidMetaIsRejected(): void {
    $result = $this->validate(
      [
        $this->entry('history', 'chat_in', 'history', 'history', ['limit' => 0]),
        $this->entry('message', 'chat_in', 'message', 'message', ['limit' => 'ten']),
      ],
      [],
    );
    // `limit` is only `turn`'s on a history entry; elsewhere it is free meta.
    $this->assertSame(['R15_TURN_META_INVALID'], $this->codes($result));
    $this->assertSame('schema.input.0', $result->getErrors()[0]->getParameter());

    $listMeta = $this->entry('numbers', 'calc', 'values');
    $listMeta['meta'] = ['a', 'b'];
    $this->assertSame(['R15_TURN_META_INVALID'], $this->codes($this->validate([$listMeta], [])));
  }

  /**
   * Every entry that carries `turn` earns one deprecation warning, no error.
   *
   * `turn` is deprecated in flowdrop:2.7.0 (the chat binding lives in the
   * Playground settings). It is still validated (R15.a-f), so a bad value
   * gets its error AND the warning; an entry without `turn` gets neither.
   *
   * Covers spec-registry: R15.g (a deprecation warning, not an error).
   */
  public function testTurnIsDeprecatedWithWarningNotError(): void {
    $result = $this->validate(
      [
        $this->entry('message', 'chat_in', 'message', 'message'),
        $this->entry('numbers', 'calc', 'values'),
        $this->entry('history', 'chat_in', 'history', 'history', ['limit' => 5]),
      ],
      [$this->entry('reply', 'chat_out', 'message', 'reply')],
    );

    $this->assertTrue($result->isValid(), 'A deprecation never blocks a save.');
    $warnings = $result->getWarnings();
    $this->assertSame(['schema.input.0', 'schema.input.2', 'schema.output.0'], array_map(
      static fn(ValidationWarning $warning): string => $warning->getParameter(),
      $warnings,
    ));
    foreach ($warnings as $warning) {
      $this->assertSame(WorkflowValidatorInterface::CODE_TURN_DEPRECATED, $warning->getCode());
      $this->assertStringContainsString('Playground settings', $warning->getMessage());
    }
    $this->assertSame('R15_TURN_DEPRECATED', $warnings[0]->toArray()['code'] ?? NULL);

    // Held to the same rules until it is removed: the error stays, and the
    // warning comes with it.
    $invalid = $this->validate([$this->entry('message', 'chat_in', 'message', 'greeting')], []);
    $this->assertSame(['R15_TURN_UNKNOWN'], $this->codes($invalid));
    $this->assertCount(1, $invalid->getWarnings());
  }

  /**
   * Two message turns are reported by the validator's finding in the doctor.
   *
   * Covers spec-registry: TURN-5 (two message ports are reported through
   * R15.c).
   */
  public function testTwoMessagePortsAreReportedByTheValidator(): void {
    $storage = $this->container->get('entity_type.manager')->getStorage('flowdrop_workflow');
    $workflow = $storage->create([
      'id' => 'wf_two',
      'label' => 'Two',
      'nodes' => [self::node('a', 'chat_input'), self::node('b', 'chat_input')],
      'input_ports' => [
        ['name' => 'message', 'node_id' => 'a', 'port' => 'message', 'turn' => 'message'],
        ['name' => 'message_2', 'node_id' => 'b', 'port' => 'message', 'turn' => 'message'],
      ],
    ]);
    $this->assertInstanceOf(FlowDropWorkflowInterface::class, $workflow);
    $workflow->save();

    $doctor = $this->container->get('flowdrop_workflow.doctor');
    $this->assertInstanceOf(WorkflowDoctorInterface::class, $doctor);
    $codes = array_map(static fn(Finding $finding): string => $finding->code, $doctor->diagnose($workflow)->findings());
    $this->assertContains('R15_TURN_DUPLICATE', $codes);
    $this->assertNotContains('R15_TURN_DEPRECATED', $codes, 'The deprecation is a validator warning, not a doctor finding: the Playground diagnostic owns that.');
  }

  /**
   * Every R15 code gates the save path only, never a launch.
   *
   * Covers spec-registry: R15.f (save path only).
   */
  public function testTurnCodesAreSaveOnly(): void {
    foreach ([
      WorkflowValidatorInterface::CODE_TURN_UNKNOWN,
      WorkflowValidatorInterface::CODE_TURN_DIRECTION,
      WorkflowValidatorInterface::CODE_TURN_DUPLICATE,
      WorkflowValidatorInterface::CODE_TURN_TYPE,
      WorkflowValidatorInterface::CODE_TURN_META_INVALID,
    ] as $code) {
      $this->assertContains($code, WorkflowValidatorInterface::SAVE_ONLY_CODES);
    }
  }

  /**
   * Runs the shared validator over the fixture graph and the given maps.
   *
   * @param list<array{name: string, node_id: string, port: string, turn?: string, meta?: array<mixed>}> $inputs
   *   The input exposure map.
   * @param list<array{name: string, node_id: string, port: string, turn?: string, meta?: array<mixed>}> $outputs
   *   The output exposure map.
   */
  private function validate(array $inputs, array $outputs): ValidationResult {
    $validator = $this->container->get('flowdrop_workflow.validator');
    $this->assertInstanceOf(WorkflowValidatorInterface::class, $validator);

    $nodes = [
      self::node('chat_in', 'chat_input'),
      self::node('chat_in_2', 'chat_input'),
      self::node('chat_out', 'chat_output'),
      self::node('chat_out_2', 'chat_output'),
      self::node('calc', 'calculator'),
    ];
    return $validator->validate($nodes, [], $inputs, $outputs);
  }

  /**
   * Builds an exposure entry.
   *
   * @param string $name
   *   The exposed name.
   * @param string $nodeId
   *   The bound node.
   * @param string $port
   *   The bound port.
   * @param string|null $turn
   *   The chat turn, or NULL for none.
   * @param array<mixed>|null $meta
   *   The meta mapping, or NULL for none.
   *
   * @return array{name: string, node_id: string, port: string, turn?: string, meta?: array<mixed>}
   *   The entry.
   */
  private function entry(string $name, string $nodeId, string $port, ?string $turn = NULL, ?array $meta = NULL): array {
    $entry = ['name' => $name, 'node_id' => $nodeId, 'port' => $port];
    if ($turn !== NULL) {
      $entry['turn'] = $turn;
    }
    if ($meta !== NULL) {
      $entry['meta'] = $meta;
    }
    return $entry;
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
   * The error codes of a result, in order.
   *
   * @return list<string|null>
   *   The codes.
   */
  private function codes(ValidationResult $result): array {
    return array_values(array_map(static fn(ValidationError $error): ?string => $error->getCode(), $result->getErrors()));
  }

}
