<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_api_explorer\Functional;

use Drupal\Tests\BrowserTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the shared explorer layout and components on the style guide.
 */
#[Group('ai_api_explorer')]
#[RunTestsInSeparateProcesses]
final class ExplorerLayoutTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'ai',
    'ai_api_explorer',
    'ai_api_explorer_test',
  ];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'default_admin';

  /**
   * Tests that the style guide renders every shared component.
   */
  public function testStyleguide(): void {
    $this->drupalLogin($this->drupalCreateUser(['access ai prompt']));
    $this->drupalGet('admin/config/ai/explorers/styleguide_explorer');
    $session = $this->assertSession();
    $session->statusCodeEquals(200);

    // The layout regions and the phone tabs.
    $session->elementExists('css', '.aie[data-aie-explorer="styleguide_explorer"]');
    $session->elementExists('css', '.aie-intro .aie-intro__text');
    $session->elementExists('css', '.aie-intro__actions button[data-aie-copy]');
    $session->elementExists('css', '.aie-tabs [data-aie-tab="setup"][aria-selected="true"]');
    $session->elementExists('css', '.aie-tabs [data-aie-tab="results"][aria-selected="false"]');
    // The phone Results tab counts the runs.
    $session->elementTextEquals('css', '.aie-tabs [data-aie-tab="results"]', 'Results · 3');
    $session->elementExists('css', '#styleguide-results[data-aie-run-count="3"]');
    $session->elementExists('css', '.aie-ws .aie-panel .aie-panel__body textarea[name="prompt"]');
    $session->elementExists('css', '.aie-panel .aie-panel__foot input[data-aie-run-submit][data-aie-run-label="Running the style guide"]');
    $session->elementExists('css', '.aie-ws #styleguide-results.aie-results');

    // Radios and checkboxes styled as a segmented control and chips keep
    // their form values.
    $session->elementExists('css', '.aie-seg input[name="size"][value="square"]:checked');
    $session->elementExists('css', '.aie-chips input[name="languages[de]"]:checked');

    // Run cards, with the code panel hidden behind a toggle.
    $session->elementsCount('css', '#styleguide-results [data-aie-runs] > [data-aie-run]', 3);
    $session->elementExists('css', '#styleguide-results .aie-chip:contains("3 runs")');
    $session->elementExists('css', '#styleguide-run-ok .aie-badge');
    $session->elementExists('css', '#styleguide-run-ok .aie-status--ok');
    $session->elementExists('css', '#styleguide-run-ok button[data-aie-toggle][aria-controls="styleguide-run-ok-code"][aria-expanded="false"]');
    // A disclosure is not also a toggle button.
    $session->elementNotExists('css', 'button[data-aie-toggle][aria-pressed]');
    $session->elementExists('css', '#styleguide-run-ok-code[hidden] .aie-code .aie-code__pre');
    $session->elementTextContains('css', '#styleguide-run-ok-code .aie-code__pre', "createInstance('openai')");
    $session->elementExists('css', '#styleguide-run-error.aie-run--error .aie-run-error[role="alert"]');
    $session->elementTextContains('css', '#styleguide-run-error .aie-run-error code', 'Invalid size');

    // Scores, notices, empty state and icons.
    $session->elementExists('css', '.aie-bars .aie-bar--top .aie-bar__fill[style="width: 82%"]');
    $session->elementExists('css', '.aie-bars .aie-bar--dim');
    $session->elementExists('css', '.aie-kv dt');
    $session->elementExists('css', '.aie-notice--warning[role="status"]');
    $session->elementExists('css', '.aie-notice--error[role="alert"]');
    $session->elementExists('css', '.aie-notice--info');
    $session->elementExists('css', '.aie-empty .aie-empty__title');
    $session->elementExists('css', '.aie-icon-btn svg.aie-icon');

    // Media viewers. The sample files come from the test module's own path,
    // which also holds under a symlinked module directory.
    $assets = base_path() . $this->container->get('extension.list.module')->getPath('ai_api_explorer_test') . '/assets/';
    $audio = $session->elementExists('css', '#styleguide-audio [data-aie-player] audio[data-aie-audio][src$="/assets/sample.wav"]');
    $this->assertSame($assets . 'sample.wav', $audio->getAttribute('src'));
    $this->assertSame($assets . 'before.svg', $session->elementExists('css', '#styleguide-images [data-aie-compare] .aie-compare__before img')->getAttribute('src'));
    $session->elementExists('css', '#styleguide-audio [data-aie-player] [data-aie-seek][type="range"]');
    $session->elementExists('css', '#styleguide-audio [data-aie-player] button[data-aie-play][aria-label="Play the sample"]');
    $session->elementExists('css', '#styleguide-audio [data-aie-player] a[download="sample.wav"]');
    $session->elementTextContains('css', '#styleguide-audio .aie-player--unplayable', 'Browsers cannot play audio/pcm audio.');
    $session->elementNotExists('css', '#styleguide-audio .aie-player--unplayable audio');
    $image = $session->elementExists('css', '#styleguide-images .aie-image');
    $this->assertStringContainsString('aspect-ratio: 640 / 420', $image->getAttribute('style'));
    $dialog = $session->elementExists('css', '#styleguide-images dialog.aie-lightbox');
    $session->elementExists('css', '#styleguide-images .aie-image__open[data-aie-dialog-open="' . $dialog->getAttribute('id') . '"]');
    $session->elementTextContains('css', '#styleguide-images dialog.aie-lightbox .aie-kv', '640 × 420');
    $session->elementExists('css', '#styleguide-images [data-aie-compare] [data-aie-compare-range]');
    $session->elementExists('css', '#styleguide-images [data-aie-compare] .aie-compare__before img[src$="/assets/before.svg"]');
    $session->elementsCount('css', '#styleguide-images [data-aie-boxes] [data-aie-box]', 3);
    $box = $session->elementExists('css', '#styleguide-images [data-aie-box][data-label="circle"]');
    $this->assertSame('left: 14.063%; top: 28.571%; width: 34.375%; height: 52.381%;', $box->getAttribute('style'));
    $session->elementExists('css', '#styleguide-images [data-aie-box-label="card"] .aie-count:contains("2")');
    $session->responseContains('ai_api_explorer/js/explorer-media.js');
    $session->elementExists('css', '.aie-audio-compare .aie-audio-compare__row:not(.aie-audio-compare__row--result) [data-aie-play][aria-label="Play original"]');
    $session->elementTextContains('css', '.aie-audio-compare__row:first-child .aie-audio-compare__label small', 'WAV · 25 KB');
    $session->elementExists('css', '.aie-audio-compare__row--result [data-aie-play][aria-label="Play result"]');
    $session->elementTextContains('css', '.aie-audio-compare__row--result .aie-audio-compare__missing', 'The audio file was deleted.');
    // The checkerboard shows behind an image with alpha, found in the file.
    $session->elementExists('css', '.aie-image.aie-checker img[src$="/assets/transparent.png"]');
    $session->elementNotExists('css', '#styleguide-images .aie-image.aie-checker');
    // The web server serves the sample files at those URLs.
    foreach (['sample.wav', 'before.svg', 'transparent.png'] as $file) {
      $this->drupalGet($assets . $file);
      $session->statusCodeEquals(200);
    }
    $this->drupalGet('admin/config/ai/explorers/styleguide_explorer');

    // Section head, label chips and a view switch.
    $session->elementExists('css', '.aie-section-head > .aie-section-title + .form-item input[name="compare"]');
    $labels = $session->elementExists('css', 'textarea[name="labels"][data-aie-label-chips]');
    $this->assertSame("billing\ntechnical", $labels->getValue());
    $session->elementExists('css', '[data-aie-label-chips-nojs]');
    $session->responseContains('ai_api_explorer/js/explorer-label-chips.js');
    $switch = $session->elementExists('css', '.aie-view-switch[role="group"][data-aie-view-switch="styleguide"][hidden]');
    $this->assertSame('one', $switch->getAttribute('data-aie-view-default'));
    $this->assertSame('[data-aie-styleguide-views]', $switch->getAttribute('data-aie-view-scope'));
    $session->elementExists('css', '.aie-view-switch button[data-aie-view="one"][aria-pressed="true"]');
    $session->elementExists('css', '.aie-view-switch button[data-aie-view="two"][aria-pressed="false"]');
    $session->elementExists('css', 'p[data-aie-view-pane="styleguide:two"]');

    // The shared library is attached.
    $session->responseContains('ai_api_explorer/css/explorer-ui.css');
    $session->responseContains('ai_api_explorer/js/explorer-ui.js');
  }

  /**
   * Tests that the run button replaces the results region over AJAX.
   */
  public function testRunButtonAjaxSettings(): void {
    $this->drupalLogin($this->drupalCreateUser(['access ai prompt']));
    $this->drupalGet('admin/config/ai/explorers/styleguide_explorer');
    $button = $this->assertSession()->elementExists('css', 'input[data-aie-run-submit]');
    $ajax = json_decode((string) $this->getSession()->getPage()->find('css', 'script[data-drupal-selector="drupal-settings-json"]')->getText(), TRUE)['ajax'] ?? [];
    $settings = $ajax[$button->getAttribute('id')] ?? NULL;
    $this->assertNotNull($settings);
    $this->assertSame('styleguide-results', $settings['wrapper']);
    $this->assertSame('none', $settings['progress']['type']);
  }

}
