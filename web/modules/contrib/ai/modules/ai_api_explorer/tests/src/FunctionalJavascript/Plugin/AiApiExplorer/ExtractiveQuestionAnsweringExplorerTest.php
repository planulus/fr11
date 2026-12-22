<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_api_explorer\FunctionalJavascript\Plugin\AiApiExplorer;

use Drupal\Tests\ai\FunctionalJavascriptTests\BaseClassFunctionalJavascriptTests;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests picking a candidate in the Extractive Question Answering explorer.
 *
 * @group 3586781
 */
#[Group('ai_api_explorer')]
#[Group('3586781')]
#[RunTestsInSeparateProcesses]
final class ExtractiveQuestionAnsweringExplorerTest extends BaseClassFunctionalJavascriptTests {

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
   * Tests that picking a candidate moves the highlight to that answer.
   */
  public function testPickCandidate(): void {
    // cspell:ignore Combien coûte crème brûlée fermons
    // Two-byte, three-byte and four-byte characters and a line break sit
    // before the candidates, so a script that counted bytes, UTF-16 units or
    // the submitted CR LF would highlight the wrong characters.
    $passage = "Café ☕ opens at 8 😀.\nLe crème brûlée coûte 5 €. Nous fermons à 22 h.";
    $first = 'Café ☕ opens at 8 😀.';
    $best = 'Le crème brûlée coûte 5 €.';
    $last = 'Nous fermons à 22 h.';

    $this->drupalLogin($this->drupalCreateUser(['access ai prompt']));
    $this->drupalGet('admin/config/ai/explorers/extractive_question_answering_generator');
    $session = $this->assertSession();
    $page = $this->getSession()->getPage();

    $page->fillField('question', 'Combien coûte la crème brûlée ?');
    // The driver cannot type characters outside the Basic Multilingual Plane.
    $this->getSession()->executeScript('document.querySelector(\'textarea[name="context"]\').value = ' . json_encode($passage) . ';');
    $page->selectFieldOption('provider[provider_model]', 'ai_api_explorer_test_extractive_qa__sentences');
    $session->assertWaitOnAjaxRequest();
    $page->pressButton('Find the answer');
    $run = $session->waitForElementVisible('css', '#extractive-qa-results .aie-run [data-aie-eqa]');
    $this->assertNotNull($run);
    $this->takeScreenshot('1_best_answer');

    // The server highlights the best answer and presses its candidate.
    $shown = $run->find('css', '[data-aie-eqa-passage]');
    $range = $run->find('css', '[data-aie-eqa-range]');
    $this->assertSame($best, $this->markedText());
    $buttons = $run->findAll('css', '[data-aie-eqa-pick]');
    $this->assertCount(3, $buttons);
    $candidates = [];
    foreach ($buttons as $button) {
      $candidates[$button->find('css', '.aie-extractive_question_answering__candidate-text')->getText()] = $button;
    }
    $this->assertSame([$best, $first, $last], array_keys($candidates));
    $this->assertSame('true', $candidates[$best]->getAttribute('aria-pressed'));
    $best_range = $range->getText();

    // Picking the answer after the line break moves the highlight there.
    $candidates[$last]->click();
    $this->assertSame($last, $this->markedText());
    $session->elementsCount('css', '#extractive-qa-results .aie-run [data-aie-eqa-passage] mark', 1);
    $this->assertSame('true', $candidates[$last]->getAttribute('aria-pressed'));
    $this->assertSame('false', $candidates[$best]->getAttribute('aria-pressed'));
    $this->assertSame($candidates[$last]->getAttribute('data-range'), $range->getText());
    $this->assertNotSame($best_range, $range->getText());
    // The passage itself stays as it was.
    $this->assertSame($passage, $this->getSession()->evaluateScript('document.querySelector("#extractive-qa-results .aie-run [data-aie-eqa-passage]").textContent'));
    $this->takeScreenshot('2_last_answer');

    // The answer at the very start, which ends with a four-byte character.
    $candidates[$first]->click();
    $this->assertSame($first, $this->markedText());
    $this->assertSame('true', $candidates[$first]->getAttribute('aria-pressed'));
    $this->assertSame('false', $candidates[$last]->getAttribute('aria-pressed'));
    $this->assertSame('Characters 0–20 of the passage', $range->getText());

    // And back to the best answer.
    $candidates[$best]->click();
    $this->assertSame($best, $this->markedText());
    $this->assertSame($best_range, $range->getText());
    $this->assertTrue($shown->isVisible());
  }

  /**
   * Returns the highlighted text of the newest run, character for character.
   */
  private function markedText(): string {
    return (string) $this->getSession()->evaluateScript('document.querySelector("#extractive-qa-results .aie-run [data-aie-eqa-passage] mark").textContent');
  }

}
