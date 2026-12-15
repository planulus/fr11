<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_node_processor\Unit\Plugin\FlowDropNodeProcessor;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\flowdrop\DTO\ParameterBag;
use Drupal\flowdrop\Exception\InvalidNodeConfigurationException;
use Drupal\flowdrop\Exception\NodeProcessingException;
use Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor\TextReplace;
use PHPUnit\Framework\TestCase;

/**
 * Tests the TextReplace node processor.
 *
 * @group flowdrop_node_processor
 */
#[Group('flowdrop_node_processor')]
#[CoversClass(TextReplace::class)]
class TextReplaceTest extends TestCase {

  /**
   * Creates a TextReplace instance.
   */
  private function createProcessor(): TextReplace {
    return new TextReplace([], 'text_replace', ['id' => 'text_replace']);
  }

  /**
   * Runs the processor over the given parameters.
   *
   * @param array<string, mixed> $params
   *   The parameters.
   *
   * @return array<string, mixed>
   *   The node output.
   */
  private function execute(array $params): array {
    return $this->createProcessor()->process(new ParameterBag($params));
  }

  /**
   * Every literal occurrence is replaced, and counted.
   */
  public function testLiteralReplacesEveryOccurrence(): void {
    $result = $this->execute([
      'text' => 'one fish two fish',
      'search' => 'fish',
      'replace' => 'cat',
    ]);

    $this->assertSame('one cat two cat', $result['text']);
    $this->assertSame(2, $result['replaced']);
    $this->assertTrue($result['replaced_any']);
  }

  /**
   * Literal is the default mode when none is supplied.
   */
  public function testLiteralIsTheDefaultMode(): void {
    $result = $this->execute([
      'text' => 'a.b.c',
      'search' => '.',
      'replace' => '-',
    ]);

    // In regex mode `.` would match every character; literally it matches two.
    $this->assertSame('a-b-c', $result['text']);
    $this->assertSame(2, $result['replaced']);
  }

  /**
   * An unknown mode refuses; it does not fall back to the default.
   *
   * The port is connectable, so this value can arrive from a model or from
   * data. A `glob` or `regexp` falling back to `literal` turns `.` from "any
   * character" into a full stop and still returns rewritten text with a
   * non-zero count — a wrong answer indistinguishable from a right one.
   */
  public function testUnknownModeRefuses(): void {
    $this->expectException(InvalidNodeConfigurationException::class);
    $this->expectExceptionMessage('Unsupported mode "glob"');

    $this->execute([
      'text' => 'a.b',
      'search' => '.',
      'replace' => '-',
      'mode' => 'glob',
    ]);
  }

  /**
   * A near-miss on the regex mode refuses rather than matching literally.
   *
   * The case the fallback made dangerous: `regexp` is a plausible typo, and
   * under the old behaviour it silently produced a literal match.
   */
  public function testRegexpTypoRefuses(): void {
    $this->expectException(InvalidNodeConfigurationException::class);

    $this->execute([
      'text' => 'a.b',
      'search' => '.',
      'replace' => '-',
      'mode' => 'regexp',
    ]);
  }

  /**
   * Case and surrounding whitespace on the mode are forgiven.
   *
   * They carry no second meaning — `Regex` can only be the one mode this node
   * has — so normalising them serves the author instead of quizzing them.
   */
  public function testModeCaseAndWhitespaceAreForgiven(): void {
    foreach (['REGEX', 'Regex', ' regex ', "\tregex\n"] as $spelling) {
      $result = $this->execute([
        'text' => 'a.b',
        'search' => '.',
        'replace' => '-',
        'mode' => $spelling,
      ]);

      $this->assertSame('---', $result['text'],
        "'{$spelling}' must resolve to the regex mode, where `.` matches anything.");
    }
  }

  /**
   * An empty mode is an unwired port, which takes the default.
   */
  public function testEmptyModeTakesTheDefault(): void {
    $result = $this->execute([
      'text' => 'a.b',
      'search' => '.',
      'replace' => '-',
      'mode' => '',
    ]);

    $this->assertSame('a-b', $result['text'],
      'An unwired mode is the literal default, not a refusal.');
  }

