<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_api_explorer\Functional\Explorer;

use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\ai_api_explorer\Traits\CodeExampleAssertionsTrait;
use Drupal\Tests\ai_api_explorer\Traits\ExportImportAssertionsTrait;
use Drupal\Tests\ai_api_explorer\Traits\XssAssertionsTrait;
use Drupal\ai\OperationType\Summarization\SummarizationInterface;
use Drupal\ai\OperationType\Summarization\SummarizationOutput;
use Drupal\ai_api_explorer\Entity\ExplorerRunInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the Summarize Text explorer.
 */
#[Group('ai_api_explorer')]
#[RunTestsInSeparateProcesses]
final class SummarizeExplorerTest extends BrowserTestBase {

  use CodeExampleAssertionsTrait;
  use ExportImportAssertionsTrait;
  use XssAssertionsTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['ai', 'ai_test', 'ai_api_explorer', 'ai_api_explorer_test'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'default_admin';

  /**
   * The explorer path.
   */
  private const PATH = 'admin/config/ai/explorers/summarize_generator';

  /**
   * A source text of 25 words in four sentences.
   */
  private const TEXT = "The library's doors open at 8:00 on Monday. Group study moves to the ground floor. Members can borrow twenty items. The café closes in March.";

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // Runs are checked in storage, and the history is off by default.
    $this->config('ai_api_explorer.settings')->set('history.enabled', TRUE)->save();
    $this->drupalLogin($this->drupalCreateUser(['access ai prompt']));
  }

  /**
   * Summarizes text with the test summarizer.
   */
  private function summarize(string $text, string $instructions = '', string $model = 'ai_api_explorer_test_summarize__first'): void {
    $this->drupalGet(self::PATH);
    $this->submitForm([
      'text' => $text,
      'instructions' => $instructions,
      'provider[provider_model]' => $model,
    ], 'Summarize');
  }

  /**
   * Tests the form: presets next to the instructions, and the empty state.
   */
  public function testForm(): void {
    $this->drupalGet(self::PATH);
    $session = $this->assertSession();
    $session->fieldExists('text');
    $session->fieldExists('instructions');
    $this->assertSame('aie-summarize-hint', $session->fieldExists('instructions')->getAttribute('aria-describedby'));
    $session->elementTextContains('css', '#aie-summarize-hint', 'Some models ignore instructions');
    $presets = $this->getSession()->getPage()->findAll('css', '[data-aie-summarize-presets] button[aria-pressed="false"]');
    $this->assertSame(['One sentence', '3 bullet points', 'For a newsletter'], array_map(fn ($button) => $button->getText(), $presets));
    $this->assertSame('Summarize in one sentence.', $presets[0]->getAttribute('data-aie-summarize-preset'));
    $session->elementExists('css', '#summarize-results [data-aie-runs-empty]');
    $session->elementTextContains('css', '#summarize-results', 'Summaries show up here with their instructions');

    // The text is required.
    $this->submitForm(['text' => '', 'provider[provider_model]' => 'ai_api_explorer_test_summarize__first'], 'Summarize');
    $session->pageTextContains('Text to summarize field is required.');
    $session->elementNotExists('css', '#summarize-results .aie-run');
  }

  /**
   * Tests a summary with a preset, its length and its code example.
   */
  public function testSummarize(): void {
    $this->summarize(self::TEXT, 'Summarize in 3 bullet points.');
    $session = $this->assertSession();
    $run = '#summarize-results .aie-run';
    $session->elementsCount('css', $run, 1);
    $session->elementTextEquals('css', "$run .aie-badge", '3 bullet points');
    $session->elementTextEquals('css', "$run .aie-run__title", 'Summarize in 3 bullet points.');
    $session->elementTextContains('css', "$run .aie-run__meta", 'Test summarizer · first');
    $summary = "• The library's doors open at 8:00 on Monday.\n• Group study moves to the ground floor.\n• Members can borrow twenty items.";
    $session->elementTextContains('css', "$run .aie-summarize__text", '• Group study moves to the ground floor.');
    $this->assertSame($summary, $session->elementExists('css', "$run button[data-aie-copy-text]")->getAttribute('data-aie-copy-text'));

    // 20 of 25 words, compared with a bar per text.
    $length = "$run .aie-summarize__length";
    $session->elementsCount('css', "$length .aie-bar", 2);
    $session->elementTextContains('css', "$length .aie-bar:first-child", 'Original');
    $session->elementTextContains('css', "$length .aie-bar:first-child", '25 words');
    $session->elementTextContains('css', "$length .aie-bar:last-child", 'Summary');
    $session->elementTextContains('css', "$length .aie-bar:last-child", '20 words');
    $session->elementAttributeContains('css', "$length .aie-bar:last-child .aie-bar__fill", 'style', 'width: 80%');
    $session->elementTextContains('css', "$length .aie-stats", '20% shorter');
    $session->elementTextContains('css', "$length .aie-stats", sprintf('%d → %d characters', mb_strlen(self::TEXT), mb_strlen($summary)));

    // The PHP example is new: the old explorer had none.
    $code = $this->codeFromElement($session->elementExists('css', "$run .aie-code__pre"));
    $this->assertValidCodeExample($code, [
      'provider' => SummarizationInterface::class,
      'output' => SummarizationOutput::class,
    ]);
    $this->assertStringContainsString("\$text = 'The library\\'s doors open at 8:00 on Monday.", $code);
    $this->assertStringContainsString("new SummarizationInput(\$text, 'Summarize in 3 bullet points.');", $code);
    $this->assertStringContainsString("->createInstance('ai_api_explorer_test_summarize');", $code);
    $this->assertStringContainsString("summarize(\$input, 'first', ['my_module']);", $code);
    $this->assertStringContainsString('$summary = $output->getNormalized();', $code);
  }

