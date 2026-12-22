<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_api_explorer\FunctionalJavascript;

use Drupal\Tests\ai\FunctionalJavascriptTests\BaseClassFunctionalJavascriptTests;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that a long file name does not push a recent chip out of the picker.
 *
 * @group 3586863
 * @group 3586909
 */
#[Group('ai_api_explorer')]
#[Group('3586863')]
#[Group('3586909')]
#[RunTestsInSeparateProcesses]
final class InputPickerLongNameTest extends BaseClassFunctionalJavascriptTests {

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
   * The explorer, which picks audio.
   */
  private const PATH = 'admin/config/ai/explorers/audio_to_audio_generator';

  /**
   * The picker of its audio input.
   */
  private const PICKER = '[data-drupal-selector="edit-audio"] .aie-file__choices';

  /**
   * The test model that cleans the audio it is given.
   */
  private const MODEL = 'ai_api_explorer_test_audio_to_audio__cleaner';

  /**
   * A name with nowhere to break it, so it is the chip that has to give way.
   */
  private const LONG = 'aVeryLongRecordingNameWithNoPlaceToBreakItAtAll1234567890.wav';

  /**
   * A name that fits, to compare against.
   */
  private const SHORT = 'short.wav';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // Recent files come from the run history, which is off by default.
    $this->config('ai_api_explorer.settings')->set('history.enabled', TRUE)->save();
    $this->drupalLogin($this->drupalCreateUser(['access ai prompt']));
  }

  /**
   * Returns the path of an audio file with the given name.
   */
  private function audioFile(string $name): string {
    $file_system = \Drupal::service('file_system');
    $path = $file_system->getTempDirectory() . '/' . $name;
    $sample = \Drupal::service('extension.list.module')->getPath('ai_api_explorer_test') . '/assets/sample.wav';
    file_put_contents($path, file_get_contents($sample));
    return $file_system->realpath($path) ?: $path;
  }

  /**
   * Uploads one audio file and runs the explorer on it, so it stays around.
   */
  private function process(string $name): void {
    $session = $this->assertSession();
    $page = $this->getSession()->getPage();
    $this->drupalGet(self::PATH);
    // Once there is a recent file the picker starts on it, and the upload
    // field is hidden until its own source is chosen.
    $upload = $session->waitForElementVisible('css', self::PICKER . ' input[value="upload"] + label');
    $this->assertNotNull($upload);
    $upload->click();
    $page->attachFileToField('files[audio_upload]', $this->audioFile($name));
    $session->assertWaitOnAjaxRequest();
    $this->assertNotNull($session->waitForElementVisible('css', '[data-drupal-selector="edit-audio"] .aie-file__preview-name'));
    $page->selectFieldOption('provider[provider_model]', self::MODEL);
    $session->assertWaitOnAjaxRequest();
    $page->pressButton('Remove noise');
    $session->assertWaitOnAjaxRequest();
    $this->assertNotNull($session->waitForElementVisible('css', '#audio-to-audio-results .aie-run'));
  }

  /**
   * Returns how the browser laid out the chip of one recent file.
   *
   * @param string $name
   *   The file name the chip shows.
   *
   * @return array
   *   How far the chip reaches past the picker, how tall it is, whether its
   *   name is cut, how it is cut, and what its title says.
   */
  private function chip(string $name): array {
    $script = 'return (() => {'
      . 'const picker = document.querySelector(' . json_encode(self::PICKER) . ');'
      . 'const chip = [...picker.querySelectorAll(".aie-file__recent")].find((item) => {'
      . 'const found = item.querySelector(".aie-file__name");'
      . 'return found && found.textContent === ' . json_encode($name) . ';'
      . '});'
      . 'if (!chip) { return null; }'
      . 'const label = chip.querySelector("label");'
      . 'const found = chip.querySelector(".aie-file__name");'
      . 'const box = label.getBoundingClientRect();'
      . 'return {'
      . 'pastPicker: Math.round(box.right - picker.getBoundingClientRect().right),'
      . 'height: Math.round(box.height),'
      . 'cut: found.scrollWidth > found.clientWidth + 1,'
      . 'ending: window.getComputedStyle(found).textOverflow,'
      . 'title: label.getAttribute("title")'
      . '};})();';
    $chip = $this->getSession()->evaluateScript($script);
    $this->assertIsArray($chip, 'No chip for ' . $name);
    return $chip;
  }

  /**
   * Tests that a long name is cut and a short one is left alone.
   */
  public function testLongNameStaysInThePicker(): void {
    $this->process(self::LONG);
    $this->process(self::SHORT);

    // Both files are offered as recent files now.
    $this->drupalGet(self::PATH);
    $this->assertNotNull($this->assertSession()->waitForElementVisible('css', self::PICKER . ' .aie-file__name'));
    $this->takeScreenshot('1_recent_files');

    $long = $this->chip(self::LONG);
    $short = $this->chip(self::SHORT);

    // The long name is cut with an ellipsis and its chip stays inside the
    // picker, on one line: as tall as the chip of a name that fits.
    $this->assertLessThanOrEqual(0, $long['pastPicker']);
    $this->assertSame($short['height'], $long['height']);
    $this->assertTrue($long['cut']);
    $this->assertSame('ellipsis', $long['ending']);

    // Nothing is lost: the whole name is one hover away.
    $this->assertSame(self::LONG . ', from Audio to Audio', $long['title']);

    // A name that fits is shown whole, as before.
    $this->assertFalse($short['cut']);
    $this->assertLessThan(0, $short['pastPicker']);
  }

}