  /**
   * A no-match run reports zero and hands the text back untouched.
   */
  public function testNoMatchReportsZeroAndReturnsTheInput(): void {
    $result = $this->execute([
      'text' => 'one fish',
      'search' => 'whale',
      'replace' => 'cat',
    ]);

    $this->assertSame('one fish', $result['text']);
    $this->assertSame(0, $result['replaced']);
    $this->assertFalse($result['replaced_any'],
      'The gate is the only port that can tell a no-match apart from a match.');
  }

  /**
   * An empty replacement deletes what was found.
   */
  public function testEmptyReplacementDeletes(): void {
    $result = $this->execute([
      'text' => 'a-b-c',
      'search' => '-',
      'replace' => '',
    ]);

    $this->assertSame('abc', $result['text']);
    $this->assertSame(2, $result['replaced']);
  }

  /**
   * An empty search replaces nothing in LITERAL mode.
   */
  public function testEmptySearchDoesNothingInLiteralMode(): void {
    $result = $this->execute([
      'text' => 'abc',
      'search' => '',
      'replace' => 'X',
    ]);

    $this->assertSame('abc', $result['text']);
    $this->assertSame(0, $result['replaced']);
    $this->assertFalse($result['replaced_any']);
  }

  /**
   * An empty search replaces nothing in REGEX mode either.
   *
   * The rule that has to hold: `//` is a valid pattern matching the zero-width
   * position between every character, so without the guard an unwired `search`
   * would splice the replacement through the whole document.
   */
  public function testEmptySearchDoesNothingInRegexMode(): void {
    $result = $this->execute([
      'text' => 'abc',
      'search' => '',
      'replace' => 'X',
      'mode' => 'regex',
    ]);

    $this->assertSame('abc', $result['text']);
    $this->assertSame(0, $result['replaced']);
    $this->assertFalse($result['replaced_any']);
  }

  /**
   * Literal matching respects case by default.
   */
  public function testLiteralIsCaseSensitiveByDefault(): void {
    $result = $this->execute([
      'text' => 'Fish fish',
      'search' => 'fish',
      'replace' => 'cat',
    ]);

    $this->assertSame('Fish cat', $result['text']);
    $this->assertSame(1, $result['replaced']);
  }

  /**
   * Clearing case sensitivity matches either casing in literal mode.
   */
  public function testLiteralCaseInsensitive(): void {
    $result = $this->execute([
      'text' => 'Fish fish',
      'search' => 'fish',
      'replace' => 'cat',
      'case_sensitive' => FALSE,
    ]);

    $this->assertSame('cat cat', $result['text']);
    $this->assertSame(2, $result['replaced']);
  }

  /**
   * First-match-only stops after one literal replacement.
   */
  public function testFirstOnlyLiteral(): void {
    $result = $this->execute([
      'text' => 'one fish two fish',
      'search' => 'fish',
      'replace' => 'cat',
      'first_only' => TRUE,
    ]);

    $this->assertSame('one cat two fish', $result['text']);
    $this->assertSame(1, $result['replaced']);
  }

  /**
   * A case-insensitive first-match splice leaves surrounding casing intact.
   */
  public function testFirstOnlyLiteralCaseInsensitivePreservesTheRest(): void {
    $result = $this->execute([
      'text' => 'Hello FISH and fish',
      'search' => 'fish',
      'replace' => 'cat',
      'case_sensitive' => FALSE,
      'first_only' => TRUE,
    ]);

    $this->assertSame('Hello cat and fish', $result['text']);
    $this->assertSame(1, $result['replaced']);
  }

  /**
   * A first-only run that finds nothing reports zero.
   */
  public function testFirstOnlyLiteralWithNoMatch(): void {
    $result = $this->execute([
      'text' => 'one fish',
      'search' => 'whale',
      'replace' => 'cat',
      'first_only' => TRUE,
    ]);

    $this->assertSame('one fish', $result['text']);
    $this->assertSame(0, $result['replaced']);
  }

