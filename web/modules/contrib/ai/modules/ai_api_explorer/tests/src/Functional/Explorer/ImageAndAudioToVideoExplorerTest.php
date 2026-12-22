<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_api_explorer\Functional\Explorer;

use Drupal\Core\File\FileExists;
use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\ai_api_explorer\Traits\CodeExampleAssertionsTrait;
use Drupal\Tests\ai_api_explorer\Traits\StoredFileNameTrait;
use Drupal\ai\OperationType\GenericType\VideoFile;
use Drupal\ai\OperationType\ImageAndAudioToVideo\ImageAndAudioToVideoInterface;
use Drupal\ai\OperationType\ImageAndAudioToVideo\ImageAndAudioToVideoOutput;
use Drupal\ai_api_explorer\Entity\ExplorerRunInterface;
use Drupal\file\FileInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the Image and Audio to Video explorer.
 */
#[Group('ai_api_explorer')]
#[RunTestsInSeparateProcesses]
final class ImageAndAudioToVideoExplorerTest extends BrowserTestBase {

  use CodeExampleAssertionsTrait;
  use StoredFileNameTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['ai', 'ai_api_explorer', 'ai_api_explorer_test'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'default_admin';

  /**
   * The explorer path.
   */
  private const PATH = 'admin/config/ai/explorers/image_and_audio_to_video_generator';

  /**
   * The test provider.
   */
  private const PROVIDER = 'ai_api_explorer_test_image_and_audio_to_video';

  /**
   * The results region.
   */
  private const RESULTS = '#image-and-audio-to-video-results';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // Runs are checked in storage, and the history is off by default.
    $this->config('ai_api_explorer.settings')->set('history.enabled', TRUE)->save();
    $this->drupalLogin($this->drupalCreateUser(['access ai prompt']));
  }

  /**
   * Copies a fixture to a file with the given name and returns its path.
   */
  private function fixture(string $source, string $name): string {
    $file_system = \Drupal::service('file_system');
    return $file_system->realpath($file_system->copy($source, 'public://' . $name, FileExists::Replace));
  }

  /**
   * Uploads a 360 × 240 PNG and a WAV under the given names and runs them.
   *
   * The image name picks the answer of the test provider.
   */
  private function generate(string $image, string $audio = 'welcome.wav', string $model = 'poster'): void {
    $this->drupalGet(self::PATH);
    $this->submitForm([
      'image[choice]' => 'upload',
      'files[image_upload]' => $this->fixture($this->root . '/core/tests/fixtures/files/image-1.png', $image),
      'audio[choice]' => 'upload',
      'files[audio_upload]' => $this->fixture($this->assetsDir() . '/sample.wav', $audio),
      'provider[provider_model]' => self::PROVIDER . '__' . $model,
    ], 'Generate video');
  }

  /**
   * Returns the folder of the test module's media files.
   */
  private function assetsDir(): string {
    return $this->root . '/' . \Drupal::service('extension.list.module')->getPath('ai_api_explorer_test') . '/assets';
  }

  /**
   * Returns the newest run.
   */
  private function latestRun(): ExplorerRunInterface {
    $storage = \Drupal::entityTypeManager()->getStorage('ai_api_explorer_run');
    $storage->resetCache();
    $ids = $storage->getQuery()->accessCheck(FALSE)->sort('id', 'DESC')->range(0, 1)->execute();
    $run = $storage->load(reset($ids));
    $this->assertInstanceOf(ExplorerRunInterface::class, $run);
    return $run;
  }

  /**
   * Returns a file of a run by its ID.
   */
  private function runFile(ExplorerRunInterface $run, int $fid): FileInterface {
    foreach ($run->getFiles() as $file) {
      if ((int) $file->id() === $fid) {
        return $file;
      }
    }
    $this->fail("The run has no file $fid.");
  }

  /**
   * Returns the URL of a file, as the page shows it.
   */
  private function fileUrl(FileInterface $file): string {
    return \Drupal::service('file_url_generator')->generateString($file->getFileUri());
  }

