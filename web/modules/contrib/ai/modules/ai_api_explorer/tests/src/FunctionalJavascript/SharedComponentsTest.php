<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_api_explorer\FunctionalJavascript;

use Drupal\Tests\ai\FunctionalJavascriptTests\BaseClassFunctionalJavascriptTests;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the scripts of the shared components on the style guide.
 *
 * @group 3586776
 */
#[Group('ai_api_explorer')]
#[Group('3586776')]
#[RunTestsInSeparateProcesses]
final class SharedComponentsTest extends BaseClassFunctionalJavascriptTests {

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
   * Tests the view switch, label chips and disclosure buttons.
   */
  public function testComponents(): void {
    $this->drupalLogin($this->drupalCreateUser(['access ai prompt']));
    $this->drupalGet('admin/config/ai/explorers/styleguide_explorer');
    $session = $this->assertSession();
    $page = $this->getSession()->getPage();

    // The switch shows once the script runs, with the default view.
    $switch = $session->waitForElementVisible('css', '[data-aie-view-switch="styleguide"]');
    $this->assertNotNull($switch);
    $one = $page->find('css', '[data-aie-view-pane="styleguide:one"]');
    $two = $page->find('css', '[data-aie-view-pane="styleguide:two"]');
    $this->assertTrue($one->isVisible());
    $this->assertFalse($two->isVisible());
    $this->getSession()->executeScript("document.querySelector('[data-aie-view-switch]').addEventListener('aie:view', (event) => { window.aieView = event.detail.value; });");
    $switch->find('css', '[data-aie-view="two"]')->click();
    $this->assertFalse($one->isVisible());
    $this->assertTrue($two->isVisible());
    $this->assertSame('true', $switch->find('css', '[data-aie-view="two"]')->getAttribute('aria-pressed'));
    $this->assertSame('false', $switch->find('css', '[data-aie-view="one"]')->getAttribute('aria-pressed'));
    $this->assertSame('two', $page->find('css', '[data-aie-styleguide-views]')->getAttribute('data-aie-view-styleguide'));
    $this->assertSame('two', $this->getSession()->evaluateScript('window.aieView'));

    // Label chips: the textarea hides, chips show, and both stay in sync.
    $input = $session->waitForElementVisible('css', '.aie-label-chips__add');
    $this->assertNotNull($input);
    $this->assertFalse($page->find('css', 'textarea[name="labels"]')->isVisible());
    $this->assertFalse($page->find('css', '[data-aie-label-chips-nojs]')->isVisible());
    $session->elementsCount('css', '.aie-label-chips__list .aie-tag', 2);
    $input->setValue('sales, billing, refunds');
    $input->blur();
    $session->elementsCount('css', '.aie-label-chips__list .aie-tag', 4);
    $page->find('css', '.aie-label-chips__list button[aria-label="Remove label billing"]')->click();
    $session->elementsCount('css', '.aie-label-chips__list .aie-tag', 3);
    $this->assertSame("technical\nsales\nrefunds", $this->getSession()->evaluateScript("document.querySelector('textarea[name=\"labels\"]').value"));
    $this->getSession()->executeScript("Drupal.aieLabelChips.set(document.querySelector('textarea[name=\"labels\"]'), ['a', 'b'])");
    $session->elementsCount('css', '.aie-label-chips__list .aie-tag', 2);

    // A disclosure only says whether it is expanded.
    $toggle = $page->find('css', '#styleguide-run-ok button[data-aie-toggle]');
    $toggle->click();
    $this->assertSame('true', $toggle->getAttribute('aria-expanded'));
    $this->assertFalse($toggle->hasAttribute('aria-pressed'));
    $this->assertTrue($page->find('css', '#styleguide-run-ok-code')->isVisible());
  }

  /**
   * Tests the audio player, the checkerboard and the box labels.
   */
  public function testMediaViewers(): void {
    $this->drupalLogin($this->drupalCreateUser(['access ai prompt']));
    $this->drupalGet('admin/config/ai/explorers/styleguide_explorer');
    $session = $this->assertSession();
    $page = $this->getSession()->getPage();
    $player = '#styleguide-audio [data-aie-player]';

    // The player plays the copy that the waveform loaded, so the file is
    // only loaded once.
    $this->assertTrue($this->getSession()->wait(10000, "document.querySelector('$player audio').currentSrc.startsWith('blob:')"));

    // The speed button says the speed it is at.
    $rate = $session->elementExists('css', "$player [data-aie-rate]");
    $this->assertSame('Playback speed 1×', $rate->getAttribute('aria-label'));
    $rate->click();
    $this->assertSame('1.25×', $rate->getText());
    $this->assertSame('Playback speed 1.25×', $rate->getAttribute('aria-label'));

    // Audio that cannot be played says so instead of doing nothing.
    $error = $session->elementExists('css', "$player [data-aie-player-error]");
    $this->assertFalse($error->isVisible());
    $this->getSession()->executeScript("document.querySelector('$player audio').src = '/ai-api-explorer-missing.wav';");
    $session->elementExists('css', "$player [data-aie-play]")->click();
    $this->assertTrue($this->getSession()->wait(10000, "!document.querySelector('$player [data-aie-player-error]').hidden"));
    $this->assertSame('The audio could not be played.', $error->getText());
    $this->assertFalse($page->find('css', "$player [data-aie-rate]")->isVisible());
    $this->assertTrue($page->find('css', "$player [data-aie-play]")->hasAttribute('disabled'));

    // A transparent image keeps the checkerboard behind it.
    $background = $this->getSession()->evaluateScript("getComputedStyle(document.querySelector('.aie-image.aie-checker')).backgroundImage");
    $this->assertStringContainsString('conic-gradient', $background);

    // A box at the top edge shows its label inside the box, the others
    // above it.
    $this->getSession()->executeScript("const min = document.querySelector('#styleguide-images [data-aie-box-min]'); min.value = 0; min.dispatchEvent(new Event('input'));");
    $top = $session->elementExists('css', '#styleguide-images [data-aie-box][style*="top: 0%"]');
    $this->assertTrue($top->isVisible());
    $this->assertStringContainsString('aie-bbox--tag-inside', $top->getAttribute('class'));
    $circle = $session->elementExists('css', '#styleguide-images [data-aie-box][data-label="circle"]');
    $this->assertStringNotContainsString('aie-bbox--tag-inside', $circle->getAttribute('class'));
    $this->assertTrue($this->getSession()->evaluateScript("(() => { const tag = document.querySelector('#styleguide-images .aie-bbox--tag-inside .aie-bbox__tag').getBoundingClientRect(); return tag.top >= document.querySelector('#styleguide-images .aie-boxes').getBoundingClientRect().top; })()"));
  }

}