  /**
   * A regex pattern replaces every match.
   */
  public function testRegexReplacesEveryMatch(): void {
    $result = $this->execute([
      'text' => 'a1b22c333',
      'search' => '\d+',
      'replace' => '#',
      'mode' => 'regex',
    ]);

    $this->assertSame('a#b#c#', $result['text']);
    $this->assertSame(3, $result['replaced']);
  }

  /**
   * Backreferences expand in regex mode.
   */
  public function testRegexExpandsBackreferences(): void {
    $result = $this->execute([
      'text' => 'Doe, John',
      'search' => '(\w+), (\w+)',
      'replace' => '$2 $1',
      'mode' => 'regex',
    ]);

    $this->assertSame('John Doe', $result['text']);
    $this->assertSame(1, $result['replaced']);
  }

  /**
   * A `$1` in literal mode is two characters, not a backreference.
   */
  public function testLiteralModeDoesNotExpandBackreferences(): void {
    $result = $this->execute([
      'text' => 'price: X',
      'search' => 'X',
      'replace' => '$1',
    ]);

    $this->assertSame('price: $1', $result['text']);
  }

  /**
   * First-match-only bounds a regex run as well.
   */
  public function testFirstOnlyRegex(): void {
    $result = $this->execute([
      'text' => 'a1b2c3',
      'search' => '\d',
      'replace' => '#',
      'mode' => 'regex',
      'first_only' => TRUE,
    ]);

    $this->assertSame('a#b2c3', $result['text']);
    $this->assertSame(1, $result['replaced']);
  }

  /**
   * Clearing case sensitivity adds the `i` modifier in regex mode.
   */
  public function testRegexCaseInsensitive(): void {
    $result = $this->execute([
      'text' => 'Fish fish',
      'search' => 'f.sh',
      'replace' => 'cat',
      'mode' => 'regex',
      'case_sensitive' => FALSE,
    ]);

    $this->assertSame('cat cat', $result['text']);
    $this->assertSame(2, $result['replaced']);
  }

  /**
   * An allowed flag reaches the pattern.
   */
  public function testAllowedFlagIsApplied(): void {
    // Without `s` the dot would not cross the newline and nothing would match.
    $result = $this->execute([
      'text' => "start\nend",
      'search' => 'start.end',
      'replace' => 'joined',
      'mode' => 'regex',
      'flags' => 's',
    ]);

    $this->assertSame('joined', $result['text']);
    $this->assertSame(1, $result['replaced']);
  }

  /**
   * The `m` flag anchors per line.
   */
  public function testMultilineFlagAnchorsPerLine(): void {
    $result = $this->execute([
      'text' => "a\nb",
      'search' => '^',
      'replace' => '> ',
      'mode' => 'regex',
      'flags' => 'm',
    ]);

    $this->assertSame("> a\n> b", $result['text']);
    $this->assertSame(2, $result['replaced']);
  }

  /**
   * The `i` flag is refused so only one setting controls case.
   */
  public function testCaseFlagIsRefused(): void {
    $this->expectException(InvalidNodeConfigurationException::class);
    $this->expectExceptionMessage('Case sensitive');

    $this->execute([
      'text' => 'Fish',
      'search' => 'fish',
      'replace' => 'cat',
      'mode' => 'regex',
      'flags' => 'i',
    ]);
  }

  /**
   * An unlisted flag is refused rather than passed to PCRE.
   */
  public function testUnknownFlagIsRefused(): void {
    $this->expectException(InvalidNodeConfigurationException::class);
    $this->expectExceptionMessage('Unsupported regex flag "z"');

    $this->execute([
      'text' => 'abc',
      'search' => 'a',
      'replace' => 'b',
      'mode' => 'regex',
      'flags' => 'z',
    ]);
  }

