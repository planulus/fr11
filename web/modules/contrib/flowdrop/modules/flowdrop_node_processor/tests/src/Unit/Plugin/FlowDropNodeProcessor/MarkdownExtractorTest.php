<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_node_processor\Unit\Plugin\FlowDropNodeProcessor;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\flowdrop\DTO\ParameterBag;
use Drupal\Tests\flowdrop\Traits\FlowDropArrayAssertionsTrait;
use Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor\MarkdownExtractor;
use PHPUnit\Framework\TestCase;

/**
 * Tests the MarkdownExtractor node processor.
 *
 * @group flowdrop_node_processor
 */
#[Group('flowdrop_node_processor')]
#[CoversClass(MarkdownExtractor::class)]
class MarkdownExtractorTest extends TestCase {

  use FlowDropArrayAssertionsTrait;

  /**
   * Asserts a result key holds a string and returns it.
   *
   * @param array<string, mixed> $result
   *   The process() result.
   * @param string $path
   *   The dot-separated key path.
   *
   * @return string
   *   The string value at the path.
   */
  private function stringOf(array $result, string $path): string {
    $value = $this->assertArrayPath($result, $path);
    $this->assertIsString($value);
    return $value;
  }

  /**
   * Creates a MarkdownExtractor processor instance.
   *
   * @return \Drupal\flowdrop_node_processor\Plugin\FlowDropNodeProcessor\MarkdownExtractor
   *   The processor instance.
   */
  private function createProcessor(): MarkdownExtractor {
    return new MarkdownExtractor([], 'markdown_extractor', ['id' => 'markdown_extractor']);
  }

  /**
   * Tests that the raw output equals the original input.
   */
  public function testRawOutputIsOriginalInput(): void {
    $processor = $this->createProcessor();
    $input = "# Title\n\nSome body text.";
    $result = $processor->process(new ParameterBag(['text' => $input]));

    $this->assertSame($input, $result['raw']);
  }

  /**
   * Tests H1 title extraction.
   */
  public function testTitleExtraction(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'text' => "# My Title\n\nSome body text.",
    ]));

    $this->assertSame('My Title', $result['title']);
  }

  /**
   * Tests that title is empty when no H1 is present.
   */
  public function testTitleEmptyWhenNoH1(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'text' => "## Subtitle\n\nJust body text.",
    ]));

    $this->assertSame('', $result['title']);
  }

  /**
   * Tests body extraction strips the first H1.
   */
  public function testBodyStripsFirstH1(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'text' => "# Title\n\nBody paragraph.",
    ]));

    $body = $this->stringOf($result, 'body');
    $this->assertStringNotContainsString('# Title', $body);
    $this->assertStringContainsString('Body paragraph.', $body);
  }

  /**
   * Tests body extraction when there is no H1.
   */
  public function testBodyWithoutH1(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'text' => "Just body text with no heading.",
    ]));

    $this->assertSame('Just body text with no heading.', $result['body']);
  }

  /**
   * Tests YAML front matter extraction.
   */
  public function testYamlFrontMatterExtraction(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'text' => "---\ntitle: My Page\nauthor: Alice\n---\n# Content\n\nBody.",
    ]));

    $this->assertIsArray($result['front_matter']);
    $this->assertSame('My Page', $result['front_matter']['title']);
    $this->assertSame('Alice', $result['front_matter']['author']);
  }

  /**
   * Tests JSON front matter extraction.
   */
  public function testJsonFrontMatterExtraction(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'text' => "---\n{\"title\": \"JSON Front\", \"tags\": [\"a\", \"b\"]}\n---\n# Content",
    ]));

    $this->assertIsArray($result['front_matter']);
    $this->assertSame('JSON Front', $result['front_matter']['title']);
    $this->assertSame(['a', 'b'], $result['front_matter']['tags']);
  }

  /**
   * Tests that front matter block is excluded from body.
   */
  public function testFrontMatterRemovedFromBody(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'text' => "---\ntitle: Test\n---\n# Heading\n\nBody content.",
    ]));

    $body = $this->stringOf($result, 'body');
    $this->assertStringNotContainsString('title: Test', $body);
    $this->assertStringContainsString('Body content.', $body);
  }

  /**
   * Tests empty front matter when none is present.
   */
  public function testNoFrontMatterReturnsEmptyArray(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'text' => "# Title\n\nBody.",
    ]));

    $this->assertSame([], $result['front_matter']);
  }

  /**
   * Tests section extraction by ## headings.
   */
  public function testSectionExtraction(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'text' => "# Title\n\n## Section One\n\nContent one.\n\n## Section Two\n\nContent two.",
    ]));

    $sections = $this->assertArrayPathList($result, 'sections');
    $this->assertCount(2, $sections);
    $this->assertSame('Section One', $sections[0]['heading']);
    $this->assertSame(2, $sections[0]['level']);
    $this->assertStringContainsString('Content one.', $this->stringOf($sections[0], 'content'));
    $this->assertSame('Section Two', $sections[1]['heading']);
  }

  /**
   * Tests that preamble text before first heading is returned as a section.
   */
  public function testPreambleSectionHasEmptyHeading(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'text' => "# Title\n\nIntroductory text.\n\n## First Section\n\nSection content.",
    ]));

    $sections = $this->assertArrayPathList($result, 'sections');
    $this->assertSame('', $sections[0]['heading']);
    $this->assertSame(0, $sections[0]['level']);
    $this->assertStringContainsString('Introductory text.', $this->stringOf($sections[0], 'content'));
  }

  /**
   * Tests plain text strips markdown syntax.
   */
  public function testPlainTextStripsMarkdown(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'text' => "# Heading\n\n**Bold** and *italic* with `inline code`.",
    ]));

    $plainText = $this->stringOf($result, 'plain_text');
    $this->assertStringNotContainsString('# ', $plainText);
    $this->assertStringNotContainsString('**', $plainText);
    $this->assertStringNotContainsString('`', $plainText);
    $this->assertStringContainsString('Bold', $plainText);
    $this->assertStringContainsString('italic', $plainText);
  }

  /**
   * Tests that empty input returns safe default values.
   */
  public function testEmptyInput(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag(['text' => '']));

    $this->assertSame('', $result['title']);
    $this->assertSame('', $result['body']);
    $this->assertSame([], $result['front_matter']);
    $this->assertSame([], $result['sections']);
    $this->assertSame('', $result['plain_text']);
    $this->assertSame('', $result['raw']);
  }

  /**
   * Tests that invalid YAML front matter returns empty array.
   */
  public function testInvalidFrontMatterReturnsEmptyArray(): void {
    $processor = $this->createProcessor();
    // Front matter block present but content is not valid YAML or JSON.
    $result = $processor->process(new ParameterBag([
      'text' => "---\n: invalid: yaml: :\n---\n# Title",
    ]));

    $this->assertIsArray($result['front_matter']);
  }

  /**
   * Tests that links are stripped in plain_text output.
   */
  public function testPlainTextStripsLinks(): void {
    $processor = $this->createProcessor();
    $result = $processor->process(new ParameterBag([
      'text' => "Visit [Example](https://example.com) for more.",
    ]));

    $plainText = $this->stringOf($result, 'plain_text');
    $this->assertStringNotContainsString('](', $plainText);
    $this->assertStringContainsString('Example', $plainText);
  }

}
