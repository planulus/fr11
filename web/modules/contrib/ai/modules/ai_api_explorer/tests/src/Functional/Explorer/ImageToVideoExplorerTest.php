<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_api_explorer\Functional\Explorer;

use Drupal\Core\File\FileExists;
use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\ai_api_explorer\Traits\CodeExampleAssertionsTrait;
use Drupal\Tests\ai_api_explorer\Traits\StoredFileNameTrait;
use Drupal\ai\OperationType\GenericType\VideoFile;
use Drupal\ai\OperationType\ImageToVideo\ImageToVideoInterface;
use Drupal\ai\OperationType\ImageToVideo\ImageToVideoOutput;
use Drupal\ai_api_explorer\Entity\ExplorerRunInterface;
use Drupal\ai_api_explorer_test\Plugin\AiProvider\TestImageToVideoProvider;
use Drupal\file\FileInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the Image to Video explorer.
 */
#[Group('ai_api_explorer')]
#[RunTestsInSeparateProcesses]
final class ImageToVideoExplorerTest extends BrowserTestBase {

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
  private const PATH = 'admin/config/ai/explorers/image_to_video_generator';

  /**
   * The test provider.
   */
  private const PROVIDER = 'ai_api_explorer_test_image_to_video';

  /**
   * The results region.
   */
  private const RESULTS = '#image-to-video-results';