  /**
   * Flags are ignored in literal mode, where they mean nothing.
   */
  public function testFlagsAreIgnoredInLiteralMode(): void {
    $result = $this->execute([
      'text' => 'abc',
      'search' => 'a',
      'replace' => 'X',
      'flags' => 'zzz',
    ]);

    $this->assertSame('Xbc', $result['text']);
  }

  /**
   * A pattern that does not compile REFUSES.
   *
   * The rule this pins: a rewriter cannot report a broken pattern by handing
   * the text back, because a correct pattern with no matches does exactly the
   * same thing.
   */
  public function testUncompilablePatternRefuses(): void {
    $this->expectException(InvalidNodeConfigurationException::class);
    $this->expectExceptionMessage('is not a valid regular expression');

    $this->execute([
      'text' => 'abc',
      'search' => '([a-z',
      'replace' => 'X',
      'mode' => 'regex',
    ]);
  }

  /**
   * A pattern that blows the backtrack limit REFUSES too.
   */
  public function testCatastrophicBacktrackingRefuses(): void {
    $this->expectException(NodeProcessingException::class);
    $this->expectExceptionMessage('backtrack limit');

    $this->execute([
      'text' => str_repeat('a', 200) . 'b',
      'search' => '(a+)+$',
      'replace' => 'X',
      'mode' => 'regex',
    ]);
  }

  /**
   * The backtrack ceiling is restored after a run that hit it.
   */
  public function testBacktrackLimitIsRestoredAfterFailure(): void {
    $before = ini_get('pcre.backtrack_limit');

    try {
      $this->execute([
        'text' => str_repeat('a', 200) . 'b',
        'search' => '(a+)+$',
        'replace' => 'X',
        'mode' => 'regex',
      ]);
    }
    catch (NodeProcessingException) {
      // The refusal is asserted above; here only the cleanup matters.
    }

    $this->assertSame($before, ini_get('pcre.backtrack_limit'));
  }

  /**
   * Multibyte text survives a literal replacement.
   */
  public function testMultibyteLiteralReplacement(): void {
    $result = $this->execute([
      'text' => 'über café',
      'search' => 'café',
      'replace' => 'coffee',
    ]);

    $this->assertSame('über coffee', $result['text']);
    $this->assertSame(1, $result['replaced']);
  }

  /**
   * An empty subject replaces nothing.
   */
  public function testEmptyTextReplacesNothing(): void {
    $result = $this->execute([
      'text' => '',
      'search' => 'a',
      'replace' => 'b',
    ]);

    $this->assertSame('', $result['text']);
    $this->assertSame(0, $result['replaced']);
  }

  /**
   * A missing text port reads as an empty subject rather than refusing.
   */
  public function testMissingTextReadsAsEmpty(): void {
    $result = $this->execute([
      'search' => 'a',
      'replace' => 'b',
    ]);

    $this->assertSame('', $result['text']);
    $this->assertSame(0, $result['replaced']);
  }

  /**
   * A scalar on the text port casts.
   */
  public function testScalarTextCasts(): void {
    $result = $this->execute([
      'text' => 12321,
      'search' => '2',
      'replace' => '-',
    ]);

    $this->assertSame('1-3-1', $result['text']);
    $this->assertSame(2, $result['replaced']);
  }

  /**
   * A non-scalar on the text port is serialized, not blanked.
   */
  public function testNonScalarTextIsSerialized(): void {
    $result = $this->execute([
      'text' => ['name' => 'fish'],
      'search' => 'fish',
      'replace' => 'cat',
    ]);

    $this->assertSame('{"name":"cat"}', $result['text']);
    $this->assertSame(1, $result['replaced']);
  }

  /**
   * A serialized subject stays searchable: no \uXXXX, no escaped slashes.
   *
   * The `json_encode()` defaults would render this subject as
   * `{"name":"caf\u00e9","path":"a\/b"}`, so a search for either `café` or
   * `a/b` — the two things an author would type — would find nothing. For a
   * node that exists to locate a substring, mangling the subject before the
   * search is a correctness bug, not a formatting preference.
   */
  public function testNonScalarTextStaysSearchable(): void {
    $result = $this->execute([
      'text' => ['name' => 'café', 'path' => 'a/b'],
      'search' => 'café',
      'replace' => 'coffee',
    ]);

    $this->assertSame('{"name":"coffee","path":"a/b"}', $result['text']);
    $this->assertSame(1, $result['replaced']);
  }

