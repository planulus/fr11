<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_node_processor\Unit\Plugin\FlowDropNodeProcessor;

use Symfony\Component\DependencyInjection\ContainerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Tests\flowdrop\Traits\FlowDropArrayAssertionsTrait;
use Drupal\flowdrop\DTO\ParameterBag;
use Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor\RegexExtractor;
use PHPUnit\Framework\TestCase;

/**
 * Tests the RegexExtractor node processor.
 *
 * RegexExtractor has NO throw statements: a PCRE compile failure or a
 * backtrack-limit trip is caught by `preg_last_error()` and degrades
 * in-band to an "error" output key instead of raising an exception — there
 * is no error-edge contract to bind to RT-ERR here. No spec-registry rule
 * governs `regex_extractor` today (confirmed against
 * docs/development/specification-registry.md: GR-LANG covers the
 * DataMapper-family expression sub-languages, not raw PCRE, and RT-DATA
 * covers cross-wire dependency ordering, not this node's own transform),
 * so these tests pin today's behaviour without a `spec-registry:` binding.
 *
 * @group flowdrop_node_processor
 */
#[Group('flowdrop_node_processor')]
#[CoversClass(RegexExtractor::class)]
class RegexExtractorTest extends TestCase {

  use FlowDropArrayAssertionsTrait;

  /**
   * Creates a RegexExtractor processor instance.
   *
   * @return \Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor\RegexExtractor
   *   The processor instance.
   */
  private function createProcessor(): RegexExtractor {
    return new RegexExtractor([], 'regex_extractor', ['id' => 'regex_extractor']);
  }

  /**
   * Tests the static factory constructs a processor.
   */
  public function testCreateReturnsInstance(): void {
    $container = $this->createMock(ContainerInterface::class);
    $processor = RegexExtractor::create($container, [], 'regex_extractor', ['id' => 'regex_extractor']);
    $this->assertInstanceOf(RegexExtractor::class, $processor);
  }

  /**
   * Tests missing pattern/text short-circuits to an empty, error-free result.
   */
  public function testMissingPatternAndTextYieldsEmptyResult(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([]));

