<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_api_explorer\FunctionalJavascript\Explorer;

use Drupal\Tests\ai\FunctionalJavascriptTests\BaseClassFunctionalJavascriptTests;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the instruction presets of the Summarize Text explorer.
 *
 * @group 3586406
 */
#[Group('ai_api_explorer')]
#[Group('3586406')]
#[RunTestsInSeparateProcesses]
final class SummarizePresetsTest extends BaseClassFunctionalJavascriptTests {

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
   * Tests that a preset fills the instructions and shows as pressed.
   */
  public function testPresets(): void {
    $this->drupalLogin($this->drupalCreateUser(['access ai prompt']));
    $this->drupalGet('admin/config/ai/explorers/summarize_generator');
    $session = $this->assertSession();
    $page = $this->getSession()->getPage();

    // The presets are hidden in the markup and show once the script runs.
    $group = $session->waitForElementVisible('css', '[data-aie-summarize-presets]');
    $this->assertNotNull($group);
    $this->assertSame('Instruction presets', $group->getAttribute('aria-label'));
    $instructions = $page->findField('instructions');
    $sentence = $page->findButton('One sentence');
    $bullets = $page->findButton('3 bullet points');
    $this->assertSame('false', $sentence->getAttribute('aria-pressed'));
    $this->assertSame('false', $bullets->getAttribute('aria-pressed'));

    // A preset replaces the instructions and is the only one pressed.
    $instructions->setValue('My own instructions.');
    $bullets->click();
    $this->assertSame('Summarize in 3 bullet points.', $instructions->getValue());
    $this->assertSame('true', $bullets->getAttribute('aria-pressed'));
    $this->assertSame('false', $sentence->getAttribute('aria-pressed'));
    $sentence->click();
    $this->assertSame('Summarize in one sentence.', $instructions->getValue());
    $this->assertSame('true', $sentence->getAttribute('aria-pressed'));
    $this->assertSame('false', $bullets->getAttribute('aria-pressed'));

    // Changed instructions are no preset any more.
    $instructions->setValue('Summarize in one sentence. In Swedish.');
    $this->assertSame('false', $sentence->getAttribute('aria-pressed'));

    // A preset does not submit the form, and the run uses its instructions.
    $bullets->click();
    $session->elementNotExists('css', '#summarize-results .aie-run');
    $page->fillField('text', 'First sentence. Second sentence.');
    $page->selectFieldOption('provider[provider_model]', 'echoai__gpt-test');
    $page->pressButton('Summarize');
    $run = $session->waitForElement('css', '#summarize-results .aie-run');
    $this->assertNotNull($run);
    $this->assertSame('3 bullet points', $run->find('css', '.aie-badge')->getText());
    $this->assertSame('Summarize in 3 bullet points.', $run->find('css', '.aie-run__title')->getText());
    // The form is still there, with the preset pressed.
    $this->assertSame('true', $page->findButton('3 bullet points')->getAttribute('aria-pressed'));
  }

}