  /**
   * The slash half of the same rule, searched on its own.
   */
  public function testNonScalarTextKeepsUnescapedSlashes(): void {
    $result = $this->execute([
      'text' => ['path' => 'a/b'],
      'search' => 'a/b',
      'replace' => 'x',
    ]);

    $this->assertSame('{"path":"x"}', $result['text']);
    $this->assertSame(1, $result['replaced']);
  }

  /**
   * Case-insensitive LITERAL matching folds accented characters.
   *
   * The intersection the first suite missed: the case-insensitive tests were
   * ASCII-only and the multibyte test was case-sensitive, so the one
   * combination that `str_ireplace()` gets wrong was covered by neither. It
   * folds case per byte, so it answers 0 replacements here — which reads as
   * a genuine no-match and is exactly the silent-wrong-answer this node
   * refuses to ship for a bad pattern.
   */
  public function testLiteralCaseInsensitiveFoldsAccentedCharacters(): void {
    $result = $this->execute([
      'text' => 'CAFÉ au lait',
      'search' => 'café',
      'replace' => 'coffee',
      'case_sensitive' => FALSE,
    ]);

    $this->assertSame('coffee au lait', $result['text']);
    $this->assertSame(1, $result['replaced']);
    $this->assertTrue($result['replaced_any']);
  }

  /**
   * Every accented occurrence is replaced, not just the first.
   */
  public function testLiteralCaseInsensitiveFoldsEveryAccentedOccurrence(): void {
    $result = $this->execute([
      'text' => 'CAFÉ, café, Café',
      'search' => 'café',
      'replace' => 'x',
      'case_sensitive' => FALSE,
    ]);

    $this->assertSame('x, x, x', $result['text']);
    $this->assertSame(3, $result['replaced']);
  }

  /**
   * A multibyte character BEFORE the match does not shift the splice.
   *
   * The trap in the fix rather than in the original: `mb_stripos()` returns a
   * CODEPOINT offset, so pairing it with the byte-based `substr_replace()`
   * corrupts output whenever a multibyte character precedes the match —
   * trading a silent no-match for a silent mangle. Here `é` sits before the
   * needle, so the two rulers disagree and only the all-`mb_` path is right.
   */
  public function testFirstOnlyCaseInsensitiveIsNotShiftedByEarlierMultibyte(): void {
    $result = $this->execute([
      'text' => 'é FISH and fish',
      'search' => 'fish',
      'replace' => 'cat',
      'case_sensitive' => FALSE,
      'first_only' => TRUE,
    ]);

    $this->assertSame('é cat and fish', $result['text']);
    $this->assertSame(1, $result['replaced']);
  }

  /**
   * The same trap on the replace-every path.
   */
  public function testAllCaseInsensitiveIsNotShiftedByEarlierMultibyte(): void {
    $result = $this->execute([
      'text' => 'é FISH and fish',
      'search' => 'fish',
      'replace' => 'cat',
      'case_sensitive' => FALSE,
    ]);

    $this->assertSame('é cat and cat', $result['text']);
    $this->assertSame(2, $result['replaced']);
  }

  /**
   * Case-SENSITIVE multibyte matching stays on the byte path and is exact.
   */
  public function testLiteralCaseSensitiveDoesNotFoldAccentedCharacters(): void {
    $result = $this->execute([
      'text' => 'CAFÉ au lait',
      'search' => 'café',
      'replace' => 'coffee',
    ]);

    $this->assertSame('CAFÉ au lait', $result['text']);
    $this->assertSame(0, $result['replaced']);
  }

