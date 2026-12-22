<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_api_explorer\FunctionalJavascript;

use Drupal\Tests\ai\FunctionalJavascriptTests\BaseClassFunctionalJavascriptTests;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the script of the Rerank explorer: documents as numbered rows.
 *
 * @group 3586408
 */
#[Group('ai_api_explorer')]
#[Group('3586408')]
#[RunTestsInSeparateProcesses]
final class RerankDocumentsTest extends BaseClassFunctionalJavascriptTests {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['ai', 'ai_test', 'ai_api_explorer'];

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
   * The explorer path.
   */
  private const PATH = 'admin/config/ai/explorers/rerank_generator';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->drupalLogin($this->drupalCreateUser(['access ai prompt']));
  }

  /**
   * Returns the value of the documents textarea, the real form value.
   */
  private function documentsValue(): string {
    return $this->getSession()->evaluateScript("document.querySelector('textarea[name=\"documents\"]').value");
  }

  /**
   * Returns the documents in the rows.
   *
   * @return string[]
   *   The value of each row, keyed by its accessible name.
   */
  private function rowValues(): array {
    $rows = [];
    foreach ($this->getSession()->getPage()->findAll('css', '.aie-rerank__rows textarea') as $field) {
      $rows[$field->getAttribute('aria-label')] = $field->getValue();
    }
    return $rows;
  }

  /**
   * Tests the rows: add, remove, paste a list, and a run with their value.
   */
  public function testDocumentRows(): void {
    $this->drupalGet(self::PATH);
    $session = $this->assertSession();
    $page = $this->getSession()->getPage();

    // The script shows a row per document in place of the textarea.
    $this->assertNotNull($session->waitForElementVisible('css', '.aie-rerank__rows'));
    $this->assertFalse($page->findField('documents')->isVisible());
    $this->assertFalse($page->find('css', '[data-aie-rerank-nojs]')->isVisible());
    $this->assertSame([
      'Document 1' => 'Paris is the capital of France.',
      'Document 2' => 'London is the capital of the UK.',
      'Document 3' => 'Berlin is the capital of Germany.',
      'Document 4' => 'France has a beautiful capital city.',
    ], $this->rowValues());
    $session->elementTextEquals('css', '.aie-rerank__head .aie-count', '4');
    $session->buttonExists('Rerank 4 documents');
    // The rows are a group named by the label of the field.
    $group = $session->elementExists('css', '.aie-rerank__docs[role="group"]');
    $session->elementTextEquals('css', '#' . $group->getAttribute('aria-labelledby'), 'Documents');

    // A new row goes to the end, and the textarea follows what is typed.
    $page->find('css', '.aie-rerank__add')->click();
    $session->elementsCount('css', '.aie-rerank__rows li', 5);
    // An empty row is not a document yet.
    $session->elementTextEquals('css', '.aie-rerank__head .aie-count', '4');
    $page->find('css', '.aie-rerank__rows textarea[aria-label="Document 5"]')->setValue('Madrid is the capital of Spain.');
    $session->elementTextEquals('css', '.aie-rerank__head .aie-count', '5');
    $session->buttonExists('Rerank 5 documents');
    $this->assertStringEndsWith("France has a beautiful capital city.\n\nMadrid is the capital of Spain.", $this->documentsValue());

    // Removing a row renumbers the ones after it.
    $page->find('css', '.aie-rerank__rows button[aria-label="Remove document 2"]')->click();
    $this->assertSame([
      'Document 1' => 'Paris is the capital of France.',
      'Document 2' => 'Berlin is the capital of Germany.',
      'Document 3' => 'France has a beautiful capital city.',
      'Document 4' => 'Madrid is the capital of Spain.',
    ], $this->rowValues());
    $session->elementNotExists('css', '.aie-rerank__rows button[aria-label="Remove document 5"]');
    $this->assertStringNotContainsString('London', $this->documentsValue());
    $session->buttonExists('Rerank 4 documents');

    // "Paste a list" shows the textarea, and its documents become the rows.
    $mode = $session->elementExists('css', '.aie-rerank__mode');
    $this->assertSame('Paste a list', $mode->getText());
    $mode->click();
    $this->assertSame('Show as rows', $mode->getText());
    $this->assertTrue($page->findField('documents')->isVisible());
    $this->assertFalse($page->find('css', '.aie-rerank__docs')->isVisible());
    $this->assertTrue($page->find('css', '[data-aie-rerank-nojs]')->isVisible());
    $page->fillField('documents', "First\nwith a second line\n\nSecond");
    $session->elementTextEquals('css', '.aie-rerank__head .aie-count', '2');
    $mode->click();
    $this->assertFalse($page->findField('documents')->isVisible());
    $this->assertSame([
      'Document 1' => "First\nwith a second line",
      'Document 2' => 'Second',
    ], $this->rowValues());

    // The run takes the documents of the rows.
    $page->selectFieldOption('provider[provider_model]', 'echoai__gpt-test');
    $session->assertWaitOnAjaxRequest();
    $page->pressButton('Rerank 2 documents');
    $this->assertNotNull($session->waitForElement('css', '#rerank-results .aie-run .aie-rerank__row'));
    $session->elementTextEquals('css', '#rerank-results .aie-run .aie-badge', 'All 2 ranked');
    // The ai_test provider puts the last document first.
    $session->elementTextEquals('css', '#rerank-results .aie-run ol li:first-child .aie-rerank__text', 'Second');
    $session->elementTextEquals('css', '#rerank-results .aie-run ol li:last-child .aie-rerank__text', 'First with a second line');
  }

  /**
   * Tests the Return controls: the number field and "Return all".
   */
  public function testReturnControls(): void {
    $this->drupalGet(self::PATH);
    $session = $this->assertSession();
    $page = $this->getSession()->getPage();
    $this->assertNotNull($session->waitForElementVisible('css', '.aie-rerank__rows'));

    // The checkbox stands next to the number field, not on top of it.
    $edges = $this->getSession()->evaluateScript(<<<'JS'
      (() => {
        const number = document.querySelector('.aie-rerank__top input[name="top_n"]').getBoundingClientRect();
        const checkbox = document.querySelector('.aie-rerank__top input[name="return_all"]').getBoundingClientRect();
        return [number.right, checkbox.left, number.bottom, checkbox.top];
      })()
      JS);
    $this->assertTrue($edges[1] >= $edges[0] || $edges[3] >= $edges[2], sprintf('The "Return all" checkbox starts at %s, inside the number field that ends at %s.', $edges[1], $edges[0]));

    // "Return all" turns the number of results off.
    $number = $page->findField('top_n');
    $this->assertFalse($number->hasAttribute('disabled'));
    $page->checkField('return_all');
    $this->assertTrue($number->hasAttribute('disabled'));
    $page->uncheckField('return_all');
    $this->assertFalse($number->hasAttribute('disabled'));
  }

}
