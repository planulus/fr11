<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_api_explorer\FunctionalJavascript\Plugin\AiApiExplorer;

use Drupal\Tests\ai\FunctionalJavascriptTests\BaseClassFunctionalJavascriptTests;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the scripts of the Tools explorer: picking, searching and output.
 *
 * @group 3586407
 * @group 3586865
 */
#[Group('ai_api_explorer')]
#[Group('3586407')]
#[Group('3586865')]
#[RunTestsInSeparateProcesses]
final class ToolsExplorerTest extends BaseClassFunctionalJavascriptTests {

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
   * Tests picking a tool, the search, short groups and long tables.
   */
  public function testPickSearchAndRun(): void {
    $this->drupalLogin($this->drupalCreateUser(['access ai prompt']));
    $this->drupalGet('admin/config/ai/explorers/tools_explorer');
    $session = $this->assertSession();
    $page = $this->getSession()->getPage();
    $session->elementTextContains('css', '#aie-tools-card', 'No tool picked yet.');
    $session->elementTextContains('css', '#aie-tools-hint', 'Pick a tool to run.');

    // A long group shows its first rows and a button for the rest.
    $actions = $page->find('xpath', '//details[@data-aie-tools-group][.//input[@value="action_plugin:action_message_action"]]');
    $rows = count($actions->findAll('css', '[data-aie-tools-row]'));
    $this->assertGreaterThan(7, $rows);
    $visible = fn () => count(array_filter($actions->findAll('css', '[data-aie-tools-row]'), fn ($row) => $row->isVisible()));
    // Only the first group starts open.
    if (!$actions->hasAttribute('open')) {
      $actions->find('css', 'summary')->click();
    }
    $this->assertSame(5, $visible());
    $more = $actions->find('css', '[data-aie-tools-show]');
    $this->assertSame('Show ' . ($rows - 5) . ' more', $more->getText());
    $more->click();
    $this->assertSame($rows, $visible());
    $session->elementNotExists('css', '[data-aie-tools-show]');

    // The search keeps the groups with a match, open, and hides the rest.
    $search = $page->find('css', '[data-aie-tools-search]');
    $search->setValue('markdown');
    $this->assertFalse($actions->isVisible());
    $this->assertTrue($page->find('css', 'input[name="tool"][value="ai_agent:html_to_markdown"]')->isVisible());
    $search->setValue('');
    $this->assertTrue($actions->isVisible());
    $this->assertSame(5, $visible());

    // A search that matches nothing says so, in place of the list.
    $empty = $page->find('css', '[data-aie-tools-empty]');
    $this->assertNotNull($empty);
    $this->assertFalse($empty->isVisible());
    $search->setValue('xylophone');
    $this->assertTrue($empty->isVisible());
    $this->assertSame('No tools match xylophone.', $empty->getText());
    $this->assertFalse($actions->isVisible());
    // A screen reader hears the same line once the typing stops, with the
    // whole query rather than the first letters that matched nothing.
    $this->assertJsCondition("document.getElementById('drupal-live-announce').textContent.trim() === 'No tools match xylophone.'");

    // The query is shown as text, whatever it is.
    $search->setValue('<em>x</em>');
    $this->assertSame('No tools match <em>x</em>.', $empty->getText());
    $session->elementNotExists('css', '[data-aie-tools-empty] em');

    // Clearing the search takes the line away and brings the groups back.
    $search->setValue('');
    $this->assertFalse($empty->isVisible());
    $this->assertTrue($actions->isVisible());
    $this->assertSame(5, $visible());

    // Picking a tool that may change the site shows its card, its arguments
    // and the confirmation, without a form error for the missing values.
    $search->setValue('markdown');
    $page->find('css', 'input[name="tool"][value="ai_agent:html_to_markdown"]')->click();
    $this->assertNotNull($session->waitForField('args[content]'));
    $session->elementTextContains('css', '#aie-tools-card', 'HTML to Markdown');
    $session->elementTextContains('css', '#aie-tools-card', 'Likely changes the site');
    $session->fieldExists('confirm');
    $session->elementTextContains('css', '#aie-tools-hint', 'Tools that can change the site run only after you confirm.');

    // Picking a tool that only reads swaps all of that, also while the
    // confirmation of the tool before was not ticked.
    $search->setValue('colors');
    $page->find('css', 'input[name="tool"][value="ai_api_explorer_test:list_colors"]')->click();
    $this->assertNotNull($session->waitForText('This tool takes no arguments.'));
    $session->elementTextContains('css', '#aie-tools-card', 'Likely reads only');
    $session->fieldNotExists('confirm');
    $session->fieldNotExists('args[content]');
    $session->elementTextContains('css', '#aie-tools-hint', 'Its group suggests it only reads, so it runs right away.');
    $session->pageTextNotContains('Confirm that the tool may change the site.');

    $page->pressButton('Run tool');
    $this->assertNotNull($session->waitForElementVisible('css', '#tools-results .aie-run .aie-tools__table'));
    $session->pageTextNotContains('Confirm that the tool may change the site.');
    $session->elementTextContains('css', '#tools-results .aie-run .aie-run__title', 'ai_api_explorer_test_list_colors()');

    // The switch shows the raw output of the run and back.
    $run = $page->find('css', '#tools-results .aie-run');
    $raw = $run->find('css', 'pre.aie-tools__raw');
    $this->assertFalse($raw->isVisible());
    $run->find('css', '[data-aie-view="raw"]')->click();
    $this->assertTrue($raw->isVisible());
    $this->assertFalse($run->find('css', '.aie-tools__table')->isVisible());
    $this->assertSame('true', $run->find('css', '[data-aie-view="raw"]')->getAttribute('aria-pressed'));

    // A long table shows its first rows and a button for the rest.
    $search->setValue('markdown');
    $page->find('css', 'input[name="tool"][value="ai_agent:html_to_markdown"]')->click();
    $this->assertNotNull($session->waitForField('args[content]'));
    $lines = [];
    foreach (range(1, 10) as $number) {
      $lines[] = 'key' . $number . ': value ' . $number;
    }
    $page->fillField('args[content]', '<p>' . implode('<br>', $lines) . '</p>');
    $page->checkField('confirm');
    $page->pressButton('Run tool');
    $this->assertNotNull($session->waitForElementVisible('css', '#tools-results .aie-run:first-child [data-aie-tools-more]'));
    $run = $page->find('css', '#tools-results .aie-run:first-child');
    $shown = fn () => count(array_filter($run->findAll('css', '.aie-tools__table tbody tr'), fn ($row) => $row->isVisible()));
    $this->assertSame(8, $shown());
    $button = $run->find('css', '[data-aie-tools-more]');
    $button->click();
    $this->assertSame(10, $shown());
    $this->assertSame('true', $button->getAttribute('aria-expanded'));
    $this->assertSame('Show fewer rows', $button->getText());
    $button->click();
    $this->assertSame(8, $shown());
    $this->assertSame('Show all 10 rows', $button->getText());
  }

}
