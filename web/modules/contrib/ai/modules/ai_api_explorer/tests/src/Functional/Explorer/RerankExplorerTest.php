<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_api_explorer\Functional\Explorer;

use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\ai_api_explorer\Traits\CodeExampleAssertionsTrait;
use Drupal\Tests\ai_api_explorer\Traits\ExportImportAssertionsTrait;
use Drupal\Tests\ai_api_explorer\Traits\XssAssertionsTrait;
use Drupal\ai\OperationType\Rerank\ReRankInterface;
use Drupal\ai\OperationType\Rerank\ReRankOutput;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the Rerank explorer.
 *
 * The ai_test provider scores the documents in the order they are sent, so
 * the last document comes first, and it returns all of them.
 */
#[Group('ai_api_explorer')]
#[RunTestsInSeparateProcesses]
final class RerankExplorerTest extends BrowserTestBase {

  use CodeExampleAssertionsTrait;
  use ExportImportAssertionsTrait;
  use XssAssertionsTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['ai', 'ai_test', 'ai_api_explorer'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'default_admin';

  /**
   * The explorer path.
   */
  private const PATH = 'admin/config/ai/explorers/rerank_generator';

  /**
   * The newest run card.
   */
  private const RUN = '#rerank-results .aie-run';

  /**
   * The documents of the form, separated by a blank line.
   */
  private const DOCUMENTS = "Paris is the capital of France.\n\nLondon is the capital of the UK.\n\nBerlin is the capital of Germany.\n\nFrance has a beautiful capital city.";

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
   * Reranks documents.
   */
  private function rerank(string $query, string $documents = self::DOCUMENTS, int $top_n = 3, bool $all = FALSE): void {
    $this->drupalGet(self::PATH);
    $this->submitForm([
      'query' => $query,
      'documents' => $documents,
      'top_n' => (string) $top_n,
      'return_all' => $all,
      'provider[provider_model]' => 'echoai__gpt-test',
    ], 'Rerank documents');
  }

  /**
   * Returns the rows of the newest run.
   *
   * @param string $list
   *   The list: ranked, or below for the rows under the cut.
   *
   * @return array
   *   Rows with rank, text, move and score.
   */
  private function rows(string $list = 'ranked'): array {
    $selector = self::RUN . ($list === 'ranked' ? ' ol.aie-rerank__list' : ' ul.aie-rerank__list--below') . ' > li';
    $rows = [];
    foreach ($this->getSession()->getPage()->findAll('css', $selector) as $row) {
      $rows[] = [
        $row->find('css', '.aie-rerank__rank')->getText(),
        $row->find('css', '.aie-rerank__text')->getText(),
        $row->find('css', '.aie-rerank__move')->getText(),
        $row->find('css', '.aie-rerank__score')->getText(),
      ];
    }
    return $rows;
  }

  /**
   * Tests the form: the query, the documents as text and Top N.
   */
  public function testForm(): void {
    $this->drupalGet(self::PATH);
    $session = $this->assertSession();
    $session->fieldValueEquals('query', 'What is the capital of France?');
    // Without JavaScript the documents are a textarea, a blank line apart.
    $documents = $session->fieldExists('documents');
    $this->assertSame('textarea', $documents->getTagName());
    $this->assertSame(self::DOCUMENTS, $documents->getValue());
    $session->pageTextContains('Separate documents with a blank line.');
    $session->elementExists('css', '[data-aie-rerank-nojs]');
    $session->fieldValueEquals('top_n', '3');
    $session->checkboxNotChecked('return_all');
    $session->buttonExists('Rerank documents');
    // buildLayout() attaches the library of the explorer, once, and it does
    // not bring the audio and image viewers along.
    $this->assertSame(1, substr_count($this->getSession()->getPage()->getContent(), 'js/explorers/rerank.js'));
    $session->responseContains('css/explorers/rerank.css');
    $session->responseContains('core/misc/announce.js');
    $session->responseNotContains('js/explorer-media.js');
    $session->responseNotContains('css/explorer-media.css');
    $session->elementTextContains('css', '#rerank-results', 'No runs yet');
  }

  /**
   * Tests a run: ranks, score bars, moves and the cut below Top N.
   */
  public function testRerank(): void {
    $this->rerank('What is the capital of France?');
    $session = $this->assertSession();
    $session->elementTextEquals('css', self::RUN . ' .aie-badge', 'Top 3 of 4');
    $session->elementTextEquals('css', self::RUN . ' .aie-run__title', 'What is the capital of France?');
    $session->elementTextContains('css', self::RUN . ' .aie-run__meta', 'EchoAI · gpt-test');
    $session->elementTextContains('css', self::RUN . ' .aie-run__meta', '4 documents');

    $this->assertSame([
      ['1', 'France has a beautiful capital city.', '↑3 · Up 3 places, was #4', 'Score 1.000'],
      ['2', 'Berlin is the capital of Germany.', '↑1 · Up 1 place, was #3', 'Score 0.750'],
      ['3', 'London is the capital of the UK.', '↓1 · Down 1 place, was #2', 'Score 0.500'],
    ], $this->rows());
    // The provider returned all four; the fourth is under the cut, dimmed.
    $session->elementTextEquals('css', self::RUN . ' .aie-rerank__cut', 'Below the top 3');
    $this->assertSame([
      ['4', 'Paris is the capital of France.', '↓3 · Down 3 places, was #1', 'Score 0.250'],
    ], $this->rows('below'));
    $session->elementExists('css', self::RUN . ' .aie-rerank__row--below.aie-rerank__row--down');
    $session->elementExists('css', self::RUN . ' ol .aie-rerank__row--up');
    $session->elementAttributeContains('css', self::RUN . ' ol li:first-child .aie-rerank__fill', 'style', 'width: 100%');
    $session->elementAttributeContains('css', self::RUN . ' ul li .aie-rerank__fill', 'style', 'width: 25%');

    // The normalized response, behind a toggle.
    $toggle = $session->elementExists('css', self::RUN . ' .aie-rerank__foot [data-aie-toggle]');
    $this->assertSame('Show the response', $toggle->getText());
    $response = $session->elementExists('css', '#' . $toggle->getAttribute('aria-controls'));
    $this->assertTrue($response->hasAttribute('hidden'));
    $json = json_decode($this->codeFromElement($response), TRUE);
    $this->assertSame([3, 2, 1, 0], array_column($json, 'index'));
    $this->assertSame(1.0, $json[0]['relevance_score']);

    $code = $this->codeFromElement($session->elementExists('css', self::RUN . ' [data-aie-run-code] .aie-code__pre'));
    $this->assertValidCodeExample($code, [
      'provider' => ReRankInterface::class,
      'output' => ReRankOutput::class,
    ]);
    $this->assertStringContainsString('use Drupal\ai\OperationType\Rerank\ReRankInput;', $code);
    $this->assertStringContainsString("  'Paris is the capital of France.',\n  'London is the capital of the UK.',", $code);
    $this->assertStringContainsString("\$input = new ReRankInput('What is the capital of France?', \$documents, 3);", $code);
    $this->assertStringContainsString("->createInstance('echoai');", $code);
    $this->assertStringContainsString("\$output = \$provider->rerank(\$input, 'gpt-test', ['my_module']);", $code);
    $this->assertStringContainsString("\$text = \$documents[\$result['index']];", $code);
  }

  /**
   * Tests that a document can span several lines.
   *
   * The old explorer took one document per line.
   */
  public function testMultiLineDocuments(): void {
    $this->rerank('Lines', "First line\nsecond line\n\n  Other document  \n\n\n \nThird\nand last");
    $session = $this->assertSession();
    // Asking for as many as there are returns all of them.
    $session->elementTextEquals('css', self::RUN . ' .aie-badge', 'All 3 ranked');
    $session->elementNotExists('css', self::RUN . ' .aie-rerank__cut');
    $text = $session->elementExists('css', self::RUN . ' ol li:last-child .aie-rerank__text');
    $this->assertSame("First line\nsecond line", $text->getHtml());
    $this->assertSame([
      ['1', 'Third and last', '↑2 · Up 2 places, was #3', 'Score 1.000'],
      ['2', 'Other document', '– · stayed at #2', 'Score 0.670'],
      ['3', 'First line second line', '↓2 · Down 2 places, was #1', 'Score 0.330'],
    ], $this->rows());

    $code = $this->codeFromElement($session->elementExists('css', self::RUN . ' [data-aie-run-code] .aie-code__pre'));
    $this->assertValidCodeExample($code, ['provider' => ReRankInterface::class]);
    $this->assertStringContainsString("  'First line\nsecond line',\n  'Other document',\n  'Third\nand last',", $code);
    $this->assertStringContainsString("// A top N of 0 returns every document.\n\$input = new ReRankInput('Lines', \$documents, 0);", $code);
  }

  /**
   * Tests Return all.
   */
  public function testReturnAll(): void {
    $this->rerank('All', self::DOCUMENTS, 2, TRUE);
    $session = $this->assertSession();
    $session->elementTextEquals('css', self::RUN . ' .aie-badge', 'All 4 ranked');
    $session->elementsCount('css', self::RUN . ' ol.aie-rerank__list > li', 4);
    $session->elementNotExists('css', self::RUN . ' .aie-rerank__cut');
    $code = $this->codeFromElement($session->elementExists('css', self::RUN . ' [data-aie-run-code] .aie-code__pre'));
    $this->assertStringContainsString("new ReRankInput('All', \$documents, 0);", $code);
  }

  /**
   * Tests that the PHP escapes the query and the documents.
   *
   * The old example HTML-escaped the query into a PHP string.
   */
  public function testCodeEscapesQuery(): void {
    $query = "Don't \"quote\" <b>me</b> & C:\\path \$var";
    $this->rerank($query, "It's <i>one</i>\n\nTwo \\ \$x");
    $session = $this->assertSession();
    $session->elementTextEquals('css', self::RUN . ' .aie-run__title', $query);
    $session->elementNotExists('css', self::RUN . ' .aie-run__title b');
    $session->elementNotExists('css', self::RUN . ' .aie-rerank__text i');
    $session->elementTextEquals('css', self::RUN . ' ol li:last-child .aie-rerank__text', "It's <i>one</i>");

    $code = $this->codeFromElement($session->elementExists('css', self::RUN . ' [data-aie-run-code] .aie-code__pre'));
    $this->assertValidCodeExample($code, ['provider' => ReRankInterface::class]);
    $this->assertStringContainsString("\$documents = ['It\\'s <i>one</i>', 'Two \\\\ \$x'];", $code);
    $this->assertStringContainsString("new ReRankInput('Don\\'t \"quote\" <b>me</b> & C:\\\\path \$var', \$documents, 0);", $code);
    $this->assertStringNotContainsString('&quot;', $code);
    $this->assertStringNotContainsString('&lt;', $code);
  }

  /**
   * Tests that a query and documents that run script show as text.
   */
  public function testMarkupShowsAsText(): void {
    $documents = [...self::xssPayloads(), self::xssUrl()];
    $this->rerank(self::xssText(), implode("\n\n", $documents), 4, TRUE);
    $this->assertXssShownAsText(self::RUN . ' .aie-run__title');
    $texts = array_column(array_merge($this->rows(), $this->rows('below')), 1);
    $this->assertEqualsCanonicalizing($documents, $texts);
    $code = $this->codeFromElement($this->assertSession()->elementExists('css', self::RUN . ' [data-aie-run-code] .aie-code__pre'));
    $this->assertStringContainsString(var_export(self::xssText(), TRUE), $code);
    $this->assertNoXss();
  }

  /**
   * Tests that the query and the documents are required.
   */
  public function testRequired(): void {
    $this->rerank('', self::DOCUMENTS);
    $session = $this->assertSession();
    $session->pageTextContains('Query field is required.');
    $session->elementNotExists('css', self::RUN);

    $this->rerank('Query', " \n\n \n");
    $session->pageTextContains('Documents field is required.');
    $session->elementNotExists('css', self::RUN);
  }

  /**
   * Tests that editing a run restores its input.
   */
  public function testEditRun(): void {
    $this->rerank('Capital?', "One\nline two\n\nThree", 1);
    $edit = $this->getSession()->getPage()->find('css', self::RUN . ' a[aria-label="Edit and run again"]');
    $this->drupalGet($this->getAbsoluteUrl($edit->getAttribute('href')));
    $session = $this->assertSession();
    $session->fieldValueEquals('query', 'Capital?');
    $session->fieldValueEquals('documents', "One\nline two\n\nThree");
    $session->fieldValueEquals('top_n', '1');
    $session->checkboxNotChecked('return_all');
    $session->fieldValueEquals('provider[provider_model]', 'echoai__gpt-test');

    $this->rerank('Everything', 'Only one', 3, TRUE);
    $edit = $this->getSession()->getPage()->find('css', self::RUN . ' a[aria-label="Edit and run again"]');
    $this->drupalGet($this->getAbsoluteUrl($edit->getAttribute('href')));
    $session->fieldValueEquals('documents', 'Only one');
    $session->checkboxChecked('return_all');
  }

  /**
   * Tests that a ranking exports as JSON and imports again.
   */
  public function testExportAndImport(): void {
    $this->assertImportOffered(self::PATH);

    $this->rerank('What is the capital of France?', self::DOCUMENTS, 2);
    $export = $this->exportedRun(self::RUN);
    $this->assertSame('ai_api_explorer_rerank', $export['format']);
    $this->assertSame(1, $export['version']);
    $this->assertSame('What is the capital of France?', $export['input']['query']);
    $this->assertSame([
      'Paris is the capital of France.',
      'London is the capital of the UK.',
      'Berlin is the capital of Germany.',
      'France has a beautiful capital city.',
    ], $export['input']['documents']);
    $this->assertSame(2, $export['input']['top_n']);
    $this->assertArrayNotHasKey('provider', $export['input']);

    $this->drupalGet(self::PATH);
    $this->importExport($export);
    $session = $this->assertSession();
    $session->pageTextContains('Imported the run from the file.');
    $session->fieldValueEquals('query', 'What is the capital of France?');
    $session->fieldValueEquals('documents', self::DOCUMENTS);
    $session->fieldValueEquals('top_n', '2');
    $session->fieldValueEquals('provider[provider_model]', 'echoai__gpt-test');

    $this->assertBadImportsRejected(self::PATH, 'ai_api_explorer_rerank');
  }

  /**
   * Tests that "Return all" survives an export and an import.
   */
  public function testExportAndImportReturnAll(): void {
    $this->rerank('Everything', self::DOCUMENTS, 3, TRUE);
    $export = $this->exportedRun(self::RUN);
    $this->assertSame(0, $export['input']['top_n']);

    $this->drupalGet(self::PATH);
    $this->importExport($export);
    $session = $this->assertSession();
    $session->pageTextContains('Imported the run from the file.');
    $session->checkboxChecked('return_all');
  }

}
