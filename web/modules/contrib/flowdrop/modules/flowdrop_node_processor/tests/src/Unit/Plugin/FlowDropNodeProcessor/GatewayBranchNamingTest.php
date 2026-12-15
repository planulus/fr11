<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_node_processor\Unit\Plugin\FlowDropNodeProcessor;

use Drupal\flowdrop\Constants\ReservedName;
use Drupal\flowdrop\DTO\ParameterBag;
use Drupal\flowdrop\Exception\InvalidNodeConfigurationException;
use Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor\AorB;
use Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor\BooleanGateway;
use Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor\IfElse;
use PHPUnit\Framework\TestCase;

/**
 * Tests that gateways emit their configured branch names.
 *
 * The editor draws one output port per configured branch NAME, so an edge's
 * source handle carries that name. A gateway emitting anything else names a
 * port that does not exist: no branch matches, every outgoing edge is gated
 * off, and the workflow stalls downstream with no error.
 *
 * These three gateways used to emit hardcoded literals — "true"/"false"
 * against configured names "True"/"False", and AorB the configured VALUES
 * "a"/"b" against names "A"/"B". They only worked because branch membership
 * is compared case-insensitively, which made the defect invisible until a
 * sitebuilder renamed a branch.
 *
 * Covers spec-registry: BR-4 (gateways emit configured branch names, and
 * refuse rather than emit a name no port carries when the configured
 * branches answer no outcome).
 *
 * @group flowdrop_node_processor
 */
class GatewayBranchNamingTest extends TestCase {

  /**
   * Branch config with names deliberately unlike the historical literals.
   *
   * @return list<array{name: string, value: mixed}>
   *   Renamed boolean branches.
   */
  private static function renamedBooleanBranches(): array {
    return [
      ['name' => 'Yes', 'value' => TRUE],
      ['name' => 'No', 'value' => FALSE],
    ];
  }

  /**
   * The shipped default branch config for the boolean gateways.
   *
   * @return list<array{name: string, value: mixed}>
   *   Default boolean branches.
   */
  private static function defaultBooleanBranches(): array {
    return [
      ['name' => 'True', 'value' => TRUE],
      ['name' => 'False', 'value' => FALSE],
    ];
  }

  /**
   * BooleanGateway emits the renamed branch, not "true"/"false".
   */
  public function testBooleanGatewayHonoursRenamedBranches(): void {
    $gateway = new BooleanGateway([], 'boolean_gateway', ['id' => 'boolean_gateway']);

    $onTrue = $gateway->process(new ParameterBag([
      'value' => TRUE,
      ReservedName::BRANCHES => self::renamedBooleanBranches(),
    ]));
    $this->assertSame(['Yes'], $onTrue[ReservedName::ACTIVE_BRANCHES]);

    $onFalse = $gateway->process(new ParameterBag([
      'value' => FALSE,
      ReservedName::BRANCHES => self::renamedBooleanBranches(),
    ]));
    $this->assertSame(['No'], $onFalse[ReservedName::ACTIVE_BRANCHES]);
  }

  /**
   * With the shipped defaults it emits the exact port casing, not lowercase.
   *
   * Stored workflows carry ports named "True"/"False"; matching them no longer
   * depends on the membership test being case-insensitive.
   */
  public function testBooleanGatewayEmitsConfiguredCasing(): void {
    $gateway = new BooleanGateway([], 'boolean_gateway', ['id' => 'boolean_gateway']);

    $result = $gateway->process(new ParameterBag([
      'value' => TRUE,
      ReservedName::BRANCHES => self::defaultBooleanBranches(),
    ]));

    $this->assertSame(['True'], $result[ReservedName::ACTIVE_BRANCHES]);
  }

  /**
   * An unconfigured gateway keeps the historical literal.
   */
  public function testBooleanGatewayFallsBackWithoutBranchConfig(): void {
    $gateway = new BooleanGateway([], 'boolean_gateway', ['id' => 'boolean_gateway']);

    $result = $gateway->process(new ParameterBag(['value' => TRUE]));

    $this->assertSame(['true'], $result[ReservedName::ACTIVE_BRANCHES]);
  }

