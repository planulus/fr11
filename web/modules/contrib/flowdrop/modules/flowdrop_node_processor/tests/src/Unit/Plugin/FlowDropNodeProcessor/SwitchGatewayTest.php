<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_node_processor\Unit\Plugin\FlowDropNodeProcessor;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\flowdrop\Constants\ReservedName;
use Drupal\flowdrop\DTO\ParameterBag;
use Drupal\flowdrop\Exception\InvalidNodeConfigurationException;
use Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor\SwitchGateway;
use PHPUnit\Framework\TestCase;

/**
 * Tests the SwitchGateway node processor's branch selection semantics.
 *
 * Despite its name, the `expression` parameter is never evaluated by any
 * expression engine: it is compared as a plain value, strictly (`===`),
 * against each branch's configured value.
 *
 * @group flowdrop_node_processor
 */
#[Group('flowdrop_node_processor')]
#[CoversClass(SwitchGateway::class)]
class SwitchGatewayTest extends TestCase {

  /**
   * Creates the SwitchGateway processor under test.
   */
  private function createProcessor(): SwitchGateway {
    return new SwitchGateway([], "switch_gateway", ["id" => "switch_gateway"]);
  }

  /**
   * The expression is matched literally, never evaluated.
   *
   * A JSONPath-looking string selects the branch whose value is that exact
   * string — no engine resolves it against any data.
   *
   * Covers spec-registry: LANG-27 (expression is NOT evaluated — plain
   * comparison against branch values).
   */
  public function testExpressionIsComparedLiterallyNotEvaluated(): void {
    $result = $this->createProcessor()->process(new ParameterBag([
      "expression" => '$.user.role',
      "default_branch" => "default",
      ReservedName::BRANCHES => [
        ["name" => "Admin", "value" => "admin"],
        ["name" => "Literal", "value" => '$.user.role'],
      ],
    ]));

    $this->assertSame(["Literal"], $result[ReservedName::ACTIVE_BRANCHES]);
  }

  /**
   * The comparison is strict: "1" (string) does not match 1 (int).
   *
   * Covers spec-registry: LANG-27 (strict === comparison, no type
   * juggling).
   */
  public function testComparisonIsStrict(): void {
    $result = $this->createProcessor()->process(new ParameterBag([
      "expression" => "1",
      "default_branch" => "Fallback",
      ReservedName::BRANCHES => [
        ["name" => "IntOne", "value" => 1],
      ],
    ]));

    $this->assertSame(["Fallback"], $result[ReservedName::ACTIVE_BRANCHES]);
  }

  /**
   * No branch matches: the configured default branch is activated.
   *
   * Covers spec-registry: LANG-27 (no match falls back to default_branch).
   */
  public function testNoMatchFallsBackToDefaultBranch(): void {
    $result = $this->createProcessor()->process(new ParameterBag([
      "expression" => "unmatched",
      "default_branch" => "Catchall",
      ReservedName::BRANCHES => [
        ["name" => "A", "value" => "a"],
        ["name" => "B", "value" => "b"],
      ],
    ]));

    $this->assertSame(["Catchall"], $result[ReservedName::ACTIVE_BRANCHES]);
  }

  /**
   * No match and an empty default branch is a configuration error.
   *
   * Covers spec-registry: LANG-27 (empty default with no match throws
   * InvalidNodeConfigurationException).
   */
  public function testNoMatchWithEmptyDefaultThrows(): void {
    $this->expectException(InvalidNodeConfigurationException::class);
    $this->expectExceptionMessage("No active branch found");
    $this->createProcessor()->process(new ParameterBag([
      "expression" => "unmatched",
      "default_branch" => "",
      ReservedName::BRANCHES => [
        ["name" => "A", "value" => "a"],
      ],
    ]));
  }

  /**
   * A branch that DID match but is named "0" throws all the same.
   *
   * The guard is `empty($activeBranch)`, not a NULL check, so any falsy
   * branch NAME is indistinguishable from "no branch matched" — "0" and ""
   * both take the throw arm even though the comparison succeeded. Pinned as
   * it behaves: the exception message still blames the expression.
   *
   * Covers spec-registry: LANG-27 (the empty() guard also rejects a matched
   * branch whose name is falsy).
   */
  public function testMatchedBranchWithFalsyNameStillThrows(): void {
    $this->expectException(InvalidNodeConfigurationException::class);
    $this->expectExceptionMessage("No active branch found for expression: zero");
    $this->createProcessor()->process(new ParameterBag([
      "expression" => "zero",
      "default_branch" => "Catchall",
      ReservedName::BRANCHES => [
        ["name" => "0", "value" => "zero"],
      ],
    ]));
  }

  /**
   * The `input_value` output is always NULL — the match is never echoed.
   *
   * The output port exists, but SwitchGateway writes a hardcoded NULL into
   * it on every path, so a downstream node wired to it receives nothing.
   *
   * Covers spec-registry: LANG-27 (input_value is always NULL).
   */
  public function testInputValueIsAlwaysNullOnSuccessfulMatch(): void {
    $result = $this->createProcessor()->process(new ParameterBag([
      "expression" => "a",
      "default_branch" => "Catchall",
      ReservedName::BRANCHES => [
        ["name" => "A", "value" => "a"],
      ],
    ]));

    $this->assertSame(["A"], $result[ReservedName::ACTIVE_BRANCHES]);
    $this->assertArrayHasKey("input_value", $result);
    $this->assertNull($result["input_value"]);
  }

  /**
   * The default branch names a branch, and says so to the editor.
   *
   * The `x-item-ref` hint lets the config form show the default as a mark on
   * the branch row it names, instead of a separate free-text field.
   */
  public function testDefaultBranchReferencesBranchByName(): void {
    $schema = $this->createProcessor()->getParameterSchema();
    $defaultBranch = $schema["properties"]["default_branch"];
    $branches = $schema["properties"][ReservedName::BRANCHES];

    $this->assertArrayHasKey("x-item-ref", $defaultBranch);
    $this->assertSame(
      ["array" => ReservedName::BRANCHES, "key" => "name"],
      $defaultBranch["x-item-ref"],
    );
    $this->assertArrayHasKey("description", $defaultBranch);
    $this->assertSame("Branch to use when no value matches", $defaultBranch["description"]);
    $this->assertArrayHasKey("items", $branches);
    $this->assertIsArray($branches["items"]);
    $this->assertArrayHasKey("title", $branches["items"]);
    $this->assertSame("Branch", $branches["items"]["title"]);
  }

}
