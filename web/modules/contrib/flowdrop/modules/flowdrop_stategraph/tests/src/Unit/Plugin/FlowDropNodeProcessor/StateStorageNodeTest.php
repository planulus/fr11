<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_stategraph\Unit\Plugin\FlowDropNodeProcessor;

use Drupal\Tests\UnitTestCase;
use Drupal\Tests\flowdrop\Traits\FlowDropArrayAssertionsTrait;
use Drupal\flowdrop\DTO\ParameterBag;
use Drupal\flowdrop_stategraph\Plugin\FlowDropNodeProcessor\StateStorageNode;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Tests the StateStorageNode processor's four supported operations.
 *
 * Almost nothing here throws: every input is coerced and an unrecognized
 * operation falls through to `get`, so these tests pin the coercions — a silent
 * coercion is exactly how a state write lands under the wrong key. The two
 * exceptions are `delete` and `clear`, which are refused outright.
 *
 * The processor is pure. It reads the graph state's `data` map out of the
 * injected `__data__` parameter and returns a *delta* under
 * `state_update.data` — the smallest nested map naming only what changed. That
 * shape is the contract: `data` is folded in by the merge reducer, which adds
 * rather than replaces, so a whole-map write double-counts. Several assertions
 * below exist only to pin the delta rather than the resulting value, and
 * StateStorageReductionTest proves the two compose.
 *
 * Three outputs asserted below — `count`, `previous_value` and `amount` — are
 * emitted by process() but declared in neither getOutputSchema() nor the
 * shipped node type, so exposure filtering strips them before they reach a
 * downstream node. They are pinned here as the processor's own return contract,
 * which is all they currently are.
 *
 * Covers spec-registry: SG-1 (the delta must suit the field's reducer),
 * SG-2 (the `__data__` consumption side), SG-3
 *
 * @group flowdrop_stategraph
 */
#[Group('flowdrop_stategraph')]
#[CoversClass(StateStorageNode::class)]
class StateStorageNodeTest extends UnitTestCase {

  use FlowDropArrayAssertionsTrait;

  /**
   * Creates the processor under test.
   *
   * @return \Drupal\flowdrop_stategraph\Plugin\FlowDropNodeProcessor\StateStorageNode
   *   The processor instance.
   */
  private function processor(): StateStorageNode {
    return new StateStorageNode([], 'state_storage', ['id' => 'state_storage']);
  }

  /**
   * Runs the processor over the given parameters.
   *
   * @param array<string, mixed> $params
   *   The parameters, as the runtime would hand them over.
   *
   * @return array<string, mixed>
   *   The processor output.
   */
  private function runNode(array $params): array {
    return $this->processor()->process(new ParameterBag($params));
  }

  /**
   * Tests the static factory builds a working instance.
   *
   * The factory takes no services, so this pins that it stays that way: a
   * dependency added here would have to be registered before the node could
   * run at all.
   */
  public function testCreateFactoryBuildsWorkingInstance(): void {
    $container = $this->createMock(ContainerInterface::class);
    $container->expects($this->never())->method('get');

    $processor = StateStorageNode::create($container, [], 'state_storage', ['id' => 'state_storage']);

    $this->assertInstanceOf(StateStorageNode::class, $processor);
    $this->assertSame('get', $processor->process(new ParameterBag([]))['operation']);
  }

  /**
   * Tests set writes a delta naming only the key it touched.
   */
  public function testSetStoresFlatKey(): void {
    $result = $this->runNode([
      'operation' => 'set',
      'key' => 'greeting',
      'value' => 'hello',
      '__data__' => ['kept' => 1],
    ]);

    $this->assertSame('set', $result['operation']);
    $this->assertSame('hello', $result['value']);
    $this->assertSame('greeting', $result['key']);
    $this->assertTrue($result['exists']);

    // The update names ONLY the key that changed. `kept` is absent, not
    // repeated: the merge reducer adds what arrives and leaves the rest alone,
    // so re-sending the whole map is both redundant and — for a list — the
    // thing that double-counts.
    $data = $this->assertArrayPathArray($result, 'state_update.data');
    $this->assertSame(['greeting' => 'hello'], $data);
  }

  /**
   * Tests set creates intermediate arrays for a dot-notation key.
   */
  public function testSetCreatesNestedIntermediates(): void {
    $result = $this->runNode([
      'operation' => 'set',
      'key' => 'user.profile.name',
      'value' => 'Ada',
      '__data__' => [],
    ]);

    $this->assertSame(
      ['user' => ['profile' => ['name' => 'Ada']]],
      $this->assertArrayPathArray($result, 'state_update.data'),
    );
  }

  /**
   * Tests the delta names the path regardless of what is stored there.
   *
   * The node no longer inspects the stored shape before writing: it emits the
   * path it was asked for and lets the reducer resolve the collision, which
   * replaces the scalar with the incoming map. Pinned because the previous
   * implementation built this result itself, and the outcome has to be the same
   * either way.
   */
  public function testSetDeltaNamesThePathOverStoredScalar(): void {
    $result = $this->runNode([
      'operation' => 'set',
      'key' => 'user.name',
      'value' => 'Ada',
      '__data__' => ['user' => 'not-an-array'],
    ]);

    $this->assertSame(
      ['user' => ['name' => 'Ada']],
      $this->assertArrayPathArray($result, 'state_update.data'),
    );
  }

  /**
   * Tests an empty key writes to the empty-string key rather than nowhere.
   *
   * `explode('.', '')` yields `['']`, so a keyless set is a set under `''`.
   * Documented here because "no key" reads like a no-op and is not one: the
   * value lands in state where nothing will ever read it back by name.
   */
  public function testSetWithEmptyKeyWritesToTheEmptyStringKey(): void {
    $result = $this->runNode([
      'operation' => 'set',
      'value' => 'orphan',
      '__data__' => [],
    ]);

    $this->assertSame(['' => 'orphan'], $this->assertArrayPathArray($result, 'state_update.data'));
  }

  /**
   * Tests get returns a stored value and reports it as existing.
   */
  public function testGetReturnsStoredValue(): void {
    $result = $this->runNode([
      'operation' => 'get',
      'key' => 'greeting',
      'default' => 'fallback',
      '__data__' => ['greeting' => 'hello'],
    ]);

    $this->assertSame('hello', $result['value']);
    $this->assertTrue($result['exists']);
    // A read must not ask the orchestrator to write anything.
    $this->assertArrayNotHasKey('state_update', $result);
  }

  /**
   * Tests get falls back to the default for a missing key.
   */
  public function testGetFallsBackToDefault(): void {
    $result = $this->runNode([
      'operation' => 'get',
      'key' => 'absent',
      'default' => 'fallback',
      '__data__' => ['greeting' => 'hello'],
    ]);

    $this->assertSame('fallback', $result['value']);
    $this->assertFalse($result['exists']);
  }

  /**
   * Tests a stored NULL is reported as existing and does not take the default.
   *
   * The distinction the second half of the `exists` expression buys: a key
   * holding NULL is present, so `get` returns NULL rather than the caller's
   * default. Without `hasNestedKey()` the two cases would be identical and a
   * deliberately-nulled key would silently re-acquire its default.
   */
  public function testGetDistinguishesStoredNullFromMissing(): void {
    $result = $this->runNode([
      'operation' => 'get',
      'key' => 'cleared',
      'default' => 'fallback',
      '__data__' => ['cleared' => NULL],
    ]);

    $this->assertNull($result['value']);
    $this->assertTrue($result['exists']);
  }

  /**
   * Tests get descends a dot-notation path.
   */
  public function testGetReadsNestedPath(): void {
    $result = $this->runNode([
      'operation' => 'get',
      'key' => 'user.profile.name',
      '__data__' => ['user' => ['profile' => ['name' => 'Ada']]],
    ]);

    $this->assertSame('Ada', $result['value']);
    $this->assertTrue($result['exists']);
  }

  /**
   * Tests a path that runs into a scalar mid-way reads as missing.
   */
  public function testGetTreatsScalarMidPathAsMissing(): void {
    $result = $this->runNode([
      'operation' => 'get',
      'key' => 'user.profile.name',
      'default' => 'fallback',
      '__data__' => ['user' => ['profile' => 'not-an-array']],
    ]);

    $this->assertSame('fallback', $result['value']);
    $this->assertFalse($result['exists']);
  }

  /**
   * Tests an unknown operation falls through to get.
   *
   * The `default` arm of the match. It matters because `operation` ships
   * required with an enum: anything that reaches here came from a runtime
   * value or a hand-edited workflow, and it reads state instead of failing.
   */
  public function testUnknownOperationFallsThroughToGet(): void {
    $result = $this->runNode([
      'operation' => 'upsert',
      'key' => 'greeting',
      '__data__' => ['greeting' => 'hello'],
    ]);

    $this->assertSame('get', $result['operation']);
    $this->assertSame('hello', $result['value']);
    $this->assertArrayNotHasKey('state_update', $result);
  }

  /**
   * Tests a missing operation defaults to get.
   */
  public function testMissingOperationDefaultsToGet(): void {
    $result = $this->runNode(['key' => 'greeting', '__data__' => ['greeting' => 'hello']]);

    $this->assertSame('get', $result['operation']);
    $this->assertSame('hello', $result['value']);
  }

  /**
   * Tests append initializes a list when the key is absent.
   */
  public function testAppendInitializesMissingKeyAsList(): void {
    $result = $this->runNode([
      'operation' => 'append',
      'key' => 'log',
      'value' => 'first',
      '__data__' => [],
    ]);

    $this->assertSame(['first'], $result['value']);
    $this->assertSame(1, $result['count']);
    $this->assertTrue($result['exists']);
    $this->assertSame(
      ['log' => ['first']],
      $this->assertArrayPathArray($result, 'state_update.data'),
    );
  }

  /**
   * Tests append sends ONLY the new item when a list is already stored.
   *
   * The heart of the fix. `value` reports the whole list because that is what
   * the author wants downstream, but the state update carries one element and
   * lets the reducer concatenate. Sending `['first', 'second']` here is what
   * produced 2^n - 1 growth, so this assertion is the regression guard.
   */
  public function testAppendSendsOnlyTheNewItemForStoredList(): void {
    $result = $this->runNode([
      'operation' => 'append',
      'key' => 'log',
      'value' => 'second',
      '__data__' => ['log' => ['first']],
    ]);

    $this->assertSame(['first', 'second'], $result['value']);
    $this->assertSame(2, $result['count']);
    $this->assertSame(
      ['log' => ['second']],
      $this->assertArrayPathArray($result, 'state_update.data'),
    );
  }

  /**
   * Tests append sends the COMPLETE list when a scalar is already stored.
   *
   * The one case a delta cannot express. The reducer replaces a stored scalar
   * with whatever array arrives rather than descending into it, so a
   * one-element delta would drop `first` entirely. Sending the full list is
   * correct here precisely because a scalar base is replaced wholesale.
   */
  public function testAppendSendsTheWholeListOverStoredScalar(): void {
    $result = $this->runNode([
      'operation' => 'append',
      'key' => 'log',
      'value' => 'second',
      '__data__' => ['log' => 'first'],
    ]);

    $this->assertSame(['first', 'second'], $result['value']);
    $this->assertSame(2, $result['count']);
    $this->assertSame(
      ['log' => ['first', 'second']],
      $this->assertArrayPathArray($result, 'state_update.data'),
    );
  }

  /**
   * Tests append builds a nested delta for a dot-notation key.
   */
  public function testAppendSendsNestedDelta(): void {
    $result = $this->runNode([
      'operation' => 'append',
      'key' => 'stats.log',
      'value' => 'b',
      '__data__' => ['stats' => ['log' => ['a']]],
    ]);

    $this->assertSame(['a', 'b'], $result['value']);
    $this->assertSame(
      ['stats' => ['log' => ['b']]],
      $this->assertArrayPathArray($result, 'state_update.data'),
    );
  }

  /**
   * Tests increment starts from zero when the key is absent.
   */
  public function testIncrementStartsFromZeroWhenAbsent(): void {
    $result = $this->runNode([
      'operation' => 'increment',
      'key' => 'hits',
      '__data__' => [],
    ]);

    $this->assertSame(1, $result['value']);
    $this->assertSame(0, $result['previous_value']);
    $this->assertSame(1, $result['amount']);
    $this->assertTrue($result['exists']);
  }

  /**
   * Tests increment discards a non-numeric existing value.
   */
  public function testIncrementResetsNonNumericExistingValue(): void {
    $result = $this->runNode([
      'operation' => 'increment',
      'key' => 'hits',
      'amount' => 5,
      '__data__' => ['hits' => 'not-a-number'],
    ]);

    $this->assertSame(5, $result['value']);
    $this->assertSame(0, $result['previous_value']);
  }

  /**
   * Tests increment adds to a numeric string without stringifying the result.
   */
  public function testIncrementAddsToNumericString(): void {
    $result = $this->runNode([
      'operation' => 'increment',
      'key' => 'hits',
      '__data__' => ['hits' => '41'],
    ]);

    $this->assertSame(42, $result['value']);
    // The previous value is reported as stored, unconverted.
    $this->assertSame('41', $result['previous_value']);
  }

  /**
   * Tests a float amount increments by that float.
   */
  public function testIncrementAcceptsFloatAmount(): void {
    $result = $this->runNode([
      'operation' => 'increment',
      'key' => 'ratio',
      'amount' => 0.5,
      '__data__' => ['ratio' => 1],
    ]);

    $this->assertSame(1.5, $result['value']);
    $this->assertSame(0.5, $result['amount']);
  }

  /**
   * Tests a numeric-string amount is coerced to a number, not to the default.
   */
  public function testIncrementCoercesNumericStringAmount(): void {
    $result = $this->runNode([
      'operation' => 'increment',
      'key' => 'hits',
      'amount' => '3',
      '__data__' => [],
    ]);

    $this->assertSame(3, $result['value']);
    $this->assertSame(3, $result['amount']);
  }

  /**
   * Tests a non-numeric amount silently falls back to a step of one.
   *
   * The coercion most likely to surprise: a bad dynamic input does not fail
   * the node, it increments by 1.
   */
  public function testIncrementFallsBackToOneForNonNumericAmount(): void {
    $result = $this->runNode([
      'operation' => 'increment',
      'key' => 'hits',
      'amount' => 'lots',
      '__data__' => ['hits' => 10],
    ]);

    $this->assertSame(11, $result['value']);
    $this->assertSame(1, $result['amount']);
  }

  /**
   * Tests increment writes through a dot-notation path.
   */
  public function testIncrementWritesNestedPath(): void {
    $result = $this->runNode([
      'operation' => 'increment',
      'key' => 'stats.hits',
      '__data__' => ['stats' => ['hits' => 2]],
    ]);

    $this->assertSame(
      ['stats' => ['hits' => 3]],
      $this->assertArrayPathArray($result, 'state_update.data'),
    );
  }

  /**
   * Tests delete is refused loudly rather than silently doing nothing.
   *
   * It shipped for releases as a no-op: the node returned the map minus the
   * key and the merge reducer put the key straight back, while the outputs
   * reported `was_present: TRUE`. Removal cannot be expressed through an
   * additive reducer, so the operation throws until a channel for it exists.
   * A \RuntimeException is the node-error contract, so this routes to an error
   * edge instead of looking like it worked.
   */
  public function testDeleteIsRefused(): void {
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('"delete" operation is not supported');

    $this->runNode([
      'operation' => 'delete',
      'key' => 'greeting',
      '__data__' => ['greeting' => 'hello'],
    ]);
  }

  /**
   * Tests clear is refused loudly for the same reason.
   *
   * Worse than delete in practice: merging an empty overlay is definitionally
   * a no-op, so a workflow resetting state between iterations kept every
   * earlier value and compounded across runs.
   */
  public function testClearIsRefused(): void {
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('"clear" operation is not supported');

    $this->runNode([
      'operation' => 'clear',
      '__data__' => ['a' => 1, 'b' => 2],
    ]);
  }

  /**
   * Tests the refusal explains itself rather than just failing.
   *
   * The message is what a workflow author sees on the error edge, and these
   * two operations were documented for long enough that "not supported" alone
   * would read as a bug rather than a decision.
   */
  public function testRefusalMessageNamesTheReason(): void {
    try {
      $this->runNode(['operation' => 'clear', '__data__' => []]);
      $this->fail('Expected the refused operation to throw.');
    }
    catch (\RuntimeException $e) {
      $this->assertStringContainsString('merge reducer', $e->getMessage());
      $this->assertStringContainsString('silently do nothing', $e->getMessage());
    }
  }

  /**
   * Tests a scalar key is stringified rather than rejected.
   */
  public function testScalarKeyIsStringified(): void {
    $result = $this->runNode([
      'operation' => 'set',
      'key' => 7,
      'value' => 'seven',
      '__data__' => [],
    ]);

    $this->assertSame('7', $result['key']);
    $this->assertSame(['7' => 'seven'], $this->assertArrayPathArray($result, 'state_update.data'));
  }

  /**
   * Tests a non-scalar key degrades to the empty key.
   *
   * An array arriving on the `key` port cannot be stringified, so the write
   * lands under `''` — the same nowhere-useful slot as a keyless set. Pinned
   * because nothing about the output says the key was thrown away.
   */
  public function testNonScalarKeyDegradesToEmptyKey(): void {
    $result = $this->runNode([
      'operation' => 'set',
      'key' => ['not', 'a', 'key'],
      'value' => 'lost',
      '__data__' => [],
    ]);

    $this->assertSame('', $result['key']);
    $this->assertSame(['' => 'lost'], $this->assertArrayPathArray($result, 'state_update.data'));
  }

  /**
   * Tests a non-array __data__ is treated as an empty map.
   *
   * `__data__` is injected by the orchestrator, so a non-array only arrives
   * when the node runs outside a state graph — where there is no state at all
   * and starting from empty is the only honest answer.
   */
  public function testNonArrayInjectedDataIsTreatedAsEmpty(): void {
    $result = $this->runNode([
      'operation' => 'set',
      'key' => 'greeting',
      'value' => 'hello',
      '__data__' => 'not-an-array',
    ]);

    $this->assertSame(
      ['greeting' => 'hello'],
      $this->assertArrayPathArray($result, 'state_update.data'),
    );
  }

  /**
   * Tests integer keys in the injected map are normalized to strings.
   */
  public function testIntegerKeysInInjectedDataAreNormalized(): void {
    $result = $this->runNode([
      'operation' => 'get',
      'key' => '0',
      '__data__' => [0 => 'zeroth'],
    ]);

    $this->assertSame('zeroth', $result['value']);
    $this->assertTrue($result['exists']);
  }

  /**
   * Tests the parameter schema declares the operation enum and hides __data__.
   */
  public function testParameterSchemaDeclaresOperationsAndHidesInjectedData(): void {
    $schema = $this->processor()->getParameterSchema();

    $this->assertSame(['operation'], $this->assertArrayPath($schema, 'required'));
    // The enum is what the node type form offers. `delete` and `clear` are
    // absent because they cannot be implemented, not because they were
    // forgotten — offering an operation that throws would be worse than the
    // no-op it replaced.
    $this->assertSame(
      ['set', 'get', 'append', 'increment'],
      $this->assertArrayPath($schema, 'properties.operation.enum'),
    );
    // The injected parameter must never be offered as an author-facing field.
    $this->assertSame('hidden', $this->assertArrayPath($schema, 'properties.__data__.format'));
  }

  /**
   * Tests the output schema ships state_update hidden by default.
   *
   * The half a node type cannot supply on its own: exposure resolves from
   * config, but the node type form and generator seed a fresh entity from this
   * suggestion, so the engine channel has to declare itself hidden here too or
   * a regenerated entity puts it back on the canvas.
   */
  public function testOutputSchemaShipsStateUpdateHiddenByDefault(): void {
    $schema = $this->processor()->getOutputSchema();
    $properties = $this->assertArrayPathArray($schema, 'properties');

    $this->assertSame(
      ['value', 'key', 'operation', 'exists', 'state_update'],
      array_keys($properties),
    );
    $this->assertFalse(
      $this->assertArrayPath($schema, 'properties.state_update.x-exposed-by-default'),
    );
  }

}