  /**
   * Tests that a run without instructions says so, also in its code.
   */
  public function testNoInstructions(): void {
    $this->summarize(self::TEXT);
    $session = $this->assertSession();
    $run = '#summarize-results .aie-run';
    $session->elementTextEquals('css', "$run .aie-badge", 'Default');
    $session->elementTextEquals('css', "$run .aie-run__title .aie-summarize__none", 'No instructions');
    $session->elementTextEquals('css', "$run .aie-summarize__text", "The library's doors open at 8:00 on Monday.");
    $session->elementTextContains('css', "$run .aie-stats", '68% shorter');
    $code = $this->codeFromElement($session->elementExists('css', "$run .aie-code__pre"));
    $this->assertValidCodeExample($code, ['provider' => SummarizationInterface::class]);
    $this->assertStringContainsString('$input = new SummarizationInput($text);', $code);
  }

  /**
   * Tests that every run stays in the results with its own instructions.
   */
  public function testRunsKeepTheirInstructions(): void {
    $this->summarize(self::TEXT, 'Summarize in one sentence.');
    $this->summarize(self::TEXT, 'Two short lines for <Slack>.');
    $this->drupalGet(self::PATH);
    $runs = $this->getSession()->getPage()->findAll('css', '#summarize-results .aie-run');
    $this->assertCount(2, $runs);
    $this->assertSame('Custom', $runs[0]->find('css', '.aie-badge')->getText());
    $this->assertSame('Two short lines for <Slack>.', $runs[0]->find('css', '.aie-run__title')->getText());
    $this->assertSame('One sentence', $runs[1]->find('css', '.aie-badge')->getText());
    $this->assertSame('Summarize in one sentence.', $runs[1]->find('css', '.aie-run__title')->getText());
  }

  /**
   * Tests a summary longer than its source, from the ai_test provider.
   */
  public function testLongerSummary(): void {
    $this->summarize('Short text here.', '', 'echoai__gpt-test');
    $session = $this->assertSession();
    $run = '#summarize-results .aie-run';
    $session->elementTextEquals('css', "$run .aie-summarize__text", 'Summary of: Short text here.');
    $session->elementTextContains('css', "$run .aie-run__meta", 'EchoAI · gpt-test');
    $session->elementTextContains('css', "$run .aie-stats", '67% longer');
    // The longer text fills its bar.
    $session->elementAttributeContains('css', "$run .aie-bar:last-child .aie-bar__fill", 'style', 'width: 100%');
    $session->elementAttributeContains('css', "$run .aie-bar:first-child .aie-bar__fill", 'style', 'width: 60%');
  }

  /**
   * Tests that text without spaces between words is compared by characters.
   */
  public function testLengthInCharacters(): void {
    // Two sentences of 34 and 17 characters without a space inside; the
    // summary is the first one.
    $first = str_repeat('图书馆周一早上八点开门', 3) . '.';
    $this->summarize($first . ' ' . str_repeat('小组学习搬到一楼', 2) . '.');
    $session = $this->assertSession();
    $length = '#summarize-results .aie-run .aie-summarize__length';
    $session->elementTextContains('css', "$length .aie-bar:first-child", '52 characters');
    $session->elementTextContains('css', "$length .aie-bar:last-child", '34 characters');
    $session->elementAttributeContains('css', "$length .aie-bar:last-child .aie-bar__fill", 'style', 'width: 65.4%');
    $session->elementTextContains('css', "$length .aie-stats", '35% shorter');
    $session->elementTextContains('css', "$length .aie-stats", '52 → 34 characters');
  }