    $this->assertSame([], $result['matches']);
    $this->assertSame(0, $result['total_matches']);
    $this->assertArrayNotHasKey('error', $result);
  }

  /**
   * Tests a single match (matchAll FALSE, the default) against plain text.
   */
  public function testSingleMatchWithoutCaptureGroups(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'pattern' => '\\d+',
      'text' => 'abc123def',
    ]));

    $this->assertSame(['123'], $result['matches']);
    $this->assertSame(1, $result['total_matches']);
    $this->assertFalse($result['match_all']);
    $this->assertArrayNotHasKey('error', $result);
  }

  /**
   * Tests "total_matches" in single-match mode counts ARRAY ELEMENTS.
   *
   * Documented surprise: "total_matches" is `count($matches)`, and in
   * matchAll=FALSE mode $matches is preg_match()'s own output array — one
   * element for the full match plus one per capture group. So a pattern
   * with two capture groups reports total_matches=3 for what is plainly a
   * single match; the key does not mean "how many times the pattern
   * matched" in this mode, only in matchAll mode (see
   * testMatchAllCountsMatchSetsNotArrayElements()). Pinned as a
   * decision-on-record, not fixed here.
   */
  public function testSingleMatchTotalCountsCaptureGroupsToo(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'pattern' => '(\\d+)-(\\d+)',
      'text' => '12-34',
    ]));

    $this->assertSame(['12-34', '12', '34'], $result['matches']);
    $this->assertSame(3, $result['total_matches']);
  }

  /**
   * Tests matchAll=TRUE finds every occurrence via PREG_SET_ORDER.
   *
   * Here "total_matches" DOES mean "how many times the pattern matched" —
   * count() is over the outer PREG_SET_ORDER array, one entry per match.
   */
  public function testMatchAllCountsMatchSetsNotArrayElements(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'pattern' => '\\d+',
      'text' => 'a1 b22 c333',
      'matchAll' => TRUE,
    ]));

    $this->assertSame([['1'], ['22'], ['333']], $result['matches']);
    $this->assertSame(3, $result['total_matches']);
  }

  /**
   * Tests a pattern that never matches yields an empty result, not an error.
   */
  public function testNoMatchYieldsEmptyMatchesWithoutError(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'pattern' => 'xyz',
      'text' => 'abc',
    ]));

    $this->assertSame([], $result['matches']);
    $this->assertSame(0, $result['total_matches']);
    $this->assertArrayNotHasKey('error', $result);
  }

  /**
   * Tests a supplied flag (case-insensitive "i") is honoured.
   */
  public function testFlagsAreHonoured(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'pattern' => 'hello',
      'text' => 'HELLO world',
      'flags' => 'i',
    ]));

    $this->assertSame(['HELLO'], $result['matches']);
    $this->assertSame('i', $result['flags']);
  }

  /**
   * Tests an explicit text of "0" is treated as absent, not as real input.
   *
   * Documented surprise: text is read with `$params->get("text") ?: ""`,
   * and PHP's `?:` treats the string "0" as falsy — so an author-supplied
   * literal "0" is silently discarded and the node behaves as though no
   * text were given at all, unlike "pattern"/"flags" which are only
   * replaced when actually NULL or non-scalar. Pinned as a
   * decision-on-record, not fixed here.
   */
  public function testExplicitZeroStringTextIsTreatedAsAbsent(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'pattern' => '\\d',
      'text' => '0',
    ]));

    $this->assertSame([], $result['matches']);
    $this->assertSame(0, $result['total_matches']);
  }

  /**
   * Tests a non-string scalar pattern is coerced to a string and still runs.
   */
  public function testNonStringScalarPatternIsCoercedAndMatches(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'pattern' => 5,
      'text' => 'x5y',
    ]));

    $this->assertSame('5', $result['pattern']);
    $this->assertSame(['5'], $result['matches']);
  }

  /**
   * Tests a non-string scalar "flags" is coerced to a string too.
   *
   * A coerced "0" is not a valid PCRE modifier character, so this
   * incidentally also exercises the malformed-regex error path — the
   * coercion itself is the point, not a clean match.
   */
  public function testNonStringScalarFlagsIsCoercedToString(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'pattern' => '5',
      'text' => 'x5y',
      'flags' => 0,
    ]));

    $this->assertSame('0', $result['flags']);
    $this->assertArrayHasKey('error', $result);
  }

  /**
   * Tests "match_all" echoes the raw matchAll parameter, not a cast bool.
   *
   * A truthy non-bool value still routes into the preg_match_all() branch
   * (executed correctly), but the "match_all" output key reflects whatever
   * was passed in verbatim.
   */
  public function testMatchAllOutputEchoesRawValue(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'pattern' => '\\d',
      'text' => '1 2',
      'matchAll' => 'yes',
    ]));

    $this->assertSame('yes', $result['match_all']);
    // A truthy string still takes the matchAll branch (PREG_SET_ORDER sets).
    $this->assertSame([['1'], ['2']], $result['matches']);
  }

  /**
   * Tests a malformed pattern degrades to an "Internal regex error" message.
   */
  public function testMalformedPatternDegradesToInternalErrorMessage(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'pattern' => '(unclosed',
      'text' => 'abc',
    ]));

    $this->assertSame([], $result['matches']);
    $this->assertSame(0, $result['total_matches']);
    $this->assertSame('Internal regex error occurred.', $result['error']);
  }

  /**
   * Tests catastrophic backtracking degrades to a backtrack-limit message.
   *
   * The classic `^(a+)+$` ReDoS pattern against a run of "a"s with a
   * trailing non-matching character defeats the processor's own reduced
   * pcre.backtrack_limit (min(previous, 100000)) almost immediately, so the
   * test stays fast while still exercising the real PCRE error path.
   */
  public function testCatastrophicBacktrackingDegradesToBacktrackLimitMessage(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'pattern' => '^(a+)+$',
      'text' => str_repeat('a', 25) . 'b',
    ]));

    $this->assertSame([], $result['matches']);
    $this->assertSame(
      'Regex backtrack limit exceeded. Simplify the pattern or reduce input size.',
      $result['error'],
    );
  }

  /**
   * The ReDoS ceiling still applies when the host has removed its own.
   *
   * PCRE reads a negative `pcre.backtrack_limit` as UNLIMITED, and the guard
   * took the LOWER of the host's value and its own — so `min(-1, 100000)`
   * handed back `-1` and switched the guard off entirely on such a host.
   */
  public function testHostRemovingItsBacktrackLimitDoesNotRemoveOurs(): void {
    $before = ini_get('pcre.backtrack_limit');
    ini_set('pcre.backtrack_limit', '-1');

    try {
      $result = $this->createProcessor()->process(new ParameterBag([
        'pattern' => '^(a+)+$',
        'text' => str_repeat('a', 25) . 'b',
      ]));

      $this->assertSame([], $result['matches']);
      $error = $result['error'] ?? '';
      $this->assertIsString($error);
      $this->assertStringContainsString('backtrack limit', $error);
    }
    finally {
      ini_set('pcre.backtrack_limit', $before === FALSE ? '1000000' : $before);
    }
  }

  /**
   * The host's value is restored verbatim, not round-tripped through an int.
   */
  public function testTheHostLimitIsRestoredVerbatim(): void {
    $before = ini_get('pcre.backtrack_limit');
    ini_set('pcre.backtrack_limit', '-1');

    try {
      $this->createProcessor()->process(new ParameterBag([
        'pattern' => 'a',
        'text' => 'abc',
      ]));

      $this->assertSame('-1', ini_get('pcre.backtrack_limit'));
    }
    finally {
      ini_set('pcre.backtrack_limit', $before === FALSE ? '1000000' : $before);
    }
  }

  /**
   * Tests the parameter schema declares the four input properties.
   */
  public function testParameterSchemaShape(): void {
    $processor = $this->createProcessor();
    $schema = $processor->getParameterSchema();

    $this->assertSame('object', $this->assertArrayPath($schema, 'type'));
    $properties = $this->assertArrayPathArray($schema, 'properties');
    $this->assertArrayHasKey('text', $properties);
    $this->assertArrayHasKey('pattern', $properties);
    $this->assertArrayHasKey('flags', $properties);
    $this->assertArrayHasKey('matchAll', $properties);
    $this->assertFalse($this->assertArrayPath($schema, 'properties.matchAll.default'));
  }

  /**
   * Tests the output schema declares all five output keys.
   *
   * Note the schema does not declare an "error" property even though
   * process() adds one conditionally — the same shape gap already pinned
   * for other processors in this wave, not re-litigated here.
   */
  public function testOutputSchemaShape(): void {
    $processor = $this->createProcessor();
    $schema = $processor->getOutputSchema();

    $properties = $this->assertArrayPathArray($schema, 'properties');
    foreach (['matches', 'pattern', 'flags', 'match_all', 'total_matches'] as $key) {
      $this->assertArrayHasKey($key, $properties);
    }
    $this->assertArrayNotHasKey('error', $properties);
  }

}
