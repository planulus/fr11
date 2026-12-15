<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_node_processor\Unit\Plugin\FlowDropNodeProcessor;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\flowdrop\DTO\ParameterBag;
use Drupal\Tests\flowdrop\Traits\FlowDropArrayAssertionsTrait;
use Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor\HtmlToMarkdown;
use PHPUnit\Framework\TestCase;

/**
 * Tests the HtmlToMarkdown node processor.
 *
 * @group flowdrop_node_processor
 */
#[Group('flowdrop_node_processor')]
#[CoversClass(HtmlToMarkdown::class)]
class HtmlToMarkdownTest extends TestCase {

  use FlowDropArrayAssertionsTrait;

  /**
   * Asserts the result carries a string "markdown" output and returns it.
   *
   * @param array<string, mixed> $result
   *   The process() result.
   *
   * @return string
   *   The markdown output.
   */
  private function markdownOf(array $result): string {
    $markdown = $this->assertArrayPath($result, 'markdown');
    $this->assertIsString($markdown);
    return $markdown;
  }

  /**
   * Creates an HtmlToMarkdown processor instance.
   *
   * @return \Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor\HtmlToMarkdown
   *   The processor instance.
   */
  private function createProcessor(?LoggerChannelFactoryInterface $loggerFactory = NULL): HtmlToMarkdown {
    if ($loggerFactory === NULL) {
      $logger = $this->createMock(LoggerChannelInterface::class);
      $loggerFactory = $this->createMock(LoggerChannelFactoryInterface::class);
      $loggerFactory->method('get')->willReturn($logger);
    }
    return new HtmlToMarkdown([], "html_to_markdown", ["id" => "html_to_markdown"], $loggerFactory);
  }

