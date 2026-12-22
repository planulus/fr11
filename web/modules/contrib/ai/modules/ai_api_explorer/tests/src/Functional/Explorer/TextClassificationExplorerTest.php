<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_api_explorer\Functional\Explorer;

use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\ai_api_explorer\Traits\CodeExampleAssertionsTrait;
use Drupal\Tests\ai_api_explorer\Traits\ExportImportAssertionsTrait;
use Drupal\Tests\ai_api_explorer\Traits\XssAssertionsTrait;
use Drupal\ai\OperationType\TextClassification\TextClassificationInterface;
use Drupal\ai\OperationType\TextClassification\TextClassificationItem;
use Drupal\ai\OperationType\TextClassification\TextClassificationOutput;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the Text Classification explorer.
 */
#[Group('ai_api_explorer')]
#[RunTestsInSeparateProcesses]
final class TextClassificationExplorerTest extends BrowserTestBase {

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
  private const PATH = 'admin/config/ai/explorers/text_classification_generator';

  /**
   * The newest run card.
   */
  private const RUN = '#text-classification-results .aie-run';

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
   * Classifies text.
   */
  private function classify(string $text, string $labels, string $model = 'ai_api_explorer_test_text_classification__scorer'): void {
    $this->drupalGet(self::PATH);
    $this->submitForm([
      'text' => $text,
      'labels' => $labels,
      'provider[provider_model]' => $model,
    ], 'Classify');
  }

  /**
   * Returns the labels and shown scores of the bars of the newest run.
   *
   * @return string[]
   *   Shown scores keyed by label, in the order of the bars.
   */
  private function bars(): array {
    $bars = [];
    foreach ($this->getSession()->getPage()->findAll('css', self::RUN . ' .aie-bar') as $bar) {
      $bars[$bar->find('css', '.aie-bar__label')->getText()] = $bar->find('css', '.aie-bar__value')->getText();
    }
    return $bars;
  }

  /**
   * Tests the form: a plain text label, labels as a textarea and presets.
   */
  public function testForm(): void {
    $this->drupalGet(self::PATH);
    $session = $this->assertSession();
    $session->elementTextEquals('css', 'label[for="' . $session->fieldExists('text')->getAttribute('id') . '"]', 'Text');
    $session->pageTextNotContains('counts against your API usage');
    // Without JavaScript the labels are a textarea, one label per line.
    $labels = $session->fieldExists('labels');
    $this->assertSame('textarea', $labels->getTagName());
    $this->assertSame("positive\nnegative\nneutral", $labels->getValue());
    $session->pageTextContains('One label per line.');
    // Presets need the script, so they start hidden.
    $session->elementAttributeExists('css', '[data-aie-text-classification-presets]', 'hidden');
    $preset = $session->elementExists('named', ['button', 'Support topic'], $session->elementExists('css', '[data-aie-text-classification-presets]'));
    $this->assertSame(['billing', 'technical', 'sales'], json_decode($preset->getAttribute('data-aie-text-classification-preset')));
    $session->buttonExists('Classify');
    // The hint of the design sits below the run button.
    $session->elementTextEquals('css', '.aie-panel__foot .aie-text-classification__usage', 'One request, scored against every label.');
    $session->responseContains('js/explorers/text_classification.js');
    $session->elementTextContains('css', '#text-classification-results', 'No runs yet');
  }

  /**
   * Tests a run: ranked score bars, best first, and its PHP.
   */
  public function testClassify(): void {
    $this->classify("It's \$5 \\ <b>ok</b>", "billing\ntechnical\nsales");
    $session = $this->assertSession();
    $session->elementTextEquals('css', self::RUN . ' .aie-badge', 'Support topic');
    $session->elementTextEquals('css', self::RUN . ' .aie-run__title', 'Top label technical with 0.70');
    $session->elementTextEquals('css', self::RUN . ' .aie-run__title strong', 'technical');
    // The label is isolated, so a right-to-left label does not turn the
    // words around it.
    $session->elementTextEquals('css', self::RUN . ' .aie-run__title strong bdi', 'technical');
    $session->elementTextContains('css', self::RUN . ' .aie-run__meta', 'Test classifier · scorer');
    $session->elementTextEquals('css', self::RUN . ' .aie-quote', "It's \$5 \\ <b>ok</b>");
    $session->elementNotExists('css', self::RUN . ' .aie-quote b');
    // The provider scores 0.1, 0.7 and 0.2; the bars rank them.
    $this->assertSame(['technical' => '0.70', 'sales' => '0.20', 'billing' => '0.10'], $this->bars());
    $session->elementTextEquals('css', self::RUN . ' .aie-bar--top .aie-bar__label', 'technical');
    $session->elementsCount('css', self::RUN . ' .aie-bar--top', 1);
    $session->elementAttributeContains('css', self::RUN . ' .aie-bar--top .aie-bar__fill', 'style', 'width: 70%');
    $session->elementNotExists('css', self::RUN . ' .aie-bars__foot');

    $code = $this->codeFromElement($session->elementExists('css', self::RUN . ' .aie-code__pre'));
    $this->assertValidCodeExample($code, [
      'provider' => TextClassificationInterface::class,
      'output' => TextClassificationOutput::class,
      'item' => TextClassificationItem::class,
    ]);
    $this->assertStringContainsString("->createInstance('ai_api_explorer_test_text_classification');", $code);
    $this->assertStringContainsString("  'It\\'s \$5 \\\\ <b>ok</b>',\n  ['billing', 'technical', 'sales'],\n);", $code);
    $this->assertStringContainsString("textClassification(\$input, 'scorer', ['my_module']);", $code);
  }

