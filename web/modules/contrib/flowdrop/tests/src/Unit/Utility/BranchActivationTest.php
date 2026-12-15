<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop\Unit\Utility;

use Drupal\flowdrop\Utility\BranchActivation;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Tests the shared branch-activation rule.
 *
 * @group flowdrop
 */
#[CoversClass(BranchActivation::class)]
class BranchActivationTest extends UnitTestCase {

  /**
   * Tests branch activation across the rule's cases.
   *
   * Covers spec-registry: BR-1 (membership in active_branches decides).
   *
   * Covers spec-registry: BR-2 (unnamed port, no declaration, value port
   * all stay TRUE).
   *
   * @param bool $expected
   *   The expected activation result.
   * @param string $branchName
   *   The source port name the edge leaves from.
   * @param array<string, mixed> $output
   *   The source node's output data.
   * @param string $case
   *   Description of what the case pins.
   *
   * @dataProvider isActiveProvider
   */
  public function testIsActive(bool $expected, string $branchName, array $output, string $case): void {
    $this->assertSame($expected, BranchActivation::isActive($branchName, $output), $case);
  }

  /**
   * Provides branch-activation cases.
   *
   * @return array<string, array{bool, string, array<string, mixed>, string}>
   *   Expected result, branch name, source output, and case description.
   */
  public static function isActiveProvider(): array {
    return [
      'unnamed port is never gated' => [
        TRUE, '', ['active_branches' => 'true'],
        'An edge leaving no named port carries no branch claim.',
      ],
      'source declares no branches' => [
        TRUE, 'result', ['result' => 'x'],
        'Ordinary nodes emit values, not branches.',
      ],
      'empty active_branches gates nothing' => [
        TRUE, 'true', ['active_branches' => ''],
        'An empty declaration is not a declaration.',
      ],
      'list declaration, member' => [
        TRUE, 'True', ['active_branches' => ['true']],
        'A list of branch names is the shape gateways emit.',
      ],
      'list declaration, non-member' => [
        FALSE, 'False', ['active_branches' => ['true']],
        'A name absent from the list is gated.',
      ],
      'list declaration, several branches' => [
        TRUE, 'b', ['active_branches' => ['a', 'B', 'c']],
        'Several branches travel as several entries, matched case-insensitively.',
      ],
      'list of non-strings gates nothing' => [
        TRUE, 'true', ['active_branches' => [5, NULL]],
        'A branch name is a port name; nothing else is one, so the list is '
        . 'empty and no branch is declared.',
      ],
      'active branch matches' => [
        TRUE, 'True', ['active_branches' => 'true'],
        'Matching is case-insensitive.',
      ],
      'inactive branch is gated' => [
        FALSE, 'False', ['active_branches' => 'true'],
        'The untaken branch must not be followed.',
      ],
      'a string is one name, commas and all' => [
        TRUE, 'a, b ,c', ['active_branches' => 'a, b ,c'],
        'The string spelling names exactly one branch, taken verbatim. It '
        . 'used to be split on commas, which corrupted the legitimate case: '
        . 'a branch really named "a, b" is one port, not two.',
      ],
      'a comma string does not match its fragments' => [
        FALSE, 'b', ['active_branches' => 'a, b ,c'],
        'The split is gone, so "b" is not a member of the single name.',
      ],
      'data port sharing a name is never gated' => [
        TRUE, 'confirmed', ['active_branches' => 'true', 'confirmed' => FALSE],
        'Dual-mode nodes emit a value port alongside branches; gating it would '
        . 'skip everything downstream of the value.',
      ],
      'falsy data port value still counts as a data port' => [
        TRUE, 'confirmed', ['active_branches' => 'true', 'confirmed' => NULL],
        'Presence of the key decides, not its truthiness.',
      ],
    ];
  }

  /**
   * Configured branches decide value-vs-branch, not the payload.
   *
   * Covers spec-registry: BR-4 (configured branches are the authority).
   *
   * @param bool $expected
   *   The expected activation result.
   * @param string $branchName
   *   The source port name the edge leaves from.
   * @param array<string, mixed> $output
   *   The source node's output data.
   * @param list<string>|null $branches
   *   Configured branch names, or NULL for the no-declaration fallback.
   * @param string $case
   *   Description of what the case pins.
   *
   * @dataProvider declaredBranchesProvider
   */
  public function testIsActiveWithDeclaredBranches(bool $expected, string $branchName, array $output, ?array $branches, string $case): void {
    $this->assertSame($expected, BranchActivation::isActive($branchName, $output, $branches), $case);
  }

