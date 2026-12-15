<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_interrupt\Unit\Plugin\FlowDropNodeProcessor;

use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop\DTO\ExecutionContextDTO;
use Drupal\flowdrop\DTO\ParameterBag;
use Drupal\flowdrop_interrupt\Enum\InterruptType;
use Drupal\flowdrop_interrupt\Exception\InterruptRequiredException;
use Drupal\flowdrop_interrupt\Message\HitlInterruptMessage;
use Drupal\flowdrop_interrupt\Plugin\FlowDropNodeProcessor\FormInputNode;
use Drupal\flowdrop_orchestration\DTO\ResolvedInterruptInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the pause payload and answer handling of the form input node.
 *
 * This is the widest of the HITL nodes: the operator supplies the JSON Schema
 * verbatim and it becomes the interrupt's schema unchanged. That pass-through
 * is the behaviour worth pinning, because the same schema is what
 * `SchemaFormHandler` later renders the resolve form from AND what
 * `FlowDropSchemaFormBuilder::validateValue()` validates the submission
 * against — a node that reshaped it would silently change what the operator
 * is allowed to answer.
 *
 * The one transformation the node does make is stringifying the schema's top
 * level keys, which keeps the declared `array<string, mixed>` shape true even
 * when the schema arrives from an upstream port as a list.
 *
 * spec-registry: INT-19 (every HITL shape is `SchemaForm`-typed, not
 * `ExternalCall`)
 * spec-registry: INT-18 (an open-ended HITL prompt carries no expiry and is
 * therefore never swept)
 *
 * @group flowdrop_interrupt
 */
#[Group('flowdrop_interrupt')]
#[CoversClass(FormInputNode::class)]
class FormInputNodeTest extends UnitTestCase {

  /**
   * The pause carries the default prompt and an unbounded, SchemaForm shape.
   */
  public function testPauseDefaultsToSchemaFormWithNoExpiry(): void {
    $message = $this->pause([]);

    $this->assertSame(InterruptType::SchemaForm, $message->getType());
    $this->assertSame('Please fill out the form', $message->getMessage());
    $this->assertSame([], $message->schema);
    $this->assertNull($message->defaultValue);
    $this->assertNull($message->expiresIn);
  }

  /**
   * The exception is the pause, and carries an empty resume context.
   */
  public function testProcessAlwaysPausesAndNeverReturns(): void {
    $node = new FormInputNode([], 'form_input', []);

    try {
      $node->process(new ParameterBag(['message' => 'Fill this in']));
      $this->fail('The node must pause by throwing InterruptRequiredException.');
    }
    catch (InterruptRequiredException $e) {
      $this->assertSame('Workflow paused for user form input', $e->getMessage());
      $this->assertSame([], $e->getExecutionContext());
      $this->assertNull(
        $e->getInterrupt(),
        'This is the message shape — the entity is persisted by the subscriber, not by the node.',
      );
    }
  }

  /**
   * The operator's schema reaches the interrupt untouched.
   */
  public function testSchemaIsPassedThroughVerbatim(): void {
    $authored = [
      'type' => 'object',
      'properties' => [
        'name' => ['type' => 'string', 'title' => 'Name', 'minLength' => 2],
        'age' => ['type' => 'integer', 'minimum' => 0],
      ],
      'required' => ['name'],
    ];

    $this->assertSame($authored, $this->pause(['schema' => $authored])->schema);
  }

  /**
   * A list-shaped schema survives the key normalisation with its values.
   *
   * A schema arriving from an upstream port is not guaranteed to be an
   * associative array. The node stringifies each key on the way in, which
   * satisfies the message DTO's declared `array<string, mixed>` at the type
   * level; PHP then normalises the numeric strings straight back to integers,
   * so the runtime keys are unchanged. What matters — and what is pinned here
   * — is that nothing is dropped or reordered on the way through.
   */
  public function testListShapedSchemaSurvivesKeyNormalisation(): void {
    $schema = $this->pause(['schema' => ['first', 'second']])->schema;

    $this->assertSame(['first', 'second'], array_values($schema));
    $this->assertCount(2, $schema);
  }

  /**
   * A non-array schema degrades to an empty schema rather than crashing.
   *
   * `SchemaFormHandler` substitutes a bare `['type' => 'object']` for an
   * empty `schema_form` schema, so the operator still gets a resolvable
   * prompt instead of a fatal in the inbox.
   */
  public function testNonArraySchemaDegradesToEmpty(): void {
    $this->assertSame([], $this->pause(['schema' => '{"type":"object"}'])->schema);
    $this->assertSame([], $this->pause(['schema' => NULL])->schema);
  }

