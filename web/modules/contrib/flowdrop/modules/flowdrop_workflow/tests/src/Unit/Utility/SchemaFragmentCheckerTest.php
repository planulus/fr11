<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_workflow\Unit\Utility;

use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop_workflow\Utility\SchemaFragmentChecker;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Tests value checking against FlowDrop Schema contract fragments.
 *
 * @group flowdrop_workflow
 */
#[CoversClass(SchemaFragmentChecker::class)]
class SchemaFragmentCheckerTest extends UnitTestCase {

  /**
   * Declared data types collapse onto checking kinds, aliases included.
   */
  public function testKindClassification(): void {
    $this->assertSame('integer', SchemaFragmentChecker::kind('int'));
    $this->assertSame('number', SchemaFragmentChecker::kind('Float'));
    $this->assertSame('boolean', SchemaFragmentChecker::kind(' bool '));
    $this->assertSame('json', SchemaFragmentChecker::kind('object'));
    $this->assertSame('json', SchemaFragmentChecker::kind('list'));
    $this->assertSame('string', SchemaFragmentChecker::kind('string'));
    $this->assertSame('string', SchemaFragmentChecker::kind('something_custom'));
    // `mixed`/`any` are declared no-constraint types, not unknown ones — they
    // must NOT land on the `string` default alongside something_custom.
    $this->assertSame('mixed', SchemaFragmentChecker::kind('mixed'));
    $this->assertSame('mixed', SchemaFragmentChecker::kind('any'));
    $this->assertSame('mixed', SchemaFragmentChecker::kind(' MIXED '));
  }

  /**
   * A `mixed`/`any` port constrains nothing, so every value matches.
   *
   * Regression: `kind()` had no `mixed` arm, so a declared-`mixed` port was
   * checked as `string` (`is_scalar()`). Arrays and NULL are the two shapes
   * that distinguishes, and an array is what a caller most often sends to an
   * unconstrained port — every launch or session turn supplying one was
   * refused with "expected mixed, got array" before the run started, even
   * though `ParameterResolver` accepts the same value once inside the run.
   */
  public function testMixedAcceptsEveryValue(): void {
    foreach (['mixed', 'any'] as $dataType) {
      foreach ([['a' => 1], [], NULL, 'text', 0, 1.5, TRUE] as $value) {
        $this->assertTrue(
          SchemaFragmentChecker::matchesType($value, $dataType),
          sprintf('A "%s" port must accept %s.', $dataType, get_debug_type($value)),
        );
        $this->assertNull(SchemaFragmentChecker::checkValue($value, ['type' => $dataType]));
      }
    }
  }

  /**
   * Widening `mixed` does not soften any other declared type.
   */
  public function testOtherTypesStillRefuseMismatches(): void {
    $this->assertFalse(SchemaFragmentChecker::matchesType(['x'], 'string'));
    $this->assertFalse(SchemaFragmentChecker::matchesType(NULL, 'string'));
    $this->assertFalse(SchemaFragmentChecker::matchesType('5', 'integer'));
    $this->assertFalse(SchemaFragmentChecker::matchesType('x', 'json'));
    // An unknown type keeps falling through to the scalar-only default.
    $this->assertFalse(SchemaFragmentChecker::matchesType(['x'], 'something_custom'));
  }

  /**
   * The control lanes waive the type check, like the sinks they are.
   *
   * The loopback ports that used to say `any` now say `trigger`, and a
   * stored snapshot carries whatever spelling was current when it was
   * written. Without this arm `trigger` would fall to the scalar-only
   * default and a manifest input bound to a loopback port would go from
   * unconstrained to scalar-only — a narrowing of the launch and
   * session-turn endpoints, arriving as a side effect of a refactor. It is
   * the one thing SCH-40 exists to forbid.
   *
   * Covers spec-registry: SCH-40 (a lane change states its boundary effect).
   */
  public function testControlLanesWaiveTheTypeCheck(): void {
    foreach (['trigger', 'tool', 'mixed', 'any'] as $lane) {
      $this->assertSame('mixed', SchemaFragmentChecker::kind($lane),
        sprintf('%s constrains nothing, so it must waive the check.', $lane));
      foreach ([NULL, ['a' => 1], 'text', 5, TRUE] as $value) {
        $this->assertTrue(SchemaFragmentChecker::matchesType($value, $lane),
          sprintf('A %s port must accept %s.', $lane, get_debug_type($value)));
      }
    }
  }

