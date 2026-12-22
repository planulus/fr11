<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_api_explorer\FunctionalJavascript;

use Drupal\Tests\ai\FunctionalJavascriptTests\BaseClassFunctionalJavascriptTests;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests in a browser how the explorers lay out right-to-left text.
 *
 * CSpell:ignore اجتمع المجلس الاثنين جملة واحدة
 *
 * @group 3586862
 */
#[Group('ai_api_explorer')]
#[Group('3586862')]
#[RunTestsInSeparateProcesses]
final class TextDirectionScriptTest extends BaseClassFunctionalJavascriptTests {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['ai', 'ai_api_explorer', 'ai_api_explorer_test'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'default_admin';

  /**
   * {@inheritdoc}
   */
  protected string $screenshotModuleName = 'ai_api_explorer';

  /**
   * {@inheritdoc}
   */
  protected bool $videoRecording = TRUE;

  /**
   * One short Arabic sentence, so the text stays on one line.
   */
  private const ARABIC = 'اجتمع المجلس يوم الاثنين.';

  /**
   * Arabic instructions, which the run card shows as its title.
   */
  private const ARABIC_INSTRUCTIONS = 'لخص في جملة واحدة.';

  /**
   * Returns how the browser laid out the text of one element.
   *
   * @param string $selector
   *   A CSS selector of one element.
   *
   * @return array
   *   The computed direction and unicode-bidi, how many runs the browser
   *   laid the text out in, the side of the element the first run sits on,
   *   and whether the text reads right to left.
   */
  private function layout(string $selector): array {
    $script = 'return (() => {'
      . 'const el = document.querySelector(' . json_encode($selector) . ');'
      . 'const style = window.getComputedStyle(el);'
      . 'const range = document.createRange();'
      . 'range.selectNodeContents(el);'
      . 'const line = range.getClientRects()[0];'
      . 'const box = el.getBoundingClientRect();'
      . 'const nodes = [];'
      . 'const walker = document.createTreeWalker(el, NodeFilter.SHOW_TEXT);'
      . 'while (walker.nextNode()) { nodes.push(walker.currentNode); }'
      . 'const at = (node, offset) => { const one = document.createRange();'
      . 'one.setStart(node, offset); one.setEnd(node, offset + 1);'
      . 'return one.getBoundingClientRect(); };'
      . 'const head = nodes[0], tail = nodes[nodes.length - 1];'
      . 'const first = at(head, 0), last = at(tail, tail.length - 1);'
      . 'return {'
      . 'direction: style.direction, bidi: style.unicodeBidi,'
      . 'runs: range.getClientRects().length,'
      . 'text: line.left - box.left > box.right - line.right ? "right" : "left",'
      . 'reads: last.left < first.left ? "rtl" : "ltr"'
      . '};})();';
    return (array) $this->getSession()->evaluateScript($script);
  }

  /**
   * Summarizes one text with the test summarizer.
   */
  private function summarize(string $text, string $instructions): void {
    $this->drupalGet('admin/config/ai/explorers/summarize_generator');
    $page = $this->getSession()->getPage();
    $page->fillField('text', $text);
    $page->fillField('instructions', $instructions);
    $page->selectFieldOption('provider[provider_model]', 'ai_api_explorer_test_summarize__first');
    $page->pressButton('Summarize');
    $this->assertNotNull($this->assertSession()->waitForElementVisible('css', '#summarize-results .aie-run .aie-output'));
  }

  /**
   * Tests that the text itself turns a run around, and only that text.
   */
  public function testTheTextGivesTheDirection(): void {
    $this->drupalLogin($this->drupalCreateUser(['access ai prompt']));

    // Summarize knows no language, so the direction comes from the text.
    $this->summarize(self::ARABIC, self::ARABIC_INSTRUCTIONS);
    $this->takeScreenshot('1_arabic_run');

    // The instructions in the title and the summary stand on the right and
    // read right to left, with their full stop at their own end. The browser
    // reports ltr, because the direction comes from the text of each
    // paragraph and not from the element.
    foreach (['.aie-run__title', '.aie-output'] as $selector) {
      $layout = $this->layout('#summarize-results .aie-run ' . $selector);
      $this->assertSame('plaintext', $layout['bidi'], $selector);
      // One run, so the first and the last character sit on one line.
      $this->assertSame(1, $layout['runs'], $selector);
      $this->assertSame('right', $layout['text'], $selector);
      $this->assertSame('rtl', $layout['reads'], $selector);
    }

    // An English text is laid out as before.
    $this->summarize('The council met on Monday.', 'Summarize in one sentence.');
    foreach (['.aie-run__title', '.aie-output'] as $selector) {
      $layout = $this->layout('#summarize-results .aie-run ' . $selector);
      $this->assertSame('left', $layout['text'], $selector);
      $this->assertSame('ltr', $layout['reads'], $selector);
    }
    $this->takeScreenshot('2_english_run');
  }

  /**
   * Tests that a language the explorer knows beats the text itself.
   */
  public function testThePickedLanguageWins(): void {
    $this->drupalLogin($this->drupalCreateUser(['access ai prompt']));
    $this->drupalGet('admin/config/ai/explorers/translation_generator');
    $session = $this->assertSession();
    $page = $this->getSession()->getPage();

    // The test provider puts "[ar] " in front of the translation, so its
    // first strong character is Latin. Only the target language turns the
    // text around.
    $page->fillField('text', 'The council met on Monday.');
    $page->selectFieldOption('target', 'ar');
    $page->selectFieldOption('provider[provider_model]', 'ai_api_explorer_test_translate__tagger');
    $session->assertWaitOnAjaxRequest();
    $page->pressButton('Translate');
    $output = $session->waitForElementVisible('css', '#translate-results .aie-run .aie-output');
    $this->assertNotNull($output);
    $this->assertStringStartsWith('[ar] ', $output->getText());
    $this->assertSame('rtl', $output->getAttribute('dir'));

    $layout = $this->layout('#translate-results .aie-run .aie-output');
    $this->assertSame('rtl', $layout['direction']);
    $this->assertSame('isolate', $layout['bidi']);
    $this->assertSame('right', $layout['text']);
    $this->takeScreenshot('3_translation_into_arabic');
  }

}
