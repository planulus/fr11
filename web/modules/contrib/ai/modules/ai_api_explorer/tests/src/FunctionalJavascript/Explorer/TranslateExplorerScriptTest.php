<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_api_explorer\FunctionalJavascript\Explorer;

use Drupal\Tests\ai\FunctionalJavascriptTests\BaseClassFunctionalJavascriptTests;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the script of the Translate Text explorer in a browser.
 *
 * @group 3586405
 */
#[Group('ai_api_explorer')]
#[Group('3586405')]
#[RunTestsInSeparateProcesses]
final class TranslateExplorerScriptTest extends BaseClassFunctionalJavascriptTests {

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
   * Tests the swap button and a run that replaces the results in place.
   */
  public function testSwapAndRun(): void {
    $this->drupalLogin($this->drupalCreateUser(['access ai prompt']));
    $this->drupalGet('admin/config/ai/explorers/translation_generator');
    $session = $this->assertSession();
    $page = $this->getSession()->getPage();

    // Nothing to swap while the source language is detected.
    $swap = $session->waitForElementVisible('css', '[data-aie-translate-swap]');
    $this->assertNotNull($swap);
    $this->assertTrue($swap->hasAttribute('disabled'));
    $this->assertSame('Pick a source language to swap', $swap->getAttribute('title'));
    $this->assertSame('Swap languages', $swap->getAttribute('aria-label'));

    // A source language turns the button on, and it swaps both selects.
    $page->selectFieldOption('source', 'fr');
    $page->selectFieldOption('target', 'nl');
    $this->assertFalse($swap->hasAttribute('disabled'));
    $this->assertSame('Swap languages', $swap->getAttribute('title'));
    $swap->click();
    $session->fieldValueEquals('source', 'nl');
    $session->fieldValueEquals('target', 'fr');
    $this->assertFalse($swap->hasAttribute('disabled'));

    // Back on detect the button is off again.
    $page->selectFieldOption('source', '');
    $this->assertTrue($swap->hasAttribute('disabled'));

    // The run button shows the run without a page load, with the swapped
    // languages.
    $page->selectFieldOption('source', 'fr');
    $page->selectFieldOption('target', 'nl');
    $swap->click();
    $page->fillField('text', 'Hallo');
    $page->selectFieldOption('provider[provider_model]', 'ai_api_explorer_test_translate__tagger');
    $session->assertWaitOnAjaxRequest();
    $this->getSession()->executeScript('window.aieTranslateSamePage = true;');
    $page->pressButton('Translate');
    $output = $session->waitForElementVisible('css', '#translate-results .aie-run .aie-output');
    $this->assertNotNull($output);
    $this->assertSame('[fr] Hallo', $output->getText());
    $this->assertSame('fr', $output->getAttribute('lang'));
    $session->elementTextContains('css', '#translate-results .aie-run .aie-badge', 'Dutch → French');
    $this->assertTrue($this->getSession()->evaluateScript('window.aieTranslateSamePage === true'));
    $this->takeScreenshot('translate-run');
  }

}