  /**
   * Tests basic paragraph conversion.
   */
  public function testParagraphConversion(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      "html" => "<p>Hello world</p>",
    ]));

    $this->assertTrue($result["success"]);
    $this->assertStringContainsString("Hello world", $this->markdownOf($result));
  }

  /**
   * Tests heading conversion with default ATX style.
   */
  public function testHeadingAtxStyle(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      "html" => "<h1>Title</h1><h2>Subtitle</h2>",
    ]));

    $this->assertTrue($result["success"]);
    $this->assertStringContainsString("# Title", $this->markdownOf($result));
    $this->assertStringContainsString("## Subtitle", $this->markdownOf($result));
  }

  /**
   * Tests heading conversion with setext style.
   */
  public function testHeadingSetextStyle(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      "html" => "<h1>Title</h1>",
      "heading_style" => "setext",
    ]));

    $this->assertTrue($result["success"]);
    $this->assertStringContainsString("Title", $this->markdownOf($result));
    $this->assertStringContainsString("===", $this->markdownOf($result));
  }

  /**
   * Tests bold conversion with default style.
   */
  public function testBoldConversion(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      "html" => "<p><strong>bold text</strong></p>",
    ]));

    $this->assertTrue($result["success"]);
    $this->assertStringContainsString("**bold text**", $this->markdownOf($result));
  }

  /**
   * Tests bold conversion with underscore style.
   */
  public function testBoldUnderscoreStyle(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      "html" => "<p><strong>bold text</strong></p>",
      "bold_style" => "__",
    ]));

    $this->assertTrue($result["success"]);
    $this->assertStringContainsString("__bold text__", $this->markdownOf($result));
  }

  /**
   * Tests italic conversion with default style.
   */
  public function testItalicConversion(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      "html" => "<p><em>italic text</em></p>",
    ]));

    $this->assertTrue($result["success"]);
    $this->assertStringContainsString("*italic text*", $this->markdownOf($result));
  }

  /**
   * Tests italic conversion with underscore style.
   */
  public function testItalicUnderscoreStyle(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      "html" => "<p><em>italic text</em></p>",
      "italic_style" => "_",
    ]));

    $this->assertTrue($result["success"]);
    $this->assertStringContainsString("_italic text_", $this->markdownOf($result));
  }

  /**
   * Tests link conversion.
   */
  public function testLinkConversion(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      "html" => '<p><a href="https://example.com">Example</a></p>',
    ]));

    $this->assertTrue($result["success"]);
    $this->assertStringContainsString("[Example](https://example.com)", $this->markdownOf($result));
  }

  /**
   * Tests unordered list conversion.
   */
  public function testUnorderedListConversion(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      "html" => "<ul><li>Item 1</li><li>Item 2</li></ul>",
    ]));

    $this->assertTrue($result["success"]);
    $this->assertStringContainsString("Item 1", $this->markdownOf($result));
    $this->assertStringContainsString("Item 2", $this->markdownOf($result));
  }

  /**
   * Tests empty input returns success with empty markdown.
   */
  public function testEmptyInput(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      "html" => "",
    ]));

    $this->assertTrue($result["success"]);
    $this->assertSame("", $this->markdownOf($result));
  }

  /**
   * Tests null input returns success with empty markdown.
   */
  public function testNullInput(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      "html" => NULL,
    ]));

    $this->assertTrue($result["success"]);
    $this->assertSame("", $this->markdownOf($result));
  }

  /**
   * Tests missing html parameter returns success with empty markdown.
   */
  public function testMissingInput(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([]));

    $this->assertTrue($result["success"]);
    $this->assertSame("", $this->markdownOf($result));
  }

  /**
   * Tests oversized input is rejected with logging.
   */
  public function testOversizedInputRejected(): void {
    $logger = $this->createMock(LoggerChannelInterface::class);
    $logger->expects($this->once())
      ->method('warning')
      ->with(
        $this->stringContains('Input exceeds maximum size'),
        $this->anything(),
      );
    $loggerFactory = $this->createMock(LoggerChannelFactoryInterface::class);
    $loggerFactory->method('get')->with('flowdrop_node_processor')->willReturn($logger);

    $processor = $this->createProcessor($loggerFactory);
    $oversizedHtml = str_repeat('a', 1048577);
    $result = $processor->process(new ParameterBag([
      "html" => $oversizedHtml,
    ]));

    $this->assertFalse($result["success"]);
    $this->assertSame("", $this->markdownOf($result));
  }

  /**
   * Tests input at exactly the max size is accepted.
   */
  public function testMaxSizeInputAccepted(): void {
    $processor = $this->createProcessor();
    $html = '<p>' . str_repeat('a', 1048576 - 7) . '</p>';
    $result = $processor->process(new ParameterBag([
      "html" => $html,
    ]));

    $this->assertTrue($result["success"]);
  }

  /**
   * Tests that script tags are removed from output.
   */
  public function testScriptTagRemoved(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      "html" => "<p>Hello</p><script>alert('XSS')</script>",
    ]));

    $this->assertTrue($result["success"]);
    $this->assertStringNotContainsString("script", $this->markdownOf($result));
    $this->assertStringNotContainsString("alert", $this->markdownOf($result));
    $this->assertStringContainsString("Hello", $this->markdownOf($result));
  }

  /**
   * Tests that iframe tags are removed from output.
   */
  public function testIframeTagRemoved(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      "html" => '<p>Content</p><iframe src="https://evil.com"></iframe>',
    ]));

    $this->assertTrue($result["success"]);
    $this->assertStringNotContainsString("iframe", $this->markdownOf($result));
    $this->assertStringNotContainsString("evil.com", $this->markdownOf($result));
    $this->assertStringContainsString("Content", $this->markdownOf($result));
  }

  /**
   * Tests that style tags are removed from output.
   */
  public function testStyleTagRemoved(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      "html" => '<style>body{display:none}</style><p>Visible</p>',
    ]));

    $this->assertTrue($result["success"]);
    $this->assertStringNotContainsString("style", $this->markdownOf($result));
    $this->assertStringNotContainsString("display:none", $this->markdownOf($result));
    $this->assertStringContainsString("Visible", $this->markdownOf($result));
  }

  /**
   * Tests that javascript: URIs in links are sanitized.
   */
  public function testJavascriptUriSanitized(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      "html" => '<p><a href="javascript:alert(1)">Click</a></p>',
    ]));

    $this->assertTrue($result["success"]);
    $this->assertStringContainsString("Click", $this->markdownOf($result));
    $this->assertStringNotContainsString("javascript:", $this->markdownOf($result));
    $this->assertStringContainsString("[Click](#)", $this->markdownOf($result));
  }

  /**
   * Tests that HTML entity-encoded javascript: URIs are sanitized.
   */
  public function testEncodedJavascriptUriSanitized(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      "html" => '<p><a href="&#106;&#97;&#118;&#97;&#115;&#99;&#114;&#105;&#112;&#116;&#58;alert(1)">Click</a></p>',
    ]));

    $this->assertTrue($result["success"]);
    $this->assertStringNotContainsString("javascript:", $this->markdownOf($result));
  }

  /**
   * Tests that data: URIs in links are sanitized.
   */
  public function testDataUriSanitized(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      "html" => '<p><a href="data:text/html,&lt;script&gt;alert(1)&lt;/script&gt;">Click</a></p>',
    ]));

    $this->assertTrue($result["success"]);
    $this->assertStringNotContainsString("data:", $this->markdownOf($result));
    $this->assertStringContainsString("[Click](#)", $this->markdownOf($result));
  }

  /**
   * Tests that data: URIs in images are sanitized.
   */
  public function testDataUriInImageSanitized(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      "html" => '<img src="data:image/svg+xml;base64,PHN2ZyBvbmxvYWQ9ImFsZXJ0KDEpIj48L3N2Zz4=">',
    ]));

    $this->assertTrue($result["success"]);
    $this->assertStringNotContainsString("data:", $this->markdownOf($result));
  }

  /**
   * Tests that vbscript: URIs in links are sanitized.
   */
  public function testVbscriptUriSanitized(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      "html" => '<p><a href="vbscript:MsgBox(1)">Click</a></p>',
    ]));

    $this->assertTrue($result["success"]);
    $this->assertStringNotContainsString("vbscript:", $this->markdownOf($result));
  }

  /**
   * Tests that safe URIs (http, https, mailto, ftp, tel) are preserved.
   */
  public function testSafeUrisPreserved(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      "html" => '<p><a href="https://example.com">HTTPS</a> <a href="http://example.com">HTTP</a> <a href="mailto:test@example.com">Email</a> <a href="ftp://files.example.com">FTP</a> <a href="tel:+1234567890">Phone</a></p>',
    ]));

    $this->assertTrue($result["success"]);
    $this->assertStringContainsString("https://example.com", $this->markdownOf($result));
    $this->assertStringContainsString("http://example.com", $this->markdownOf($result));
    $this->assertStringContainsString("mailto:test@example.com", $this->markdownOf($result));
    $this->assertStringContainsString("ftp://files.example.com", $this->markdownOf($result));
    $this->assertStringContainsString("tel:+1234567890", $this->markdownOf($result));
  }

  /**
   * Tests that unknown URI schemes are blocked by allowlist.
   */
  public function testUnknownUriSchemeBlocked(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      "html" => '<p><a href="custom-scheme:payload">Click</a></p>',
    ]));

    $this->assertTrue($result["success"]);
    $this->assertStringNotContainsString("custom-scheme:", $this->markdownOf($result));
    $this->assertStringContainsString("[Click](#)", $this->markdownOf($result));
  }

  /**
   * Tests that object and embed tags are removed from output.
   */
  public function testObjectAndEmbedTagsRemoved(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      "html" => '<p>Safe</p><object data="evil.swf"></object><embed src="evil.swf">',
    ]));

    $this->assertTrue($result["success"]);
    $this->assertStringNotContainsString("object", $this->markdownOf($result));
    $this->assertStringNotContainsString("embed", $this->markdownOf($result));
    $this->assertStringNotContainsString("evil.swf", $this->markdownOf($result));
    $this->assertStringContainsString("Safe", $this->markdownOf($result));
  }

  /**
   * Tests that form tags are removed from output.
   */
  public function testFormTagRemoved(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      "html" => '<form action="https://evil.com"><input type="text"></form><p>Content</p>',
    ]));

    $this->assertTrue($result["success"]);
    $this->assertStringNotContainsString("form", $this->markdownOf($result));
    $this->assertStringNotContainsString("input", $this->markdownOf($result));
    $this->assertStringContainsString("Content", $this->markdownOf($result));
  }

  /**
   * Tests parameter schema structure.
   */
  public function testGetParameterSchema(): void {
    $processor = $this->createProcessor();
    $schema = $processor->getParameterSchema();

    $this->assertSame("object", $this->assertArrayPath($schema, "type"));
    $properties = $this->assertArrayPathArray($schema, "properties");
    $this->assertArrayHasKey("html", $properties);
    $this->assertArrayHasKey("heading_style", $properties);
    $this->assertArrayHasKey("bold_style", $properties);
    $this->assertArrayHasKey("italic_style", $properties);
    $this->assertArrayHasKey("strip_placeholder_links", $properties);
    $this->assertArrayNotHasKey("strip_tags", $properties);
  }

  /**
   * Tests output schema structure.
   */
  public function testGetOutputSchema(): void {
    $processor = $this->createProcessor();
    $schema = $processor->getOutputSchema();

    $this->assertSame("object", $this->assertArrayPath($schema, "type"));
    $properties = $this->assertArrayPathArray($schema, "properties");
    $this->assertArrayHasKey("markdown", $properties);
    $this->assertArrayHasKey("success", $properties);
  }

  /**
   * Tests that SVG elements and their content are removed.
   */
  public function testSvgTagRemoved(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      "html" => '<p>Safe</p><svg onload="alert(1)"><circle r="50"/></svg>',
    ]));

    $this->assertTrue($result["success"]);
    $this->assertStringNotContainsString("svg", $this->markdownOf($result));
    $this->assertStringNotContainsString("onload", $this->markdownOf($result));
    $this->assertStringNotContainsString("circle", $this->markdownOf($result));
    $this->assertStringContainsString("Safe", $this->markdownOf($result));
  }

  /**
   * Tests that math elements are removed from output.
   */
  public function testMathTagRemoved(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      "html" => '<p>Content</p><math><mi>x</mi></math>',
    ]));

    $this->assertTrue($result["success"]);
    $this->assertStringNotContainsString("math", $this->markdownOf($result));
    $this->assertStringContainsString("Content", $this->markdownOf($result));
  }

  /**
   * Tests that applet tags are removed from output.
   */
  public function testAppletTagRemoved(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      "html" => '<p>Safe</p><applet code="Evil.class"></applet>',
    ]));

    $this->assertTrue($result["success"]);
    $this->assertStringNotContainsString("applet", $this->markdownOf($result));
    $this->assertStringNotContainsString("Evil", $this->markdownOf($result));
    $this->assertStringContainsString("Safe", $this->markdownOf($result));
  }

}