  /**
   * REGEX mode leaves the `u` modifier to the author, and this pins that.
   *
   * Not a bug and deliberately not "fixed": forcing `u` whenever the case box
   * is cleared would silently change what working patterns mean (`.` and `\w`
   * begin counting characters rather than bytes) and would make a subject
   * that is not valid UTF-8 fail outright rather than simply not match. The
   * `flags` description carries the explanation so the choice is informed.
   */
  public function testRegexCaseInsensitiveNeedsTheUnicodeFlagForAccentedText(): void {
    $params = [
      'text' => 'CAFÉ au lait',
      'search' => 'café',
      'replace' => 'coffee',
      'mode' => 'regex',
      'case_sensitive' => FALSE,
    ];

    $without = $this->execute($params);
    $this->assertSame('CAFÉ au lait', $without['text'],
      'PCRE folds case per byte until the author adds `u`.');
    $this->assertSame(0, $without['replaced']);

    $with = $this->execute($params + ['flags' => 'u']);
    $this->assertSame('coffee au lait', $with['text']);
    $this->assertSame(1, $with['replaced']);
  }

  /**
   * The count is the replacement delta, never a length comparison.
   */
  public function testSameLengthReplacementIsStillCounted(): void {
    $result = $this->execute([
      'text' => 'aaa',
      'search' => 'a',
      'replace' => 'b',
    ]);

    $this->assertSame('bbb', $result['text']);
    $this->assertSame(3, $result['replaced'],
      'A same-length rewrite would read as a no-op if the count were a size diff.');
  }

  /**
   * Every documented port is present on every return path.
   */
  public function testAllPortsArePresentOnEveryPath(): void {
    $expected = ['text', 'replaced_any', 'replaced'];

    foreach ([
      ['text' => 'abc', 'search' => 'a', 'replace' => 'X'],
      ['text' => 'abc', 'search' => 'z', 'replace' => 'X'],
      ['text' => 'abc', 'search' => ''],
      ['text' => 'abc', 'search' => 'a', 'replace' => 'X', 'first_only' => TRUE],
      ['text' => 'abc', 'search' => 'a', 'replace' => 'X', 'mode' => 'regex'],
    ] as $index => $params) {
      $result = $this->execute($params);
      foreach ($expected as $port) {
        $this->assertArrayHasKey($port, $result, "Case {$index} must emit {$port}.");
      }
    }
  }

  /**
   * The schema declares every parameter the processor reads.
   */
  public function testParameterSchemaCoversEveryReadParameter(): void {
    $properties = $this->createProcessor()->getParameterSchema()['properties'] ?? [];

    foreach (['text', 'search', 'replace', 'mode', 'case_sensitive', 'first_only', 'flags'] as $name) {
      $this->assertArrayHasKey($name, $properties);
    }
    $this->assertSame(['literal', 'regex'], $properties['mode']['enum'] ?? NULL);
    $this->assertTrue($properties['case_sensitive']['default'] ?? NULL,
      'Case-sensitive is the safe default: it never matches more than the author typed.');
  }

  /**
   * The hidden half of the pair declares its exposure in the schema.
   *
   * Both sides must say so or a regenerated node type seeds the diagnostic
   * count exposed and drifts from the shipped config.
   */
  public function testOutputSchemaDeclaresTheHiddenHalf(): void {
    $properties = $this->createProcessor()->getOutputSchema()['properties'] ?? [];

    $this->assertArrayNotHasKey('x-exposed-by-default', $properties['replaced_any'] ?? [],
      'The gate ships exposed.');
    $this->assertFalse($properties['replaced']['x-exposed-by-default'] ?? NULL,
      'The diagnostic count ships hidden.');
  }

  /**
   * A pattern that blows the JIT stack refuses as a RUNTIME failure.
   *
   * PCRE2 compiles with the JIT enabled, so a catastrophically backtracking
   * pattern over a large subject exhausts the JIT stack rather than
   * `pcre.backtrack_limit` — the sibling test above only reaches the backtrack
   * limit because its subject is small. Both are the same ReDoS, and reporting
   * this one as an invalid pattern sent the author to fix a pattern that
   * compiles perfectly.
   */
  public function testJitStackLimitRefusesAsRuntimeFailure(): void {
    $this->expectException(NodeProcessingException::class);
    $this->expectExceptionMessage('JIT stack limit');

    $this->execute([
      'text' => str_repeat('a', 100000) . 'b',
      'search' => '(a|a)+$',
      'replace' => 'X',
      'mode' => 'regex',
    ]);
  }