  /**
   * Tests that the PHP escapes the text and the labels.
   *
   * The old example pasted both into PHP strings unescaped.
   */
  public function testCodeEscapesTextAndLabels(): void {
    $text = "Don't \"quote\" me\non \\this";
    $this->classify($text, "it's\nsay \"hi\"\nC:\\path\n\$var");
    $session = $this->assertSession();
    $this->assertSame(['say "hi"' => '0.70', 'C:\\path' => '0.20', "it's" => '0.10', '$var' => '0.05'], $this->bars());
    $session->elementTextEquals('css', self::RUN . ' .aie-badge', '4 labels');

    $code = $this->codeFromElement($session->elementExists('css', self::RUN . ' .aie-code__pre'));
    $this->assertValidCodeExample($code, ['provider' => TextClassificationInterface::class]);
    $this->assertStringContainsString("  'Don\\'t \"quote\" me\non \\\\this',", $code);
    $this->assertStringContainsString("  ['it\\'s', 'say \"hi\"', 'C:\\\\path', '\$var'],", $code);
  }

  /**
   * Tests that markup that runs script shows as text, not as markup.
   */
  public function testMarkupShowsAsText(): void {
    $labels = [...self::xssPayloads(), self::xssUrl()];
    $this->classify(self::xssText(), implode("\n", $labels));
    $session = $this->assertSession();
    $this->assertXssShownAsText(self::RUN . ' .aie-quote');
    // The provider sends the labels back; the second one scores highest.
    $this->assertEqualsCanonicalizing($labels, array_keys($this->bars()));
    $session->elementTextEquals('css', self::RUN . ' .aie-run__title strong', $labels[1]);
    $code = $this->codeFromElement($session->elementExists('css', self::RUN . ' .aie-code__pre'));
    $this->assertValidCodeExample($code, ['provider' => TextClassificationInterface::class]);
    $this->assertStringContainsString(var_export(self::xssText(), TRUE), $code);
    $this->assertNoXss();
  }

  /**
   * Tests that blank lines, spaces and repeated labels are dropped.
   */
  public function testLabelsAreCleanedUp(): void {
    $this->classify('Text', "  positive \n\nPositive\nnegative\n\n");
    $this->assertSame(['negative' => '0.70', 'positive' => '0.10'], $this->bars());
    $this->assertSession()->elementTextEquals('css', self::RUN . ' .aie-badge', '2 labels');
  }

  /**
   * Tests a run without labels, where the model uses its own set.
   */
  public function testWithoutLabels(): void {
    $this->classify('Hello', '');
    $session = $this->assertSession();
    $session->elementTextEquals('css', self::RUN . ' .aie-badge', 'Model labels');
    $this->assertSame(['other' => '0.10'], $this->bars());
    $code = $this->codeFromElement($session->elementExists('css', self::RUN . ' .aie-code__pre'));
    $this->assertValidCodeExample($code, ['provider' => TextClassificationInterface::class]);
    $this->assertStringContainsString("// Without labels the model scores its own set.\n\$input = new TextClassificationInput(\n  'Hello',\n);", $code);
  }

  /**
   * Tests labels without a score and labels the provider left out.
   */
  public function testPartialScores(): void {
    $this->classify('partial', "spam\nnot spam\nunsure");
    $session = $this->assertSession();
    $this->assertSame(['spam' => '0.60', 'not spam' => 'no score'], $this->bars());
    $session->elementTextEquals('css', self::RUN . ' .aie-bars__foot', 'Not scored: unsure');
    $session->elementTextEquals('css', self::RUN . ' .aie-run__title', 'Top label spam with 0.60');
  }

