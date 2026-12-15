<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_node_processor\Unit\Plugin\FlowDropNodeProcessor;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\flowdrop\Constants\ReservedName;
use Drupal\flowdrop\DTO\ParameterBag;
use Drupal\flowdrop\Exception\InvalidNodeConfigurationException;
use Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor\IfElse;
use PHPUnit\Framework\TestCase;

/**
 * Tests the IfElse node processor's operator validation semantics.
 *
 * IfElse declares a closed operator enum in its parameter schema and nothing
 * else: there is no IfElse-specific validator. The enum is enforced
 * generically (WorkflowValidator at save, ParameterResolver at resolution),
 * and `matchText` is NEVER checked for regex compilability at save time — an
 * uncompilable pattern only surfaces at runtime. Both runtime arms throw
 * InvalidNodeConfigurationException. Branch-name emission is pinned
 * separately in GatewayBranchNamingTest.
 *
 * @group flowdrop_node_processor
 */
#[Group('flowdrop_node_processor')]
#[CoversClass(IfElse::class)]
class IfElseTest extends TestCase {

  /**
   * Creates the IfElse processor under test.
   */
  private function createProcessor(): IfElse {
    return new IfElse([], "if_else", ["id" => "if_else"]);
  }

  /**
   * An unknown operator reaching runtime is a configuration error.
   *
   * Covers spec-registry: LANG-28 (unknown operator at runtime throws
   * InvalidNodeConfigurationException).
   */
  public function testUnknownOperatorAtRuntimeThrows(): void {
    $this->expectException(InvalidNodeConfigurationException::class);
    $this->expectExceptionMessage("Unknown operator: bogus");
    $this->createProcessor()->process(new ParameterBag([
      "data" => "hello",
      "matchText" => "hello",
      "operator" => "bogus",
    ]));
  }

  /**
   * An uncompilable regex is a RUNTIME failure — nothing checks it at save.
   *
   * `matchText` carries no `pattern`/`format` constraint and there is no
   * IfElse-specific validator, so a pattern that preg_match() cannot compile
   * passes save and resolution untouched and only fails when the node runs.
   *
   * Covers spec-registry: LANG-28 (no save-time regex validation; an
   * uncompilable pattern throws InvalidNodeConfigurationException at
   * runtime).
   */
  public function testUncompilableRegexThrowsAtRuntime(): void {
    $this->expectException(InvalidNodeConfigurationException::class);
    $this->expectExceptionMessage("Regex execution failed for pattern: no-delimiters");
    @$this->createProcessor()->process(new ParameterBag([
      "data" => "hello",
      "matchText" => "no-delimiters",
      "operator" => "regex",
    ]));
  }

  /**
   * A FALSE caseSensitive never rewrites the regex PATTERN itself.
   *
   * Lowercasing the pattern did not merely fold character classes, it
   * corrupted case-bearing ESCAPES: `\D` (non-digit) became `\d` (digit),
   * inverting the author's intent outright, and `\S`/`\B`/`\p{Lu}` fared
   * the same way. Here `/^\D+$/` against "abc" answered "false" — a
   * non-digit pattern rejecting non-digits — because the pattern it actually
   * ran was `/^\d+$/`. The pattern text is now passed through untouched, so
   * the escape survives and the match succeeds.
   *
   * Note the interaction with the "i" flag, which is how case-insensitivity
   * is applied instead (see the sibling test): under `i` a class like [A-Z]
   * does also match lowercase, because that IS the case-insensitive
   * comparison the author asked for. What LANG-28 forbids is rewriting the
   * pattern text, and that is what this pins.
   *
   * Covers spec-registry: LANG-28 (caseSensitive: FALSE never rewrites the
   * regex pattern).
   */
  public function testCaseInsensitiveRegexDoesNotCorruptPatternEscapes(): void {
    $params = [
      "data" => "abc",
      "matchText" => '/^\D+$/',
      "operator" => "regex",
    ];

    // Default caseSensitive (FALSE): \D survives as \D, so the
    // all-non-digit input matches.
    $lenient = $this->createProcessor()->process(new ParameterBag($params));
    $this->assertSame(["true"], $lenient[ReservedName::ACTIVE_BRANCHES]);

    // caseSensitive: TRUE agrees — the pattern was never the thing case
    // sensitivity acted on.
    $strict = $this->createProcessor()->process(new ParameterBag(
      $params + ["caseSensitive" => TRUE],
    ));
    $this->assertSame(["true"], $strict[ReservedName::ACTIVE_BRANCHES]);
  }

  /**
   * A FALSE caseSensitive still makes the regex COMPARISON case-insensitive.
   *
   * The fix must not lose the actual intended behaviour: case-insensitivity
   * is expressed as the regex engine's own "i" flag rather than by rewriting
   * the pattern, so a pattern with no case-varying character classes still
   * matches input of a different case when caseSensitive is FALSE.
   *
   * Covers spec-registry: LANG-28 (caseSensitive: FALSE applies to the
   * comparison via the regex "i" flag).
   */
  public function testCaseInsensitiveRegexStillMatchesCaseInsensitively(): void {
    $params = [
      "data" => "ABC",
      "matchText" => '/^abc$/',
      "operator" => "regex",
      "caseSensitive" => FALSE,
    ];

    $result = $this->createProcessor()->process(new ParameterBag($params));
    $this->assertSame(["true"], $result[ReservedName::ACTIVE_BRANCHES]);
  }

}