  /**
   * A fragment with no `type` is not checked at all.
   *
   * This is what an unconstrained port looks like after SCH-34: the lane
   * lives in `x-data-type` and the shape is simply undeclared. checkValue()
   * must reach the same permissive answer it reached for `type: mixed`,
   * or retyping those ports would have moved the boundary.
   *
   * Covers spec-registry: SCH-34, SCH-40.
   */
  public function testAnAbsentTypeIsNotChecked(): void {
    $fragment = ['x-data-type' => 'mixed'];
    foreach ([NULL, ['a' => 1], 'text', 5, TRUE] as $value) {
      $this->assertNull(SchemaFragmentChecker::checkValue($value, $fragment),
        sprintf('An undeclared shape must accept %s.', get_debug_type($value)));
    }
  }

  /**
   * An enum on a `mixed` port is still enforced.
   *
   * `mixed` waives the TYPE constraint only — `checkValue()` must go on to the
   * enum check rather than short-circuiting to NULL on the type arm.
   */
  public function testMixedStillHonoursEnum(): void {
    $fragment = ['type' => 'mixed', 'enum' => ['asc', 'desc']];
    $this->assertNull(SchemaFragmentChecker::checkValue('asc', $fragment));
    $this->assertNotNull(SchemaFragmentChecker::checkValue('up', $fragment));
  }

  /**
   * Type matching is strict — no coercion of numeric strings or the like.
   */
  public function testMatchesTypeIsStrict(): void {
    $this->assertTrue(SchemaFragmentChecker::matchesType(3, 'integer'));
    $this->assertFalse(SchemaFragmentChecker::matchesType('3', 'integer'));
    $this->assertTrue(SchemaFragmentChecker::matchesType(3, 'number'));
    $this->assertTrue(SchemaFragmentChecker::matchesType(3.5, 'number'));
    $this->assertFalse(SchemaFragmentChecker::matchesType('3.5', 'number'));
    $this->assertTrue(SchemaFragmentChecker::matchesType(TRUE, 'boolean'));
    $this->assertFalse(SchemaFragmentChecker::matchesType(1, 'boolean'));
    $this->assertTrue(SchemaFragmentChecker::matchesType(['a' => 1], 'object'));
    $this->assertFalse(SchemaFragmentChecker::matchesType('{"a":1}', 'object'));
    // "string" accepts any scalar: numbers stringify losslessly downstream.
    $this->assertTrue(SchemaFragmentChecker::matchesType('x', 'string'));
    $this->assertTrue(SchemaFragmentChecker::matchesType(5, 'string'));
    $this->assertFalse(SchemaFragmentChecker::matchesType(NULL, 'string'));
    $this->assertFalse(SchemaFragmentChecker::matchesType(['x'], 'string'));
  }

  /**
   * A type violation names the expected and the actual type.
   */
  public function testCheckValueReportsTypeViolation(): void {
    $violation = SchemaFragmentChecker::checkValue('five', ['type' => 'integer']);
    $this->assertSame('expected integer, got string', $violation);
    $this->assertNull(SchemaFragmentChecker::checkValue(5, ['type' => 'integer']));
  }

  /**
   * Enum membership is checked strictly and names the allowed set.
   */
  public function testCheckValueReportsEnumViolation(): void {
    $fragment = ['type' => 'string', 'enum' => ['asc', 'desc']];
    $this->assertNull(SchemaFragmentChecker::checkValue('asc', $fragment));
    $violation = SchemaFragmentChecker::checkValue('up', $fragment);
    $this->assertNotNull($violation);
    $this->assertStringContainsString('"asc"', $violation);
    $this->assertStringContainsString('"desc"', $violation);
    // Strict comparison: the integer 1 is not the string "1".
    $this->assertNotNull(SchemaFragmentChecker::checkValue(1, ['enum' => ['1']]));
  }

  /**
   * Constraints the fragment doesn't declare (or malforms) are skipped.
   */
  public function testCheckValueSkipsUndeclaredOrMalformedConstraints(): void {
    $this->assertNull(SchemaFragmentChecker::checkValue('anything', []));
    // A union type array is outside the checked subset — skip, don't fail.
    $this->assertNull(SchemaFragmentChecker::checkValue('x', ['type' => ['string', 'null']]));
    $this->assertNull(SchemaFragmentChecker::checkValue('x', ['enum' => 'not-a-list']));
  }

}
