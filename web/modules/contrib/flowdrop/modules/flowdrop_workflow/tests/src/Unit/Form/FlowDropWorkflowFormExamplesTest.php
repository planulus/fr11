<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_workflow\Unit\Form;

use Drupal\flowdrop_workflow\Form\FlowDropWorkflowForm;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Tests the pure example parse/format/classify helpers on the workflow form.
 *
 * These drive the exposed-input examples widget: classifying a port data type,
 * coercing one-per-line textarea input to typed values, reporting un-coercible
 * lines, and rendering stored values back to textarea text. The methods are
 * protected and pure, exercised here via a reflection shim.
 *
 * @group flowdrop_workflow
 */
#[CoversClass(FlowDropWorkflowForm::class)]
class FlowDropWorkflowFormExamplesTest extends UnitTestCase {

  /**
   * Invokes a protected static method on the form class.
   */
  private static function call(string $method, mixed ...$args): mixed {
    $ref = new \ReflectionMethod(FlowDropWorkflowForm::class, $method);
    return $ref->invoke(NULL, ...$args);
  }

  /**
   * Invokes parseExamplesText() and narrows its tagged result array.
   *
   * @return array<string, mixed>
   *   The values/errors result array.
   */
  private function parse(string $raw, string $dataType): array {
    $result = self::call('parseExamplesText', $raw, $dataType);
    $this->assertIsArray($result);
    $shaped = [];
    foreach ($result as $key => $value) {
      $shaped[(string) $key] = $value;
    }
    return $shaped;
  }

  /**
   * The form keeps a stored `turn`/`meta` it has no widget for.
   *
   * The admin form rebuilds every exposure entry from its own working copy
   * on save, so a key it does not carry is a key a save deletes. Covers
   * spec-registry: MAN-24 (the form path stores them too).
   */
  public function testTurnAndMetaSurviveTheFormsWorkingCopy(): void {
    $narrowed = self::call('narrowEntries', [
      ['name' => 'message', 'node_id' => 'chat_in', 'port' => 'message', 'turn' => 'message'],
      ['name' => 'history', 'node_id' => 'chat_in', 'port' => 'history', 'turn' => 'history', 'meta' => ['limit' => 3]],
      ['name' => 'plain', 'node_id' => 'calc', 'port' => 'values', 'turn' => '', 'meta' => []],
    ]);
    $this->assertSame([
      ['name' => 'message', 'node_id' => 'chat_in', 'port' => 'message', 'turn' => 'message'],
      ['name' => 'history', 'node_id' => 'chat_in', 'port' => 'history', 'turn' => 'history', 'meta' => ['limit' => 3]],
      ['name' => 'plain', 'node_id' => 'calc', 'port' => 'values'],
    ], $narrowed);
  }

  /**
   * Data types map to the expected parsing kind.
   */
  public function testExampleKind(): void {
    $this->assertSame('integer', self::call('exampleKind', 'integer'));
    $this->assertSame('integer', self::call('exampleKind', 'INT'));
    $this->assertSame('number', self::call('exampleKind', 'float'));
    $this->assertSame('boolean', self::call('exampleKind', 'boolean'));
    $this->assertSame('json', self::call('exampleKind', 'object'));
    $this->assertSame('json', self::call('exampleKind', 'array'));
    $this->assertSame('string', self::call('exampleKind', 'string'));
    $this->assertSame('string', self::call('exampleKind', ''));
    // `mixed`/`any` are their own kind since they became declared
    // no-constraint types in the value checker (spec-registry MAN-16). The
    // examples path is unaffected in behaviour: neither examplesHelp() nor
    // the parser has a `mixed` arm, so both still take the same `default`
    // as `string` and an unconstrained port's examples are stored as the
    // raw typed line — pinned by testParseMixedExamplesLikeStrings() below.
    $this->assertSame('mixed', self::call('exampleKind', 'any'));
    $this->assertSame('mixed', self::call('exampleKind', 'mixed'));
  }

  /**
   * A `mixed` port parses its examples exactly the way a `string` port does.
   *
   * `exampleKind()` started returning a distinct `mixed` kind when the value
   * checker learned that `mixed`/`any` constrain nothing. That is a checker
   * concern; the examples textarea has no `mixed` arm and must keep falling
   * through to the string default rather than acquiring new behaviour by
   * accident.
   */
  public function testParseMixedExamplesLikeStrings(): void {
    $mixed = $this->parse("a@b.com\n\n c@d.com \n", 'mixed');
    $string = $this->parse("a@b.com\n\n c@d.com \n", 'string');
    $this->assertSame($string, $mixed);
    $this->assertSame(['a@b.com', 'c@d.com'], $mixed['values']);
    $this->assertSame([], $mixed['errors']);
  }