  /**
   * Tests a run against the ai_test provider.
   */
  public function testEchoProvider(): void {
    $this->classify('Great support team.', "spam\nnot spam", 'echoai__gpt-test');
    $session = $this->assertSession();
    $session->elementTextEquals('css', self::RUN . ' .aie-badge', 'Spam check');
    $session->elementTextContains('css', self::RUN . ' .aie-run__meta', 'EchoAI · gpt-test');
    // Equal scores keep the order of the provider.
    $this->assertSame(['spam' => '0.50', 'not spam' => '0.50'], $this->bars());
  }

  /**
   * Tests that no labels back is a failed run, not an empty card.
   */
  public function testNoLabelsReturned(): void {
    $this->classify('empty', "a\nb");
    $session = $this->assertSession();
    $session->elementTextContains('css', self::RUN . '.aie-run--error', 'The provider returned no labels.');
    $session->elementNotExists('css', self::RUN . ' .aie-bars');
  }

  /**
   * Tests that a provider error is kept next to its run with Retry.
   */
  public function testProviderError(): void {
    $this->classify('fail', "a\nb");
    $session = $this->assertSession();
    $session->elementTextContains('css', self::RUN . '.aie-run--error', 'The test classifier failed.');
    $session->elementExists('css', self::RUN . '.aie-run--error [data-aie-rerun]');
    $session->elementNotExists('css', self::RUN . ' .aie-code__pre');
  }

  /**
   * Tests that the text is required.
   */
  public function testTextRequired(): void {
    $this->classify('', "a\nb");
    $this->assertSession()->pageTextContains('Text field is required.');
    $this->assertSession()->elementNotExists('css', self::RUN);
  }

  /**
   * Tests that editing a run restores its input.
   */
  public function testEditRun(): void {
    $this->classify('Images fail to upload.', "billing\ntechnical\nsales");
    $edit = $this->getSession()->getPage()->find('css', self::RUN . ' a[aria-label="Edit and run again"]');
    $this->drupalGet($this->getAbsoluteUrl($edit->getAttribute('href')));
    $session = $this->assertSession();
    $session->fieldValueEquals('text', 'Images fail to upload.');
    $session->fieldValueEquals('labels', "billing\ntechnical\nsales");
    $session->fieldValueEquals('provider[provider_model]', 'ai_api_explorer_test_text_classification__scorer');

    // A run without labels is restored without labels, not the preset.
    $this->classify('Hello', '');
    $edit = $this->getSession()->getPage()->find('css', self::RUN . ' a[aria-label="Edit and run again"]');
    $this->drupalGet($this->getAbsoluteUrl($edit->getAttribute('href')));
    $session->fieldValueEquals('labels', '');
  }

  /**
   * Tests that a classification exports as JSON and imports again.
   */
  public function testExportAndImport(): void {
    $this->assertImportOffered(self::PATH);

    $this->classify('The invoice is wrong.', "billing\ntechnical\nsales");
    $export = $this->exportedRun(self::RUN);
    $this->assertSame('ai_api_explorer_text_classification', $export['format']);
    $this->assertSame(1, $export['version']);
    $this->assertSame('The invoice is wrong.', $export['input']['text']);
    $this->assertSame(['billing', 'technical', 'sales'], $export['input']['labels']);
    $this->assertArrayNotHasKey('provider', $export['input']);

    $this->drupalGet(self::PATH);
    $this->importExport($export);
    $session = $this->assertSession();
    $session->pageTextContains('Imported the run from the file.');
    $session->fieldValueEquals('text', 'The invoice is wrong.');
    $session->fieldValueEquals('labels', "billing\ntechnical\nsales");
    $session->fieldValueEquals('provider[provider_model]', 'ai_api_explorer_test_text_classification__scorer');

    $this->assertBadImportsRejected(self::PATH, 'ai_api_explorer_text_classification');
  }

  /**
   * Tests that a run without labels imports without labels, not the preset.
   */
  public function testExportAndImportWithoutLabels(): void {
    $this->classify('Hello', '');
    $export = $this->exportedRun(self::RUN);
    $this->assertSame([], $export['input']['labels']);

    $this->drupalGet(self::PATH);
    $this->importExport($export);
    $session = $this->assertSession();
    $session->pageTextContains('Imported the run from the file.');
    $session->fieldValueEquals('text', 'Hello');
    $session->fieldValueEquals('labels', '');

    // A file that leaves the labels out keeps the preset.
    $this->drupalGet(self::PATH);
    $this->importExport(['text' => 'Hello']);
    $this->assertNotSame('', $session->fieldExists('labels')->getValue());
  }

}
