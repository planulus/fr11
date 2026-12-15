<?php

declare(strict_types=1);

namespace Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\flowdrop\Attribute\FlowDropNodeProcessor;
use Drupal\flowdrop\DTO\ParameterBagInterface;
use Drupal\flowdrop\Exception\FlowDropException;
use Drupal\flowdrop\Exception\InvalidNodeConfigurationException;
use Drupal\flowdrop\Exception\NodeProcessingException;
use Drupal\flowdrop\Plugin\FlowDropNodeProcessor\AbstractFlowDropNodeProcessor;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Find and replace within a text value, literally or by regular expression.
 *
 * The module could MATCH text and could not REWRITE it. {@see RegexExtractor}
 * runs `preg_match`/`preg_match_all` and returns capture groups;
 * {@see TextProcessor} applies five fixed transforms (case, trim, tags);
 * {@see SplitText} and {@see DataExtractor} cut a value up. None of them
 * substitutes. The only substitution an author had was a Twig expression in a
 * {@see DataMapper} — `{{ text|replace({'a': 'b'}) }}` — which covers literal
 * pairs and nothing else, because neither Drupal's Twig nor Symfony's
 * ExpressionLanguage exposes a regex replace. So a global regex rewrite meant
 * matching with `regex_extractor` and reassembling the string by hand, which
 * does not survive more than one match.
 *
 * EMPTY SEARCH IS A NO-OP, IN BOTH MODES. This is the rule that has to be
 * stated, because the two modes fail differently and one of them fails loudly:
 * `str_replace('', 'x', $t)` returns the subject untouched, but the regex `//`
 * is a VALID pattern that matches the zero-width position between every
 * character — so an unwired or blank `search` would splice the replacement
 * through the whole document rather than doing nothing. An unwired port
 * contributes nothing ({@see MessageAssemble} makes the same choice), so both
 * modes return the subject and a zero count.
 *
 * A PATTERN THAT DOES NOT COMPILE REFUSES; IT DOES NOT PASS THE TEXT THROUGH.
 * `regex_extractor` reports a bad pattern as an extra `error` key beside an
 * empty match list, which is survivable for a matcher — no matches is a
 * legitimate answer. For a rewriter it is not: text-out-equals-text-in is
 * exactly what a correct pattern with no matches also produces, so a silently
 * failing pattern is indistinguishable from a working one and a workflow would
 * carry it forever. The node throws instead, and the reserved `error` output
 * port is where an author who wants to handle it catches it.
 *
 * ONE SPELLING OF CASE-INSENSITIVITY, AND IT REACHES ONLY AS FAR AS THE MODE
 * CAN CARRY IT. `case_sensitive` governs both modes and `i` is therefore
 * REFUSED in the `flags` field — two ways to say the same thing is two ways
 * to disagree, and an author who cleared the checkbox and also wrote `i`
 * would have no way to read which won. What the two modes can then deliver
 * differs, and the difference is not hidden:
 *
 * - LITERAL mode folds case per CODEPOINT, via `mb_stripos()`. The obvious
 *   `str_ireplace()` folds case per BYTE, so `café` would not match `CAFÉ`
 *   and the node would answer 0 replacements — indistinguishable from a
 *   genuine no-match, which is the exact failure this class refuses to ship
 *   for a bad pattern and must not ship here either. {@see TextProcessor}
 *   already holds this line with `mb_convert_case()`.
 * - REGEX mode folds case the way PCRE does, which is per byte unless the
 *   author adds the `u` modifier. That stays the AUTHOR'S call and is not
 *   forced: `u` changes far more than case folding (`.` and `\w` begin
 *   matching codepoints rather than bytes, so a working pattern silently
 *   changes meaning) and it makes a subject that is not valid UTF-8 fail
 *   outright rather than simply not match. Forcing it would trade a visible
 *   limitation for two invisible ones. The `flags` description says what `u`
 *   is for so the choice is an informed one.
 *
 * @see \Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor\RegexExtractor
 * @see \Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor\TextProcessor
 *
 * @internal This class is not part of the public API and may change without
 *   notice.
 */
#[FlowDropNodeProcessor(
  id: "text_replace",
  label: new TranslatableMarkup("Find and Replace"),
  description: "Replace text by literal string or regular expression, with a count of what changed",
  version: "1.0.0"
)]
class TextReplace extends AbstractFlowDropNodeProcessor {

  /**
   * The substitution modes.
   */
  private const MODES = ['literal', 'regex'];

