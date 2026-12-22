<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_api_explorer\FunctionalJavascript;

use Drupal\Tests\ai\FunctionalJavascriptTests\BaseClassFunctionalJavascriptTests;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the Export button on a run card.
 *
 * Export is a submit button, which the admin theme styles as a .button: it
 * had a margin, a padding that cut off its label and a gray fill, and sat
 * below the other actions. It answers with a download, so the page stays
 * open, and Drupal core's guard against a second submit with the same values
 * then blocked the next Export.
 *
 * @group ai_api_explorer
 * @group 3586881
 */
#[Group('ai_api_explorer')]
#[Group('3586881')]
#[RunTestsInSeparateProcesses]
final class RunCardExportButtonTest extends BaseClassFunctionalJavascriptTests {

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
   * Tests that Export looks like the Code toggle beside it.
   */
  public function testExportMatchesTheCodeToggle(): void {
    $this->drupalLogin($this->drupalCreateUser(['access ai prompt']));
    $this->drupalGet('admin/config/ai/explorers/text_to_image_generator');
    $session = $this->assertSession();
    $page = $this->getSession()->getPage();
    $page->selectFieldOption('provider[provider_model]', 'ai_api_explorer_test_text_to_image__painter');
    $session->assertWaitOnAjaxRequest();
    $page->fillField('prompt', 'A lighthouse');
    $page->pressButton('Generate');
    $this->assertNotNull($session->waitForElement('css', '.aie-run [name^="aie_explorer_export_archive__"]'));
    $this->takeScreenshot('run_card');

    $box = $this->getSession()->evaluateScript(<<<'JS'
      (() => {
        const card = document.querySelector('.aie-run');
        const measure = (element) => {
          const rect = element.getBoundingClientRect();
          const style = getComputedStyle(element);
          return {
            top: Math.round(rect.top),
            height: Math.round(rect.height),
            clipped: element.scrollHeight > element.clientHeight + 1,
            margin: style.marginTop,
            background: style.backgroundColor,
          };
        };
        return {
          export: measure(card.querySelector('[name^="aie_explorer_export_archive__"]')),
          code: measure(card.querySelector('.aie-run__actions [data-aie-toggle]')),
        };
      })()
    JS);

    $this->assertSame($box['code']['top'], $box['export']['top'], 'Export is in line with Code.');
    $this->assertSame($box['code']['height'], $box['export']['height'], 'Export is as tall as Code.');
    $this->assertFalse($box['export']['clipped'], 'The Export label is not cut off.');
    $this->assertSame('0px', $box['export']['margin'], 'Export has no margin of its own.');
    $this->assertSame($box['code']['background'], $box['export']['background'], 'Export has the fill of Code.');
  }

  /**
   * Tests that Export can be pressed again on the same page.
   *
   * Drupal core keeps the values of the last submit on the form and blocks a
   * submit with the same values. An Export downloads the archive and leaves
   * the page as it is, so without the reset the browser never sent the next
   * Export of the run.
   */
  public function testExportCanBePressedAgain(): void {
    $this->config('ai_api_explorer.settings')->set('history.enabled', FALSE)->save();
    $this->drupalLogin($this->drupalCreateUser(['access ai prompt']));
    $this->drupalGet('admin/config/ai/explorers/text_to_image_generator');
    $session = $this->assertSession();
    $page = $this->getSession()->getPage();
    $page->selectFieldOption('provider[provider_model]', 'ai_api_explorer_test_text_to_image__painter');
    $session->assertWaitOnAjaxRequest();
    $page->fillField('prompt', 'A lighthouse');
    $page->pressButton('Generate');
    $export = $session->waitForElement('css', '.aie-run [name^="aie_explorer_export_archive__"]');
    $this->assertNotNull($export);

    $export->click();
    $this->assertTrue(
      $this->getSession()->wait(5000, 'document.querySelector(\'[name^="aie_explorer_export_archive__"]\') !== null && !document.querySelector(\'[name^="aie_explorer_export_archive__"]\').form.hasAttribute("data-drupal-form-submit-last")'),
      'The values of the Export submit are forgotten, so the next Export is sent.',
    );
    $this->assertNotNull($page->find('css', '.aie-run [name^="aie_explorer_export_archive__"]'), 'The run is still on the page.');
  }

}