  /**
   * Provides configured-branch cases.
   *
   * @return array<string, array{bool, string, array<string, mixed>, list<string>|null, string}>
   *   Expected result, branch name, output, configured branches, description.
   */
  public static function declaredBranchesProvider(): array {
    // Mirrors the shipped Confirmation node: True/False are its configured
    // branches; `confirmed` is an ordinary output port.
    $confirmationBranches = ['True', 'False'];

    return [
      'port outside the branch set is a value port' => [
        TRUE, 'confirmed', ['active_branches' => 'True'], $confirmationBranches,
        'A value port is a value port even when this run emitted no key for '
        . 'it — the payload heuristic could not see that.',
      ],
      'inactive configured branch gates' => [
        FALSE, 'False', ['active_branches' => 'True'], $confirmationBranches,
        'A configured branch that did not fire must not be followed.',
      ],
      'active configured branch passes' => [
        TRUE, 'True', ['active_branches' => 'True'], $confirmationBranches,
        'The active branch is reachable.',
      ],
      'branch set matched case-insensitively' => [
        TRUE, 'true', ['active_branches' => 'True'], $confirmationBranches,
        'Workflows stored before gateways emitted configured casing still '
        . 'resolve.',
      ],
      'an emitted key does not excuse a configured branch' => [
        FALSE, 'False', ['active_branches' => 'True', 'False' => 'debug'], $confirmationBranches,
        'A branch that happens to share a name with an emitted key must still '
        . 'gate — the heuristic got this wrong and the declaration fixes it.',
      ],
      'no configured branches falls back to the payload' => [
        TRUE, 'confirmed', ['active_branches' => 'true', 'confirmed' => FALSE], NULL,
        'With no authority the emitted key is the only signal available.',
      ],
      'empty branch config gates nothing' => [
        TRUE, 'anything', ['active_branches' => 'true'], [],
        'A node that configures zero branches has no branch ports.',
      ],
    ];
  }

  /**
   * Tests declaresBranches().
   */
  public function testDeclaresBranches(): void {
    $this->assertTrue(BranchActivation::declaresBranches(['active_branches' => 'true']));
    $this->assertTrue(BranchActivation::declaresBranches(['active_branches' => ['true']]));
    $this->assertFalse(BranchActivation::declaresBranches(['active_branches' => '']));
    $this->assertFalse(BranchActivation::declaresBranches(['active_branches' => []]));
    $this->assertFalse(BranchActivation::declaresBranches(['active_branches' => ['', ' ']]));
    $this->assertFalse(BranchActivation::declaresBranches(['active_branches' => 5]));
    $this->assertFalse(BranchActivation::declaresBranches([]));
    $this->assertFalse(BranchActivation::declaresBranches(['result' => 'x']));
  }

  /**
   * Tests parse().
   *
   * The shape rule in full: a list of strings is the canonical spelling, a bare
   * string is ONE name taken verbatim (no comma splitting), non-strings are
   * dropped rather than coerced, and every surviving name is trimmed and
   * lower-cased.
   *
   * Covers spec-registry: BR-3 (active_branches shape — bare string is one
   * verbatim name, non-strings dropped).
   */
  public function testParse(): void {
    $this->assertSame(['true'], BranchActivation::parse(['True']));
    $this->assertSame(['a', 'b', 'c'], BranchActivation::parse(['a', ' B ', 'c']));
    $this->assertSame(['true'], BranchActivation::parse('True'));

    // A string is one name. Commas inside it are part of that name.
    $this->assertSame(['a, b ,c'], BranchActivation::parse('a, B ,c'));

    $this->assertSame([], BranchActivation::parse(''));
    $this->assertSame([], BranchActivation::parse([]));
    $this->assertSame([], BranchActivation::parse(NULL));
    $this->assertSame([], BranchActivation::parse(5));

    // A comma inside a LIST entry is part of that name too — the branch really
    // named "a, b" is one port in both spellings.
    $this->assertSame(['a, b'], BranchActivation::parse(['A, b']));

    // Non-string entries are dropped, not coerced.
    $this->assertSame(['keep'], BranchActivation::parse(['keep', 5, NULL, '']));
    $this->assertSame(['keep'], BranchActivation::parse(['keep', TRUE, 1.5, ['nested']]));

    // Dropping is per entry: a list of nothing but non-strings declares no
    // branches at all, which is the "no declaration" case (BR-2).
    $this->assertSame([], BranchActivation::parse([5, NULL, TRUE]));
  }

}