  /**
   * String examples pass through one-per-line; blank lines are dropped.
   */
  public function testParseStringExamples(): void {
    $result = $this->parse("a@b.com\n\n c@d.com \n", 'string');
    $this->assertSame(['a@b.com', 'c@d.com'], $result['values']);
    $this->assertSame([], $result['errors']);
  }

  /**
   * Integer examples coerce; non-integers are reported by line number.
   */
  public function testParseIntegerExamplesWithError(): void {
    $result = $this->parse("1\nabc\n-3", 'integer');
    $this->assertSame([1, -3], $result['values']);
    $this->assertSame([2], $result['errors']);
  }

  /**
   * Number examples coerce to int or float.
   */
  public function testParseNumberExamples(): void {
    $result = $this->parse("1.5\n2\nx", 'number');
    $this->assertSame([1.5, 2], $result['values']);
    $this->assertSame([3], $result['errors']);
  }

  /**
   * Boolean examples accept true/false/1/0 case-insensitively.
   */
  public function testParseBooleanExamples(): void {
    $result = $this->parse("true\nFALSE\n1\n0\nyes", 'boolean');
    $this->assertSame([TRUE, FALSE, TRUE, FALSE], $result['values']);
    $this->assertSame([5], $result['errors']);
  }

  /**
   * JSON examples decode; malformed JSON is reported.
   */
  public function testParseJsonExamples(): void {
    $result = $this->parse('{"id": 1}' . "\n" . '[1, 2]' . "\n" . '{bad}', 'object');
    $this->assertSame([['id' => 1], [1, 2]], $result['values']);
    $this->assertSame([3], $result['errors']);
  }

  /**
   * Stored values render back to one-per-line textarea text.
   */
  public function testFormatExamplesText(): void {
    $this->assertSame("a\nb", self::call('formatExamplesText', ['a', 'b'], 'string'));
    $this->assertSame("true\nfalse", self::call('formatExamplesText', [TRUE, FALSE], 'boolean'));
    $this->assertSame('{"id":1}', self::call('formatExamplesText', [['id' => 1]], 'object'));
  }

  /**
   * A format → parse round-trip preserves typed values.
   */
  public function testRoundTrip(): void {
    $original = [['id' => 1], ['id' => 2]];
    $text = self::call('formatExamplesText', $original, 'array');
    $this->assertIsString($text);
    $this->assertSame($original, $this->parse($text, 'array')['values']);
  }

  /**
   * Type matching flags examples that no longer fit their port type.
   */
  public function testExampleMatchesType(): void {
    $this->assertTrue(self::call('exampleMatchesType', 3, 'integer'));
    $this->assertFalse(self::call('exampleMatchesType', 'abc', 'integer'));
    $this->assertTrue(self::call('exampleMatchesType', ['a'], 'array'));
    $this->assertFalse(self::call('exampleMatchesType', 'x', 'array'));
    $this->assertTrue(self::call('exampleMatchesType', TRUE, 'boolean'));
  }

  /**
   * NarrowEntries() round-trips the `required` flag on a cached entry.
   *
   * `required` joins the six-key allowlist (name/node_id/port/title/
   * description/examples) narrowEntries() already narrows a cached entry
   * down to; a truthy flag survives, a falsy or absent one is omitted rather
   * than persisted as an explicit FALSE.
   *
   * Covers spec-registry: MAN-15 (authoring form round-trips `required`).
   */
  public function testNarrowEntriesRoundTripsRequiredFlag(): void {
    $raw = [
      ['name' => 'a', 'node_id' => 'n1', 'port' => 'p1', 'required' => TRUE],
      ['name' => 'b', 'node_id' => 'n1', 'port' => 'p2', 'required' => FALSE],
      ['name' => 'c', 'node_id' => 'n1', 'port' => 'p3'],
    ];

    $result = self::call('narrowEntries', $raw);
    $this->assertIsArray($result);
    $entries = array_values($result);
    $this->assertCount(3, $entries);
    $this->assertIsArray($entries[0]);
    $this->assertIsArray($entries[1]);
    $this->assertIsArray($entries[2]);

    $this->assertTrue($entries[0]['required']);
    $this->assertArrayNotHasKey('required', $entries[1]);
    $this->assertArrayNotHasKey('required', $entries[2]);
  }

}
