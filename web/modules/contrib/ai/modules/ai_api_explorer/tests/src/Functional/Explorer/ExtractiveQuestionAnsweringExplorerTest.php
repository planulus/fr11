<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_api_explorer\Functional\Explorer;

use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\ai_api_explorer\Traits\CodeExampleAssertionsTrait;
use Drupal\Tests\ai_api_explorer\Traits\ExportImportAssertionsTrait;
use Drupal\Tests\ai_api_explorer\Traits\XssAssertionsTrait;
use Drupal\ai\OperationType\ExtractiveQuestionAnswering\ExtractiveQuestionAnsweringInterface;
use Drupal\ai\OperationType\ExtractiveQuestionAnswering\ExtractiveQuestionAnsweringItem;
use Drupal\ai\OperationType\ExtractiveQuestionAnswering\ExtractiveQuestionAnsweringOutput;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the Extractive Question Answering explorer.
 */
#[Group('ai_api_explorer')]
#[RunTestsInSeparateProcesses]
final class ExtractiveQuestionAnsweringExplorerTest extends BrowserTestBase {

  use CodeExampleAssertionsTrait;
  use ExportImportAssertionsTrait;
  use XssAssertionsTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['ai', 'ai_api_explorer', 'ai_api_explorer_test', 'ai_test'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'default_admin';

  /**
   * The explorer path.
   */
  private const PATH = 'admin/config/ai/explorers/extractive_question_answering_generator';

  /**
   * The test reader, which answers with the sentences of the passage.
   */
  private const READER = 'ai_api_explorer_test_extractive_qa__sentences';

  /**
   * A passage with a quote, markup and three sentences.
   */
  private const PASSAGE = "Orders ship the same day. Returns are free within 30 days of 'delivery'. Refunds are <em>paid</em> within five days.";

  /**
   * The output of the newest run.
   */
  private const RUN = '#extractive-qa-results .aie-run';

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
   * Asks a question about a passage.
   */
  private function ask(string $question, string $passage = self::PASSAGE, string $provider_model = self::READER): void {
    $this->drupalGet(self::PATH);
    $this->submitForm([
      'question' => $question,
      'context' => $passage,
      'provider[provider_model]' => $provider_model,
    ], 'Find the answer');
  }

  /**
   * Tests the best answer, highlighted in the passage, and the candidates.
   */
  public function testAnswer(): void {
    $this->ask('When are refunds paid?');
    $session = $this->assertSession();
    $best = 'Refunds are <em>paid</em> within five days.';

    $session->elementTextEquals('css', self::RUN . ' .aie-badge', 'Question');
    $session->elementTextEquals('css', self::RUN . ' .aie-run__title', 'When are refunds paid?');
    $session->elementTextContains('css', self::RUN . ' .aie-run__meta', 'Test reader · sentences');
    $session->elementTextEquals('css', self::RUN . ' .aie-extractive_question_answering__best', $best);
    $session->elementTextEquals('css', self::RUN . ' .aie-extractive_question_answering__score', 'Score 0.57');

    // The passage is text: its markup shows as typed, and only the best
    // answer is highlighted.
    $passage = $session->elementExists('css', self::RUN . ' [data-aie-eqa-passage]');
    $this->assertSame(self::PASSAGE, $passage->getText());
    $this->assertCount(1, $passage->findAll('css', 'mark'));
    $this->assertNull($passage->find('css', 'em'));
    $session->elementTextEquals('css', self::RUN . ' [data-aie-eqa-passage] mark', $best);
    $start = mb_strpos(self::PASSAGE, $best);
    $session->elementTextEquals('css', self::RUN . ' [data-aie-eqa-range]', sprintf('Characters %d–%d of the passage', $start, $start + mb_strlen($best)));

    // Candidates are sorted by score, though the provider returns them in
    // passage order, and the best one is pressed.
    $session->elementTextEquals('css', self::RUN . ' .aie-subtitle', 'Answers the model found');
    $candidates = $this->getSession()->getPage()->findAll('css', self::RUN . ' [data-aie-eqa-pick]');
    $this->assertCount(3, $candidates);
    $expected = [
      [$best, '0.57', 'true'],
      ["Returns are free within 30 days of 'delivery'.", '0.29', 'false'],
      ['Orders ship the same day.', '0.14', 'false'],
    ];
    foreach ($expected as $index => [$answer, $score, $pressed]) {
      $candidate = $candidates[$index];
      $this->assertSame($answer, $candidate->find('css', '.aie-extractive_question_answering__candidate-text')->getText());
      $this->assertSame('Score ' . $score, $candidate->find('css', '.aie-bar__value')->getText());
      $this->assertSame($pressed, $candidate->getAttribute('aria-pressed'));
      $this->assertSame('button', $candidate->getAttribute('type'));
      $start = mb_strpos(self::PASSAGE, $answer);
      $this->assertSame((string) $start, $candidate->getAttribute('data-start'));
      $this->assertSame((string) ($start + mb_strlen($answer)), $candidate->getAttribute('data-end'));
    }
    $group = $session->elementExists('css', self::RUN . ' [role="group"]');
    $this->assertSame($session->elementExists('css', self::RUN . ' .aie-subtitle')->getAttribute('id'), $group->getAttribute('aria-labelledby'));
  }

  /**
   * Tests that the start and end offsets are no longer a table.
   */
  public function testNoOffsetTable(): void {
    $this->ask('When are refunds paid?');
    $session = $this->assertSession();
    $session->elementExists('css', self::RUN . ' [data-aie-eqa-passage] mark');
    $session->elementNotExists('css', '#extractive-qa-results table');
  }

  /**
   * Tests that the code example escapes the question and the passage.
   */
  public function testCodeExample(): void {
    $question = 'When are refunds paid? It\'s "urgent" \\o/';
    $this->ask($question);
    $code = $this->codeFromElement($this->assertSession()->elementExists('css', self::RUN . ' .aie-code__pre'));
    $this->assertValidCodeExample($code, [
      'provider' => ExtractiveQuestionAnsweringInterface::class,
      'output' => ExtractiveQuestionAnsweringOutput::class,
      'best' => ExtractiveQuestionAnsweringItem::class,
      'a' => ExtractiveQuestionAnsweringItem::class,
      'b' => ExtractiveQuestionAnsweringItem::class,
    ]);
    $this->assertStringContainsString("->createInstance('ai_api_explorer_test_extractive_qa');", $code);
    $this->assertStringContainsString('$passage = \'Orders ship the same day. Returns are free within 30 days of \\\'delivery\\\'. Refunds are <em>paid</em> within five days.\';', $code);
    $this->assertStringContainsString('$input = new ExtractiveQuestionAnsweringInput(\'When are refunds paid? It\\\'s "urgent" \\\\o/\', $passage);', $code);
    $this->assertStringContainsString("extractiveQuestionAnswering(\$input, 'sentences', ['my_module']);", $code);
    $this->assertStringContainsString('$best = $answers[0] ?? NULL;', $code);
    $this->assertStringContainsString('$found = $best?->getAnswer();', $code);
  }

  /**
   * Tests that the code example finds the answer whatever the offsets are.
   *
   * The offsets of an answer are optional, and the ai_test provider counts
   * them in bytes, so the example must not cut the answer out with them.
   */
  public function testCodeExampleRuns(): void {
    // No offsets at all.
    $this->ask('no offsets');
    $this->assertSame('Orders ship the same day.', $this->runExample()['found']);

    // Offsets in bytes, in a passage with multibyte characters.
    $this->ask('What opens?', 'Café ☕ opens at 8.', 'echoai__gpt-test');
    $this->assertSame('☕ opens ', $this->runExample()['found']);

    // Offsets in characters, with the best answer at the end of the passage
    // and the provider returning it last.
    $this->ask('When are refunds paid?');
    $variables = $this->runExample();
    $this->assertSame('Refunds are <em>paid</em> within five days.', $variables['found']);
    $this->assertSame(self::PASSAGE, $variables['passage']);

    // No answer.
    $this->ask('empty');
    $this->assertNull($this->runExample()['found']);
  }

  /**
   * Runs the code example of the newest run.
   *
   * @return array
   *   The variables the example defines, keyed by name.
   */
  private function runExample(): array {
    $code = $this->codeFromElement($this->assertSession()->elementExists('css', self::RUN . ' .aie-code__pre'));
    $file = $this->tempFilesDirectory . '/example-' . $this->randomMachineName() . '.php';
    file_put_contents($file, "<?php\n" . $code . "\nreturn get_defined_vars();\n");
    return (static fn (): array => include $file)();
  }

  /**
   * Tests that markup that runs script shows as text, not as markup.
   */
  public function testMarkupShowsAsText(): void {
    $passage = 'One <script>alert(1)</script> here. Two <img src=x onerror=alert(1)> here. Three "><svg onload=alert(1)> javascript:alert(1) here.';
    $this->ask(self::xssText('Which one is here'), $passage);
    $session = $this->assertSession();
    $this->assertXssShownAsText(self::RUN . ' .aie-run__title');
    $this->assertXssShownAsText(self::RUN . ' [data-aie-eqa-passage]');
    $this->assertXssShownAsText(self::RUN . ' .aie-extractive_question_answering__candidates');
    $session->elementExists('css', self::RUN . ' [data-aie-eqa-passage] mark');
    $this->assertNoXss();
  }

  /**
   * Tests offsets in characters, with multibyte characters and CR LF.
   */
  public function testMultibyteOffsets(): void {
    // cspell:ignore Combien coûte crème brûlée fermons
    $passage = "Café ☕ opens at 8.\r\nLe crème brûlée coûte 5 € 😀. Nous fermons à 22 h.";
    $best = 'Le crème brûlée coûte 5 € 😀.';
    $this->ask('Combien coûte la crème brûlée ?', $passage);
    $session = $this->assertSession();
    $session->elementTextEquals('css', self::RUN . ' [data-aie-eqa-passage] mark', $best);
    $session->elementTextEquals('css', self::RUN . ' .aie-extractive_question_answering__best', $best);
    // The range counts the submitted passage; the script counts what the
    // browser shows, where CR LF is one line break.
    $start = mb_strpos($passage, $best);
    $this->assertSame(20, $start);
    $session->elementTextEquals('css', self::RUN . ' [data-aie-eqa-range]', sprintf('Characters %d–%d of the passage', $start, $start + mb_strlen($best)));
    $pressed = $session->elementExists('css', self::RUN . ' [data-aie-eqa-pick][aria-pressed="true"]');
    $this->assertSame('19', $pressed->getAttribute('data-start'));
    $this->assertSame((string) (19 + mb_strlen($best)), $pressed->getAttribute('data-end'));
  }

  /**
   * Tests byte offsets and a single answer from the ai_test provider.
   */
  public function testEchoProvider(): void {
    // EchoAI answers with ten bytes after the first space, measured in
    // bytes. The explorer still highlights the right characters.
    $this->ask('What opens?', 'Café ☕ opens at 8.', 'echoai__gpt-test');
    $session = $this->assertSession();
    $session->elementTextEquals('css', self::RUN . ' [data-aie-eqa-passage] mark', '☕ opens');
    $session->elementTextEquals('css', self::RUN . ' [data-aie-eqa-range]', 'Characters 5–13 of the passage');
    $session->elementTextEquals('css', self::RUN . ' .aie-extractive_question_answering__score', 'Score 0.85');
    // One answer needs no list to pick from.
    $session->elementNotExists('css', self::RUN . ' [data-aie-eqa-pick]');
  }

  /**
   * Tests answers without offsets, which are looked up in the passage.
   */
  public function testAnswerWithoutOffsets(): void {
    $this->ask('no offsets');
    $session = $this->assertSession();
    $session->elementTextEquals('css', self::RUN . ' [data-aie-eqa-passage] mark', 'Orders ship the same day.');
    $session->elementTextEquals('css', self::RUN . ' [data-aie-eqa-range]', 'Characters 0–25 of the passage');
    $start = mb_strpos(self::PASSAGE, 'Refunds');
    $session->elementAttributeContains('css', self::RUN . ' [data-aie-eqa-pick]:nth-child(3)', 'data-start', (string) $start);
  }

  /**
   * Tests a run where the model finds no answer.
   */
  public function testNoAnswer(): void {
    $this->ask('empty');
    $session = $this->assertSession();
    $session->elementNotExists('css', '#extractive-qa-results .aie-run--error');
    $session->elementTextContains('css', self::RUN . ' .aie-notice', 'No answer found');
    $session->elementTextEquals('css', self::RUN . ' [data-aie-eqa-passage]', self::PASSAGE);
    $session->elementNotExists('css', self::RUN . ' mark');
    $session->elementExists('css', self::RUN . ' .aie-code__pre');
  }

  /**
   * Tests that a failed request is kept as a run with Retry.
   */
  public function testFailedRun(): void {
    $this->ask('fail');
    $session = $this->assertSession();
    $session->elementTextContains('css', '#extractive-qa-results .aie-run--error', 'The test reader failed.');
    $session->elementExists('css', '#extractive-qa-results .aie-run--error button[data-aie-rerun]');
  }

  /**
   * Tests that a question longer than a run label still runs.
   */
  public function testLongQuestion(): void {
    $question = str_repeat('When are refunds paid? ', 15);
    $this->ask($question);
    $this->assertSession()->elementTextEquals('css', self::RUN . ' .aie-run__title', trim($question));
    $this->assertSession()->elementNotExists('css', '#extractive-qa-results .aie-run--error');
  }

  /**
   * Tests that editing a run restores its input.
   */
  public function testEditRun(): void {
    $this->ask('When are refunds paid?');
    $edit = $this->getSession()->getPage()->find('css', self::RUN . ' a[aria-label="Edit and run again"]');
    $this->drupalGet($this->getAbsoluteUrl($edit->getAttribute('href')));
    $session = $this->assertSession();
    $session->fieldValueEquals('question', 'When are refunds paid?');
    $session->fieldValueEquals('context', self::PASSAGE);
    $session->fieldValueEquals('provider[provider_model]', self::READER);
  }

  /**
   * Tests that a question exports as JSON and imports again.
   */
  public function testExportAndImport(): void {
    $this->assertImportOffered(self::PATH);

    $this->ask('When are refunds paid?');
    $export = $this->exportedRun(self::RUN);
    $this->assertSame('ai_api_explorer_extractive_question_answering', $export['format']);
    $this->assertSame(1, $export['version']);
    $this->assertSame('When are refunds paid?', $export['input']['question']);
    $this->assertSame(self::PASSAGE, $export['input']['context']);
    $this->assertArrayNotHasKey('provider', $export['input']);
    $this->assertNotEmpty($export['settings']['provider']);

    $this->drupalGet(self::PATH);
    $this->importExport($export);
    $session = $this->assertSession();
    $session->pageTextContains('Imported the run from the file.');
    $session->fieldValueEquals('question', 'When are refunds paid?');
    $session->fieldValueEquals('context', self::PASSAGE);
    $session->fieldValueEquals('provider[provider_model]', self::READER);

    $this->assertBadImportsRejected(self::PATH, 'ai_api_explorer_extractive_question_answering');
  }

}