  /**
   * Tests a run: the video plays next to its image and audio, with the code.
   *
   * The second model is picked, so this also covers the model being read
   * from the wrong form field before.
   */
  public function testGenerate(): void {
    $this->drupalGet(self::PATH);
    $session = $this->assertSession();
    $session->elementExists('css', 'fieldset.aie-file[data-aie-iav-input=image] input[name="image[choice]"][value="upload"]');
    $session->elementExists('css', 'fieldset.aie-file[data-aie-iav-input=audio] input[name="audio[choice]"][value="upload"]');
    // The shape and length of the video are shown before running.
    $session->elementTextEquals('css', '[data-aie-iav-out] [data-aie-iav-shape]', 'from the image');
    $session->elementTextEquals('css', '[data-aie-iav-out] [data-aie-iav-length]', 'from the audio');
    // The picked audio plays in the picker's preview, not in a second player.
    $session->elementNotExists('css', '[data-aie-iav-listen]');
    $session->elementTextContains('css', self::RESULTS, 'No runs yet');

    $this->generate('courier.png');
    $card = self::RESULTS . ' .aie-run';
    $session->elementNotExists('css', self::RESULTS . ' .aie-run--error');
    $session->pageTextNotContains('Configuration Error');
    $session->elementTextEquals('css', "$card .aie-badge", 'Video');
    $session->elementTextEquals('css', "$card .aie-run__title", 'courier.png with welcome.wav');
    $session->elementTextContains('css', "$card .aie-run__meta", 'Test video maker · poster');
    $session->elementTextContains('css', "$card .aie-run__meta", 'MP4 · 4.21 KB');

    // The provider got the model that was picked, and its video is saved
    // as it is.
    $run = $this->latestRun();
    $this->assertSame(self::PROVIDER, $run->getProvider());
    $this->assertSame('poster', $run->getModel());
    $output = $run->getOutput();
    $this->assertCount(1, $output['videos']);
    $this->assertSame('video/mp4', $output['videos'][0]['mime']);
    $this->assertSame(['name' => 'courier.png', 'width' => 360, 'height' => 240], $output['image']);
    $video = $this->runFile($run, $output['videos'][0]['fid']);
    $this->assertSame('poster.mp4', $video->getFilename());
    $this->assertSame('video/mp4', $video->getMimeType());
    $this->assertSame(file_get_contents($this->assetsDir() . '/sample.mp4'), file_get_contents($video->getFileUri()));
    $this->assertTrue($video->isPermanent());
    // The image and the audio are kept with the run, for editing it.
    $image = $this->runFile($run, $run->getInput()['image_fid']);
    $audio = $this->runFile($run, $run->getInput()['audio_fid']);
    $this->assertSame('courier.png', $image->getFilename());
    $this->assertSame('welcome.wav', $audio->getFilename());
    $this->assertTrue($image->isPermanent());
    $this->assertTrue($audio->isPermanent());

    // The video plays in the card, in the shape of the image.
    $player = $session->elementExists('css', "$card video[data-aie-video]");
    $this->assertSame($this->fileUrl($video), $player->getAttribute('src'));
    $this->assertTrue($player->hasAttribute('controls'));
    $this->assertSame('Video made from courier.png and welcome.wav', $player->getAttribute('aria-label'));
    $this->assertSame('360', $player->getAttribute('width'));
    $this->assertSame('240', $player->getAttribute('height'));
    $download = $session->elementExists('css', "$card a[download]");
    $this->assertSame('Download MP4', $download->getText());
    $this->assertSame($this->fileUrl($video), $download->getAttribute('href'));
    $this->assertSame('poster.mp4', $download->getAttribute('download'));
    $this->drupalGet($this->getAbsoluteUrl($this->fileUrl($video)));
    $session->statusCodeEquals(200);
    $session->responseHeaderContains('Content-Type', 'video/mp4');
    $this->drupalGet(self::PATH);

    // What it was made from: the image and the audio, which can be played.
    $session->elementAttributeContains('css', "$card .aie-image-and-audio-to-video__inputs .aie-image__open img", 'src', $this->fileUrl($image));
    $session->elementAttributeContains('css', "$card .aie-image-and-audio-to-video__inputs .aie-image__open img", 'alt', 'courier.png');
    $session->elementTextContains('css', "$card .aie-image-and-audio-to-video__inputs", 'courier.png');
    $session->elementTextContains('css', "$card .aie-image-and-audio-to-video__inputs", '360 × 240');
    $session->elementAttributeContains('css', "$card .aie-image-and-audio-to-video__inputs [data-aie-player] [data-aie-play]", 'aria-label', 'Play welcome.wav');
    $session->elementAttributeContains('css', "$card .aie-image-and-audio-to-video__inputs [data-aie-player] audio", 'src', $this->fileUrl($audio));

    $code = $this->codeFromElement($session->elementExists('css', "$card .aie-code__pre"));
    $this->assertValidCodeExample($code, [
      'provider' => ImageAndAudioToVideoInterface::class,
      'output' => ImageAndAudioToVideoOutput::class,
      'video' => VideoFile::class,
    ]);
    $this->assertStringContainsString("->createInstance('" . self::PROVIDER . "');", $code);
    $this->assertStringContainsString("\$image = new ImageFile(file_get_contents('path/to/courier.png'), 'image/png', 'courier.png');", $code);
    $this->assertStringContainsString("\$audio = new AudioFile(file_get_contents('path/to/welcome.wav'), 'audio/x-wav', 'welcome.wav');", $code);
    $this->assertStringContainsString('$input = new ImageAndAudioToVideoInput($image, $audio);', $code);
    $this->assertStringContainsString("\$output = \$provider->imageAndAudioToVideo(\$input, 'poster', ['my_module']);", $code);
    $this->assertStringContainsString("\$file = \$video->getAsFileEntity('public://ai-video/', 'poster.mp4');", $code);
  }

