<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_interrupt\Unit\Plugin\FlowDropNodeProcessor;

use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop\DTO\ExecutionContextDTO;
use Drupal\flowdrop\DTO\ParameterBag;
use Drupal\flowdrop_interrupt\Enum\InterruptType;
use Drupal\flowdrop_interrupt\Exception\InterruptRequiredException;
use Drupal\flowdrop_interrupt\Message\HitlInterruptMessage;
use Drupal\flowdrop_interrupt\Plugin\FlowDropNodeProcessor\ChoiceNode;
use Drupal\flowdrop_orchestration\DTO\ResolvedInterruptInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the pause payload and resolution routing of the choice node.
 *
 * The node has exactly two jobs and both are branch-heavy. `process()` never
 * returns — it builds the schema the operator will be asked to answer and
 * pauses; get that schema wrong and the inbox renders the wrong question, or
 * renders it with the wrong labels. `resume()` then has to reconcile whatever
 * shape the answer arrived in with the single/multiple mode the node was
 * configured for, which is where a scalar answer to a multi-select and an
 * array answer to a single-select both have to be made safe.
 *
 * The schema payload is not private to this node: the session→frontend bridge
 * in `SessionExecutionService` rebuilds `{value, label, description}` option
 * objects from the parallel `enum`/`enumLabels`/`enumDescriptions` arrays, and
 * reads them from `items` in multiple mode and from the top level in single
 * mode. Both placements are pinned here.
 *
 * spec-registry: INT-19 (every HITL shape is `SchemaForm`-typed, not
 * `ExternalCall`, which is what keeps the machine callback route from
 * answering a human's prompt)
 * spec-registry: INT-18 (an open-ended HITL prompt carries no expiry and is
 * therefore never swept)
 *
 * @group flowdrop_interrupt
 */
#[Group('flowdrop_interrupt')]
#[CoversClass(ChoiceNode::class)]
class ChoiceNodeTest extends UnitTestCase {

  /**
   * The pause carries the default prompt and an unbounded, SchemaForm shape.
   */
  public function testPauseDefaultsToSchemaFormWithNoExpiry(): void {
    $message = $this->pause([]);

    $this->assertSame(InterruptType::SchemaForm, $message->getType());
    $this->assertSame('Please select an option', $message->getMessage());
    $this->assertNull($message->defaultValue);
    $this->assertNull(
      $message->expiresIn,
      'A choice prompt waits on a person, so it must not be given a TTL that would let the reaper cancel the run.',
    );
    $this->assertSame([], $message->getContext());
  }

  /**
   * The exception is the pause, and carries an empty resume context.
   */
  public function testProcessAlwaysPausesAndNeverReturns(): void {
    $node = new ChoiceNode([], 'choice_input', []);

    try {
      $node->process(new ParameterBag(['message' => 'Pick one']));
      $this->fail('The node must pause by throwing InterruptRequiredException.');
    }
    catch (InterruptRequiredException $e) {
      $this->assertSame('Workflow paused for user selection', $e->getMessage());
      $this->assertSame([], $e->getExecutionContext());
      $this->assertNull(
        $e->getInterrupt(),
        'This is the message shape — the entity is persisted by the subscriber, not by the node.',
      );
    }
  }

  /**
   * Single-select emits parallel enum and label arrays, and no array wrapper.
   */
  public function testSingleSelectSchemaCarriesEnumAndLabels(): void {
    $schema = $this->schema([
      'message' => 'Choose a colour',
      'options' => [
        ['value' => 'r', 'label' => 'Red'],
        ['value' => 'g', 'label' => 'Green'],
      ],
    ]);

    $this->assertSame([
      'type' => 'string',
      'enum' => ['r', 'g'],
      'enumLabels' => ['Red', 'Green'],
    ], $schema);
  }

  /**
   * A missing label falls back to the option's value, positionally.
   *
   * The fallback has to stay index-aligned with `enum` or the bridge pairs
   * every option with the wrong caption.
   */
  public function testMissingLabelFallsBackToValue(): void {
    $schema = $this->schema([
      'options' => [
        ['value' => 'first'],
        ['value' => 'second', 'label' => 'Second'],
      ],
    ]);

    $this->assertSame(['first', 'second'], $schema['enum']);
    $this->assertSame(['first', 'Second'], $schema['enumLabels']);
  }

  /**
   * Descriptions are emitted only when at least one option has one.
   *
   * An all-NULL `enumDescriptions` array is noise on the wire, and its
   * presence would make the bridge build description-bearing option objects
   * for a list that has none.
   */
  public function testDescriptionsAreOmittedWhenNoOptionHasOne(): void {
    $schema = $this->schema([
      'options' => [
        ['value' => 'a', 'label' => 'A'],
        ['value' => 'b', 'label' => 'B', 'description' => ''],
      ],
    ]);

    $this->assertArrayNotHasKey('enumDescriptions', $schema);
  }

  /**
   * One described option puts the whole parallel array on the schema.
   *
   * The undescribed siblings hold NULL rather than collapsing, which is what
   * keeps the array index-aligned with `enum`.
   */
  public function testOneDescriptionEmitsThePositionalDescriptionArray(): void {
    $schema = $this->schema([
      'options' => [
        ['value' => 'a', 'label' => 'A'],
        ['value' => 'b', 'label' => 'B', 'description' => 'The second one'],
      ],
    ]);

    $this->assertSame([NULL, 'The second one'], $schema['enumDescriptions']);
  }

  /**
   * Malformed option rows fall away instead of raising a TypeError.
   *
   * Options are operator-authored config that can also arrive from an
   * upstream node, so a scalar row or an array-valued `value` is reachable.
   * A TypeError here would escape the node's error edge as the wrong
   * exception class entirely.
   */
  public function testMalformedOptionRowsAreDroppedOrEmptied(): void {
    $schema = $this->schema([
      'options' => [
        'not-an-array',
        ['value' => ['nested'], 'label' => 'Ignored value'],
        ['value' => 'ok', 'label' => ['nested']],
        ['value' => 5, 'label' => 5],
      ],
    ]);

    $this->assertSame(
      ['', 'ok', '5'],
      $schema['enum'],
      'The scalar row is dropped whole; the array-valued value empties to a string.',
    );
    $this->assertSame(['Ignored value', '', '5'], $schema['enumLabels']);
  }

  /**
   * A non-array `options` value degrades to an empty enum, not a crash.
   */
  public function testNonArrayOptionsProducesAnEmptyEnum(): void {
    $schema = $this->schema(['options' => 'red,green']);

    $this->assertSame(['type' => 'string', 'enum' => [], 'enumLabels' => []], $schema);
  }

  /**
   * Multiple mode nests the enum under `items` and declares the minimum.
   *
   * The nesting is the contract half the bridge switches on — top-level
   * labels in single mode, `items` labels in multiple mode.
   */
  public function testMultipleSelectNestsTheEnumUnderItems(): void {
    $schema = $this->schema([
      'multiple' => TRUE,
      'min_selections' => 2,
      'options' => [
        ['value' => 'a', 'label' => 'A', 'description' => 'First'],
        ['value' => 'b', 'label' => 'B'],
      ],
    ]);

    $this->assertSame([
      'type' => 'array',
      'items' => [
        'type' => 'string',
        'enum' => ['a', 'b'],
        'enumLabels' => ['A', 'B'],
        'enumDescriptions' => ['First', NULL],
      ],
      'multiple' => TRUE,
      'minSelections' => 2,
    ], $schema);
  }

  /**
   * Multiple mode defaults the minimum to one selection.
   */
  public function testMultipleSelectDefaultsMinimumToOne(): void {
    $schema = $this->schema(['multiple' => TRUE]);

    $this->assertSame(1, $schema['minSelections']);
    $this->assertTrue($schema['multiple']);
  }

  /**
   * A numeric-string maximum is coerced; a non-numeric one is dropped.
   *
   * The value reaches the node straight from stored config or an upstream
   * port, so "3" is the common shape, and an empty string is what an
   * untouched optional integer field leaves behind.
   */
  public function testMaxSelectionsIsCoercedOnlyWhenNumeric(): void {
    $coerced = $this->schema(['multiple' => TRUE, 'max_selections' => '3']);
    $this->assertSame(3, $coerced['maxSelections']);

    $dropped = $this->schema(['multiple' => TRUE, 'max_selections' => '']);
    $this->assertArrayNotHasKey('maxSelections', $dropped);

    $absent = $this->schema(['multiple' => TRUE]);
    $this->assertArrayNotHasKey('maxSelections', $absent);
  }

  /**
   * PINS CURRENT BEHAVIOUR — UPDATE THIS TEST WHEN THE FIX LANDS.
   *
   * `min_selections` and `max_selections` are advertised in the parameter
   * schema as "Minimum/Maximum number of selections required/allowed", and
   * this node faithfully copies them onto the interrupt schema as
   * `minSelections`/`maxSelections`. Nothing server-side enforces either.
   * `FlowDropSchemaFormBuilder::validateValue()` — the only validator a
   * `schema_form` interrupt passes through, via `SchemaFormHandler` — knows
   * `minLength`/`maxLength`/`pattern`/`minimum`/`maximum`/`enum` and has no
   * array-cardinality branch at all, under either the JSON Schema names
   * (`minItems`/`maxItems`) or these. So a resolution that selects one option
   * against `min_selections: 2`, or four against `max_selections: 2`, is
   * accepted and resumed, and `resume()` reports the out-of-range
   * `selection_count` downstream without comment.
   *
   * This test asserts the resolution goes through, which is the bug. When
   * cardinality enforcement lands, it must be inverted.
   */
  public function testSelectionCardinalityIsAdvisoryAndNotEnforcedOnResume(): void {
    $node = new ChoiceNode([], 'choice_input', []);
    $params = new ParameterBag([
      'multiple' => TRUE,
      'min_selections' => 3,
      'max_selections' => 3,
    ]);

    $output = $node->resume($this->resolved(['only-one']), $params);

    $this->assertSame(['only-one'], $output['selected']);
    $this->assertSame(
      1,
      $output['selection_count'],
      'One selection against a configured minimum of three is currently accepted.',
    );
  }

  /**
   * Single-select flattens an array answer to its first element.
   */
  public function testSingleSelectFlattensAnArrayAnswer(): void {
    $node = new ChoiceNode([], 'choice_input', []);

    $output = $node->resume($this->resolved(['b', 'c']), new ParameterBag([]));

    $this->assertSame('b', $output['selected']);
    $this->assertSame(1, $output['selection_count']);
  }

  /**
   * Single-select turns an empty array answer into no selection at all.
   *
   * `reset([])` returns FALSE, which downstream would read as a selected
   * option named "false"; NULL and a count of zero is the honest shape.
   */
  public function testSingleSelectEmptyArrayBecomesNull(): void {
    $node = new ChoiceNode([], 'choice_input', []);

    $output = $node->resume($this->resolved([]), new ParameterBag([]));

    $this->assertNull($output['selected']);
    $this->assertSame(0, $output['selection_count']);
  }

  /**
   * Multiple mode turns a NULL answer into an empty list, not `[NULL]`.
   */
  public function testMultipleSelectNullAnswerBecomesEmptyList(): void {
    $node = new ChoiceNode([], 'choice_input', []);

    $output = $node->resume($this->resolved(NULL), new ParameterBag(['multiple' => TRUE]));

    $this->assertSame([], $output['selected']);
    $this->assertSame(0, $output['selection_count']);
  }

  /**
   * Single-select with no answer reports a zero count.
   */
  public function testSingleSelectNullAnswerCountsZero(): void {
    $node = new ChoiceNode([], 'choice_input', []);

    $output = $node->resume($this->resolved(NULL), new ParameterBag([]));

    $this->assertNull($output['selected']);
    $this->assertSame(0, $output['selection_count']);
  }

  /**
   * An unstamped resolution time falls back to now rather than to NULL.
   *
   * `response_time` is declared an integer in the output schema, so a NULL
   * would be a schema violation delivered to every downstream port.
   */
  public function testMissingResolvedAtFallsBackToNow(): void {
    $node = new ChoiceNode([], 'choice_input', []);
    $before = time();

    $output = $node->resume($this->resolved('a', NULL), new ParameterBag([]));

    $responseTime = $output['response_time'];
    $this->assertIsInt($responseTime);
    $this->assertGreaterThanOrEqual($before, $responseTime);
  }

  /**
   * The execution context is accepted and does not alter the pause.
   */
  public function testExecutionContextIsAcceptedWithoutChangingThePause(): void {
    $node = new ChoiceNode([], 'choice_input', []);
    $node->setExecutionContext(new ExecutionContextDTO([], 'wf', 'pipe', 'exec', 'node-1'));

    try {
      $node->process(new ParameterBag(['options' => [['value' => 'a', 'label' => 'A']]]));
      $this->fail('The node must pause by throwing InterruptRequiredException.');
    }
    catch (InterruptRequiredException $e) {
      $message = $e->getInterruptMessage();
      $this->assertInstanceOf(HitlInterruptMessage::class, $message);
      $this->assertSame(['a'], $message->schema['enum']);
    }
  }

  /**
   * Runs process() and returns the HITL message it paused with.
   *
   * @param array<string, mixed> $config
   *   The node parameters.
   */
  private function pause(array $config): HitlInterruptMessage {
    $node = new ChoiceNode([], 'choice_input', []);

    try {
      $node->process(new ParameterBag($config));
    }
    catch (InterruptRequiredException $e) {
      $message = $e->getInterruptMessage();
      $this->assertInstanceOf(HitlInterruptMessage::class, $message);
      return $message;
    }

    $this->fail('The node must pause by throwing InterruptRequiredException.');
  }

  /**
   * Runs process() and returns the interrupt schema it paused with.
   *
   * @param array<string, mixed> $config
   *   The node parameters.
   *
   * @return array<string, mixed>
   *   The schema.
   */
  private function schema(array $config): array {
    return $this->pause($config)->schema;
  }

  /**
   * Builds a resolved interrupt carrying the given answer.
   *
   * @param mixed $responseData
   *   The answer the operator gave.
   * @param int|null $resolvedAt
   *   The resolution timestamp, or NULL for an unstamped resolution.
   */
  private function resolved(mixed $responseData, ?int $resolvedAt = 1700000000): ResolvedInterruptInterface {
    $interrupt = $this->createMock(ResolvedInterruptInterface::class);
    $interrupt->method('getResponseData')->willReturn($responseData);
    $interrupt->method('getResolvedAt')->willReturn($resolvedAt);
    $interrupt->method('getResolvedBy')->willReturn(3);
    $interrupt->method('getInterruptId')->willReturn('uuid-choice');
    return $interrupt;
  }

}