  /**
   * A prompt that describes the motion.
   */
  private const PROMPT = 'The camera slowly circles the subject';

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
   * Uploads a 360 × 240 PNG under the given name and runs it.
   *
   * The image name picks the answer of the test provider.
   */
  private function generate(string $image, string $prompt = '', string $model = 'still'): void {
    $this->drupalGet(self::PATH);
    $edit = [
      'image[choice]' => 'upload',
      'files[image_upload]' => $this->fixture($this->root . '/core/tests/fixtures/files/image-1.png', $image),
      'provider[provider_model]' => self::PROVIDER . '__' . $model,
      'prompt' => $prompt,
    ];
    $this->submitForm($edit, 'Generate video');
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
   * Returns the prompt the test provider got with the last request.
   */
  private function sentPrompt(): ?string {
    \Drupal::state()->resetCache();
    return \Drupal::state()->get(TestImageToVideoProvider::PROMPT_STATE);
  }

  /**
   * Tests a run without a prompt: the video plays next to its image.
   *
   * The second model is picked, so the model is read from the right field.
   */
  public function testGenerate(): void {
    $this->drupalGet(self::PATH);
    $session = $this->assertSession();
    $session->elementExists('css', 'fieldset.aie-file[data-aie-i2v-input=image] input[name="image[choice]"][value="upload"]');
    // The shape of the video is shown before running.
    $session->elementTextEquals('css', '[data-aie-i2v-out] [data-aie-i2v-shape]', 'from the image');
    $session->elementTextEquals('css', '[data-aie-i2v-out] [data-aie-i2v-length]', 'set by the model');
    $session->elementTextContains('css', self::RESULTS, 'No runs yet');

    $this->generate('courier.png');
    $card = self::RESULTS . ' .aie-run';
    $session->elementNotExists('css', self::RESULTS . ' .aie-run--error');
    $session->elementTextEquals('css', "$card .aie-badge", 'Video');
    $session->elementTextEquals('css', "$card .aie-run__title", 'courier.png');
    $session->elementTextContains('css', "$card .aie-run__meta", 'Test animator · still');
    $session->elementTextContains('css', "$card .aie-run__meta", 'MP4 · 4.21 KB');
    $session->elementTextEquals('css', "$card .aie-image-to-video__prompt--none", 'No prompt');

    // The provider got the model that was picked and no prompt, and its
    // video is saved as it is.
    $run = $this->latestRun();
    $this->assertSame(self::PROVIDER, $run->getProvider());
    $this->assertSame('still', $run->getModel());
    $this->assertNull($this->sentPrompt());
    $output = $run->getOutput();
    $this->assertNull($output['prompt']);
    $this->assertCount(1, $output['videos']);
    $this->assertSame('video/mp4', $output['videos'][0]['mime']);
    $this->assertSame(['name' => 'courier.png', 'width' => 360, 'height' => 240], $output['image']);
    $video = $this->runFile($run, $output['videos'][0]['fid']);
    $this->assertSame('still.mp4', $video->getFilename());
    $this->assertSame('video/mp4', $video->getMimeType());
    $this->assertSame(file_get_contents($this->assetsDir() . '/sample.mp4'), file_get_contents($video->getFileUri()));
    $this->assertTrue($video->isPermanent());
    // The image is kept with the run, for editing it.
    $image = $this->runFile($run, $run->getInput()['image_fid']);
    $this->assertSame('courier.png', $image->getFilename());
    $this->assertTrue($image->isPermanent());

    // The video plays in the card, in the shape of the image.
    $player = $session->elementExists('css', "$card video[data-aie-video]");
    $this->assertSame($this->fileUrl($video), $player->getAttribute('src'));
    $this->assertTrue($player->hasAttribute('controls'));
    $this->assertSame('Video made from courier.png', $player->getAttribute('aria-label'));
    $this->assertSame('360', $player->getAttribute('width'));
    $this->assertSame('240', $player->getAttribute('height'));
    $download = $session->elementExists('css', "$card a[download]");
    $this->assertSame('Download MP4', $download->getText());
    $this->assertSame($this->fileUrl($video), $download->getAttribute('href'));
    $this->assertSame('still.mp4', $download->getAttribute('download'));
    $session->elementAttributeContains('css', "$card .aie-image-to-video__inputs .aie-image__open img", 'src', $this->fileUrl($image));
    $session->elementAttributeContains('css', "$card .aie-image-to-video__inputs .aie-image__open img", 'alt', 'courier.png');
    $session->elementTextContains('css', "$card .aie-image-to-video__inputs", '360 × 240');

    $code = $this->codeFromElement($session->elementExists('css', "$card .aie-code__pre"));
    $this->assertValidCodeExample($code, [
      'provider' => ImageToVideoInterface::class,
      'output' => ImageToVideoOutput::class,
      'video' => VideoFile::class,
    ]);
    $this->assertStringContainsString("->createInstance('" . self::PROVIDER . "');", $code);
    $this->assertStringContainsString("\$image = new ImageFile(file_get_contents('path/to/courier.png'), 'image/png', 'courier.png');", $code);
    $this->assertStringContainsString('$input = new ImageToVideoInput($image);', $code);
    $this->assertStringNotContainsString('setPrompt', $code);
    $this->assertStringContainsString("\$output = \$provider->imageToVideo(\$input, 'still', ['my_module']);", $code);
    $this->assertStringContainsString("\$file = \$video->getAsFileEntity('public://ai-video/', 'still.mp4');", $code);

    $this->drupalGet($this->getAbsoluteUrl($this->fileUrl($video)));
    $session->statusCodeEquals(200);
    $session->responseHeaderContains('Content-Type', 'video/mp4');
  }

  /**
   * Tests that the prompt reaches the provider and shows with the run.
   */
  public function testPrompt(): void {
    $this->drupalGet(self::PATH);
    $session = $this->assertSession();
    $session->fieldExists('prompt');

    $this->generate('courier.png', '  ' . self::PROMPT . "\n");
    $card = self::RESULTS . ' .aie-run';
    $this->assertSame(self::PROMPT, $this->sentPrompt());
    $run = $this->latestRun();
    $this->assertSame(self::PROMPT, $run->getInput()['prompt']);
    $this->assertSame(self::PROMPT, $run->getOutput()['prompt']);
    $session->elementTextEquals('css', "$card .aie-run__title", self::PROMPT);
    $session->elementTextEquals('css', "$card .aie-image-to-video__prompt", self::PROMPT);
    $session->elementNotExists('css', "$card .aie-image-to-video__prompt--none");
    $session->elementAttributeContains('css', "$card video", 'aria-label', 'Video made from courier.png: ' . self::PROMPT);
    $code = $this->codeFromElement($session->elementExists('css', "$card .aie-code__pre"));
    $this->assertStringContainsString("\$input->setPrompt('" . self::PROMPT . "');", $code);
    $this->assertValidCodeExample($code, [
      'provider' => ImageToVideoInterface::class,
      'output' => ImageToVideoOutput::class,
      'video' => VideoFile::class,
    ]);
  }

  /**
   * Tests a video sent without a name or a video MIME type.
   */
  public function testVideoWithoutType(): void {
    $this->generate('raw.png');
    $session = $this->assertSession();
    $session->elementNotExists('css', self::RESULTS . ' .aie-run--error');
    $run = $this->latestRun();
    $video = $this->runFile($run, $run->getOutput()['videos'][0]['fid']);
    $this->assertSame('raw.mp4', $video->getFilename());
    $this->assertSame('video/mp4', $video->getMimeType());
    $session->elementAttributeContains('css', self::RESULTS . ' .aie-run video', 'src', $this->fileUrl($video));
  }

  /**
   * Tests that a failed run keeps the provider's message, with Retry.
   */
  public function testFailure(): void {
    $this->generate('fail.png');
    $session = $this->assertSession();
    $error = self::RESULTS . ' .aie-run--error';
    $session->elementTextContains('css', $error, 'The test animator could not render the video.');
    $session->elementExists('css', "$error [data-aie-rerun]");
    $session->elementTextEquals('css', "$error .aie-run__title", 'fail.png');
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
    $this->assertSame('No video came back.', $this->latestRun()->getError());
  }

  /**
   * Tests that file names and prompts show as text.
   */
  public function testMarkupIsEscaped(): void {
    $this->generate('<i>it\'s.png', '<u>spin</u> it\'s');
    $name = $this->storedFileName('<i>it\'s.png');
    $session = $this->assertSession();
    $card = self::RESULTS . ' .aie-run';
    $session->elementNotExists('css', "$card i");
    $session->elementNotExists('css', "$card u");
    $session->elementTextEquals('css', "$card .aie-run__title", '<u>spin</u> it\'s');
    $session->elementTextContains('css', "$card .aie-image-to-video__prompt", '<u>spin</u> it\'s');
    $session->elementAttributeContains('css', "$card video", 'aria-label', "Video made from $name: <u>spin</u> it's");
    $code = $this->codeFromElement($session->elementExists('css', "$card .aie-code__pre"));
    $this->assertStringContainsString("'path/to/" . addcslashes($name, "'\\") . "'", $code);
    $this->assertStringContainsString("\$input->setPrompt('<u>spin</u> it\\'s');", $code);
    // An apostrophe in the file name or the prompt keeps the example valid.
    $this->assertValidCodeExample($code, [
      'provider' => ImageToVideoInterface::class,
      'output' => ImageToVideoOutput::class,
      'video' => VideoFile::class,
    ]);
  }

  /**
   * Tests that the image is required.
   */
  public function testImageRequired(): void {
    $this->drupalGet(self::PATH);
    $this->submitForm([
      'image[choice]' => 'upload',
      'provider[provider_model]' => self::PROVIDER . '__motion',
    ], 'Generate video');
    $this->assertSession()->pageTextContains('Image: pick or upload a file.');
    $this->assertCount(0, \Drupal::entityTypeManager()->getStorage('ai_api_explorer_run')->loadMultiple());
  }

  /**
   * Tests that editing a run restores its image, prompt and model.
   */
  public function testEditRun(): void {
    $this->generate('courier.png', self::PROMPT, 'motion');
    $first = $this->latestRun();
    $input = $first->getInput();

    $edit = $this->getSession()->getPage()->find('css', self::RESULTS . ' .aie-run a[aria-label="Edit and run again"]');
    $this->drupalGet($this->getAbsoluteUrl($edit->getAttribute('href')));
    $session = $this->assertSession();
    $session->checkboxChecked('edit-image-choice-recent' . $input['image_fid']);
    $session->fieldValueEquals('provider[provider_model]', self::PROVIDER . '__motion');
    $session->fieldValueEquals('prompt', self::PROMPT);

    // Running it again uses the same image.
    $this->submitForm([], 'Generate video');
    $second = $this->latestRun();
    $this->assertNotSame($first->id(), $second->id());
    $this->assertSame($input['image_fid'], $second->getInput()['image_fid']);
    $this->assertSame($input['prompt'], $second->getInput()['prompt']);
    $this->assertSame('motion', $second->getModel());
    $this->assertCount(2, $this->getSession()->getPage()->findAll('css', self::RESULTS . ' .aie-run'));
  }

  /**
   * Tests a "Use as source" link: an image of another run fills the image.
   */
  public function testUseAsSource(): void {
    $this->generate('courier.png');
    $first = $this->latestRun();
    $image_fid = $first->getInput()['image_fid'];
    $this->drupalGet(self::PATH, ['query' => ['source' => $first->uuid(), 'file' => $image_fid]]);
    $this->assertSession()->checkboxChecked('edit-image-choice-recent' . $image_fid);
    $this->submitForm(['provider[provider_model]' => self::PROVIDER . '__motion'], 'Generate video');
    $this->assertSame($first->id(), $this->latestRun()->getSource()?->id());

    // A video is not an image, so it does not fill the input.
    $video_fid = $first->getOutput()['videos'][0]['fid'];
    $this->drupalGet(self::PATH, ['query' => ['source' => $first->uuid(), 'file' => $video_fid]]);
    $this->assertSession()->elementNotExists('css', 'input[name="image[choice]"][value="recent' . $video_fid . '"]:checked');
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