  /**
   * Tests a video sent without a name or a video MIME type.
   *
   * The explorer passed the whole list of videos to saveData() before, and
   * showed the TypeError as "Configuration Error" (#3551584).
   */
  public function testVideoWithoutType(): void {
    $this->generate('raw.png');
    $session = $this->assertSession();
    $session->elementNotExists('css', self::RESULTS . ' .aie-run--error');
    $session->pageTextNotContains('Configuration Error');
    $run = $this->latestRun();
    $video = $this->runFile($run, $run->getOutput()['videos'][0]['fid']);
    $this->assertSame('raw.mp4', $video->getFilename());
    $this->assertSame('video/mp4', $video->getMimeType());
    $this->assertSame(file_get_contents($this->assetsDir() . '/sample.mp4'), file_get_contents($video->getFileUri()));
    $session->elementAttributeContains('css', self::RESULTS . ' .aie-run video', 'src', $this->fileUrl($video));
  }

  /**
   * Tests that a failed run keeps the provider's message, with Retry.
   */
  public function testFailure(): void {
    $this->generate('fail.png');
    $session = $this->assertSession();
    $error = self::RESULTS . ' .aie-run--error';
    $session->elementTextContains('css', $error, 'The test video maker could not render the video.');
    $session->elementExists('css', "$error [data-aie-rerun]");
    $session->elementTextEquals('css', "$error .aie-run__title", 'fail.png with welcome.wav');
    $session->pageTextNotContains('Configuration Error');
    $session->elementNotExists('css', "$error video");
  }

  /**
   * Tests a response without a video.
   */
  public function testNoVideo(): void {
    $this->generate('empty.png');
    $this->assertSession()->elementTextContains('css', self::RESULTS . ' .aie-run--error', 'The provider returned no video.');
  }

  /**
   * Tests that the messages the explorer writes for a failed run translate.
   */
  public function testErrorIsTranslated(): void {
    // Custom strings stand in for a translation, without the locale module.
    $this->writeSettings([
      'settings' => [
        'locale_custom_strings_en' => (object) [
          'value' => ['' => ['The provider returned no video.' => 'No video came back.']],
          'required' => TRUE,
        ],
      ],
    ]);
    $this->generate('empty.png');
    $this->assertSession()->elementTextContains('css', self::RESULTS . ' .aie-run--error', 'No video came back.');
    $runs = \Drupal::entityTypeManager()->getStorage('ai_api_explorer_run')->loadMultiple();
    $run = end($runs);
    $this->assertInstanceOf(ExplorerRunInterface::class, $run);
    $this->assertSame('No video came back.', $run->getError());
  }