  /**
   * Default values are carried only when there are some.
   *
   * An empty array would be a pre-fill of nothing; NULL is what tells the
   * widget builder there is no default at all.
   */
  public function testDefaultValuesAreOnlyCarriedWhenPresent(): void {
    $defaults = ['name' => 'Alice', 'age' => 30];

    $this->assertSame($defaults, $this->pause(['default_values' => $defaults])->defaultValue);
    $this->assertNull($this->pause(['default_values' => []])->defaultValue);
    $this->assertNull($this->pause([])->defaultValue);
  }

  /**
   * A non-array default_values falls away instead of reaching the widget.
   */
  public function testNonArrayDefaultValuesFallAway(): void {
    $this->assertNull($this->pause(['default_values' => 'Alice'])->defaultValue);
  }

  /**
   * The prompt message is the operator's when set.
   */
  public function testMessageOverridesTheDefaultPrompt(): void {
    $this->assertSame('Tell us about the order', $this->pause(['message' => 'Tell us about the order'])->getMessage());
  }

  /**
   * A nested answer is delivered downstream unchanged.
   *
   * Only the schema's author knows the shape, so reshaping it here would
   * corrupt it — the node's whole contribution is the pass-through.
   */
  public function testNestedAnswerIsDeliveredVerbatim(): void {
    $node = new FormInputNode([], 'form_input', []);
    $answer = [
      'name' => 'Alice',
      'address' => ['city' => 'Berlin', 'postcode' => '10115'],
      'tags' => ['a', 'b'],
    ];

    $output = $node->resume($this->resolved($answer), new ParameterBag([]));

    $this->assertSame($answer, $output['data']);
    $this->assertSame('uuid-form', $output['interrupt_id']);
    $this->assertSame(9, $output['user_id']);
  }

  /**
   * An empty answer is an empty object, not a missing one.
   */
  public function testEmptyAnswerYieldsAnEmptyDataObject(): void {
    $node = new FormInputNode([], 'form_input', []);

    $this->assertSame([], $node->resume($this->resolved([]), new ParameterBag([]))['data']);
  }

  /**
   * A NULL answer collapses to an empty object rather than to NULL.
   *
   * The output schema declares `data` an object, so a NULL would be a schema
   * violation delivered to every downstream port.
   */
  public function testNullAnswerCollapsesToAnEmptyDataObject(): void {
    $node = new FormInputNode([], 'form_input', []);

    $this->assertSame([], $node->resume($this->resolved(NULL), new ParameterBag([]))['data']);
  }

  /**
   * An anonymous resolution reports no user rather than a zero uid.
   */
  public function testAnonymousResolutionReportsNoUser(): void {
    $node = new FormInputNode([], 'form_input', []);
    $interrupt = $this->createMock(ResolvedInterruptInterface::class);
    $interrupt->method('getResponseData')->willReturn(['ok' => TRUE]);
    $interrupt->method('getResolvedAt')->willReturn(1700000000);
    $interrupt->method('getResolvedBy')->willReturn(NULL);
    $interrupt->method('getInterruptId')->willReturn('uuid-anon');

    $output = $node->resume($interrupt, new ParameterBag([]));

    $this->assertNull($output['user_id']);
  }

  /**
   * An unstamped resolution time falls back to now rather than to NULL.
   */
  public function testMissingResolvedAtFallsBackToNow(): void {
    $node = new FormInputNode([], 'form_input', []);
    $before = time();

    $output = $node->resume($this->resolved(['ok' => TRUE], NULL), new ParameterBag([]));

    $responseTime = $output['response_time'];
    $this->assertIsInt($responseTime);
    $this->assertGreaterThanOrEqual($before, $responseTime);
  }

  /**
   * The execution context is accepted and does not alter the pause.
   */
  public function testExecutionContextIsAcceptedWithoutChangingThePause(): void {
    $node = new FormInputNode([], 'form_input', []);
    $node->setExecutionContext(new ExecutionContextDTO([], 'wf', 'pipe', 'exec', 'node-1'));

    try {
      $node->process(new ParameterBag(['schema' => ['type' => 'object']]));
      $this->fail('The node must pause by throwing InterruptRequiredException.');
    }
    catch (InterruptRequiredException $e) {
      $message = $e->getInterruptMessage();
      $this->assertInstanceOf(HitlInterruptMessage::class, $message);
      $this->assertSame(['type' => 'object'], $message->schema);
    }
  }

  /**
   * Runs process() and returns the HITL message it paused with.
   *
   * @param array<string, mixed> $config
   *   The node parameters.
   */
  private function pause(array $config): HitlInterruptMessage {
    $node = new FormInputNode([], 'form_input', []);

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
    $interrupt->method('getInterruptId')->willReturn('uuid-form');
    return $interrupt;
  }

}
