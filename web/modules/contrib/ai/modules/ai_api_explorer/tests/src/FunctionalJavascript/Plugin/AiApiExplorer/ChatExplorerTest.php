<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_api_explorer\FunctionalJavascript\Plugin\AiApiExplorer;

use Drupal\Tests\ai\FunctionalJavascriptTests\BaseClassFunctionalJavascriptTests;
use Drupal\ai_api_explorer\Entity\ExplorerRunStatus;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the Chat Explorer.
 *
 * @group 3577469
 * @group 3586870
 * @group 3586930
 */
#[Group('ai_api_explorer')]
#[Group('3577469')]
#[Group('3586870')]
#[Group('3586930')]
#[RunTestsInSeparateProcesses]
class ChatExplorerTest extends BaseClassFunctionalJavascriptTests {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'ai',
    'ai_test',
    'file',
    'ai_api_explorer',
    'user',
  ];

  /**
   * {@inheritdoc}
   */
  protected string $screenshotModuleName = 'ai_api_explorer';

  /**
   * {@inheritdoc}
   */
  protected bool $videoRecording = TRUE;

  /**
   * {@inheritdoc}
   */
  public function setUp(): void {
    parent::setUp();
    // Runs are checked in storage, and the history is off by default.
    $this->config('ai_api_explorer.settings')->set('history.enabled', TRUE)->save();
    $this->setDefaultProvider('chat', 'echoai', 'gpt-test');
  }

  /**
   * Tests to create a chat message and check the response.
   */
  public function testCreateChatMessageAndResponse(): void {
    $admin = $this->drupalCreateUser([
      'administer site configuration',
      'access content',
      'access ai prompt',
    ]);
    $this->drupalLogin($admin);
    $this->drupalGet('/admin/config/ai/explorers/chat_generator');
    $this->takeScreenshot('1_before_message');

    $page = $this->getSession()->getPage();
    $page->fillField('message', 'Hello There');
    $this->takeScreenshot('2_filled_form');

    $page->pressButton('Send');
    $this->assertSession()->assertWaitOnAjaxRequest();
    $this->takeScreenshot('3_after_ajax_call');

    // The return value has to be checked, since waitForElement returns NULL
    // rather than failing when the element never turns up.
    $answer = $this->assertSession()->waitForElement('css', '.aie-msg--assistant .aie-chat__answer');
    $this->assertNotEmpty($answer);
    $this->assertStringContainsString('Hello! How can I help you today? 😊', $answer->getText());
    // The composer is empty again, ready for the next message.
    $this->assertSame('', $page->findField('message')->getValue());

    // The response metadata is hidden until Details is pressed.
    $details = $this->assertSession()->elementExists('css', '.aie-msg--assistant .ai-response-metadata');
    $this->assertFalse($details->isVisible());
    $this->assertSession()->elementExists('css', '.aie-msg--assistant .aie-chat__meta button[aria-controls="' . $details->getAttribute('id') . '"]')->click();
    $this->assertTrue($details->isVisible());
    $this->takeScreenshot('4_response_metadata');

    // The token usage the provider reported for this request.
    $this->assertMetadataRow('Input tokens', '9');
    $this->assertMetadataRow('Output tokens', '10');
    $this->assertMetadataRow('Total tokens', '19');
    $this->assertMetadataRow('Reasoning tokens', '0');
    $this->assertMetadataRow('Cached tokens', '0');

    // The rate limits report what is left of the quota rather than what this
    // request used.
    $this->assertMetadataRow('Request limit', '500');
    $this->assertMetadataRow('Token limit', '30000');
    $this->assertMetadataRow('Requests remaining', '499');
    $this->assertMetadataRow('Tokens remaining', '29981');
    $this->assertMetadataRow('Requests reset in (seconds)', '120');
    $this->assertMetadataRow('Tokens reset in (seconds)', '1');
  }

  /**
   * Tests that a streamed answer shows while it comes and is then stored.
   */
  public function testStreamedAnswer(): void {
    $this->drupalLogin($this->drupalCreateUser(['access ai prompt']));
    $this->drupalGet('/admin/config/ai/explorers/chat_generator');
    $page = $this->getSession()->getPage();
    $page->find('css', '[data-aie-chat-tab="output"]')->click();
    $page->checkField('stream');
    $page->fillField('message', 'Stream me');
    $page->pressButton('Send');

    // The answer is stored once the stream ends, and the thread is rebuilt.
    $meta = $this->assertSession()->waitForElement('css', '.aie-msg--assistant .aie-chat__meta');
    $this->assertNotEmpty($meta);
    $this->assertSession()->elementNotExists('css', '.aie-chat__answer--streaming');
    $this->assertSession()->elementTextContains('css', '.aie-msg--user .aie-chat__bubble', 'Stream me');
    $this->assertSession()->elementTextContains('css', '.aie-msg--assistant .aie-chat__answer', 'Hello world! Input: Stream me.');
    $this->assertSame('', $page->findField('message')->getValue());

    $runs = \Drupal::entityTypeManager()->getStorage('ai_api_explorer_run')->loadMultiple();
    $this->assertCount(1, $runs);
    $messages = reset($runs)->getInput()['messages'];
    $this->assertSame(['user', 'assistant'], array_column($messages, 'role'));
    $this->assertTrue($messages[1]['meta']['request']['stream']);

    // Send saves an edit in place, also with streaming on.
    $page->find('css', '[data-aie-chat-action="edit:0"]')->click();
    $this->assertNotEmpty($this->assertSession()->waitForElement('css', '[data-aie-chat-editing]'));
    $page->fillField('message', 'Edited');
    $page->pressButton('Send');
    $this->assertTrue($this->assertSession()->waitForElementRemoved('css', '[data-aie-chat-editing]'));
    $this->assertSession()->elementsCount('css', '.aie-chat__inner .aie-msg', 2);
    $this->assertSession()->elementTextContains('css', '.aie-msg--user .aie-chat__bubble', 'Edited');
    $run = \Drupal::entityTypeManager()->getStorage('ai_api_explorer_run')->loadUnchanged(reset($runs)->id());
    $this->assertSame(['Edited', $messages[1]['text']], array_column($run->getInput()['messages'], 'text'));
  }

  /**
   * Tests block spacing, code whitespace and narrow Markdown answers.
   */
  public function testRenderedMarkdownLayout(): void {
    $account = $this->drupalCreateUser(['access ai prompt']);
    $markdown = "# Heading\n\n1. First\n2. Second\n\n```text\n  indented\n    next\n```\n\n| Name | Status |\n| --- | --- |\n| Example | ~~Old~~ |\n\n- [x] Done\n- [ ] Pending";
    $markdown .= "\n\n| " . implode(' | ', array_fill(0, 16, 'Column')) . " |\n| " . implode(' | ', array_fill(0, 16, '---')) . " |\n| " . implode(' | ', array_fill(0, 16, 'Value')) . ' |';
    $chat = \Drupal::entityTypeManager()->getStorage('ai_api_explorer_run')->create([
      'explorer' => 'chat_generator',
      'uid' => $account->id(),
      'label' => 'Markdown layout',
      'status' => ExplorerRunStatus::Success->value,
      'input' => [
        'system' => '**System**',
        'messages' => [
          ['role' => 'user', 'text' => '**User**'],
          ['role' => 'assistant', 'text' => $markdown],
          ['role' => 'tool', 'text' => '**Tool**', 'tool_name' => 'example', 'tool_call_id' => 'call_1'],
        ],
        'markdown' => TRUE,
      ],
    ]);
    $chat->save();
    $this->drupalLogin($account);
    $this->drupalGet('admin/config/ai/explorers/chat_generator', ['query' => ['chat' => $chat->uuid()]]);
    $session = $this->assertSession();
    $session->elementNotExists('css', '.aie-msg--user strong, .aie-msg--tool strong');
    $session->elementTextContains('css', '.aie-msg--user .aie-chat__bubble', '**User**');
    $this->assertSame('**Tool**', $session->elementExists('css', '.aie-msg--tool .aie-chat__out')->getHtml());
    $session->elementTextContains('css', '[data-aie-chat-system-preview]', '**System**');
    $session->elementsCount('css', '.aie-chat__answer--markdown', 1);
    foreach ([1440, 390] as $width) {
      $this->getSession()->resizeWindow($width, 1100);
      $this->assertSame('normal', $this->getSession()->evaluateScript("getComputedStyle(document.querySelector('.aie-chat__answer--markdown')).whiteSpace"));
      $this->assertSame('pre', $this->getSession()->evaluateScript("getComputedStyle(document.querySelector('.aie-chat__answer--markdown pre')).whiteSpace"));
      $this->assertSame("  indented\n    next\n", $this->getSession()->evaluateScript("document.querySelector('.aie-chat__answer--markdown pre').textContent"));
      $this->assertSame('normal', $this->getSession()->evaluateScript("getComputedStyle(document.querySelector('.aie-chat__answer--markdown li')).whiteSpace"));
      $sizes = $this->getSession()->evaluateScript("(() => { const answer = document.querySelector('.aie-chat__answer--markdown'); return [answer.clientWidth, answer.scrollWidth, answer.getBoundingClientRect().width, document.querySelector('.aie-chat__messages').clientWidth]; })()");
      $this->assertLessThanOrEqual($sizes[3], $sizes[2]);
      if ($width === 390) {
        $this->assertGreaterThan($sizes[0], $sizes[1]);
      }
      $this->getSession()->executeScript("document.querySelector('.aie-chat__messages').scrollTop = 0;");
      $this->takeScreenshot('chat-markdown-' . $width);
    }
  }

  /**
   * Tests that a completed stream renders Markdown and stores the raw answer.
   */
  public function testStreamedMarkdown(): void {
    $this->drupalLogin($this->drupalCreateUser(['access ai prompt']));
    $this->drupalGet('/admin/config/ai/explorers/chat_generator');
    $page = $this->getSession()->getPage();
    $page->find('css', '[data-aie-chat-tab="output"]')->click();
    $page->checkField('stream');
    $page->checkField('markdown');
    $page->fillField('message', "**Streamed**\n\n> Quoted update\n\n```html\n<div>Example</div>\n```\n\n```php\n<?php\n\$ready = TRUE;\n```\n");
    $page->pressButton('Send');
    $this->assertNotNull($this->assertSession()->waitForElement('css', '.aie-chat__answer--markdown strong'));
    $this->assertSession()->elementNotExists('css', '.aie-chat__answer--streaming');
    $this->assertSession()->elementTextContains('css', '.aie-chat__answer--markdown strong', 'Streamed');
    $this->assertSession()->elementTextContains('css', '.aie-chat__answer--markdown blockquote p', 'Quoted update');
    $this->assertSession()->elementTextContains('css', '.aie-chat__answer--markdown code.language-html', '<div>Example</div>');
    $this->assertSession()->elementTextContains('css', '.aie-chat__answer--markdown code.language-php', '<?php');
    $runs = \Drupal::entityTypeManager()->getStorage('ai_api_explorer_run')->loadMultiple();
    $this->assertCount(1, $runs);
    $input = reset($runs)->getInput();
    $this->assertTrue($input['markdown']);
    $this->assertTrue($input['messages'][1]['meta']['request']['stream']);
    $this->assertStringContainsString('**Streamed**', $input['messages'][1]['text']);
    $this->assertStringNotContainsString('?>', $input['messages'][1]['text']);
  }

  /**
   * Tests that Import JSON works over AJAX and fills the settings.
   */
  public function testImportOverAjax(): void {
    $this->drupalLogin($this->drupalCreateUser(['access ai prompt']));
    $this->drupalGet('/admin/config/ai/explorers/chat_generator');
    $page = $this->getSession()->getPage();
    $this->getSession()->executeScript("document.getElementById('aie-chat-import').showModal();");
    $page->fillField('import_json', json_encode([
      'format' => 'ai_api_explorer_chat',
      'version' => 1,
      'system' => 'Be brief.',
      'messages' => [
        ['role' => 'user', 'text' => 'Hello'],
        ['role' => 'assistant', 'text' => 'Hi.'],
      ],
      'settings' => ['tool_mode' => 'show', 'stream' => TRUE],
    ]));
    $page->pressButton('Import');
    $this->assertSession()->assertWaitOnAjaxRequest();

    // The thread is rebuilt in place, not answered with a whole page.
    $status = $this->assertSession()->waitForElement('css', '.aie-chat__inner .messages--status, .aie-chat__inner [role="contentinfo"]');
    $this->assertNotEmpty($status);
    $this->assertStringContainsString('Imported 2 messages.', $status->getText());
    $this->assertSession()->elementsCount('css', '.aie-chat__inner .aie-msg', 3);
    $this->assertSession()->pageTextNotContains('Oops, something went wrong');
    $this->assertTrue($page->findField('stream')->isChecked());
    $this->assertSame('show', $this->getSession()->evaluateScript("document.querySelector('input[name=\"tool_mode\"]:checked').value"));
  }

  /**
   * Tests that the count on the Tools tab follows the picked tools.
   */
  public function testToolsTabCount(): void {
    $this->drupalLogin($this->drupalCreateUser(['access ai prompt']));
    $this->drupalGet('/admin/config/ai/explorers/chat_generator');
    $page = $this->getSession()->getPage();
    $session = $this->assertSession();
    $count = '#aie-chat-tab-tools .aie-count';
    $page->find('css', '[data-aie-chat-tab="tools"]')->click();

    // No tool is picked yet, so the tab has no count.
    $session->elementNotExists('css', $count);
    $boxes = $page->findAll('css', 'details[open] [data-aie-chat-tool-row]:not([hidden]) input[type="checkbox"]');
    $this->assertGreaterThanOrEqual(2, count($boxes));
    [$first, $second] = $boxes;

    // Checking and unchecking changes the count right away.
    $first->check();
    $session->elementTextEquals('css', $count, '1');
    $second->check();
    $session->elementTextEquals('css', $count, '2');
    $first->uncheck();
    $session->elementTextEquals('css', $count, '1');

    // Removing the last chip removes the count.
    $page->find('css', '.aie-chat__tchips button')->click();
    $session->elementNotExists('css', $count);

    // So does Clear.
    $first->check();
    $second->check();
    $session->elementTextEquals('css', $count, '2');
    $page->find('css', '[data-aie-chat-tools-clear]')->click();
    $session->elementNotExists('css', $count);

    // After a run the server renders the count, and it still follows the
    // picked tools.
    $first->check();
    $second->check();
    $page->fillField('message', 'Hello There');
    $page->pressButton('Send');
    $session->assertWaitOnAjaxRequest();
    $this->assertNotEmpty($session->waitForElement('css', '.aie-msg--assistant'));
    $session->elementTextEquals('css', $count, '2');
    $page->find('css', '[data-aie-chat-tab="tools"]')->click();
    $page->find('css', 'details[open] [data-aie-chat-tool-row] input[type="checkbox"]:checked')->uncheck();
    $session->elementTextEquals('css', $count, '1');
  }

  /**
   * Asserts that the response metadata shows a value against a label.
   *
   * @param string $label
   *   The label.
   * @param string $value
   *   The value expected next to it.
   */
  protected function assertMetadataRow(string $label, string $value): void {
    $term = $this->getSession()->getPage()->find(
      'xpath',
      '//*[contains(@class, "ai-response-metadata")]//dt[normalize-space() = "' . $label . '"]'
    );
    $this->assertNotNull($term, sprintf('The metadata shows a row labelled "%s".', $label));
    $this->assertSame($value, trim($term->find('xpath', 'following-sibling::dd[1]')->getText()), sprintf('The "%s" row shows the reported value.', $label));
  }

}
