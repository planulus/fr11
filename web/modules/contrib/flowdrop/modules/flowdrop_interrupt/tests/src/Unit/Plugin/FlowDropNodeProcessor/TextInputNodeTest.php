<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_interrupt\Unit\Plugin\FlowDropNodeProcessor;

use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop\DTO\ExecutionContextDTO;
use Drupal\flowdrop\DTO\ParameterBag;
use Drupal\flowdrop_interrupt\Enum\InterruptType;
use Drupal\flowdrop_interrupt\Exception\InterruptRequiredException;
use Drupal\flowdrop_interrupt\Message\HitlInterruptMessage;
use Drupal\flowdrop_interrupt\Plugin\FlowDropNodeProcessor\TextInputNode;
use Drupal\flowdrop_orchestration\DTO\ResolvedInterruptInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the pause payload and answer normalisation of the text input node.
 *
 * `process()` decides what the operator is shown — a single line or a text
 * area, with or without a placeholder and length bounds — and `resume()`
 * decides what counts as the answer. The length constraints are the part that
 * carries weight beyond presentation: `SchemaFormHandler` hands the stored
 * schema to `FlowDropSchemaFormBuilder::validateValue()`, which enforces
 * `minLength`/`maxLength` on submission, so whether this node emits those keys
 * is the difference between a bounded field and an unbounded one.
 *
 * The optional bounds are read with `get()` rather than `getInt()` precisely so
 * that "absent" and "zero" stay distinguishable; the numeric guard is what
 * turns an untouched optional field (an empty string) into an absent bound
 * instead of a zero one.
 *
 * spec-registry: INT-19 (every HITL shape is `SchemaForm`-typed, not
 * `ExternalCall`)
 * spec-registry: INT-18 (an open-ended HITL prompt carries no expiry and is
 * therefore never swept)
 *
 * @group flowdrop_interrupt
 */
#[Group('flowdrop_interrupt')]
#[CoversClass(TextInputNode::class)]
class TextInputNodeTest extends UnitTestCase {

  /**
   * The pause carries the default prompt and an unbounded, SchemaForm shape.
   */
  public function testPauseDefaultsToSchemaFormWithNoExpiry(): void {
    $message = $this->pause([]);

    $this->assertSame(InterruptType::SchemaForm, $message->getType());
    $this->assertSame('Please enter text', $message->getMessage());
    $this->assertNull($message->expiresIn);
    $this->assertSame(['type' => 'string', 'format' => 'text'], $message->schema);
  }

  /**
   * The exception is the pause, and carries an empty resume context.
   */
  public function testProcessAlwaysPausesAndNeverReturns(): void {
    $node = new TextInputNode([], 'text_input_interrupt', []);

    try {
      $node->process(new ParameterBag(['message' => 'Say something']));
      $this->fail('The node must pause by throwing InterruptRequiredException.');
    }
    catch (InterruptRequiredException $e) {
      $this->assertSame('Workflow paused for user text input', $e->getMessage());
      $this->assertSame([], $e->getExecutionContext());
      $this->assertNull(
        $e->getInterrupt(),
        'This is the message shape — the entity is persisted by the subscriber, not by the node.',
      );
    }
  }

  /**
   * Multiline switches the format, which is what picks the widget.
   */
  public function testMultilineSwitchesTheFormat(): void {
    $this->assertSame('multiline', $this->schema(['multiline' => TRUE])['format']);
    $this->assertSame('text', $this->schema(['multiline' => FALSE])['format']);
  }

  /**
   * A truthy string for multiline is honoured, an unrecognised one is not.
   *
   * Config round-trips through storage and forms as strings, so "true" is a
   * reachable value; anything the bag cannot read falls back to the default.
   */
  public function testMultilineAcceptsStringTruth(): void {
    $this->assertSame('multiline', $this->schema(['multiline' => 'true'])['format']);
    $this->assertSame('text', $this->schema(['multiline' => 'yes-please'])['format']);
  }

  /**
   * An empty placeholder is omitted rather than emitted blank.
   */
  public function testEmptyPlaceholderIsOmitted(): void {
    $this->assertArrayNotHasKey('placeholder', $this->schema([]));
    $this->assertArrayNotHasKey('placeholder', $this->schema(['placeholder' => '']));
    $this->assertSame('e.g. Jane', $this->schema(['placeholder' => 'e.g. Jane'])['placeholder']);
  }

  /**
   * Numeric-string bounds are coerced to integers.
   *
   * These are the keys the submit-time validator actually enforces, so the
   * coercion is what makes an operator's bound binding rather than decorative.
   */
  public function testNumericStringBoundsAreCoercedToIntegers(): void {
    $schema = $this->schema(['min_length' => '5', 'max_length' => '140']);

    $this->assertSame(5, $schema['minLength']);
    $this->assertSame(140, $schema['maxLength']);
  }

  /**
   * A zero minimum survives, because zero is a meaningful bound.
   */
  public function testZeroMinimumIsEmittedNotTreatedAsAbsent(): void {
    $this->assertSame(0, $this->schema(['min_length' => 0])['minLength']);
  }