  /**
   * A truthy non-boolean input must not match a string-valued branch.
   *
   * Guards the type-aware comparison: PHP's `==` holds every non-empty string
   * equal to TRUE, so loose matching would select branch "a" here.
   */
  public function testBooleanGatewayDoesNotLooseMatchStringBranches(): void {
    $gateway = new BooleanGateway([], 'boolean_gateway', ['id' => 'boolean_gateway']);

    $result = $gateway->process(new ParameterBag([
      'value' => 'some string',
      ReservedName::BRANCHES => [
        ['name' => 'A', 'value' => 'a'],
        ['name' => 'Yes', 'value' => TRUE],
      ],
    ]));

    $this->assertSame(['Yes'], $result[ReservedName::ACTIVE_BRANCHES]);
  }

  /**
   * Branches that deny a boolean outcome make the gateway fail, not guess.
   *
   * Neither "yes" nor "no" denotes a boolean (only a real bool, int 0/1, or
   * the strings true/false/1/0 do), so no configured branch matches. The
   * gateway used to fall back to its literal "true"/"false" here, which named
   * no configured port: every outgoing edge was gated off and the run stalled
   * downstream with nothing said. BR-4 requires the opposite — a name no port
   * carries is never emitted, so the node fails with an error output an error
   * edge can route (ERR-7).
   *
   * The message is asserted because it is what an author has to act on: the
   * outcome that found no home, and the branches that were on offer.
   */
  public function testBooleanGatewayFailsWhenNoBranchValueIsBoolean(): void {
    $gateway = new BooleanGateway([], 'boolean_gateway', ['id' => 'boolean_gateway']);
    $branches = [
      ['name' => 'Yes', 'value' => 'yes'],
      ['name' => 'No', 'value' => 'no'],
    ];

    $this->expectException(InvalidNodeConfigurationException::class);
    $this->expectExceptionMessage(
      'No configured branch matches the outcome true. Configured branches: Yes, No.',
    );

    $gateway->process(new ParameterBag([
      'value' => TRUE,
      ReservedName::BRANCHES => $branches,
    ]));
  }

  /**
   * The same refusal on the false arm, and for IfElse and AorB.
   *
   * The fallback was shared by all three gateways through
   * GatewayBranches, so the defect was too — the issue named only
   * BooleanGateway. IfElse resolves the same boolean outcome; AorB resolves
   * the strings "a"/"b", so a branch whose VALUE was renamed strands it the
   * same way a renamed boolean value stranded the other two.
   */
  public function testEveryGatewayFailsOnAnUnmatchedOutcome(): void {
    $stringValued = [
      ['name' => 'Yes', 'value' => 'yes'],
      ['name' => 'No', 'value' => 'no'],
    ];

    $booleanGateway = new BooleanGateway([], 'boolean_gateway', ['id' => 'boolean_gateway']);
    try {
      $booleanGateway->process(new ParameterBag([
        'value' => FALSE,
        ReservedName::BRANCHES => $stringValued,
      ]));
      $this->fail('BooleanGateway must refuse an outcome no branch answers.');
    }
    catch (InvalidNodeConfigurationException $e) {
      $this->assertSame(
        'No configured branch matches the outcome false. Configured branches: Yes, No.',
        $e->getMessage(),
      );
    }

    $ifElse = new IfElse([], 'if_else', ['id' => 'if_else']);
    try {
      $ifElse->process(new ParameterBag([
        'data' => 'hello',
        'matchText' => 'hello',
        'operator' => 'equals',
        ReservedName::BRANCHES => $stringValued,
      ]));
      $this->fail('IfElse must refuse an outcome no branch answers.');
    }
    catch (InvalidNodeConfigurationException $e) {
      $this->assertSame(
        'No configured branch matches the outcome true. Configured branches: Yes, No.',
        $e->getMessage(),
      );
    }

    // AorB picks "a" or "b" at random; both are stranded by these branches,
    // so the refusal does not depend on which way the coin fell.
    $aOrB = new AorB([], 'a_or_b', ['id' => 'a_or_b']);
    try {
      $aOrB->process(new ParameterBag([
        ReservedName::BRANCHES => [
          ['name' => 'Left', 'value' => 'left'],
          ['name' => 'Right', 'value' => 'right'],
        ],
      ]));
      $this->fail('AorB must refuse an outcome no branch answers.');
    }
    catch (InvalidNodeConfigurationException $e) {
      $this->assertMatchesRegularExpression(
        '/^No configured branch matches the outcome "(a|b)"\. Configured branches: Left, Right\.$/',
        $e->getMessage(),
      );
    }
  }