  private const DEFAULT_MODE = 'literal';

  /**
   * The regex modifiers an author may supply.
   *
   * Closed allowlist rather than a passthrough. `i` is absent on purpose (see
   * the class docblock: `case_sensitive` owns it), and so is every modifier
   * that changes what the pattern IS rather than how it reads — `e` was
   * removed in PHP 7 but a pattern carrying it fails the whole call, and an
   * unrecognised modifier is a compile error, so an author's typo would
   * present as a broken pattern rather than as a rejected flag.
   */
  private const ALLOWED_FLAGS = ['m', 's', 'x', 'u'];

  /**
   * The backtrack ceiling applied while a pattern runs.
   *
   * Mirrors {@see RegexExtractor::process()} — a catastrophically
   * backtracking pattern is bounded rather than allowed to hold the request
   * open, and the resulting refusal is reported instead of swallowed.
   */
  private const BACKTRACK_LIMIT = 100000;

  /**
   * {@inheritdoc}
   *
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The service container.
   * @param array<string, mixed> $configuration
   *   A configuration array containing information about the plugin instance.
   * @param string $plugin_id
   *   The plugin ID for the plugin instance.
   * @param mixed $plugin_definition
   *   The plugin implementation definition.
   */
  public static function create(
    ContainerInterface $container,
    array $configuration,
    $plugin_id,
    $plugin_definition,
  ): static {
    return new static($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   The rewritten text, the gate and the replacement count.
   *
   * @throws \Drupal\flowdrop\Exception\InvalidNodeConfigurationException
   *   When the mode names nothing this node has, a regex flag is not allowed,
   *   or the pattern does not compile.
   * @throws \Drupal\flowdrop\Exception\NodeProcessingException
   *   When a case-insensitive literal match is asked of text that is not
   *   valid UTF-8, or a pattern that compiled then fails at run time.
   */
  public function process(ParameterBagInterface $params): array {
    $text = self::coerceText($params->get('text'));
    $search = $params->getString('search');
    // The replacement takes the SAME coercion as the subject, deliberately,
    // rather than `getString()`. `getString()` answers a non-scalar with its
    // default — the empty string — so a `replace` port wired to a structure
    // would silently turn this node into a DELETE: every match removed, a
    // non-zero count, and nothing anywhere saying the replacement never
    // arrived. Serializing keeps the mis-wiring legible in the output.
    // `search` keeps `getString()` on purpose: its non-scalar answer is the
    // empty string, which lands on the replaces-nothing rule below, and
    // finding nothing is the one safe way for this node to be wrong.
    $replace = self::coerceText($params->get('replace'));

    // See the class docblock: nothing to find is nothing to do, and in regex
    // mode saying so is what stops `//` rewriting every position.
    if ($search === '') {
      return self::result($text, 0);
    }

    $mode = self::resolveMode($params->getString('mode', self::DEFAULT_MODE));

    $caseSensitive = $params->getBool('case_sensitive', TRUE);
    $firstOnly = $params->getBool('first_only', FALSE);

    if ($mode === 'literal') {
      // A CASE-INSENSITIVE literal match folds case per codepoint, and the
      // `mb_*` functions that do it do not pass an invalid byte through:
      // `mb_substr()` renders each one as `?`. The subject is reassembled
      // from those calls, so text that is not valid UTF-8 comes back ALTERED
      // — including on a run that matched nothing and reported `replaced:
      // 0`, which is the silent mangle this class refuses everywhere else.
      // Refusing is the answer the regex arm already gives for exactly this
      // condition (see self::pcreFailure()), and it costs nothing an author
      // needs: the case-SENSITIVE arm is byte-based end to end and keeps
      // handling such input untouched, which is what the message points at.
      if (!$caseSensitive && !mb_check_encoding($text, 'UTF-8')) {
        throw new NodeProcessingException(
          'A case-insensitive literal match needs valid UTF-8 text, and this input is not. Clean the input, or tick "Case sensitive" — an exact match compares bytes and handles any input.'
        );
      }

      return $firstOnly
        ? self::replaceFirstLiteral($text, $search, $replace, $caseSensitive)
        : self::replaceAllLiteral($text, $search, $replace, $caseSensitive);
    }

    return self::replaceRegex(
      $text,
      $search,
      $replace,
      $caseSensitive,
      $firstOnly,
      $params->getString('flags')
    );
  }

  /**
   * Replaces every literal occurrence.
   *
   * @param string $text
   *   The subject.
   * @param string $search
   *   The literal needle.
   * @param string $replace
   *   The replacement, used verbatim — `$1` is the two characters `$1` here,
   *   not a backreference.
   * @param bool $caseSensitive
   *   Whether the match respects case.
   *
   * @return array<string, mixed>
   *   The node output.
   */
  private static function replaceAllLiteral(string $text, string $search, string $replace, bool $caseSensitive): array {
    // A case-SENSITIVE literal match is an exact byte comparison, which is
    // already correct for multibyte text: identical codepoints are identical
    // bytes. Only case folding needs to know about codepoints.
    if ($caseSensitive) {
      $count = 0;
      $result = str_replace($search, $replace, $text, $count);
      return self::result($result, $count);
    }

    // PHP ships no `mb_str_ireplace()`, so the scan is written out. It walks
    // forward with an offset rather than re-slicing the remainder each time,
    // so a document with many matches stays linear instead of quadratic.
    $needleLength = mb_strlen($search);
    if ($needleLength === 0) {
      // Unreachable: process() refuses an empty search before dispatching
      // here. Guarded anyway, because a zero-length needle would leave the
      // offset unmoved and spin forever.
      return self::result($text, 0);
    }

    $result = '';
    $offset = 0;
    $count = 0;
    while (($position = mb_stripos($text, $search, $offset)) !== FALSE) {
      $result .= mb_substr($text, $offset, $position - $offset) . $replace;
      $offset = $position + $needleLength;
      $count++;
    }

    return self::result($result . mb_substr($text, $offset), $count);
  }

  /**
   * Replaces the first literal occurrence only.
   *
   * `str_replace()` has no limit parameter, so the bound is applied
   * positionally: locate the needle once and splice over exactly its length,
   * which preserves the ORIGINAL casing of everything around a
   * case-insensitive match — the needle's own casing is what gets discarded,
   * which is the point.
   *
   * BYTES AND CODEPOINTS MUST NOT BE MIXED HERE. The two arms use two
   * different rulers and each stays on its own: `strpos()` returns a byte
   * offset and pairs with `strlen()`/`substr_replace()`, while
   * `mb_stripos()` returns a CODEPOINT offset and pairs with
   * `mb_strlen()`/`mb_substr()`. Feeding an `mb_stripos()` offset to
   * `substr_replace()` corrupts the output whenever a multibyte character
   * sits BEFORE the match — a silent mangle, which is worse than the silent
   * no-match that using the byte functions throughout would cause.
   *
   * @param string $text
   *   The subject.
   * @param string $search
   *   The literal needle.
   * @param string $replace
   *   The replacement, used verbatim.
   * @param bool $caseSensitive
   *   Whether the match respects case.
   *
   * @return array<string, mixed>
   *   The node output.
   */
  private static function replaceFirstLiteral(string $text, string $search, string $replace, bool $caseSensitive): array {
    if ($caseSensitive) {
      $position = strpos($text, $search);
      return $position === FALSE
        ? self::result($text, 0)
        : self::result(substr_replace($text, $replace, $position, strlen($search)), 1);
    }

    $position = mb_stripos($text, $search);
    if ($position === FALSE) {
      return self::result($text, 0);
    }

    return self::result(
      mb_substr($text, 0, $position) . $replace . mb_substr($text, $position + mb_strlen($search)),
      1
    );
  }

  /**
   * Replaces by regular expression.
   *
   * The pattern is wrapped in `/…/` — the same delimiter
   * {@see RegexExtractor} uses, so one syntax covers both nodes and a literal
   * `/` needs escaping in either. The replacement DOES expand backreferences
   * (`$1`, `\1`, `${1}`), which is why the literal mode above exists: an
   * author replacing a string that contains `$` wants that mode, not this one
   * with escaping.
   *
   * @param string $text
   *   The subject.
   * @param string $search
   *   The pattern, without delimiters.
   * @param string $replace
   *   The replacement, with backreferences expanded.
   * @param bool $caseSensitive
   *   Whether the match respects case; FALSE adds the `i` modifier.
   * @param bool $firstOnly
   *   Whether to stop after one replacement.
   * @param string $flags
   *   Extra modifiers, validated against self::ALLOWED_FLAGS.
   *
   * @return array<string, mixed>
   *   The node output.
   *
   * @throws \Drupal\flowdrop\Exception\InvalidNodeConfigurationException
   *   When a flag is not allowed, or the pattern does not compile.
   * @throws \Drupal\flowdrop\Exception\NodeProcessingException
   *   When the pattern compiles and then fails while running — a blown PCRE
   *   limit, or any other run-time error.
   */
  private static function replaceRegex(
    string $text,
    string $search,
    string $replace,
    bool $caseSensitive,
    bool $firstOnly,
    string $flags,
  ): array {
    $modifiers = self::validateFlags($flags);
    if (!$caseSensitive) {
      $modifiers .= 'i';
    }

    $pattern = '/' . $search . '/' . $modifiers;

    $count = 0;
    // The host's value is kept as the RAW string it was read as and restored
    // verbatim. Round-tripping it through `(int)` looks equivalent and is not:
    // any value PHP's integer cast does not reproduce — a shorthand, an empty
    // string on a host where the directive is blank — would be written back
    // ALTERED, leaving every later `preg_*` call in the request running under
    // a limit this node invented.
    $previousLimit = (string) ini_get('pcre.backtrack_limit');
    ini_set('pcre.backtrack_limit', (string) self::backtrackCeiling($previousLimit));

    try {
      $result = @preg_replace(
        $pattern,
        $replace,
        $text,
        $firstOnly ? 1 : -1,
        $count
      );
    }
    finally {
      ini_set('pcre.backtrack_limit', $previousLimit);
    }

    if ($result === NULL) {
      throw self::pcreFailure($search, preg_last_error());
    }

    return self::result($result, $count);
  }

  /**
   * Resolves the requested mode, or refuses it.
   *
   * THE MODE IS CONNECTABLE, so this value does not only come from the enum
   * select in the config form — it can arrive from a wired port, from a model,
   * or from data. That is why an unrecognised value is not quietly swallowed
   * here the way {@see TextProcessor} swallows an unknown operation: the two
   * modes do not do a similar thing slightly differently, they disagree about
   * what the author's `search` MEANS. A `regexp` typo falling back to
   * `literal` turns `.` from "any character" into a full stop, and the run
   * still returns rewritten text with a non-zero count — a wrong answer
   * indistinguishable from a right one, which is the failure this class
   * refuses everywhere else.
   *
   * Case and surrounding whitespace ARE forgiven, because they carry no
   * second meaning: `Regex`, ` regex ` and `REGEX` can only be the one mode
   * this node has, so normalising them serves the author instead of quizzing
   * them. Anything still unrecognised after that is a genuine ambiguity and
   * refuses.
   *
   * @param string $mode
   *   The requested mode.
   *
   * @return string
   *   A member of self::MODES.
   *
   * @throws \Drupal\flowdrop\Exception\InvalidNodeConfigurationException
   *   When the value names no mode this node has.
   */
  private static function resolveMode(string $mode): string {
    $normalized = strtolower(trim($mode));
    if ($normalized === '') {
      return self::DEFAULT_MODE;
    }
    if (!in_array($normalized, self::MODES, TRUE)) {
      throw new InvalidNodeConfigurationException(sprintf(
        'Unsupported mode "%s". Use one of: %s.',
        $mode,
        implode(', ', self::MODES)
      ));
    }

    return $normalized;
  }

  /**
   * Picks the backtrack ceiling to run a pattern under.
   *
   * The ceiling is the LOWER of the host's limit and this class's own, so a
   * host that has already tightened the bound keeps its choice. A host value
   * of `0` or a negative number is not a lower bound, though — PCRE reads a
   * negative limit as UNLIMITED, and `min()` would hand that straight back,
   * silently switching off the one guard standing between a pathological
   * pattern and a request that never returns. Neither is treated as a bound;
   * this class's own applies.
   *
   * @param string $hostLimit
   *   The host's `pcre.backtrack_limit`, as read.
   *
   * @return int
   *   The limit to run under.
   */
  private static function backtrackCeiling(string $hostLimit): int {
    $host = (int) $hostLimit;

    return $host > 0 ? min($host, self::BACKTRACK_LIMIT) : self::BACKTRACK_LIMIT;
  }

  /**
   * Validates the author-supplied modifiers.
   *
   * @param string $flags
   *   The raw flag string.
   *
   * @return string
   *   The deduplicated modifiers, safe to append to a pattern.
   *
   * @throws \Drupal\flowdrop\Exception\InvalidNodeConfigurationException
   *   When a character is not an allowed modifier.
   */
  private static function validateFlags(string $flags): string {
    $seen = [];
    foreach (str_split($flags) as $flag) {
      if ($flag === '') {
        continue;
      }
      if ($flag === 'i') {
        throw new InvalidNodeConfigurationException(
          'The regex flag "i" is not accepted here: untick "Case sensitive" instead, so only one setting controls case.'
        );
      }
      if (!in_array($flag, self::ALLOWED_FLAGS, TRUE)) {
        throw new InvalidNodeConfigurationException(sprintf(
          'Unsupported regex flag "%s". Allowed flags: %s.',
          $flag,
          implode(', ', self::ALLOWED_FLAGS)
        ));
      }
      $seen[$flag] = TRUE;
    }

    return implode('', array_keys($seen));
  }

  /**
   * Builds the exception for a `preg_replace()` that returned NULL.
   *
   * A compile failure is the author's pattern and reads as configuration; a
   * limit blown at run time is a runtime failure of a pattern that did
   * compile. Both refuse, and neither is retryable — the same input reproduces
   * it — so neither carries RetryableExceptionInterface.
   *
   * ONLY PREG_INTERNAL_ERROR MEANS "DID NOT COMPILE", so it is the only code
   * that may be reported as a bad pattern, and everything unrecognised falls
   * to a runtime failure rather than the other way round. Reading the default
   * as a compile failure was wrong in the case that matters most: PCRE2's JIT
   * is enabled by default, so a catastrophically backtracking pattern over a
   * large subject exhausts the JIT STACK — `PREG_JIT_STACKLIMIT_ERROR` — long
   * before it reaches `pcre.backtrack_limit`. That is the ReDoS this class
   * bounds on purpose, and it was arriving as an
   * `InvalidNodeConfigurationException` telling the author their pattern was
   * invalid when it compiles perfectly — sending them to fix the one thing
   * that was not broken.
   *
   * @param string $search
   *   The pattern, for the message.
   * @param int $error
   *   The value of preg_last_error().
   *
   * @return \Drupal\flowdrop\Exception\FlowDropException
   *   The exception to throw.
   */
  private static function pcreFailure(string $search, int $error): FlowDropException {
    return match ($error) {
      PREG_BACKTRACK_LIMIT_ERROR => new NodeProcessingException(
        'Regex backtrack limit exceeded. Simplify the pattern or reduce the input size.'
      ),
      PREG_JIT_STACKLIMIT_ERROR => new NodeProcessingException(
        'Regex JIT stack limit exceeded: the pattern backtracks catastrophically on this input. Simplify the pattern or reduce the input size.'
      ),
      PREG_RECURSION_LIMIT_ERROR => new NodeProcessingException(
        'Regex recursion limit exceeded. Simplify the pattern.'
      ),
      PREG_BAD_UTF8_ERROR, PREG_BAD_UTF8_OFFSET_ERROR => new NodeProcessingException(
        'The input is not valid UTF-8, which the "u" flag requires. Drop the flag or clean the input.'
      ),
      PREG_INTERNAL_ERROR => new InvalidNodeConfigurationException(sprintf(
        'The pattern "%s" is not a valid regular expression.',
        $search
      )),
      default => new NodeProcessingException(sprintf(
        'The pattern "%s" compiled and then failed while running (PCRE error %d).',
        $search,
        $error
      )),
    };
  }

  /**
   * Coerces an incoming value to a string.
   *
   * Used for both the `text` and the `replace` port, which is why it is not
   * named for the subject: the two ports need the same answer to the same
   * question, and {@see process()} says why `replace` cannot use
   * `getString()`.
   *
   * Follows {@see MessageFromText::coerceContent()} on what a non-string on a
   * text port MEANS — a scalar casts, a non-scalar is JSON-serialized rather
   * than blanked, so a structure that reaches this port survives as text a
   * pattern can act on, and a value that cannot be encoded reads as no text.
   *
   * IT DIVERGES ON THE ENCODER FLAGS, DELIBERATELY. `json_encode()`'s
   * defaults escape non-ASCII to `\uXXXX` and forward slashes to `\/`, so
   * `['name' => 'café', 'path' => 'a/b']` arrives here as
   * `{"name":"caf\u00e9","path":"a\/b"}` — and a search for `café` or `a/b`,
   * the two things an author would actually type, then finds nothing. For a
   * node whose entire job is locating a substring, mangling the subject
   * before the search is not a cosmetic difference. `JSON_UNESCAPED_UNICODE`
   * and `JSON_UNESCAPED_SLASHES` keep the text searchable. MessageFromText
   * has the same escaping and does not need the same fix: its output is read
   * as prose by a model, never matched against an author's literal.
   *
   * @param mixed $raw
   *   The raw value on the port.
   *
   * @return string
   *   The coerced string.
   */
  private static function coerceText(mixed $raw): string {
    if ($raw === NULL) {
      return '';
    }
    if (is_scalar($raw)) {
      return (string) $raw;
    }
    $encoded = json_encode($raw, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    return $encoded === FALSE ? '' : $encoded;
  }

  /**
   * Assembles the output triple.
   *
   * The count is the number of substitutions PERFORMED, reported by PHP's own
   * out-parameter — never a comparison of lengths, which reads a
   * same-length replacement as a no-op and a multi-match rewrite as one.
   *
   * @param string $text
   *   The rewritten text.
   * @param int $count
   *   How many replacements were made.
   *
   * @return array<string, mixed>
   *   The node output.
   */
  private static function result(string $text, int $count): array {
    return [
      'text' => $text,
      'replaced_any' => $count > 0,
      'replaced' => $count,
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getParameterSchema(): array {
    return [
      'type' => 'object',
      'properties' => [
        'text' => [
          'type' => 'string',
          'title' => 'Text',
          'description' => 'The text to rewrite. Wire any string output here.',
          'default' => '',
          'format' => 'multiline',
        ],
        'search' => [
          'type' => 'string',
          'title' => 'Find',
          'description' => 'What to look for: a literal string, or a regular expression without delimiters when Mode is `regex`. Leaving this empty replaces nothing.',
          'default' => '',
        ],
        'replace' => [
          'type' => 'string',
          'title' => 'Replace with',
          'description' => 'The replacement. In `regex` mode backreferences expand (`$1`, `${1}`); in `literal` mode the text is used exactly as written. Empty deletes what was found.',
          'default' => '',
        ],
        'mode' => [
          'type' => 'string',
          'title' => 'Mode',
          'description' => 'How to interpret Find: `literal` matches the string as typed, `regex` treats it as a pattern. Wiring this port with any other value refuses the run rather than guessing — the two modes disagree about what Find means, so a wrong guess rewrites text and reports success.',
          'default' => self::DEFAULT_MODE,
          'enum' => self::MODES,
        ],
        'case_sensitive' => [
          'type' => 'boolean',
          'title' => 'Case sensitive',
          'description' => 'Whether Find must match case. This is the only case setting — the regex flag `i` is refused. In `literal` mode a case-insensitive match handles accented and non-Latin text correctly, and requires the text to be valid UTF-8 — an exact match has no such requirement. In `regex` mode it matches PCRE, which folds case byte by byte until you add the `u` flag — so `café` will not match `CAFÉ` without it.',
          'default' => TRUE,
        ],
        'first_only' => [
          'type' => 'boolean',
          'title' => 'First match only',
          'description' => 'Replace only the first occurrence instead of every one.',
          'default' => FALSE,
          'x-exposed-by-default' => FALSE,
        ],
        'flags' => [
          'type' => 'string',
          'title' => 'Regex flags',
          'description' => 'Extra regex modifiers, `regex` mode only. Allowed: `m` (^ and $ per line), `s` (dot matches newline), `x` (ignore whitespace in the pattern), `u` (treat pattern and text as UTF-8 — required for a case-insensitive match on accented or non-Latin text, and it also makes `.` and `\w` count characters rather than bytes; a subject that is not valid UTF-8 fails instead of matching). Any other flag is refused.',
          'default' => '',
          'x-exposed-by-default' => FALSE,
        ],
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getOutputSchema(): array {
    return [
      'type' => 'object',
      'properties' => [
        'text' => [
          'type' => 'string',
          'title' => 'Text',
          'description' => 'The rewritten text. Identical to the input when nothing matched.',
        ],
        'replaced_any' => [
          'type' => 'boolean',
          'title' => 'Replaced Any',
          'description' => 'TRUE when at least one replacement was made. Wire straight into a Boolean Gateway — the `text` port alone cannot tell a no-match apart from a match, since both return a string.',
        ],
        'replaced' => [
          'type' => 'integer',
          'title' => 'Replacements',
          'description' => 'How many replacements were made. Diagnostic; reveal it when a pattern is matching more or less than you expect. Always 0 or 1 when First match only is set.',
          'x-exposed-by-default' => FALSE,
        ],
      ],
    ];
  }

}
