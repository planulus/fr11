<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_api_explorer\Functional;

use Drupal\Tests\BrowserTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that the explorers lay out right-to-left text in its own direction.
 *
 * CSpell:ignore اجتمع المجلس الاثنين لمناقشة الحديقة الجديدة
 * cspell:ignore السكان المزيد الأشجار جملة واحدة
 */
#[Group('ai_api_explorer')]
#[Group('3586862')]
#[RunTestsInSeparateProcesses]
final class TextDirectionTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['ai', 'ai_api_explorer', 'ai_api_explorer_test'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'default_admin';

  /**
   * The Translate Text explorer, which knows the language of its output.
   */
  private const PATH = 'admin/config/ai/explorers/translation_generator';

  /**
   * An Arabic text that ends in a full stop.
   */
  private const ARABIC = 'اجتمع المجلس يوم الاثنين لمناقشة الحديقة الجديدة.';

  /**
   * A second Arabic sentence, so the summary has one to leave out.
   */
  private const ARABIC_SECOND = 'طلب السكان المزيد من الأشجار.';

  /**
   * Arabic instructions, which the run card shows as its title.
   */
  private const ARABIC_INSTRUCTIONS = 'لخص في جملة واحدة.';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->config('ai_api_explorer.settings')->set('history.enabled', TRUE)->save();
    $this->drupalLogin($this->drupalCreateUser(['access ai prompt']));
  }

  /**
   * Runs the Translate Text explorer once.
   */
  private function translate(string $text, string $source, string $target): void {
    $this->drupalGet(self::PATH);
    $this->submitForm([
      'text' => $text,
      'source' => $source,
      'target' => $target,
      'provider[provider_model]' => 'ai_api_explorer_test_translate__tagger',
    ], 'Translate');
  }

  /**
   * Tests that a language that was picked gives the direction of a text.
   */
  public function testPickedLanguageGivesTheDirection(): void {
    $session = $this->assertSession();

    // Into Arabic. The test provider puts "[ar] " in front, so the first
    // strong character of the translation is Latin and only the language
    // tells the browser to lay the text out right to left.
    $this->translate('The council met on Monday.', '', 'ar');
    $output = $session->elementExists('css', '#translate-results .aie-run .aie-output');
    $this->assertStringStartsWith('[ar] ', $output->getText());
    $this->assertSame('ar', $output->getAttribute('lang'));
    $this->assertSame('rtl', $output->getAttribute('dir'));

    // The text that was typed has no language of its own here, because the
    // provider detected it. It keeps its direction from its own characters,
    // through the stylesheet, so it carries no dir.
    $quote = $session->elementExists('css', '#translate-results .aie-run .aie-quote');
    $this->assertFalse($quote->hasAttribute('dir'));

    // From Arabic into German: each of the two texts gets its own direction.
    $this->translate(self::ARABIC, 'ar', 'de');
    $quote = $session->elementExists('css', '#translate-results .aie-run:first-child .aie-quote');
    $this->assertSame(self::ARABIC, $quote->getText());
    $this->assertSame('ar', $quote->getAttribute('lang'));
    $this->assertSame('rtl', $quote->getAttribute('dir'));
    $output = $session->elementExists('css', '#translate-results .aie-run:first-child .aie-output');
    $this->assertSame('de', $output->getAttribute('lang'));
    $this->assertSame('ltr', $output->getAttribute('dir'));
  }

  /**
   * Tests that the blocks the rule names hold the text, with the sheet.
   */
  public function testTheRuleReachesTheRun(): void {
    // Summarize knows no language, so the direction of both the title and
    // the summary comes from the text itself, through the stylesheet.
    $this->drupalGet('admin/config/ai/explorers/summarize_generator');
    $this->submitForm([
      'text' => self::ARABIC . ' ' . self::ARABIC_SECOND,
      'instructions' => self::ARABIC_INSTRUCTIONS,
      'provider[provider_model]' => 'ai_api_explorer_test_summarize__first',
    ], 'Summarize');
    $session = $this->assertSession();

    $title = $session->elementExists('css', '#summarize-results .aie-run .aie-run__title');
    $this->assertSame(self::ARABIC_INSTRUCTIONS, $title->getText());
    $this->assertFalse($title->hasAttribute('dir'));
    $output = $session->elementExists('css', '#summarize-results .aie-run .aie-output');
    $this->assertStringContainsString(self::ARABIC, $output->getText());
    $this->assertFalse($output->hasAttribute('dir'));

    // The stylesheet with the rule is on the page.
    $session->elementExists('css', 'link[href*="explorer-ui.css"]');

    // The rule covers those blocks. A browser test cannot read a computed
    // style; TextDirectionScriptTest does that.
    $path = \Drupal::service('extension.list.module')->getPath('ai_api_explorer');
    $css = (string) file_get_contents($path . '/css/explorer-ui.css');
    $blocks = array_values(array_filter(explode('}', $css), static fn (string $block): bool => str_contains($block, 'unicode-bidi: plaintext;')));
    $this->assertCount(1, $blocks);
    foreach ([
      '.aie-run__title',
      '.aie-quote',
      '.aie-output',
      '.aie-bar__label',
      '.aie-extractive_question_answering__passage',
      '.aie-rerank__text',
      '.aie-chat__title',
      '.aie-chat__item-title',
      '.aie-speech-to-text__diff',
      '.aie-speech-to-text__line',
    ] as $selector) {
      $this->assertStringContainsString("\n" . $selector . ",\n", $blocks[0]);
    }
    $this->assertStringContainsString('text-align: start;', $blocks[0]);

    // A dir an explorer sets wins over the rule, which would ignore it.
    $this->assertStringContainsString(".aie [dir] {\n  unicode-bidi: isolate;\n}", $css);
  }

}
