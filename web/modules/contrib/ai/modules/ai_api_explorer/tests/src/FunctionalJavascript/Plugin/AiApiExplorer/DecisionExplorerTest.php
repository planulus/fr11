<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_api_explorer\FunctionalJavascript\Plugin\AiApiExplorer;

use Drupal\Tests\ai\FunctionalJavascriptTests\BaseClassFunctionalJavascriptTests;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the question cards and state fields of the Decision explorer.
 *
 * @group 3586779
 */
#[Group('ai_api_explorer')]
#[Group('3586779')]
#[RunTestsInSeparateProcesses]
final class DecisionExplorerTest extends BaseClassFunctionalJavascriptTests {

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
   * The explorer path.
   */
  private const PATH = 'admin/config/ai/explorers/decision_generator';

  /**
   * The model that declares every feature.
   */
  private const JUDGE = 'ai_api_explorer_test_decision__judge';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->drupalLogin($this->drupalCreateUser(['access ai prompt']));
  }

  /**
   * Returns the requests the test provider got.
   */
  private function requests(): array {
    $this->container->get('state')->resetCache();
    return $this->container->get('state')->get('ai_api_explorer_test.decision_requests', []);
  }

  /**
   * Returns the decoded JSON of a textarea, also while it is hidden.
   */
  private function json(string $name): mixed {
    return json_decode((string) $this->getSession()->evaluateScript("document.querySelector('textarea[name=\"$name\"]').value"), TRUE);
  }

  /**
   * Waits until the model check has followed the questions.
   *
   * The script asks for it a moment after the questions change, and a run
   * pressed meanwhile is held back until it is done.
   */
  private function settle(): void {
    $this->getSession()->wait(700);
    $this->assertJsCondition('window.jQuery.active === 0 && !document.querySelector("[data-aie-held]")');
  }

  /**
   * Picks the model and waits for its check.
   */
  private function pickModel(): void {
    $this->settle();
    $this->getSession()->getPage()->selectFieldOption('provider[provider_model]', self::JUDGE);
    $this->assertNotNull($this->assertSession()->waitForElement('css', '.aie-decision__check'));
    $this->settle();
  }

  /**
   * Presses Ask.
   */
  private function pressAsk(): void {
    $this->assertSession()->elementExists('css', '[data-aie-run-submit]')->click();
  }

  /**
   * Asserts that Ask said what to fix and sent nothing.
   */
  private function assertNotAsked(string $note): void {
    $session = $this->assertSession();
    $this->assertNotNull($session->waitForElement('css', '.aie-toast'));
    $session->elementTextContains('css', '.aie-toast', $note);
    $this->settle();
    $session->elementNotExists('css', '#decision-results .aie-run');
    $session->elementNotExists('css', '[data-aie-running]');
    $this->assertSame([], $this->requests());
  }

  /**
   * Tests that two questions with one ID are not sent as they were before.
   */
  public function testDuplicateQuestionIds(): void {
    $this->drupalGet(self::PATH);
    $session = $this->assertSession();
    $page = $this->getSession()->getPage();
    $note = 'Give each question its own ID first';

    $page->fillField('state', 'I was billed twice.');
    $session->waitForElementVisible('css', '.aie-decision__cards button[data-type="score"]')->click();
    $page->find('css', '.aie-decision__q[data-index="0"] textarea')->setValue('How calm is the customer?');
    $page->find('css', '.aie-decision__cards button[data-type="noul"]')->click();
    $page->find('css', '.aie-decision__q[data-index="1"] textarea')->setValue('Is it urgent?');
    $this->assertSame(['question_1', 'question_2'], array_keys($this->json('questions')));
    $this->pickModel();

    // The second question takes the ID of the first, then its text changes.
    $page->find('css', '.aie-decision__q[data-index="1"] input.aie-decision__mono')->setValue('question_1');
    $page->find('css', '.aie-decision__q[data-index="1"] textarea')->setValue('Is it very urgent?');
    $session->elementTextContains('css', '.aie-decision__hint--warning[role="status"]', $note);
    // The textarea, which is what Ask sends, still has the older questions.
    $this->assertSame(['How calm is the customer?', 'Is it urgent?'], array_column($this->json('questions'), 'instructions'));

    // So Ask says what to fix and sends nothing.
    $this->pressAsk();
    $this->assertNotAsked($note);
    // The JSON would show the older questions, so the cards stay.
    $toggle = $page->find('css', '[data-aie-decision-questions-toggle]');
    $toggle->click();
    $this->assertSame('false', $toggle->getAttribute('aria-pressed'));
    $this->assertTrue($page->find('css', '.aie-decision__cards')->isVisible());
    $this->assertSame('Is it very urgent?', $page->find('css', '.aie-decision__q[data-index="1"] textarea')->getValue());

    // With its own ID the question is sent as the card shows it.
    $page->find('css', '.aie-decision__q[data-index="1"] input.aie-decision__mono')->setValue('urgent');
    $this->assertFalse($page->find('css', '.aie-decision__hint--warning[role="status"]')->isVisible());
    $this->settle();
    $this->pressAsk();
    $this->assertNotNull($session->waitForElement('css', '#decision-results .aie-run'));
    $requests = $this->requests();
    $this->assertCount(1, $requests);
    $this->assertSame(['question_1', 'urgent'], array_keys($requests[0]['questions']));
    $this->assertSame('Is it very urgent?', $requests[0]['questions']['urgent']['instructions']);
  }

  /**
   * Tests that a state field with a name already in use is not dropped.
   */
  public function testClashingStateFields(): void {
    $this->drupalGet(self::PATH);
    $session = $this->assertSession();
    $page = $this->getSession()->getPage();
    $note = 'Two state fields have the same name';
    $fields = fn (): array => array_map(fn ($input) => $input->getValue(), $page->findAll('css', '.aie-decision__path'));

    $switch = $session->waitForElementVisible('css', '[data-aie-view-switch="decision-state"]');
    $switch->find('css', '[data-aie-view="fields"]')->click();
    $page->find('css', '.aie-decision__field:nth-child(1) .aie-decision__path')->setValue('ticket.subject');
    $page->find('css', '.aie-decision__field:nth-child(1) .aie-decision__value')->setValue('Charged twice');
    $page->find('css', '.aie-decision__fields > button')->click();
    $page->find('css', '.aie-decision__field:nth-child(2) .aie-decision__path')->setValue('ticket.subject');
    $page->find('css', '.aie-decision__field:nth-child(2) .aie-decision__value')->setValue('Billed twice');
    $session->elementsCount('css', '.aie-decision__field--error', 1);
    // The textarea, which is what Ask sends, cannot hold the second field.
    $this->assertSame(['ticket' => ['subject' => 'Charged twice']], $this->json('state'));

    $page->find('css', '.aie-decision__cards button[data-type="noul"]')->click();
    $page->find('css', '.aie-decision__q[data-index="0"] textarea')->setValue('Is it urgent?');
    $this->pickModel();

    // Another view would be built from the textarea: the fields stay, with
    // the one that clashes.
    $switch->find('css', '[data-aie-view="json"]')->click();
    $this->assertNotNull($session->waitForElement('css', '.aie-toast'));
    $session->elementTextContains('css', '.aie-toast', $note);
    $this->assertSame('true', $switch->find('css', '[data-aie-view="fields"]')->getAttribute('aria-pressed'));
    $this->assertTrue($page->find('css', '.aie-decision__fields')->isVisible());
    $this->assertSame(['ticket.subject', 'ticket.subject'], $fields());
    // A new field keeps the mark on the one that clashes.
    $page->find('css', '.aie-decision__fields > button')->click();
    $session->elementsCount('css', '.aie-decision__field--error', 1);
    // Ask sends nothing either.
    $this->pressAsk();
    $this->assertNotAsked($note);

    // With its own name the field is sent, and the other views open again.
    $page->find('css', '.aie-decision__field:nth-child(2) .aie-decision__path')->setValue('ticket.message');
    $session->elementsCount('css', '.aie-decision__field--error', 0);
    $this->settle();
    $switch->find('css', '[data-aie-view="json"]')->click();
    $this->assertSame('true', $switch->find('css', '[data-aie-view="json"]')->getAttribute('aria-pressed'));
    $this->assertTrue($page->find('css', 'textarea[name="state"]')->isVisible());
    $this->pressAsk();
    $this->assertNotNull($session->waitForElement('css', '#decision-results .aie-run'));
    $requests = $this->requests();
    $this->assertCount(1, $requests);
    $this->assertSame(['ticket' => ['subject' => 'Charged twice', 'message' => 'Billed twice']], $requests[0]['state']);
  }

}