  /**
   * An uncompilable pattern is still the only thing reported as a bad pattern.
   *
   * Guards the inversion in pcreFailure(): PREG_INTERNAL_ERROR is the compile
   * failure, and the default arm must no longer claim anything about the
   * pattern.
   */
  public function testOnlyCompileFailureIsReportedAsInvalidPattern(): void {
    try {
      $this->execute([
        'text' => str_repeat('a', 100000) . 'b',
        'search' => '(a|a)+$',
        'replace' => 'X',
        'mode' => 'regex',
      ]);
      $this->fail('A catastrophic pattern must refuse.');
    }
    catch (NodeProcessingException $e) {
      $this->assertStringNotContainsString('not a valid regular expression', $e->getMessage());
    }
  }

  /**
   * A case-insensitive literal match refuses text that is not valid UTF-8.
   *
   * The codepoint scan is built from `mb_*` calls, and `mb_substr()` renders
   * an invalid byte as `?` rather than passing it through — so the subject
   * came back altered even on a run that matched nothing. Refusing is the
   * answer the regex arm already gives for the same condition.
   */
  public function testCaseInsensitiveLiteralRefusesInvalidUtf8(): void {
    $this->expectException(NodeProcessingException::class);
    $this->expectExceptionMessage('valid UTF-8');

    $this->execute([
      'text' => "abc\xC3\x28XYZ",
      'search' => 'abc',
      'replace' => 'Q',
      'case_sensitive' => FALSE,
    ]);
  }

  /**
   * The refusal fires even when the search would match nothing.
   *
   * This is the case that made the mangle invisible: zero replacements, and a
   * subject quietly rewritten on the way through.
   */
  public function testInvalidUtf8RefusesEvenWithNoMatch(): void {
    $this->expectException(NodeProcessingException::class);

    $this->execute([
      'text' => "abc\xC3\x28XYZ",
      'search' => 'nothing-here',
      'replace' => 'Q',
      'case_sensitive' => FALSE,
    ]);
  }

  /**
   * A case-SENSITIVE literal match still carries any bytes through untouched.
   *
   * The byte-based arm has no UTF-8 requirement, which is what makes the
   * refusal above cost an author nothing: the message points them here.
   */
  public function testCaseSensitiveLiteralPassesInvalidUtf8Through(): void {
    $text = "abc\xC3\x28XYZ";

    $result = $this->execute([
      'text' => $text,
      'search' => 'abc',
      'replace' => 'Q',
    ]);

    $this->assertSame("Q\xC3\x28XYZ", $result['text']);
    $this->assertSame(1, $result['replaced']);
  }

  /**
   * Invalid UTF-8 is untouched by a case-insensitive match that never runs.
   *
   * `first_only` takes a different arm of the same scan, so the guard has to
   * sit in front of both.
   */
  public function testFirstOnlyCaseInsensitiveRefusesInvalidUtf8(): void {
    $this->expectException(NodeProcessingException::class);
    $this->expectExceptionMessage('valid UTF-8');

    $this->execute([
      'text' => "abc\xC3\x28XYZ",
      'search' => 'abc',
      'replace' => 'Q',
      'case_sensitive' => FALSE,
      'first_only' => TRUE,
    ]);
  }

  /**
   * A non-scalar on the replace port is serialized, never dropped.
   *
   * `getString()` answers a non-scalar with its default — the empty string —
   * which turned a mis-wired port into a silent DELETE: every match removed,
   * a non-zero count, and nothing saying the replacement never arrived.
   */
  public function testNonScalarReplacementIsSerializedNotDropped(): void {
    $result = $this->execute([
      'text' => 'aXbXc',
      'search' => 'X',
      'replace' => ['z' => 1],
    ]);

    $this->assertSame('a{"z":1}b{"z":1}c', $result['text']);
    $this->assertSame(2, $result['replaced']);
  }