  /**
   * A branch entry with no usable name does not count as branch authority.
   *
   * `normalize()` discards it, so a config consisting only of unusable
   * entries leaves the node with no configured branches at all — which is
   * the fallback's one legitimate case, not the BR-4 refusal.
   */
  public function testUnusableEntriesLeaveTheGatewayUnconfigured(): void {
    $gateway = new BooleanGateway([], 'boolean_gateway', ['id' => 'boolean_gateway']);

    $result = $gateway->process(new ParameterBag([
      'value' => TRUE,
      ReservedName::BRANCHES => [['name' => '', 'value' => 'yes']],
    ]));

    $this->assertSame(['true'], $result[ReservedName::ACTIVE_BRANCHES]);
  }

  /**
   * An entry without a non-empty string name is dropped before matching.
   */
  public function testBranchWithNoUsableNameIsDropped(): void {
    $gateway = new BooleanGateway([], 'boolean_gateway', ['id' => 'boolean_gateway']);

    $result = $gateway->process(new ParameterBag([
      'value' => TRUE,
      ReservedName::BRANCHES => [
        ['name' => '', 'value' => TRUE],
        ['name' => 'Yes', 'value' => TRUE],
      ],
    ]));

    $this->assertSame(['Yes'], $result[ReservedName::ACTIVE_BRANCHES]);
  }

  /**
   * IfElse emits the renamed branch, not "true"/"false".
   */
  public function testIfElseHonoursRenamedBranches(): void {
    $gateway = new IfElse([], 'if_else', ['id' => 'if_else']);

    $matched = $gateway->process(new ParameterBag([
      'data' => 'hello',
      'matchText' => 'hello',
      'operator' => 'equals',
      ReservedName::BRANCHES => self::renamedBooleanBranches(),
    ]));
    $this->assertSame(['Yes'], $matched[ReservedName::ACTIVE_BRANCHES]);

    $unmatched = $gateway->process(new ParameterBag([
      'data' => 'hello',
      'matchText' => 'goodbye',
      'operator' => 'equals',
      ReservedName::BRANCHES => self::renamedBooleanBranches(),
    ]));
    $this->assertSame(['No'], $unmatched[ReservedName::ACTIVE_BRANCHES]);
  }

  /**
   * AorB emits a configured branch NAME, never the underlying value.
   */
  public function testRandomGatewayEmitsBranchNameNotValue(): void {
    $gateway = new AorB([], 'a_or_b', ['id' => 'a_or_b']);

    // The pick is random, so assert membership in the configured names and
    // that the emitted token is never one of the raw values.
    for ($i = 0; $i < 20; $i++) {
      $result = $gateway->process(new ParameterBag([
        ReservedName::BRANCHES => [
          ['name' => 'Left', 'value' => 'a'],
          ['name' => 'Right', 'value' => 'b'],
        ],
      ]));

      $this->assertContains(
        $result[ReservedName::ACTIVE_BRANCHES],
        [['Left'], ['Right']],
        'AorB must emit a configured branch name.',
      );
    }
  }

}
