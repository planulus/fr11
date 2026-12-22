<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_api_explorer\FunctionalJavascript;

use Drupal\Tests\ai\FunctionalJavascriptTests\BaseClassFunctionalJavascriptTests;
use Drupal\ai_api_explorer\Entity\ExplorerRunStatus;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that HTML in a system prompt does not run in the Markdown editor.
 *
 * The Chat explorer shows the system prompt in the MDXEditor of the AI
 * module, and an imported chat can come from anyone.
 *
 * @group 3586403
 */
#[Group('ai_api_explorer')]
#[Group('3586403')]
#[RunTestsInSeparateProcesses]
final class ChatSystemPromptEditorTest extends BaseClassFunctionalJavascriptTests {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['ai', 'ai_test', 'ai_api_explorer'];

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
  protected function setUp(): void {
    parent::setUp();
    // Runs are checked in storage, and the history is off by default.
    $this->config('ai_api_explorer.settings')->set('history.enabled', TRUE)->save();
  }

  /**
   * Tests that handlers, scripts, frames and javascript: links do not run.
   */
  public function testHtmlDoesNotRun(): void {
    $account = $this->drupalCreateUser(['access ai prompt']);
    $system = implode("\n\n", [
      'Be brief.',
      '<details open ontoggle="window.__aieXss = (window.__aieXss || []).concat(\'details\')"><summary>Rules</summary>Kept</details>',
      '<iframe src="javascript:parent.__aieXss = (parent.__aieXss || []).concat(\'iframe\')"></iframe>',
      '<script src="data:text/javascript,window.__aieXss=(window.__aieXss||[]).concat(\'script\')"></script>',
      '<input autofocus onfocus="window.__aieXss = (window.__aieXss || []).concat(\'input\')" />',
      'A <a href="javascript:window.__aieXss=1">raw link</a> and a [Markdown link](javascript:window.__aieXss=1).',
      '<base href="https://example.com/" />',
    ]);
    $chat = \Drupal::entityTypeManager()->getStorage('ai_api_explorer_run')->create([
      'explorer' => 'chat_generator',
      'uid' => $account->id(),
      'label' => 'Imported',
      'status' => ExplorerRunStatus::Success->value,
      'input' => [
        'messages' => [['role' => 'user', 'text' => 'Hello']],
        'system' => $system,
      ],
    ]);
    $chat->save();

    $this->drupalLogin($account);
    $this->drupalGet('admin/config/ai/explorers/chat_generator', ['query' => ['chat' => $chat->uuid()]]);
    $session = $this->assertSession();
    // The prompt is edited in a dialog; the preview only shows text.
    $session->elementTextContains('css', '[data-aie-chat-system-preview]', 'Be brief.');
    $session->elementNotExists('css', '[data-aie-chat-system-preview] details');
    $this->getSession()->getPage()->find('css', '[data-aie-dialog-open="aie-chat-system"]')->click();
    $this->assertNotNull($session->waitForElementVisible('css', '#aie-chat-system .mdxeditor-root-editable'));
    // The editor shows the prompt, with the details element but no handler.
    $this->assertNotNull($session->waitForElement('css', '.mdxeditor-root-editable details'));
    $session->elementTextContains('css', '.mdxeditor-root-editable', 'Be brief.');
    $session->elementTextContains('css', '.mdxeditor-root-editable details', 'Kept');
    $this->getSession()->wait(1000);
    $this->assertNull($this->getSession()->evaluateScript('window.__aieXss || null'));
    foreach (['iframe', 'script', 'input', 'base', '[ontoggle]', '[onfocus]', 'a[href^="javascript:"]'] as $selector) {
      $session->elementNotExists('css', ".mdxeditor-root-editable $selector");
    }
    $this->assertStringStartsWith($this->baseUrl, $this->getSession()->evaluateScript('document.baseURI'));
    // The prompt itself is kept as written.
    $this->assertStringContainsString('ontoggle=', (string) $this->getSession()->evaluateScript('document.querySelector("textarea[data-mdxeditor]").value'));
  }

}