  /**
   * Non-numeric bounds are dropped instead of collapsing to zero.
   *
   * An untouched optional integer field leaves an empty string behind; a
   * `(int)` cast of it would silently install a zero-length minimum and, on
   * the maximum side, a field that rejects every possible answer.
   */
  public function testNonNumericBoundsAreDropped(): void {
    $empty = $this->schema(['min_length' => '', 'max_length' => '']);
    $this->assertArrayNotHasKey('minLength', $empty);
    $this->assertArrayNotHasKey('maxLength', $empty);

    $nulls = $this->schema(['min_length' => NULL, 'max_length' => NULL]);
    $this->assertArrayNotHasKey('minLength', $nulls);
    $this->assertArrayNotHasKey('maxLength', $nulls);

    $words = $this->schema(['min_length' => 'five', 'max_length' => ['140']]);
    $this->assertArrayNotHasKey('minLength', $words);
    $this->assertArrayNotHasKey('maxLength', $words);
  }

  /**
   * A configured default pre-fills the prompt; an empty one stays absent.
   *
   * NULL rather than "" matters downstream: `SchemaFormHandler` passes the
   * default straight to the widget builder, where an empty string is a
   * pre-filled blank rather than no default.
   */
  public function testDefaultValueIsOnlyCarriedWhenSet(): void {
    $this->assertSame('Draft text', $this->pause(['default_value' => 'Draft text'])->defaultValue);
    $this->assertNull($this->pause(['default_value' => ''])->defaultValue);
    $this->assertNull($this->pause([])->defaultValue);
  }

  /**
   * A `{text: ...}` answer is unwrapped.
   *
   * Handlers wrap responses differently; both wrappers are accepted so a
   * handler change cannot silently produce an empty answer.
   */
  public function testTextWrapperIsUnwrapped(): void {
    $node = new TextInputNode([], 'text_input_interrupt', []);

    $output = $node->resume($this->resolved(['text' => 'from the text key']), new ParameterBag([]));

    $this->assertSame('from the text key', $output['text']);
    $this->assertSame(17, $output['length']);
  }

  /**
   * The `value` wrapper wins over `text` when an answer carries both.
   */
  public function testValueWrapperWinsOverTextWrapper(): void {
    $node = new TextInputNode([], 'text_input_interrupt', []);

    $output = $node->resume(
      $this->resolved(['value' => 'the value', 'text' => 'the text']),
      new ParameterBag([]),
    );

    $this->assertSame('the value', $output['text']);
  }

  /**
   * A non-stringable wrapped answer empties instead of raising a TypeError.
   */
  public function testNonScalarWrappedAnswerEmpties(): void {
    $node = new TextInputNode([], 'text_input_interrupt', []);

    $this->assertSame('', $node->resume($this->resolved(['value' => ['a']]), new ParameterBag([]))['text']);
    $this->assertSame('', $node->resume($this->resolved(['text' => ['a']]), new ParameterBag([]))['text']);
  }

  /**
   * A numeric answer is stringified rather than delivered as a number.
   *
   * The output schema declares `text` a string, and `length` is measured off
   * the same value, so the coercion has to happen before the count.
   */
  public function testScalarAnswerIsStringified(): void {
    $node = new TextInputNode([], 'text_input_interrupt', []);

    $output = $node->resume($this->resolved(['value' => 42]), new ParameterBag([]));

    $this->assertSame('42', $output['text']);
    $this->assertSame(2, $output['length']);
  }

  /**
   * An unrecognised answer shape yields an empty string, not NULL.
   */
  public function testUnrecognisedAnswerShapeYieldsEmptyText(): void {
    $node = new TextInputNode([], 'text_input_interrupt', []);

    $output = $node->resume($this->resolved(['unexpected' => 'shape']), new ParameterBag([]));

    $this->assertSame('', $output['text']);
    $this->assertSame(0, $output['length']);
  }

  /**
   * Length counts characters, not bytes.
   *
   * A byte count would misreport every non-ASCII answer against the same
   * `min_length`/`max_length` the operator configured in characters.
   */
  public function testLengthCountsCharactersNotBytes(): void {
    $node = new TextInputNode([], 'text_input_interrupt', []);

    $output = $node->resume($this->resolved('Grüße 😀'), new ParameterBag([]));

    $this->assertSame(7, $output['length']);
  }

  /**
   * An unstamped resolution time falls back to now rather than to NULL.
   */
  public function testMissingResolvedAtFallsBackToNow(): void {
    $node = new TextInputNode([], 'text_input_interrupt', []);
    $before = time();

    $output = $node->resume($this->resolved('hi', NULL), new ParameterBag([]));

    $responseTime = $output['response_time'];
    $this->assertIsInt($responseTime);
    $this->assertGreaterThanOrEqual($before, $responseTime);
  }

  /**
   * The execution context is accepted and does not alter the pause.
   */
  public function testExecutionContextIsAcceptedWithoutChangingThePause(): void {
    $node = new TextInputNode([], 'text_input_interrupt', []);
    $node->setExecutionContext(new ExecutionContextDTO([], 'wf', 'pipe', 'exec', 'node-1'));

    try {
      $node->process(new ParameterBag(['message' => 'Still asks']));
      $this->fail('The node must pause by throwing InterruptRequiredException.');
    }
    catch (InterruptRequiredException $e) {
      $message = $e->getInterruptMessage();
      $this->assertInstanceOf(HitlInterruptMessage::class, $message);
      $this->assertSame('Still asks', $message->getMessage());
    }
  }

  /**
   * Runs process() and returns the HITL message it paused with.
   *
   * @param array<string, mixed> $config
   *   The node parameters.
   */
  private function pause(array $config): HitlInterruptMessage {
    $node = new TextInputNode([], 'text_input_interrupt', []);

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
    $interrupt->method('getResolvedBy')->willReturn(9);
    $interrupt->method('getInterruptId')->willReturn('uuid-text');
    return $interrupt;
  }

}
