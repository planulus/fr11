<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_node_processor\Unit\Plugin\FlowDropNodeProcessor;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\flowdrop\DTO\ParameterBag;
use Drupal\Tests\flowdrop\Traits\FlowDropArrayAssertionsTrait;
use Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor\MarkdownToHtml;
use PHPUnit\Framework\TestCase;

/**
 * Tests the MarkdownToHtml node processor.
 *
 * Tests verify the HTML output of both the CommonMark library path and the
 * regex fallback path. The plugin selects the path automatically via
 * class_exists('League\CommonMark\CommonMarkConverter'), so tests assert
 * semantic equivalence rather than byte-identical output.
 *
 * @group flowdrop_node_processor
 */
#[Group('flowdrop_node_processor')]
#[CoversClass(MarkdownToHtml::class)]
class MarkdownToHtmlTest extends TestCase {

  use FlowDropArrayAssertionsTrait;

  /**
   * Asserts the result carries a string "html" output and returns it.
   *
   * @param array<string, mixed> $result
   *   The process() result.
   *
   * @return string
   *   The HTML output.
   */
  private function htmlOf(array $result): string {
    $html = $this->assertArrayPath($result, 'html');
    $this->assertIsString($html);
    return $html;
  }

  /**
   * Creates a MarkdownToHtml processor instance.
   *
   * @return \Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor\MarkdownToHtml
   *   The processor instance.
   */
  private function createProcessor(): MarkdownToHtml {
    return new MarkdownToHtml([], 'markdown_to_html', ['id' => 'markdown_to_html']);
  }

