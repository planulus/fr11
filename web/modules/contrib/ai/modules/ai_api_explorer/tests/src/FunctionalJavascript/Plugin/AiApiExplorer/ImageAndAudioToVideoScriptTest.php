<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_api_explorer\FunctionalJavascript\Plugin\AiApiExplorer;

use Drupal\Tests\ai\FunctionalJavascriptTests\BaseClassFunctionalJavascriptTests;
use Drupal\Tests\media\Traits\MediaTypeCreationTrait;
use Drupal\file\Entity\File;
use Drupal\media\Entity\Media;
use Drupal\media\MediaTypeInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the script of the Image and Audio to Video explorer in a browser.
 *
 * @group 3586418
 */
#[Group('ai_api_explorer')]
#[Group('3586418')]
#[RunTestsInSeparateProcesses]
final class ImageAndAudioToVideoScriptTest extends BaseClassFunctionalJavascriptTests {

  use MediaTypeCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'ai',
    'ai_api_explorer',
    'ai_api_explorer_test',
    'media',
    'media_library',
  ];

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
  private const PATH = 'admin/config/ai/explorers/image_and_audio_to_video_generator';

  /**
   * Tests how Output shows the length of the picked audio.
   *
   * It is the format of the input picker's card, rounded before it is split
   * into minutes and seconds, so a length just under a full minute never
   * shows 60 seconds.
   */
  public function testAudioLength(): void {
    $this->drupalLogin($this->drupalCreateUser(['access ai prompt']));
    $this->drupalGet(self::PATH);
    $this->assertSession()->elementTextEquals('css', '[data-aie-iav-length]', 'from the audio');

    $lengths = [
      '8' => '0:08',
      '59.4' => '0:59',
      '59.97' => '1:00',
      '64.2' => '1:04',
      '119.6' => '2:00',
      '600' => '10:00',
      '3725' => '1:02:05',
    ];
    foreach ($lengths as $seconds => $expected) {
      // Output reads the player in the picker's preview once the browser has
      // read the file. The player is shown and its length set here, so no
      // audio of each length is needed.
      $this->getSession()->executeScript(<<<JS
        (() => {
          const preview = document.querySelector('[data-aie-iav-input="audio"] .aie-file__preview');
          const audio = preview.querySelector('audio');
          preview.hidden = false;
          audio.hidden = false;
          audio.setAttribute('src', 'about:blank');
          Object.defineProperty(audio, 'readyState', { configurable: true, value: 1 });
          Object.defineProperty(audio, 'duration', { configurable: true, value: $seconds });
          audio.dispatchEvent(new Event('loadedmetadata'));
        })();
        JS);
      $this->assertSame($expected, $this->getSession()->evaluateScript('document.querySelector("[data-aie-iav-length]").textContent'), "Output length of $seconds seconds");
    }
    $this->takeScreenshot('1_audio_length');
  }

  /**
   * Tests that media library picks show in Output.
   *
   * The media library sets the preview on its part of the picker, without a
   * change event. Covers pick, replace, Clear and switching to Upload and
   * back, for the image and the audio.
   */
  public function testMediaLibraryPicks(): void {
    $image = $this->createMediaType('image', ['id' => 'image']);
    $audio = $this->createMediaType('audio_file', ['id' => 'audio']);
    $this->createMediaItem($image, 'Portrait', $this->createPng('portrait.png', 240, 360));
    $this->createMediaItem($image, 'Wide', $this->createPng('wide.png', 320, 180));
    $this->createMediaItem($audio, 'Voice', $this->createWav('voice.wav', 1.0));
    $this->createMediaItem($audio, 'Longer', $this->createWav('longer.wav', 2.5));
    $this->drupalLogin($this->drupalCreateUser(['access ai prompt', 'view media']));
    $this->drupalGet(self::PATH);

    // Pick, then replace the image.
    $this->choose('image', 'media');
    $this->pickMedia('image', 'Portrait');
    $this->assertOutput('shape', '2:3 portrait · 240 × 360');
    $this->pickMedia('image', 'Wide');
    $this->assertOutput('shape', '16:9 landscape · 320 × 180');

    // Pick, then replace the audio: Output shows the length the picker's
    // card shows.
    $this->choose('audio', 'media');
    $this->pickMedia('audio', 'Voice');
    $this->assertOutput('length', '0:01');
    $this->assertSession()->elementTextContains('css', '[data-aie-iav-input="audio"] .aie-file__preview-meta', '0:01');
    $this->pickMedia('audio', 'Longer');
    $this->assertOutput('length', '0:03');
    $this->assertSession()->elementTextContains('css', '[data-aie-iav-input="audio"] .aie-file__preview-meta', '0:03');
    $this->takeScreenshot('2_media_picked');

    // Upload has no file yet; back to the media library, the pick is back.
    $this->choose('audio', 'upload');
    $this->assertOutput('length', 'from the audio');
    $this->choose('audio', 'media');
    $this->assertOutput('length', '0:03');
    $this->choose('image', 'upload');
    $this->assertOutput('shape', 'from the image');
    $this->choose('image', 'media');
    $this->assertOutput('shape', '16:9 landscape · 320 × 180');

    // Clear takes the picks back.
    $this->clear('audio');
    $this->assertOutput('length', 'from the audio');
    $this->clear('image');
    $this->assertOutput('shape', 'from the image');
    $this->takeScreenshot('3_cleared');
  }

  /**
   * Clicks a source of a picker, such as "media" or "upload".
   */
  private function choose(string $kind, string $value): void {
    $label = $this->getSession()->getPage()->find('css', '[data-aie-iav-input="' . $kind . '"] .aie-file__choices input[value="' . $value . '"] + label');
    $this->assertNotNull($label, "$kind: $value");
    $label->click();
  }

  /**
   * Picks a media item by name in the media library dialog of a picker.
   */
  private function pickMedia(string $kind, string $name): void {
    $session = $this->assertSession();
    $session->elementExists('css', '[data-aie-iav-input="' . $kind . '"] [data-aie-file-media] a.aie-file__choose')->click();
    $this->assertNotNull($session->waitForElementVisible('css', '.js-media-library-item'));
    $item = $this->getSession()->getPage()->find('xpath', '//*[contains(@class, "js-media-library-item")][.//*[contains(text(), "' . $name . '")]]');
    $this->assertNotNull($item, $name);
    $item->find('css', 'input[type="checkbox"]')->click();
    $session->elementExists('css', '.ui-dialog-buttonpane')->pressButton('Insert selected');
    $session->assertWaitOnAjaxRequest();
    $this->assertJsCondition('!document.querySelector(".media-library-widget-modal")');
  }

  /**
   * Clears the media library pick of a picker.
   */
  private function clear(string $kind): void {
    $this->assertSession()->elementExists('css', '[data-aie-iav-input="' . $kind . '"] .aie-file__clear')->click();
  }

  /**
   * Waits until a line of Output shows the expected text.
   */
  private function assertOutput(string $line, string $expected): void {
    $selector = json_encode('[data-aie-iav-' . $line . ']');
    $this->assertJsCondition('document.querySelector(' . $selector . ').textContent === ' . json_encode($expected), 10000, "Output $line: $expected");
  }

  /**
   * Creates a media item of a type with a file.
   */
  private function createMediaItem(MediaTypeInterface $type, string $name, File $file): void {
    $field = $type->getSource()->getConfiguration()['source_field'];
    Media::create([
      'bundle' => $type->id(),
      'name' => $name,
      $field => ['target_id' => $file->id()] + ($type->getSource()->getPluginId() === 'image' ? ['alt' => $name] : []),
    ])->save();
  }

  /**
   * Creates a PNG of a size, saved as a file.
   */
  private function createPng(string $name, int $width, int $height): File {
    $image = imagecreatetruecolor($width, $height);
    imagepng($image, \Drupal::service('file_system')->realpath('public://') . '/' . $name);
    return $this->saveFile('public://' . $name);
  }

  /**
   * Creates a WAV of a length in seconds: 8 kHz, 8-bit mono, saved as a file.
   */
  private function createWav(string $name, float $seconds): File {
    // PCM, one channel, 8000 samples and bytes a second, 8 bits a sample.
    $chunks = [
      'fmt ' => pack('vvVVvv', 1, 1, 8000, 8000, 1, 8),
      'data' => str_repeat(chr(128), (int) (8000 * $seconds)),
    ];
    $body = 'WAVE';
    foreach ($chunks as $id => $chunk) {
      $body .= $id . pack('V', strlen($chunk)) . $chunk;
    }
    file_put_contents('public://' . $name, 'RIFF' . pack('V', strlen($body)) . $body);
    return $this->saveFile('public://' . $name);
  }

  /**
   * Saves a permanent file entity for a URI.
   */
  private function saveFile(string $uri): File {
    $file = File::create(['uri' => $uri]);
    $file->setPermanent();
    $file->save();
    return $file;
  }

}