  /**
   * The replacement is coerced the same way the subject is.
   *
   * Same encoder flags, for the same reason: a replacement carrying `café` or
   * `a/b` must arrive as the author would read it.
   */
  public function testReplacementCoercionMatchesTheSubject(): void {
    $result = $this->execute([
      'text' => 'X',
      'search' => 'X',
      'replace' => ['name' => 'café', 'path' => 'a/b'],
    ]);

    $this->assertSame('{"name":"café","path":"a/b"}', $result['text']);
  }

  /**
   * A scalar on the replace port still casts, and an absent one still deletes.
   */
  public function testScalarAndAbsentReplacementsAreUnchanged(): void {
    $this->assertSame('a1b', $this->execute([
      'text' => 'aXb',
      'search' => 'X',
      'replace' => 1,
    ])['text']);

    $this->assertSame('ab', $this->execute([
      'text' => 'aXb',
      'search' => 'X',
    ])['text'], 'An unwired replacement deletes what was found, as documented.');
  }

  /**
   * The ReDoS ceiling still applies when the host has removed its own.
   *
   * PCRE reads a negative `pcre.backtrack_limit` as UNLIMITED, and the guard
   * took the LOWER of the host's value and its own — so `min(-1, 100000)`
   * handed back `-1` and switched off the one bound standing between a
   * pathological pattern and a request that never returns. A host value that
   * is not a bound is not treated as one.
   */
  public function testHostRemovingItsBacktrackLimitDoesNotRemoveOurs(): void {
    $before = ini_get('pcre.backtrack_limit');
    ini_set('pcre.backtrack_limit', '-1');

    try {
      $this->execute([
        'text' => str_repeat('a', 200) . 'b',
        'search' => '(a+)+$',
        'replace' => 'X',
        'mode' => 'regex',
      ]);
      $this->fail('The class ceiling must still bound the pattern.');
    }
    catch (NodeProcessingException $e) {
      $this->assertStringContainsString('limit', $e->getMessage());
    }
    finally {
      ini_set('pcre.backtrack_limit', $before === FALSE ? '1000000' : $before);
    }
  }

  /**
   * A host limit BELOW the class ceiling is still the one that governs.
   *
   * The guard tightens; it never loosens a host that has already decided.
   */
  public function testHostLimitBelowTheCeilingIsHonoured(): void {
    $before = ini_get('pcre.backtrack_limit');
    ini_set('pcre.backtrack_limit', '10');

    try {
      $this->execute([
        'text' => str_repeat('a', 50) . 'b',
        'search' => '(a+)+$',
        'replace' => 'X',
        'mode' => 'regex',
      ]);
      $this->fail('A subject this small clears the class ceiling; only the host limit can refuse it.');
    }
    catch (NodeProcessingException $e) {
      $this->assertStringContainsString('limit', $e->getMessage());
    }
    finally {
      ini_set('pcre.backtrack_limit', $before === FALSE ? '1000000' : $before);
    }
  }

  /**
   * The host's value is restored verbatim, not round-tripped through an int.
   *
   * Any value the integer cast does not reproduce would be written back
   * ALTERED, leaving every later `preg_*` call in the request running under a
   * limit this node invented.
   */
  public function testTheHostLimitIsRestoredVerbatim(): void {
    $before = ini_get('pcre.backtrack_limit');
    ini_set('pcre.backtrack_limit', '-1');

    try {
      $this->execute([
        'text' => 'abc',
        'search' => 'b',
        'replace' => 'X',
        'mode' => 'regex',
      ]);

      $this->assertSame('-1', ini_get('pcre.backtrack_limit'));
    }
    finally {
      ini_set('pcre.backtrack_limit', $before === FALSE ? '1000000' : $before);
    }
  }

}