  /**
   * Tests H1 heading conversion.
   */
  public function testH1Heading(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'text' => "# Main Title\n",
    ]));

    $this->assertStringContainsString('<h1>', $this->htmlOf($result));
    $this->assertStringContainsString('Main Title', $this->htmlOf($result));
  }

  /**
   * Tests H2 heading conversion.
   */
  public function testH2Heading(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'text' => "## Section Title\n",
    ]));

    $this->assertStringContainsString('<h2>', $this->htmlOf($result));
    $this->assertStringContainsString('Section Title', $this->htmlOf($result));
  }

  /**
   * Tests bold text conversion.
   */
  public function testBoldText(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'text' => "**bold content**",
    ]));

    $this->assertStringContainsString('<strong>', $this->htmlOf($result));
    $this->assertStringContainsString('bold content', $this->htmlOf($result));
  }

  /**
   * Tests italic text conversion.
   */
  public function testItalicText(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'text' => "*italic content*",
    ]));

    $this->assertStringContainsString('<em>', $this->htmlOf($result));
    $this->assertStringContainsString('italic content', $this->htmlOf($result));
  }

  /**
   * Tests fenced code block conversion.
   */
  public function testFencedCodeBlock(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'text' => "```php\necho 'hello';\n```\n",
    ]));

    $this->assertStringContainsString('<code', $this->htmlOf($result));
    $this->assertStringContainsString("echo", $this->htmlOf($result));
  }

  /**
   * Tests link conversion.
   */
  public function testLinkConversion(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'text' => "[Example](https://example.com)",
    ]));

    $this->assertStringContainsString('<a ', $this->htmlOf($result));
    $this->assertStringContainsString('https://example.com', $this->htmlOf($result));
    $this->assertStringContainsString('Example', $this->htmlOf($result));
  }

  /**
   * Tests that dangerous protocols are stripped from links.
   */
  public function testDangerousProtocolStripped(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'text' => "[Click](javascript:alert(1))",
    ]));

    $this->assertStringNotContainsString('javascript:', $this->htmlOf($result));
  }

  /**
   * Tests strip_h1 parameter removes the first H1 heading.
   */
  public function testStripH1RemovesFirstHeading(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'text' => "# The Title\n\nBody content.",
      'strip_h1' => TRUE,
    ]));

    $this->assertStringNotContainsString('<h1>', $this->htmlOf($result));
    $this->assertStringContainsString('Body content', $this->htmlOf($result));
  }

  /**
   * Tests that strip_h1 does not affect H2+ headings.
   */
  public function testStripH1DoesNotAffectH2(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'text' => "# Title\n\n## Section\n\nContent.",
      'strip_h1' => TRUE,
    ]));

    $this->assertStringContainsString('<h2>', $this->htmlOf($result));
    $this->assertStringContainsString('Section', $this->htmlOf($result));
  }

  /**
   * Tests that strip_h1 defaults to FALSE.
   */
  public function testStripH1DefaultsFalse(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'text' => "# My Title\n\nContent.",
    ]));

    $this->assertStringContainsString('<h1>', $this->htmlOf($result));
    $this->assertStringContainsString('My Title', $this->htmlOf($result));
  }

  /**
   * Tests that raw output equals the original input before strip_h1.
   */
  public function testRawIsOriginalInput(): void {
    $processor = $this->createProcessor();
    $input = "# Title\n\nContent.";
    $result = $processor->process(new ParameterBag([
      'text' => $input,
      'strip_h1' => TRUE,
    ]));

    $this->assertSame($input, $result['raw']);
  }

  /**
   * Tests that empty input returns empty html.
   */
  public function testEmptyInputReturnsEmptyHtml(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag(['text' => '']));

    $this->assertIsString($result['html']);
    $this->assertSame('', trim($result['html']));
  }

  /**
   * Tests that HTML special characters in headings are escaped.
   */
  public function testHeadingContentIsEscaped(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'text' => "## Hello <script>alert(1)</script>\n",
    ]));

    $this->assertStringNotContainsString('<script>', $this->htmlOf($result));
  }

  /**
   * Tests horizontal rule conversion.
   */
  public function testHorizontalRule(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'text' => "---\n",
    ]));

    $this->assertStringContainsString('<hr', $this->htmlOf($result));
  }

  /**
   * Runs the regex fallback converter directly.
   *
   * The tests above exercise whichever path convert() picks, and in this
   * checkout league/commonmark is installed, so they never reach the
   * fallback. league/commonmark is only a `suggest` entry in composer.json,
   * so on a site that has not installed it the fallback is the whole of the
   * conversion — live production code that no test could otherwise enter.
   * Reflection is the only way in: the branch is selected by class_exists()
   * on a class the test run cannot unload.
   *
   * @param string $markdown
   *   Markdown text.
   *
   * @return string
   *   The HTML the fallback produces.
   */
  private function regexConvert(string $markdown): string {
    $method = new \ReflectionMethod(MarkdownToHtml::class, 'regexConvert');
    $html = $method->invoke($this->createProcessor(), $markdown);
    $this->assertIsString($html);
    return $html;
  }

  /**
   * The fallback converts all six heading levels and escapes their content.
   */
  public function testFallbackConvertsHeadingLevels(): void {
    $this->assertSame('<h1>One</h1>', $this->regexConvert("# One\n"));
    $this->assertSame('<h3>Three</h3>', $this->regexConvert("### Three\n"));
    $this->assertSame('<h6>Six</h6>', $this->regexConvert("###### Six\n"));

    $this->assertSame(
      '<h2>Hi &lt;script&gt;x&lt;/script&gt;</h2>',
      $this->regexConvert("## Hi <script>x</script>\n"),
    );
  }

  /**
   * The fallback folds a run of quoted lines into one blockquote.
   */
  public function testFallbackConvertsBlockquote(): void {
    $this->assertSame(
      "<blockquote>quoted line\nsecond line</blockquote>",
      $this->regexConvert("> quoted line\n> second line\n"),
    );
  }

  /**
   * The fallback converts bullet lists, whichever bullet marker is used.
   */
  public function testFallbackConvertsUnorderedList(): void {
    $this->assertSame(
      "<ul>\n<li>one</li>\n<li>two</li>\n</ul>",
      $this->regexConvert("* one\n* two\n"),
    );
    $this->assertSame(
      "<ul>\n<li>dash</li>\n</ul>",
      $this->regexConvert("- dash\n"),
    );
    $this->assertSame(
      "<ul>\n<li>plus</li>\n</ul>",
      $this->regexConvert("+ plus\n"),
    );
  }

  /**
   * The fallback converts numbered lists, ignoring the numbers written.
   */
  public function testFallbackConvertsOrderedList(): void {
    $this->assertSame(
      "<ol>\n<li>one</li>\n<li>two</li>\n</ol>",
      $this->regexConvert("1. one\n2. two\n"),
    );
    $this->assertSame(
      "<ol>\n<li>first</li>\n<li>second</li>\n</ol>",
      $this->regexConvert("7. first\n7. second\n"),
    );
  }

  /**
   * The fallback accepts every horizontal-rule marker.
   */
  public function testFallbackConvertsHorizontalRule(): void {
    $this->assertSame('<hr>', $this->regexConvert("---\n"));
    $this->assertSame('<hr>', $this->regexConvert("___\n"));
    $this->assertSame('<hr>', $this->regexConvert("*****\n"));
  }

  /**
   * The fallback converts images and escapes the alt text.
   */
  public function testFallbackConvertsImage(): void {
    $this->assertSame(
      '<img src="https://example.com/a.png" alt="alt text">',
      $this->regexConvert('![alt text](https://example.com/a.png)'),
    );
    $this->assertStringContainsString(
      'alt="&lt;b&gt;x&lt;/b&gt;"',
      $this->regexConvert('![<b>x</b>](https://example.com/a.png)'),
    );
  }

  /**
   * An image source carrying a dangerous protocol loses that protocol.
   *
   * The image arm runs before the link arm, so it is a separate sanitizing
   * call site from the one testDangerousProtocolStripped() covers.
   *
   * Covers spec-registry: MD-2 (URLs sanitized before they reach an attribute).
   */
  public function testFallbackStripsDangerousProtocolFromImageSource(): void {
    $html = $this->regexConvert('![x](javascript:alert%281%29)');

    $this->assertStringNotContainsString('javascript:', $html);
    $this->assertStringContainsString('<img ', $html);
  }

  /**
   * A link label and href are both escaped, and the href is trimmed.
   *
   * Covers spec-registry: MD-2 (link href and label escaped exactly once).
   */
  public function testFallbackConvertsLink(): void {
    $this->assertSame(
      '<a href="https://example.com">&lt;b&gt;x&lt;/b&gt;</a>',
      $this->regexConvert('[<b>x</b>](https://example.com)'),
    );
    $this->assertSame(
      '<a href="https://example.com">L</a>',
      $this->regexConvert('[L](  https://example.com  )'),
    );
  }

  /**
   * Inline code is wrapped and its content escaped.
   */
  public function testFallbackConvertsInlineCode(): void {
    $this->assertSame(
      '<p>use <code>&lt;b&gt;code&lt;/b&gt;</code> now</p>',
      $this->regexConvert('use `<b>code</b>` now'),
    );
  }

  /**
   * A fenced block keeps its language class and escapes its content.
   */
  public function testFallbackConvertsFencedCodeBlock(): void {
    $with_language = $this->regexConvert("```php\necho 'hello';\n```\n");
    $this->assertStringContainsString('<code class="language-php">', $with_language);
    $this->assertStringContainsString("echo 'hello';", $with_language);

    $without_language = $this->regexConvert("```\nplain\n```\n");
    $this->assertStringContainsString('<pre><code>plain', $without_language);
    $this->assertStringNotContainsString('class="language-', $without_language);

    $dangerous = $this->regexConvert("```\n<script>alert(1)</script>\n```\n");
    $this->assertStringNotContainsString('<script>', $dangerous);
    $this->assertStringContainsString('&lt;script&gt;', $dangerous);
  }

  /**
   * Every fenced block is restored, not only the first.
   *
   * Each block is parked behind its own placeholder before the inline passes
   * run, so a lost placeholder would silently drop code from the output.
   */
  public function testFallbackRestoresEveryFencedCodeBlock(): void {
    $html = $this->regexConvert("```\nfirst\n```\n\nbetween\n\n```\nsecond\n```\n");

    $this->assertStringContainsString('first', $html);
    $this->assertStringContainsString('second', $html);
    $this->assertStringContainsString('<p>between</p>', $html);
    $this->assertSame(2, substr_count($html, '<pre><code>'));
  }

  /**
   * Windows line endings are normalized before any pattern runs.
   *
   * The heading and paragraph patterns are all line-anchored, so a stray
   * carriage return would leave both unmatched.
   */
  public function testFallbackNormalizesWindowsLineEndings(): void {
    $this->assertSame(
      "<h1>T</h1>\n\n<p>body</p>",
      $this->regexConvert("# T\r\n\r\nbody\r\n"),
    );
  }

  /**
   * Blank-line-separated prose becomes paragraphs; empty input stays empty.
   */
  public function testFallbackWrapsProseInParagraphs(): void {
    $this->assertSame(
      "<p>first para</p>\n\n<p>second para</p>",
      $this->regexConvert("first para\n\nsecond para"),
    );
    $this->assertSame('', $this->regexConvert(''));
  }

  /**
   * Bold, italic and the combined marker each get their own wrapper.
   *
   * No paragraph wrapper appears here: the inline passes run first, so a
   * block that begins with emphasis already begins with a tag by the time
   * the paragraph arm inspects it, and is left alone.
   */
  public function testFallbackConvertsEmphasis(): void {
    $this->assertSame('<strong><em>both</em></strong>', $this->regexConvert('***both***'));
    $this->assertSame('<strong>b</strong>', $this->regexConvert('**b**'));
    $this->assertSame('<strong>b</strong> and <em>i</em>', $this->regexConvert('__b__ and _i_'));
    $this->assertSame('<p>an <em>i</em> word</p>', $this->regexConvert('an _i_ word'));
  }

  /**
   * Paragraph text is escaped, including a block that opens with a tag.
   *
   * Because league/commonmark is only a `suggest` dependency, on a site
   * without it this fallback is the whole converter, over markdown that is
   * routinely model-authored — so prose is exactly where untrusted markup
   * arrives. The second case is the one the up-front escape exists for: a
   * block starting with a tag used to skip the paragraph arm's wrapper and
   * be emitted verbatim, and now cannot, because after the escape no "<"
   * survives that the converter did not write itself.
   *
   * Covers spec-registry: MD-1 (every text node escaped).
   */
  public function testFallbackEscapesParagraphText(): void {
    $this->assertSame(
      '<p>Hello &lt;script&gt;alert(1)&lt;/script&gt; there</p>',
      $this->regexConvert('Hello <script>alert(1)</script> there'),
    );

    $this->assertSame(
      '<p>&lt;script&gt;alert(1)&lt;/script&gt;</p>',
      $this->regexConvert('<script>alert(1)</script>'),
    );
  }

  /**
   * List items and blockquote lines are escaped like any other text.
   *
   * Both arms rebuild their lines from the buffer, so they inherit the
   * up-front escape rather than each repeating it.
   *
   * Covers spec-registry: MD-1 (every text node escaped).
   */
  public function testFallbackEscapesListAndQuoteText(): void {
    $this->assertStringContainsString(
      '<li>&lt;script&gt;alert(1)&lt;/script&gt;</li>',
      $this->regexConvert("* <script>alert(1)</script>\n* safe\n"),
    );
    $this->assertSame(
      '<blockquote>&lt;script&gt;alert(1)&lt;/script&gt;</blockquote>',
      $this->regexConvert("> <script>alert(1)</script>\n"),
    );
  }

  /**
   * Ampersands are encoded once, and quotes are left alone in text nodes.
   *
   * The escape runs before every pattern, so nothing downstream may escape
   * again — "&amp;lt;" appearing anywhere would mean some arm double-encoded.
   * Quotes stay literal in a text node on purpose (ENT_NOQUOTES): they are
   * harmless there and CommonMark leaves them too.
   *
   * Covers spec-registry: MD-1 (every text node escaped), MD-2 (encoded once).
   */
  public function testFallbackEscapesAmpersandsAndLeavesQuotesInProse(): void {
    $this->assertSame(
      '<p>Fish &amp; chips</p>',
      $this->regexConvert('Fish & chips'),
    );
    $this->assertSame(
      '<p>He said "hi" and it\'s fine</p>',
      $this->regexConvert('He said "hi" and it\'s fine'),
    );
    $this->assertSame(
      '<h2>Fish &amp; chips</h2>',
      $this->regexConvert("## Fish & chips\n"),
    );

    $this->assertStringNotContainsString(
      '&amp;lt;',
      $this->regexConvert("Hello <b>x</b>\n\n> quoted <b>y</b>\n\n* item <b>z</b>\n"),
    );
    $this->assertSame(
      '<a href="https://x.test/?a=1&amp;b=2">a</a>',
      $this->regexConvert('[a](https://x.test/?a=1&b=2)'),
    );
  }

  /**
   * A quote in an attribute value cannot end the attribute.
   *
   * Text nodes keep their quotes literal, so the three sites that put a
   * value between double quotes — image alt, image src, link href — are the
   * ones that have to escape them, and this is the payload shape that finds
   * out if one of them forgot.
   *
   * Covers spec-registry: MD-2 (attribute values cannot break out).
   */
  public function testFallbackEscapesQuotesInAttributeValues(): void {
    $image = $this->regexConvert('![x" onerror="alert(1)](a.png)');
    $this->assertStringNotContainsString('onerror="', $image);
    $this->assertSame(
      '<img src="a.png" alt="x&quot; onerror=&quot;alert(1)">',
      $image,
    );

    $link = $this->regexConvert('[L](https://x.test" onmouseover="alert(1))');
    $this->assertStringNotContainsString('onmouseover="', $link);
    $this->assertStringContainsString('&quot;', $link);
  }

  /**
   * PINS CURRENT BEHAVIOUR — UPDATE THIS TEST WHEN THE FIX LANDS.
   *
   * The italic pattern matches a pair of underscores anywhere, including
   * inside a word, so an identifier written in snake case is mangled into
   * emphasis. CommonMark deliberately does not emphasize there, so the two
   * conversion paths disagree on ordinary text.
   */
  public function testFallbackEmphasizesUnderscoresInsideWords(): void {
    $this->assertSame(
      '<p>use the value<em>of</em>thing here</p>',
      $this->regexConvert('use the value_of_thing here'),
    );
  }

  /**
   * PINS CURRENT BEHAVIOUR — UPDATE THIS TEST WHEN THE FIX LANDS.
   *
   * A restored code block ends up nested inside a paragraph. The paragraph
   * arm skips blocks that already start with a tag, and its pattern lists
   * the placeholder's sentinel byte in the character class — but the class
   * only applies to the character *after* a leading "<", which a bare
   * placeholder does not have. So the placeholder is wrapped, and the
   * substitution then yields "<p><pre>…</pre></p>", which is invalid HTML a
   * parser will break apart.
   */
  public function testFallbackNestsFencedCodeInsideParagraph(): void {
    $this->assertSame(
      "<p><pre><code>plain\n</code></pre></p>",
      $this->regexConvert("```\nplain\n```\n"),
    );
  }

  /**
   * PINS CURRENT BEHAVIOUR — UPDATE THIS TEST WHEN THE FIX LANDS.
   *
   * An unterminated fence — a truncated model response is the usual source
   * — matches no code-block pattern, so the fence marker is emitted as
   * literal text and the code inside it is treated as prose: no <pre>, no
   * <code>, and any language tag shown to the reader. The text is escaped
   * like any other prose (quotes stay literal in a text node), so this is a
   * fidelity defect, not a safety one.
   */
  public function testFallbackLeavesAnUnclosedFenceAsLiteralText(): void {
    $this->assertSame(
      "<p>```php\necho 'hi';</p>",
      $this->regexConvert("```php\necho 'hi';\n"),
    );
  }

}