  /**
   * Tests that file names show as text.
   */
  public function testMarkupIsEscaped(): void {
    $this->generate('<i>it\'s.png', '<u>voice.wav');
    $image = $this->storedFileName('<i>it\'s.png');
    $audio = $this->storedFileName('<u>voice.wav');
    $session = $this->assertSession();
    $card = self::RESULTS . ' .aie-run';
    $session->elementNotExists('css', "$card i");
    $session->elementNotExists('css', "$card u");
    $session->elementTextEquals('css', "$card .aie-run__title", "$image with $audio");
    $session->elementTextContains('css', "$card .aie-image-and-audio-to-video__inputs", $image);
    $session->elementAttributeContains('css', "$card video", 'aria-label', "Video made from $image and $audio");
    $session->elementAttributeContains('css', "$card [data-aie-player] [data-aie-play]", 'aria-label', "Play $audio");
    $this->assertStringContainsString("'path/to/" . addcslashes($image, "'\\") . "'", $this->codeFromElement($session->elementExists('css', "$card .aie-code__pre")));
  }

  /**
   * Tests that both files are required.
   */
  public function testFilesRequired(): void {
    $this->drupalGet(self::PATH);
    $this->submitForm([
      'image[choice]' => 'upload',
      'audio[choice]' => 'upload',
      'provider[provider_model]' => self::PROVIDER . '__talker',
    ], 'Generate video');
    $session = $this->assertSession();
    $session->pageTextContains('Image: pick or upload a file.');
    $session->pageTextContains('Audio: pick or upload a file.');
    $this->assertCount(0, \Drupal::entityTypeManager()->getStorage('ai_api_explorer_run')->loadMultiple());
  }

  /**
   * Tests that editing a run restores its image, audio and model.
   */
  public function testEditRun(): void {
    $this->generate('courier.png', 'welcome.wav', 'talker');
    $first = $this->latestRun();
    $input = $first->getInput();

    $edit = $this->getSession()->getPage()->find('css', self::RESULTS . ' .aie-run a[aria-label="Edit and run again"]');
    $this->drupalGet($this->getAbsoluteUrl($edit->getAttribute('href')));
    $session = $this->assertSession();
    $session->checkboxChecked('edit-image-choice-recent' . $input['image_fid']);
    $session->checkboxChecked('edit-audio-choice-recent' . $input['audio_fid']);
    $session->fieldValueEquals('provider[provider_model]', self::PROVIDER . '__talker');

    // Running it again uses the same files.
    $this->submitForm([], 'Generate video');
    $second = $this->latestRun();
    $this->assertNotSame($first->id(), $second->id());
    $this->assertSame($input['image_fid'], $second->getInput()['image_fid']);
    $this->assertSame($input['audio_fid'], $second->getInput()['audio_fid']);
    $this->assertSame('talker', $second->getModel());
    $this->assertCount(2, $this->getSession()->getPage()->findAll('css', self::RESULTS . ' .aie-run'));
  }

  /**
   * Tests "Use as source" links: the file goes to the input of its kind.
   */
  public function testUseAsSource(): void {
    $this->generate('courier.png');
    $first = $this->latestRun();
    $audio_fid = $first->getInput()['audio_fid'];
    $this->drupalGet(self::PATH, ['query' => ['source' => $first->uuid(), 'file' => $audio_fid]]);
    $this->assertSession()->checkboxChecked('edit-audio-choice-recent' . $audio_fid);
    $this->submitForm(['provider[provider_model]' => self::PROVIDER . '__talker'], 'Generate video');
    $this->assertSame($first->id(), $this->latestRun()->getSource()?->id());

    $image_fid = $first->getInput()['image_fid'];
    $this->drupalGet(self::PATH, ['query' => ['source' => $first->uuid(), 'file' => $image_fid]]);
    $this->assertSession()->checkboxChecked('edit-image-choice-recent' . $image_fid);
  }

  /**
   * Tests that the explorer works with run history off.
   */
  public function testHistoryOff(): void {
    $this->config('ai_api_explorer.settings')->set('history.enabled', FALSE)->save();
    $this->generate('courier.png');
    $session = $this->assertSession();
    $session->elementTextEquals('css', self::RESULTS . ' .aie-run .aie-badge', 'Video');
    $session->elementExists('css', self::RESULTS . ' .aie-run video[data-aie-video]');
    $session->elementNotExists('css', self::RESULTS . ' .aie-run a[aria-label="Edit and run again"]');
    $this->assertCount(0, \Drupal::entityTypeManager()->getStorage('ai_api_explorer_run')->loadMultiple());
  }

}
