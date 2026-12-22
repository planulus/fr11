<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_api_explorer\Functional\Explorer;

use Drupal\Core\Archiver\ArchiveTar;
use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\ai_api_explorer\Traits\CodeExampleAssertionsTrait;
use Drupal\ai_api_explorer\ExplorerRunArchive;
use Drupal\ai\OperationType\Decision\DecisionInterface;
use Drupal\ai\OperationType\Decision\DecisionResponse;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the Decision explorer.
 */
#[Group('ai_api_explorer')]
#[RunTestsInSeparateProcesses]
final class DecisionExplorerTest extends BrowserTestBase {

  use CodeExampleAssertionsTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['ai', 'ai_api_explorer', 'ai_api_explorer_test'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'default_admin';

  /**
   * The explorer path.
   */
  private const PATH = 'admin/config/ai/explorers/decision_generator';

  /**
   * The newest run card.
   */
  private const RUN = '#decision-results .aie-run:first-child';

  /**
   * The model that declares every feature and reads images.
   */
  private const JUDGE = 'ai_api_explorer_test_decision__judge';

  /**
   * The model that answers one yes / no question and reads no images.
   */
  private const BASIC = 'ai_api_explorer_test_decision__basic';

  /**
   * An example state with named fields.
   */
  private const STATE = [
    'ticket' => [
      'subject' => 'Charged twice',
      'message' => "I was billed twice for my order this month. I'm losing patience, please fix this today.",
    ],
  ];

  /**
   * Example questions: one of each type.
   */
  private const QUESTIONS = [
    'refund_requested' => [
      'type' => 'noul',
      'instructions' => 'Is the customer asking for money back in `ticket.message`?',
    ],
    'team' => [
      'type' => 'choice',
      'instructions' => 'Which team should handle `ticket`?',
      'criteria' => [
        'billing' => 'Charges, invoices, refunds or subscriptions',
        'technical' => 'Bugs, errors or integration problems',
        'sales' => 'Pricing, plans or account questions',
      ],
    ],
    'frustration' => [
      'type' => 'score',
      'instructions' => 'How frustrated does the customer appear in `ticket.message`?',
      'criteria' => [
        'Calm and matter-of-fact',
        'Frustrated but civil',
        'Very angry or threatening to leave',
      ],
    ],
  ];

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
   * Asks the questions, with the example state and questions by default.
   *
   * @param array $edit
   *   Form values that differ from the examples.
   */
  private function ask(array $edit = []): void {
    $this->drupalGet(self::PATH);
    $this->submitForm($edit + $this->example(), 'Ask');
  }

  /**
   * Returns the form values of the example state and questions.
   */
  private function example(): array {
    return [
      'state' => json_encode(self::STATE),
      'questions' => json_encode(self::QUESTIONS),
      'provider[provider_model]' => self::JUDGE,
    ];
  }

  /**
   * Returns the requests the test provider got.
   */
  private function requests(): array {
    $this->container->get('state')->resetCache();
    return $this->container->get('state')->get('ai_api_explorer_test.decision_requests', []);
  }

  /**
   * Returns the texts of the elements matching a selector in the newest run.
   *
   * @return string[]
   *   The texts.
   */
  private function texts(string $selector): array {
    return array_map(fn ($element) => trim($element->getText()), $this->getSession()->getPage()->findAll('css', self::RUN . ' ' . $selector));
  }

  /**
   * Tests the form and a run with one question of each type.
   */
  public function testAsk(): void {
    $this->drupalGet(self::PATH);
    $session = $this->assertSession();
    $session->elementTextContains('css', '.aie-intro__text', 'Your code decides what to do with the probabilities.');
    // A new explorer starts empty. The textareas are the values; the script
    // adds the text, fields and JSON views and the question cards.
    $session->fieldValueEquals('state', '');
    $session->fieldValueEquals('questions', '');
    $session->elementAttributeContains('css', 'textarea[name="state"]', 'placeholder', 'Paste the text to judge');
    foreach (['text' => 'Text', 'fields' => 'Fields', 'json' => 'JSON'] as $view => $label) {
      $session->elementTextEquals('css', '[data-aie-view-switch="decision-state"] [data-aie-view="' . $view . '"]', $label);
    }
    $session->elementTextEquals('css', '[data-aie-decision-count]', '0');
    $session->buttonExists('Ask');
    $session->elementExists('css', 'fieldset.aie-file input[name="image_reference[choice]"][value="upload"]');
    $session->elementExists('css', 'fieldset.aie-file input[name="image_target[choice]"][value="upload"]');
    $session->responseContains('js/explorers/decision.js');
    // Without questions yet, every decision model is listed; the list
    // narrows to what the questions need once there are some.
    $session->optionExists('provider[provider_model]', self::JUDGE);
    $session->optionExists('provider[provider_model]', self::BASIC);

    $this->submitForm($this->example(), 'Ask');
    $session->elementTextEquals('css', self::RUN . ' .aie-badge', '3 questions');
    // The run label stays the one the page started with, so Drupal still
    // finds the button the script relabels.
    $session->buttonExists('Ask');
    $session->elementTextContains('css', self::RUN . ' .aie-run__title', 'ticket.subject: Charged twice · ticket.message: I was billed twice');
    $session->elementTextContains('css', self::RUN . ' .aie-run__meta', 'Test judge · judge');
    $session->elementTextContains('css', self::RUN . ' .aie-run__meta', '120 in · 9 out');
    $this->assertSame(['refund_requested', 'team', 'frustration'], $this->texts('.aie-decision__answer .aie-decision__qid'));
    $this->assertSame(['Yes / No', 'Choice', 'Score'], $this->texts('.aie-decision__answer .aie-decision__type'));
    // Backtick references in the questions show as chips.
    $this->assertSame(['ticket.message', 'ticket', 'ticket.message'], $this->texts('.aie-decision__question .aie-decision__ref'));

    // Yes / no: the split and a threshold to try.
    $this->assertSame(['Yes', 'technical', '1.17'], $this->texts('.aie-decision__verdict-main'));
    $this->assertSame([
      '78% likely',
      'Bugs, errors or integration problems',
      'of 2 · most likely “Frustrated but civil”',
    ], $this->texts('.aie-decision__verdict-sub'));
    $session->elementAttributeContains('css', self::RUN . ' .aie-decision__split', 'aria-label', 'Yes 0.78, No 0.22');
    $session->elementAttributeContains('css', self::RUN . ' .aie-decision__split-yes', 'style', 'width: 78%');
    $session->elementAttributeContains('css', self::RUN . ' [data-aie-decision-threshold]', 'data-aie-decision-threshold', '0.78');
    $session->elementTextContains('css', self::RUN . ' .aie-decision__threshold-text', 'would treat the answer as yes');

    // Choice: options ranked best first, with their descriptions.
    $this->assertSame(['technical', 'billing', 'sales'], $this->texts('.aie-decision__hbar .aie-decision__key'));
    $this->assertSame(['0.70', '0.20', '0.10'], $this->texts('.aie-decision__hbar-value'));
    $session->elementTextContains('css', self::RUN . ' .aie-decision__hbar--top', 'Bugs, errors or integration problems');
    $session->elementTextContains('css', self::RUN . ' .aie-decision__confidence', 'Confidence 0.88');

    // Score: a column per level and the expected level.
    $this->assertSame(['0.06', '0.71', '0.23'], $this->texts('.aie-decision__col-value'));
    $session->elementExists('css', self::RUN . ' .aie-decision__col--top .aie-decision__col-bar[style="height: 71%"]');
    $session->elementTextContains('css', self::RUN . ' .aie-decision__col-labels', 'Very angry or threatening to leave');
    $session->elementTextContains('css', self::RUN . ' .aie-decision__expected-text', 'Expected level 1.17');

    // The JSON view shows what DecisionResponse::toArray() returns.
    $json = json_decode($this->codeFromElement($session->elementExists('css', self::RUN . ' [data-aie-view-pane="decision-result:json"] pre')), TRUE);
    $this->assertSame('judge', $json['model']);
    $this->assertSame(['input' => 120, 'output' => 9, 'total' => 129], $json['usage']);
    $this->assertSame(['type' => 'noul', 'noul' => 0.78], $json['answers']['refund_requested']);
    $this->assertSame('technical', $json['answers']['team']['choice']);

    $code = $this->codeFromElement($session->elementExists('css', self::RUN . ' [data-aie-run-code] .aie-code__pre'));
    $this->assertValidCodeExample($code, [
      'provider' => DecisionInterface::class,
      'response' => DecisionResponse::class,
    ]);
    $this->assertStringContainsString("'message' => 'I was billed twice for my order this month. I\\'m losing patience, please fix this today.',", $code);
    $this->assertStringContainsString("->createInstance('ai_api_explorer_test_decision');", $code);
    $this->assertStringContainsString('$input = new DecisionInput($state, $questions);', $code);
    $this->assertStringContainsString("\$response = \$provider->decision(\$input, 'judge', ['my_module'])->getNormalized();", $code);
    $this->assertStringContainsString("\$refund_requested = \$response->getNoul('refund_requested')->getProbability() >= 0.5;", $code);
    $this->assertStringContainsString("\$team = \$response->getChoice('team')->getChoice();", $code);
    $this->assertStringContainsString("\$frustration = \$response->getScore('frustration')->getScore();", $code);

    $requests = $this->requests();
    $this->assertCount(1, $requests);
    $this->assertSame(['ai_api_explorer'], $requests[0]['tags']);
    $this->assertSame('Charged twice', $requests[0]['state']['ticket']['subject']);
    $this->assertArrayNotHasKey('files', $requests[0]);
  }

  /**
   * Tests plain text state, a tie and a provider without token usage.
   */
  public function testPlainTextAndTie(): void {
    $this->drupalGet(self::PATH);
    $this->submitForm([
      'state' => 'A quiet ticket',
      'questions' => json_encode(['close' => ['type' => 'noul', 'instructions' => 'Is it a tie?']]),
      'provider[provider_model]' => self::JUDGE,
    ], 'Ask');
    $session = $this->assertSession();
    $session->elementTextEquals('css', self::RUN . ' .aie-badge', '1 question');
    $session->elementTextEquals('css', self::RUN . ' .aie-run__title', 'A quiet ticket');
    $session->elementTextEquals('css', self::RUN . ' .aie-decision__verdict-main', 'Undecided');
    $session->elementTextEquals('css', self::RUN . ' .aie-decision__verdict-sub', '50 / 50 · counts as yes at 0.50');
    $session->elementTextContains('css', self::RUN . ' .aie-run__meta', 'Tokens not reported');
    $code = $this->codeFromElement($session->elementExists('css', self::RUN . ' [data-aie-run-code] .aie-code__pre'));
    $this->assertStringContainsString("\$state = 'A quiet ticket';", $code);
    $this->assertSame('A quiet ticket', $this->requests()[0]['state']);
  }

  /**
   * Tests that markup in the state, questions and IDs shows as text.
   */
  public function testMarkupIsEscaped(): void {
    $this->drupalGet(self::PATH);
    $this->submitForm([
      'state' => '<em>State</em>',
      'questions' => json_encode([
        '<b>id</b>' => [
          'type' => 'choice',
          'instructions' => 'Is <em>this</em> about `<i>x</i>`?',
          'criteria' => ['<s>a</s>' => '<u>A</u>', 'b' => NULL],
        ],
      ]),
      'provider[provider_model]' => self::JUDGE,
    ], 'Ask');
    $session = $this->assertSession();
    foreach (['em', 'i', 's', 'u'] as $tag) {
      $session->elementNotExists('css', self::RUN . ' .aie-run__body ' . $tag);
    }
    // Bold is only used for numbers.
    $this->assertNotContains('id', $this->texts('.aie-run__body b'));
    $session->elementNotExists('css', self::RUN . ' .aie-run__title em');
    $session->elementTextEquals('css', self::RUN . ' .aie-decision__qid', '<b>id</b>');
    $session->elementTextContains('css', self::RUN . ' .aie-decision__question', 'Is <em>this</em> about');
    $session->elementTextEquals('css', self::RUN . ' .aie-decision__question .aie-decision__ref', '<i>x</i>');
    $this->assertSame(['b', '<s>a</s>'], $this->texts('.aie-decision__hbar .aie-decision__key'));
    $code = $this->codeFromElement($session->elementExists('css', self::RUN . ' [data-aie-run-code] .aie-code__pre'));
    $this->assertValidCodeExample($code, ['provider' => DecisionInterface::class, 'response' => DecisionResponse::class]);
    $this->assertStringContainsString("\$b_id_b = \$response->getChoice('<b>id</b>')->getChoice();", $code);
  }

  /**
   * Tests question IDs that are no PHP variable names.
   */
  public function testCodeVariableNames(): void {
    $this->drupalGet(self::PATH);
    $this->submitForm([
      'state' => 'Text',
      'questions' => json_encode([
        "can't\\escape" => ['type' => 'noul', 'instructions' => 'One?'],
        '123' => ['type' => 'noul', 'instructions' => 'Two?'],
        'response' => ['type' => 'noul', 'instructions' => 'Three?'],
        'Response' => ['type' => 'noul', 'instructions' => 'Four?'],
      ]),
      'provider[provider_model]' => self::JUDGE,
    ], 'Ask');
    $code = $this->codeFromElement($this->assertSession()->elementExists('css', self::RUN . ' [data-aie-run-code] .aie-code__pre'));
    $this->assertValidCodeExample($code, ['provider' => DecisionInterface::class, 'response' => DecisionResponse::class]);
    $this->assertStringContainsString("\$can_t_escape = \$response->getNoul('can\\'t\\\\escape')", $code);
    $this->assertStringContainsString("\$answer_123 = \$response->getNoul('123')", $code);
    $this->assertStringContainsString("\$response_2 = \$response->getNoul('response')", $code);
    $this->assertStringContainsString("\$response_3 = \$response->getNoul('Response')", $code);
  }

  /**
   * Tests that invalid input is an error on the form, not a run.
   */
  public function testInvalidInput(): void {
    $session = $this->assertSession();
    $this->ask(['questions' => '{"q": ']);
    $session->pageTextContains('The questions are not valid: Syntax error');
    $session->elementNotExists('css', '#decision-results .aie-run');

    $this->ask(['questions' => '[{"type": "noul", "instructions": "Q"}]']);
    $session->pageTextContains('The questions are not valid: Use a JSON object keyed by question ID.');

    $this->ask(['questions' => '{"q": {"type": "maybe", "instructions": "Q"}}']);
    $session->pageTextContains('The questions are not valid: Question "q": Unknown question type "maybe".');

    $this->ask(['questions' => '{"q": {"type": "score", "instructions": "Q", "criteria": ["Only"]}}']);
    $session->pageTextContains('Score criteria must contain at least 2 levels, 1 given.');

    $this->ask(['state' => '{"ticket": ']);
    $session->pageTextContains('The state looks like JSON but is not valid: Syntax error');
    // One error for one mistake: the questions are fine.
    $session->pageTextNotContains('The request is not valid');
    $session->elementNotExists('css', '#decision-results .aie-run');
    $this->assertSame([], $this->requests());
  }

  /**
   * Tests that a model without the needed features is refused before a run.
   */
  public function testIncompatibleModel(): void {
    // Basic is listed once the questions are ones it can answer.
    $this->drupalGet(self::PATH);
    $this->submitForm([
      'state' => 'Text',
      'questions' => json_encode(['q' => ['type' => 'noul', 'instructions' => 'Q']]),
      'provider[provider_model]' => self::JUDGE,
    ], 'Ask');
    $this->submitForm(['provider[provider_model]' => self::BASIC], 'Ask');
    $this->assertCount(2, $this->requests());

    $this->submitForm([
      'questions' => json_encode([
        'q' => ['type' => 'noul', 'instructions' => 'Q'],
        'pick' => ['type' => 'choice', 'instructions' => 'Pick', 'criteria' => ['a' => NULL, 'b' => NULL]],
      ]),
    ], 'Ask');
    $session = $this->assertSession();
    $session->pageTextContains('Test judge - basic does not support: Multiple Decision questions, Decision choice.');
    $session->elementsCount('css', '#decision-results .aie-run', 2);
    // The selection stays, marked, so it is clear what was refused.
    $session->optionExists('provider[provider_model]', 'Test judge - basic (incompatible)');
    $session->elementTextContains('css', '#decision-model .aie-decision__need--missing', 'Choice questions');
    $this->assertCount(2, $this->requests());
  }

  /**
   * Tests the model check below the model select.
   */
  public function testModelCheck(): void {
    $this->drupalGet(self::PATH);
    $this->submitForm($this->example(), 'Ask');
    $session = $this->assertSession();
    $this->assertSame(
      [
        'Yes / No questions: supported',
        'Choice questions: supported',
        'Score questions: supported',
        'Several questions: supported',
        'Named state fields: supported',
        'Choice descriptions: supported',
      ],
      array_map(fn ($need) => $need->getText(), $this->getSession()->getPage()->findAll('css', '#decision-model .aie-decision__need')),
    );
    $session->elementTextContains('css', '#decision-model .aie-decision__check', 'Up to 255 choice options, 10 score levels, 2 images. Not declared, so checked by the provider: questions per request.');
    $session->elementAttributeContains('css', '#decision-model [data-aie-decision-image-support]', 'data-aie-decision-image-support', '1');

    // A request over a known limit is flagged before it is sent.
    $options = [];
    foreach (range(1, 256) as $number) {
      $options['option_' . $number] = NULL;
    }
    $this->submitForm([
      'questions' => json_encode(['pick' => ['type' => 'choice', 'instructions' => 'Pick one', 'criteria' => $options]]),
    ], 'Ask');
    $session->elementTextContains('css', '#decision-model .aie-decision__hint--warning', 'supplied 256 choice options; the maximum is 255.');
    $session->elementTextContains('css', self::RUN . ' .aie-run-error', 'supplied 256 choice options; the maximum is 255.');
    $this->assertCount(1, $this->requests());

    $this->submitForm([
      'state' => 'Text',
      'questions' => json_encode(['q' => ['type' => 'noul', 'instructions' => 'Q']]),
    ], 'Ask');
    $this->submitForm(['provider[provider_model]' => self::BASIC], 'Ask');
    $session->elementTextContains('css', '#decision-model .aie-decision__check', 'Up to 1 question per request. Images: not supported.');
    $session->elementAttributeContains('css', '#decision-model [data-aie-decision-image-support]', 'data-aie-decision-image-support', '0');
    $session->elementAttributeContains('css', '#decision-model [data-aie-decision-image-support]', 'data-aie-decision-images-off', 'basic does not read images, so these are off for this model.');
  }

  /**
   * Tests a failed run: the error stays with its run, with Retry.
   */
  public function testFailedRun(): void {
    $this->ask(['state' => 'Please fail']);
    $session = $this->assertSession();
    $session->elementTextContains('css', self::RUN . '.aie-run--error', 'The test judge failed.');
    $session->elementExists('css', self::RUN . ' [data-aie-rerun]');
    $session->elementNotExists('css', self::RUN . ' [data-aie-run-code]');
  }

  /**
   * Tests images, in order, with a model that reads them.
   */
  public function testImages(): void {
    $this->drupalGet(self::PATH);
    $fixtures = $this->root . '/core/tests/fixtures/files/';
    $this->submitForm([
      'state' => 'A listing',
      'questions' => json_encode([
        'same' => ['type' => 'noul', 'instructions' => 'Does the second photo show the item in the first?'],
      ]),
      'image_reference[choice]' => 'upload',
      'files[image_reference_upload]' => $fixtures . 'image-test.png',
      'image_target[choice]' => 'upload',
      'files[image_target_upload]' => $fixtures . 'image-test.gif',
      'provider[provider_model]' => self::JUDGE,
    ], 'Ask');
    $session = $this->assertSession();
    $files = $this->requests()[0]['files'];
    $this->assertSame(['image/png', 'image/gif'], array_column($files, 'mime_type'));
    $this->assertMatchesRegularExpression('/^image-test.*\.png$/', $files[0]['filename']);
    $this->assertSame(['Reference', 'Target'], $this->texts('.aie-decision__run-images figcaption'));
    $code = $this->codeFromElement($session->elementExists('css', self::RUN . ' [data-aie-run-code] .aie-code__pre'));
    $this->assertValidCodeExample($code, ['provider' => DecisionInterface::class, 'response' => DecisionResponse::class]);
    $this->assertStringContainsString('use Drupal\ai\OperationType\GenericType\ImageFile;', $code);
    $this->assertStringContainsString('$reference = new ImageFile(file_get_contents(', $code);
    $this->assertStringContainsString("'image/gif'", $code);
    $this->assertStringContainsString('$input = new DecisionInput($state, $questions, [$reference, $target]);', $code);

    // Editing the run picks the same images again.
    $edit = $this->getSession()->getPage()->find('css', self::RUN . ' a[aria-label="Edit and run again"]');
    $this->drupalGet($this->getAbsoluteUrl($edit->getAttribute('href')));
    $this->assertNotEmpty($this->getSession()->getPage()->find('css', 'input[name="image_reference[choice]"][value^="recent:"]:checked'));
    $this->assertNotEmpty($this->getSession()->getPage()->find('css', 'input[name="image_target[choice]"][value^="recent:"]:checked'));

    // Picked images count before asking: models that read no images are
    // not offered, and the check says images are needed.
    $session->optionNotExists('provider[provider_model]', self::BASIC);
    $session->elementTextContains('css', '.aie-decision__needs', 'Images');
    // A failed run keeps its images, so editing it picks them again. The
    // edited run had one question, so the button says so.
    $this->submitForm(['state' => 'Please fail'], 'Ask 1 question');
    $session->elementTextContains('css', self::RUN . '.aie-run--error', 'The test judge failed.');
    $edit = $this->getSession()->getPage()->find('css', self::RUN . ' a[aria-label="Edit and run again"]');
    $this->drupalGet($this->getAbsoluteUrl($edit->getAttribute('href')));
    $this->assertNotEmpty($this->getSession()->getPage()->find('css', 'input[name="image_target[choice]"][value^="recent:"]:checked'));
  }

  /**
   * Tests that Export on a run asked with images exports it, and only that.
   *
   * Export is a submit button on the run card. When the form does not know
   * which button was pressed, it takes the first one, which is Ask, and the
   * question is sent to the provider again instead of being exported.
   */
  public function testExportAfterAskWithImages(): void {
    $this->drupalGet(self::PATH);
    $fixtures = $this->root . '/core/tests/fixtures/files/';
    $this->submitForm([
      'state' => 'A listing',
      'questions' => json_encode([
        'same' => ['type' => 'noul', 'instructions' => 'Does the second photo show the item in the first?'],
      ]),
      'image_reference[choice]' => 'upload',
      'files[image_reference_upload]' => $fixtures . 'image-test.png',
      'image_target[choice]' => 'upload',
      'files[image_target_upload]' => $fixtures . 'image-test.gif',
      'provider[provider_model]' => self::JUDGE,
    ], 'Ask');
    $this->assertCount(1, $this->requests(), 'Ask sent the question once.');

    $this->submitForm([], 'Export');
    $disposition = (string) $this->getSession()->getResponseHeader('Content-Disposition');
    $this->assertStringContainsString('attachment;', $disposition, 'Export answered with a download.');
    $this->assertStringContainsString('.tar.gz', $disposition);
    $this->assertCount(1, $this->requests(), 'Export did not send the question again.');

    // Each image is in the archive once, as an input. The images are keyed
    // by slot in the run input, which archiveFileKeys() names, so they are
    // not written a second time as output files.
    $path = \Drupal::service('file_system')->getTempDirectory() . '/' . $this->randomMachineName() . '.tar.gz';
    file_put_contents($path, $this->getSession()->getPage()->getContent());
    $names = array_column((new ArchiveTar($path, 'gz'))->listContent(), 'filename');
    sort($names);
    $this->assertSame([
      ExplorerRunArchive::INPUT_DIRECTORY . '0-image-test.png',
      ExplorerRunArchive::INPUT_DIRECTORY . '1-image-test.gif',
      ExplorerRunArchive::RUN_FILE,
    ], $names);
  }

  /**
   * Tests that Export from a form the page did not update is not Ask.
   *
   * When the form a request names has no button by the posted name, the form
   * API takes its first button, which is Ask, and sends the question again.
   * That happens when Export is pressed on a card the cached form does not
   * hold yet, as when the page missed the new form build ID after Ask. The
   * export is then refused instead, and nothing is sent.
   */
  public function testExportFromAnOutdatedFormIsNotAsked(): void {
    $this->config('ai_api_explorer.settings')->set('history.enabled', FALSE)->save();
    $this->drupalGet(self::PATH);
    $page = $this->getSession()->getPage();
    $outdated = (string) $page->find('css', 'input[name="form_build_id"]')->getValue();
    $fixtures = $this->root . '/core/tests/fixtures/files/';
    $this->submitForm([
      'state' => 'A listing',
      'questions' => json_encode([
        'same' => ['type' => 'noul', 'instructions' => 'Does the second photo show the item in the first?'],
      ]),
      'image_reference[choice]' => 'upload',
      'files[image_reference_upload]' => $fixtures . 'image-test.png',
      'image_target[choice]' => 'upload',
      'files[image_target_upload]' => $fixtures . 'image-test.gif',
      'provider[provider_model]' => self::JUDGE,
    ], 'Ask');
    $this->assertCount(1, $this->requests(), 'Ask sent the question once.');

    $page->find('css', 'input[name="form_build_id"]')->setValue($outdated);
    $this->submitForm([], 'Export');
    $this->assertCount(1, $this->requests(), 'Export did not send the question again.');
    // Without run history the outdated form does not hold the run.
    $this->assertSession()->pageTextContains('That run is not there any more.');
  }

  /**
   * Tests exporting a run and importing it again.
   */
  public function testExportAndImport(): void {
    $this->ask();
    $session = $this->assertSession();
    $export = json_decode($session->elementExists('css', self::RUN . ' [data-aie-export]')->getAttribute('data-aie-export'), TRUE);
    $this->assertSame('ai_api_explorer_decision', $export['format']);
    $this->assertSame(1, $export['version']);
    $this->assertSame(self::STATE, $export['input']['state']);
    $this->assertSame(['refund_requested', 'team', 'frustration'], array_keys($export['input']['questions']));
    $this->assertSame('judge', $export['settings']['provider']['model']);
    $this->assertSame(0.78, $export['response']['answers']['refund_requested']['noul']);
    $this->assertArrayNotHasKey('files', $export['input']);
    // The page can export the form too, built by the script.
    $session->elementExists('css', '[data-aie-decision-export-form="ai_api_explorer_decision"]');

    // Importing it fills the form, the model included.
    $this->drupalGet(self::PATH);
    $this->submitForm(['decision_import' => json_encode($export)], 'Import');
    $session->pageTextContains('Imported the state and 3 questions.');
    $this->assertSame(self::STATE, json_decode($session->fieldExists('state')->getValue(), TRUE));
    $this->assertSame(['refund_requested', 'team', 'frustration'], array_keys(json_decode($session->fieldExists('questions')->getValue(), TRUE)));
    $session->fieldValueEquals('provider[provider_model]', self::JUDGE);
    $this->submitForm([], 'Ask 3 questions');
    $session->elementTextEquals('css', self::RUN . ' .aie-badge', '3 questions');
    $this->assertCount(2, $this->requests());

    // A bare DecisionInput::toArray() works too, here without the model.
    $this->drupalGet(self::PATH);
    $this->submitForm([
      'decision_import' => json_encode([
        'state' => 'Plain text',
        'questions' => ['q' => ['type' => 'noul', 'instructions' => 'Is it?']],
      ]),
    ], 'Import');
    $session->fieldValueEquals('state', 'Plain text');
    $session->buttonExists('Ask 1 question');

    // Broken files are refused with the reason, and change nothing.
    foreach ([
      '{"state": ' => 'The JSON is not valid: Syntax error',
      '{"format": "ai_api_explorer_chat", "messages": []}' => 'This file is not a decision: its format is "ai_api_explorer_chat".',
      '{"questions": {}}' => 'The JSON has no state.',
      '{"state": "x", "questions": {"q": {"type": "maybe"}}}' => 'The questions are not valid',
      '{"state": "x", "questions": "q"}' => 'The questions are not valid',
    ] as $json => $error) {
      $this->drupalGet(self::PATH);
      $this->submitForm(['decision_import' => $json], 'Import');
      $session->pageTextContains($error);
      $session->fieldValueEquals('state', '');
    }
  }

  /**
   * Tests that question IDs that are numbers stay IDs in import and export.
   */
  public function testNumericQuestionIds(): void {
    $session = $this->assertSession();
    // The second is what json_encode() makes of DecisionInput::toArray().
    foreach ([
      '{"state":"Hello","questions":{"0":{"type":"noul","instructions":"Is this a greeting?"}}}',
      '{"state":"Hello","questions":[{"type":"noul","instructions":"Is this a greeting?"}]}',
    ] as $json) {
      $this->drupalGet(self::PATH);
      $this->submitForm(['decision_import' => $json], 'Import');
      $session->pageTextContains('Imported the state and 1 question.');
      // The form takes a JSON object keyed by ID, not a list.
      $this->assertStringStartsWith('{', $session->fieldExists('questions')->getValue());
      $this->assertSame([0], array_keys(json_decode($session->fieldExists('questions')->getValue(), TRUE)));
    }
    $this->submitForm(['provider[provider_model]' => self::JUDGE], 'Ask 1 question');
    $this->assertSame(['0'], $this->texts('.aie-decision__qid'));

    // The export of the run keeps the object, and imports again.
    $export = $session->elementExists('css', self::RUN . ' [data-aie-export]')->getAttribute('data-aie-export');
    $this->assertStringContainsString('"questions":{"0":{"type":"noul"', $export);
    $this->drupalGet(self::PATH);
    $this->submitForm(['decision_import' => $export], 'Import');
    $session->pageTextContains('Imported the state and 1 question.');
    $session->buttonExists('Ask 1 question');
  }

  /**
   * Tests images in an import: real images only, with safe names.
   */
  public function testImportImages(): void {
    $png = base64_encode((string) file_get_contents($this->root . '/core/tests/fixtures/files/image-test.png'));
    $this->drupalGet(self::PATH);
    $this->submitForm([
      'decision_import' => json_encode([
        'state' => 'Two photos',
        'questions' => ['same' => ['type' => 'noul', 'instructions' => 'Same item?']],
        'files' => [
          ['filename' => '../../photo one.php', 'mime_type' => 'image/png', 'base64' => 'data:image/png;base64,' . $png],
          ['filename' => 'evil.png', 'mime_type' => 'image/png', 'base64' => base64_encode('<?php echo "no";')],
        ],
      ]),
    ], 'Import');
    $session = $this->assertSession();
    $session->pageTextContains('Skipped evil.png: it is not a PNG, JPEG, GIF or WebP image of at most 10 MB.');
    $files = \Drupal::entityTypeManager()->getStorage('file')->loadMultiple();
    $this->assertCount(1, $files);
    $file = reset($files);
    // The name and extension come from the content, not the file.
    $this->assertSame('photo-one.png', $file->getFilename());
    $this->assertSame('image/png', $file->getMimeType());
    $this->assertNotEmpty($this->getSession()->getPage()->find('css', 'input[name="image_reference[choice]"][value="recent:' . $file->id() . '"]:checked'));

    // A name with nothing usable in it becomes the name of its slot.
    $this->drupalGet(self::PATH);
    $this->submitForm([
      'decision_import' => json_encode([
        'state' => 'A photo',
        'questions' => [],
        'files' => [['filename' => '---.png', 'mime_type' => 'image/png', 'base64' => $png]],
      ]),
    ], 'Import');
    $names = array_map(fn ($file) => $file->getFilename(), \Drupal::entityTypeManager()->getStorage('file')->loadMultiple());
    $this->assertSame(['photo-one.png', 'reference.png'], array_values($names));

    // Images listed by name only are named so they can be picked again.
    $this->drupalGet(self::PATH);
    $this->submitForm([
      'decision_import' => json_encode([
        'format' => 'ai_api_explorer_decision',
        'version' => 1,
        'input' => [
          'state' => 'A photo',
          'questions' => [],
          'files' => [['filename' => 'shelf.jpg', 'mime_type' => 'image/jpeg']],
        ],
      ]),
    ], 'Import');
    $session->pageTextContains('The file names these images without including them, so pick them again: shelf.jpg.');
    $session->pageTextContains('Imported the state.');
  }

  /**
   * Tests importing a decision from an archive, with its images.
   *
   * The JSON export lists images by name and can carry them as base64. The
   * archive carries them as files, and importImages() reads either.
   */
  public function testImportArchiveWithImages(): void {
    $fixture = $this->root . '/core/tests/fixtures/files/image-test.png';
    $png = (string) file_get_contents($fixture);
    $path = \Drupal::service('file_system')->getTempDirectory() . '/' . $this->randomMachineName() . '.tar.gz';
    $in_archive = ExplorerRunArchive::INPUT_DIRECTORY . '0-shelf.png';
    ExplorerRunArchive::write($path, [
      'format' => 'ai_api_explorer_decision',
      'version' => 1,
      'title' => 'A shelf',
      'input' => [
        'state' => 'One photo',
        'questions' => ['tidy' => ['type' => 'noul', 'instructions' => 'Is it tidy?']],
        'files' => [
          ['path' => $in_archive, 'filename' => 'shelf.png', 'mime_type' => 'image/png'],
        ],
      ],
    ], [$in_archive => $png]);

    $this->drupalGet(self::PATH);
    $this->submitForm(['files[decision_import_archive]' => $path], 'decision_import_archive_upload_button');
    $this->submitForm([], 'Import');

    $session = $this->assertSession();
    $session->pageTextContains('Imported the state and 1 question.');
    // The image came out of the archive, not out of a base64 blob, and the
    // picker shows it as the reference image.
    $files = array_filter(
      \Drupal::entityTypeManager()->getStorage('file')->loadMultiple(),
      static fn ($file): bool => str_ends_with((string) $file->getFilename(), '.png'),
    );
    $this->assertCount(1, $files);
    $file = reset($files);
    $this->assertSame('shelf.png', $file->getFilename());
    $this->assertSame($png, (string) file_get_contents($file->getFileUri()));
    $this->assertNotEmpty($this->getSession()->getPage()->find('css', 'input[name="image_reference[choice]"][value="recent:' . $file->id() . '"]:checked'));
    // The uploaded archive was only the carrier and is not kept.
    $this->assertSame([], array_filter(
      \Drupal::entityTypeManager()->getStorage('file')->loadMultiple(),
      static fn ($candidate): bool => str_ends_with((string) $candidate->getFilename(), '.tar.gz'),
    ));
  }

  /**
   * Tests that an image the archive cannot deliver fails the whole import.
   *
   * The reference image is valid and is saved first. The import used to
   * keep it, warn about the target and still say the state was imported.
   */
  public function testImportArchiveWithBrokenImageIsRefused(): void {
    $png = (string) file_get_contents($this->root . '/core/tests/fixtures/files/image-test.png');
    $reference = ExplorerRunArchive::INPUT_DIRECTORY . '0-shelf.png';
    $target = ExplorerRunArchive::INPUT_DIRECTORY . '1-box.png';
    $cases = [
      'The archive names "' . $target . '" but does not hold it.' => [$reference => $png],
      'The file "box.png" in the archive is not a PNG, JPEG, GIF or WebP image of at most 10 MB.' => [
        $reference => $png,
        $target => 'not an image',
      ],
    ];
    $storage = \Drupal::entityTypeManager()->getStorage('file');
    $session = $this->assertSession();
    foreach ($cases as $error => $files) {
      $path = \Drupal::service('file_system')->getTempDirectory() . '/' . $this->randomMachineName() . '.tar.gz';
      ExplorerRunArchive::write($path, [
        'format' => 'ai_api_explorer_decision',
        'version' => 1,
        'input' => [
          'state' => 'Two photos',
          'questions' => ['same' => ['type' => 'noul', 'instructions' => 'Same item?']],
          'files' => [
            ['path' => $reference, 'filename' => 'shelf.png', 'mime_type' => 'image/png'],
            ['path' => $target, 'filename' => 'box.png', 'mime_type' => 'image/png'],
          ],
        ],
      ], $files);

      $this->drupalGet(self::PATH);
      $this->submitForm(['files[decision_import_archive]' => $path], 'decision_import_archive_upload_button');
      $this->submitForm([], 'Import');

      $session->pageTextContains($error);
      $session->pageTextNotContains('Imported the state');
      $session->fieldValueNotEquals('state', 'Two photos');
      // Neither the saved reference image nor the archive is kept.
      $storage->resetCache();
      $this->assertSame([], $storage->loadMultiple(), 'The import left no file behind.');
    }
  }

  /**
   * Tests that an archive for another explorer is refused.
   */
  public function testImportArchiveForAnotherExplorerIsRefused(): void {
    $path = \Drupal::service('file_system')->getTempDirectory() . '/' . $this->randomMachineName() . '.tar.gz';
    ExplorerRunArchive::write($path, [
      'format' => 'ai_api_explorer_chat',
      'version' => 1,
      'input' => ['messages' => ['hello']],
    ], []);

    $this->drupalGet(self::PATH);
    $this->submitForm(['files[decision_import_archive]' => $path], 'decision_import_archive_upload_button');
    $this->submitForm([], 'Import');

    $this->assertSession()->pageTextContains('This file is for another explorer: its format is "ai_api_explorer_chat".');
  }

  /**
   * Tests that editing a run restores its input.
   */
  public function testEditRun(): void {
    $questions = ['tone' => ['type' => 'score', 'instructions' => 'How calm?', 'criteria' => ['Calm', 'Tense']]];
    $this->drupalGet(self::PATH);
    $this->submitForm([
      'state' => json_encode(['note' => ['text' => 'Hi', 'stars' => 4]]),
      'questions' => json_encode($questions),
      'provider[provider_model]' => self::JUDGE,
    ], 'Ask');
    $edit = $this->getSession()->getPage()->find('css', self::RUN . ' a[aria-label="Edit and run again"]');
    $this->drupalGet($this->getAbsoluteUrl($edit->getAttribute('href')));
    $session = $this->assertSession();
    $this->assertSame(['note' => ['text' => 'Hi', 'stars' => 4]], json_decode($session->fieldExists('state')->getValue(), TRUE));
    $this->assertSame($questions, json_decode($session->fieldExists('questions')->getValue(), TRUE));
    $session->fieldValueEquals('provider[provider_model]', self::JUDGE);
    $session->buttonExists('Ask 1 question');
  }

}
