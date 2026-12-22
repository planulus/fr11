<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_api_explorer\Kernel\Explorer;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Tests Chat Explorer Markdown conversion and its final sanitization boundary.
 */
#[Group('ai_api_explorer')]
#[RunTestsInSeparateProcesses]
final class ChatMarkdownTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'file', 'key', 'ai', 'ai_api_explorer'];

  /**
   * Tests extended Markdown without changing other converter consumers.
   */
  public function testChatMarkdownExtensions(): void {
    $markdown = "| Name | Status |\n| --- | --- |\n| Example | ~~Old~~ |\n\n- [x] Done\n- [ ] Pending";
    $shared = $this->container->get('ai.commonmark_converter');
    $before = (string) $shared->convert($markdown);
    $explorer = $this->container->get('plugin.manager.ai_api_explorer')->createInstance('chat_generator');
    $build = (new \ReflectionMethod($explorer, 'markdownBlock'))->invoke($explorer, $markdown, 'aie-chat__answer');
    $html = new Crawler((string) $build['#value']);
    $this->assertCount(1, $html->filter('table th')->reduce(fn (Crawler $cell) => $cell->text() === 'Name'));
    $this->assertSame('Old', $html->filter('td del')->text());
    $this->assertSame('☑', $html->filter('span[role="img"][aria-label="Completed task"]')->text());
    $this->assertSame('☐', $html->filter('span[role="img"][aria-label="Incomplete task"]')->text());
    $this->assertCount(0, $html->filter('input'));
    $this->assertSame($before, (string) $shared->convert($markdown));
    $this->assertStringNotContainsString('<table', $before);

    $unsafe = (string) $this->container->get('ai_api_explorer.chat_markdown_converter')->convert('<script>alert(1)</script>' . "\n\n[Unsafe](javascript:alert(2))");
    $this->assertStringNotContainsString('<script', $unsafe);
    $this->assertStringNotContainsString('href="javascript:', $unsafe);
  }

  /**
   * Tests the XSS filter even when a converter allows untrusted HTML through.
   */
  public function testMarkdownBlockFiltersConverterHtml(): void {
    $converter = $this->container->get('ai.commonmark_converter_factory')->fromOptions([
      'html_input' => 'allow',
      'allow_unsafe_links' => TRUE,
    ]);
    $markdown = "# Safe heading\n\n**Safe text**\n\n<script>alert(1)</script>\n\n<img src=\"example.png\" onerror=\"alert(2)\">\n\n[Unsafe](javascript:alert(3))";
    $unfiltered = (string) $converter->convert($markdown);
    $this->assertStringContainsString('<script>', $unfiltered);
    $this->assertStringContainsString('onerror=', $unfiltered);
    $this->assertStringContainsString('href="javascript:', $unfiltered);

    $this->container->set('ai_api_explorer.chat_markdown_converter', $converter);
    $explorer = $this->container->get('plugin.manager.ai_api_explorer')->createInstance('chat_generator');
    $build = (new \ReflectionMethod($explorer, 'markdownBlock'))->invoke($explorer, $markdown, 'aie-chat__answer');
    $html = new Crawler((string) $build['#value']);
    $this->assertCount(0, $html->filter('script, [onerror], a[href^="javascript:"]'));
    $this->assertSame('Safe heading', $html->filter('h1')->text());
    $this->assertSame('Safe text', $html->filter('strong')->text());
    $this->assertCount(1, $html->filter('img[src="example.png"]'));
  }

}