  /**
   * Tests a summary as long as its source.
   */
  public function testSameLength(): void {
    $this->summarize('One sentence of six words only.');
    $session = $this->assertSession();
    $length = '#summarize-results .aie-run .aie-summarize__length';
    $session->elementTextContains('css', "$length .aie-bar:first-child", '6 words');
    $session->elementTextContains('css', "$length .aie-bar:last-child", '6 words');
    $session->elementAttributeContains('css', "$length .aie-bar:first-child .aie-bar__fill", 'style', 'width: 100%');
    $session->elementAttributeContains('css', "$length .aie-bar:last-child .aie-bar__fill", 'style', 'width: 100%');
    $session->elementTextContains('css', "$length .aie-stats", 'Same length');
    $session->elementTextNotContains('css', "$length .aie-stats", '%');
  }

  /**
   * Tests that markup in a summary shows as text.
   */
  public function testMarkupShowsAsText(): void {
    $this->summarize('<em>Bold</em> claims & more. Second sentence.');
    $this->assertSession()->elementTextEquals('css', '#summarize-results .aie-run .aie-summarize__text', '<em>Bold</em> claims & more.');
    $this->assertSession()->elementNotExists('css', '#summarize-results .aie-run .aie-summarize__text em');

    // Markup that runs script shows as text in the summary the provider sent
    // back, in the instructions of the run title and in the copy button.
    $this->summarize(self::xssText() . '. Second sentence.', self::xssText('Instructions'));
    $run = '#summarize-results .aie-run:first-child';
    $this->assertXssShownAsText("$run .aie-summarize__text");
    $this->assertXssShownAsText("$run .aie-run__title");
    $copy = $this->assertSession()->elementExists('css', "$run [data-aie-copy-text]");
    $this->assertSame(self::xssText() . '.', $copy->getAttribute('data-aie-copy-text'));
    $this->assertNoXss();
  }

  /**
   * Tests that a long text is kept in full while the run label is short.
   */
  public function testLongText(): void {
    $text = str_repeat('A sentence that goes on and on. ', 40);
    $this->summarize($text);
    $this->assertSession()->elementTextEquals('css', '#summarize-results .aie-run .aie-summarize__text', 'A sentence that goes on and on.');
    $runs = \Drupal::entityTypeManager()->getStorage('ai_api_explorer_run')->loadMultiple();
    $run = reset($runs);
    $this->assertInstanceOf(ExplorerRunInterface::class, $run);
    $this->assertSame($text, $run->getInput()['text']);
    $this->assertLessThanOrEqual(120, mb_strlen($run->label()));
  }

  /**
   * Tests errors: an empty summary and a provider failure.
   */
  public function testErrors(): void {
    $this->summarize('empty');
    $session = $this->assertSession();
    $session->elementTextContains('css', '#summarize-results .aie-run--error', 'The provider returned no summary.');
    $session->elementExists('css', '#summarize-results .aie-run--error [data-aie-rerun]');
    $session->elementNotExists('css', '#summarize-results .aie-run--error button[data-aie-copy-text]');

    $this->summarize('fail');
    $session->elementTextContains('css', '#summarize-results .aie-run--error', 'The test summarizer is out of quota.');
    $session->elementsCount('css', '#summarize-results .aie-run--error', 2);
  }

  /**
   * Tests that editing a run restores its input and marks the preset.
   */
  public function testEditRun(): void {
    $this->summarize(self::TEXT, 'Write a short summary for a newsletter.');
    $edit = $this->getSession()->getPage()->find('css', '#summarize-results .aie-run a[aria-label="Edit and run again"]');
    $this->drupalGet($this->getAbsoluteUrl($edit->getAttribute('href')));
    $session = $this->assertSession();
    $session->fieldValueEquals('text', self::TEXT);
    $session->fieldValueEquals('instructions', 'Write a short summary for a newsletter.');
    $session->fieldValueEquals('provider[provider_model]', 'ai_api_explorer_test_summarize__first');
    $session->elementTextEquals('css', '[data-aie-summarize-presets] button[aria-pressed="true"]', 'For a newsletter');
  }

  /**
   * Tests that a summary exports as JSON and imports again.
   */
  public function testExportAndImport(): void {
    $this->assertImportOffered(self::PATH);

    $this->summarize(self::TEXT, 'In one sentence.');
    $export = $this->exportedRun();
    $this->assertSame('ai_api_explorer_summarize', $export['format']);
    $this->assertSame(1, $export['version']);
    $this->assertSame(self::TEXT, $export['input']['text']);
    $this->assertSame('In one sentence.', $export['input']['instructions']);
    $this->assertArrayNotHasKey('provider', $export['input']);
    $this->assertNotEmpty($export['settings']['provider']);

    $this->drupalGet(self::PATH);
    $this->importExport($export);
    $session = $this->assertSession();
    $session->pageTextContains('Imported the run from the file.');
    $session->fieldValueEquals('text', self::TEXT);
    $session->fieldValueEquals('instructions', 'In one sentence.');
    $session->fieldValueEquals('provider[provider_model]', 'ai_api_explorer_test_summarize__first');

    $this->assertBadImportsRejected(self::PATH, 'ai_api_explorer_summarize');
  }

}
