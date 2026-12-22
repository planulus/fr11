<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_api_explorer\Functional\Explorer;

use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\ai_api_explorer\Traits\CodeExampleAssertionsTrait;
use Drupal\Tests\media\Traits\MediaTypeCreationTrait;
use Drupal\ai\OperationType\GenericType\ImageFile;
use Drupal\ai\OperationType\TextToImage\TextToImageOutput;
use Drupal\ai_api_explorer\Entity\ExplorerRunInterface;
use Drupal\ai_api_explorer\Entity\ExplorerRunStatus;
use Drupal\ai_api_explorer_test\Plugin\AiProvider\TestTextToImageProvider;
use Drupal\file\Entity\File;
use Drupal\media\Entity\Media;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the Text to Image explorer.
 */
#[Group('ai_api_explorer')]
#[RunTestsInSeparateProcesses]
final class TextToImageExplorerTest extends BrowserTestBase {

  use CodeExampleAssertionsTrait;
  use MediaTypeCreationTrait;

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
  private const PATH = 'admin/config/ai/explorers/text_to_image_generator';

  /**
   * The test provider and its model that takes every size.
   */
  private const PAINTER = 'ai_api_explorer_test_text_to_image__painter';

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
   * Generates images.
   *
   * @param string $prompt
   *   The prompt.
   * @param array $settings
   *   Other form values, such as size, quality, format and count.
   * @param string $model
   *   The provider and model.
   */
  private function generate(string $prompt, array $settings = [], string $model = self::PAINTER): void {
    $this->drupalGet(self::PATH);
    // The image settings follow the model the form showed, so pick it first.
    $this->submitForm(['provider[provider_model]' => $model], 'Generate');
    $this->submitForm(['prompt' => $prompt, 'provider[provider_model]' => $model] + $settings, 'Generate');
  }

  /**
   * Returns the newest run.
   */
  private function newestRun(): ExplorerRunInterface {
    $runs = \Drupal::entityTypeManager()->getStorage('ai_api_explorer_run')->loadByProperties(['explorer' => 'text_to_image_generator']);
    $this->assertNotEmpty($runs);
    $run = end($runs);
    assert($run instanceof ExplorerRunInterface);
    return $run;
  }

  /**
   * Tests generating images in a chosen size, quality and format.
   */
  public function testGenerate(): void {
    $this->generate('A <b>lighthouse</b> at dusk', [
      'size' => '1024x1536',
      'quality' => 'low',
      'format' => 'jpeg',
      'count' => 2,
    ]);
    $session = $this->assertSession();
    $session->elementsCount('css', '#text-to-image-results .aie-run .aie-image', 2);
    // The prompt shows as text.
    $session->elementNotExists('css', '#text-to-image-results .aie-run__title b');
    $session->elementTextContains('css', '#text-to-image-results .aie-run__title', 'A <b>lighthouse</b> at dusk');
    $meta = $session->elementExists('css', '#text-to-image-results .aie-run__meta')->getText();
    // The size chip is the size that came back; the test provider draws at
    // a 32nd of the asked size.
    foreach (['Test image generator · painter', '32×48', 'Low', 'JPEG', '2 images'] as $chip) {
      $this->assertStringContainsString($chip, $meta);
    }
    $session->elementTextContains('css', '#text-to-image-results .aie-results__head', '1 run · 2 images');

    // The images are files of the run, named after the prompt.
    $files = $this->newestRun()->getFiles();
    $this->assertCount(2, $files);
    $this->assertSame(['a-b-lighthouse-b-at-dusk-1.jpg', 'a-b-lighthouse-b-at-dusk-2.jpg'], array_map(fn (File $file) => $file->getFilename(), $files));
    $this->assertSame('image/jpeg', $files[0]->getMimeType());
    $session->elementAttributeContains('css', '#text-to-image-results .aie-image img', 'src', 'a-b-lighthouse-b-at-dusk-1.jpg');
    $session->elementAttributeContains('css', '#text-to-image-results .aie-image a[download]', 'download', '.jpg');

    // The full size preview labels the prompt and copies it as it was typed.
    $session->elementTextEquals('css', '#text-to-image-results .aie-lightbox .aie-lightbox__head .aie-lightbox__label', 'Prompt');
    $copy = $session->elementExists('css', '#text-to-image-results .aie-lightbox .aie-lightbox__head button[data-aie-copy]');
    $this->assertSame('A <b>lighthouse</b> at dusk', $copy->getAttribute('data-aie-copy-text'));
    $this->assertSame('Copy prompt', $copy->getText());

    // The full size preview tells the real size and format.
    $details = $session->elementExists('css', '#text-to-image-results .aie-lightbox .aie-kv')->getText();
    foreach (['painter', '32 × 48', 'Low', 'JPEG'] as $detail) {
      $this->assertStringContainsString($detail, $details);
    }
    // Without Media, saving is off with the reason.
    $session->elementExists('css', '#text-to-image-results .aie-lightbox button[disabled]');
    $session->elementTextContains('css', '#text-to-image-results .aie-lightbox', 'Enable the Media module to save images as media.');
    $session->fieldNotExists('save_media');
    $session->elementNotExists('css', 'input[name="aie_t2i_media"]');

    $code = $this->codeFromElement($session->elementExists('css', '#text-to-image-results .aie-run .aie-code__pre'));
    $this->assertValidCodeExample($code, [
      // The test provider has the provider and the text to image methods.
      'provider' => TestTextToImageProvider::class,
      'output' => TextToImageOutput::class,
      'image' => ImageFile::class,
    ]);
    $this->assertStringContainsString("new TextToImageInput('A <b>lighthouse</b> at dusk');", $code);
    $this->assertStringContainsString("->createInstance('ai_api_explorer_test_text_to_image');", $code);
    $this->assertStringContainsString("'size' => '1024x1536',", $code);
    $this->assertStringContainsString("'quality' => 'low',", $code);
    $this->assertStringContainsString("'output_format' => 'jpeg',", $code);
    $this->assertStringContainsString("'n' => 2,", $code);
    $this->assertStringContainsString("textToImage(\$input, 'painter', ['my_module']);", $code);
    $this->assertStringContainsString("getAsFileEntity('public://ai-images/', 'image-' . \$i . '.jpg');", $code);
    // The raw response comes from the output; there is no getRaw().
    $this->assertStringContainsString('$raw = $output->getRawOutput();', $code);
    $this->assertStringNotContainsString('getRaw()', $code);
    $this->assertStringNotContainsString('$response', $code);
  }

  /**
   * Tests that files get the extension of the format they are in.
   */
  public function testFileExtensionFollowsFormat(): void {
    $this->generate('Format', ['format' => 'webp']);
    $files = $this->newestRun()->getFiles();
    $this->assertSame('format.webp', $files[0]->getFilename());
    $this->assertSame('image/webp', $files[0]->getMimeType());

    // The image data wins over a name and MIME type that say PNG.
    $this->generate('mislabeled', ['format' => 'png']);
    $files = $this->newestRun()->getFiles();
    $this->assertSame('mislabeled.jpg', $files[0]->getFilename());
    $this->assertSame('image/jpeg', $files[0]->getMimeType());
    // The run card names the format that came back, not the asked one.
    $session = $this->assertSession();
    $session->elementTextContains('css', '#text-to-image-results .aie-run .aie-run__meta', 'JPEG');
    $session->elementTextNotContains('css', '#text-to-image-results .aie-run .aie-run__meta', 'PNG');
  }

  /**
   * Tests the sizes, and a model that makes another size than asked.
   */
  public function testSizes(): void {
    $this->drupalGet(self::PATH);
    $session = $this->assertSession();
    $session->pageTextContains('Pick a model to see its image settings.');

    // A model that takes every size it lists.
    $this->submitForm(['provider[provider_model]' => self::PAINTER], 'Generate');
    foreach (['1024x1024', '1024x1536', '1536x1024', '1024x1792', '1792x1024'] as $size) {
      $session->elementExists('css', 'input[name="size"][value="' . $size . '"]:not([disabled])');
    }
    $session->elementNotExists('css', 'input[name="size"][value="auto"]');
    $session->checkboxChecked('edit-size-1024x1024');
    $session->elementTextContains('css', '.aie-text-to-image__sizes', 'Portrait');
    $session->elementTextContains('css', '.aie-text-to-image__sizes', 'Wide');

    // Providers do not say which sizes each model makes, so every listed
    // size is offered. A model that fits Wide into its own landscape size
    // gets the size it made in the card, with a note.
    $this->submitForm(['provider[provider_model]' => 'ai_api_explorer_test_text_to_image__gpt-image-1'], 'Generate');
    $session->elementExists('css', 'input[name="size"][value="1792x1024"]:not([disabled])');
    $this->submitForm(['prompt' => 'Wide', 'size' => '1792x1024'], 'Generate');
    $this->assertSame('1792x1024', $this->newestRun()->getOutput()['config']['size']);
    $run = '#text-to-image-results .aie-run:first-child';
    $session->elementTextContains('css', "$run .aie-run__meta", '48×32');
    $session->elementTextContains('css', "$run .aie-text-to-image__fit", 'Asked for 1792×1024; the model made 48×32.');

    // The same shape as asked needs no note, even at another scale.
    $this->submitForm(['prompt' => 'Square', 'size' => '1024x1024'], 'Generate');
    $session->elementNotExists('css', "$run .aie-text-to-image__fit");
  }

  /**
   * Tests that a failed run stays in the results with Retry.
   */
  public function testFailure(): void {
    $this->generate('fail');
    $session = $this->assertSession();
    $session->elementTextContains('css', '#text-to-image-results .aie-run--error', 'The test image generator failed.');
    $session->elementExists('css', '#text-to-image-results .aie-run--error [data-aie-rerun]');
    $session->elementTextContains('css', '#text-to-image-results .aie-run--error .aie-run__meta', '1 image');

    $this->generate('empty');
    $session->elementTextContains('css', '#text-to-image-results .aie-run--error', 'The provider returned no images.');
  }

  /**
   * Tests that editing a run restores its prompt and settings.
   */
  public function testEditRun(): void {
    $this->generate('Edit me', ['size' => '1536x1024', 'quality' => 'high', 'format' => 'webp', 'count' => 3]);
    $edit = $this->getSession()->getPage()->find('css', '#text-to-image-results .aie-run a[aria-label="Edit and run again"]');
    $this->drupalGet($this->getAbsoluteUrl($edit->getAttribute('href')));
    $session = $this->assertSession();
    $session->fieldValueEquals('prompt', 'Edit me');
    $session->fieldValueEquals('provider[provider_model]', self::PAINTER);
    $session->checkboxChecked('edit-size-1536x1024');
    $session->checkboxChecked('edit-quality-high');
    $session->checkboxChecked('edit-format-webp');
    $session->fieldValueEquals('count', '3');
    // Settings the explorer does not show itself stay in the configuration.
    $session->fieldNotExists('provider[config][size]');
    $this->submitForm(['provider[config][background]' => 'transparent'], 'Generate');
    $code = $this->codeFromElement($session->elementExists('css', '#text-to-image-results .aie-run .aie-code__pre'));
    $this->assertStringContainsString("'background' => 'transparent',", $code);
    $this->assertStringContainsString("'size' => '1536x1024',", $code);
    $this->assertStringContainsString("'n' => 3,", $code);

    // The preview offers the same settings and the image as a source.
    $this->drupalGet(self::PATH);
    $run = $this->newestRun();
    $session->elementAttributeContains('css', '.aie-lightbox a[href*="run=' . $run->uuid() . '"]', 'class', 'aie-btn');
    $source = $session->elementExists('css', '.aie-lightbox a[href*="/image_to_image_generator"]');
    $files = $run->getFiles();
    $this->assertStringContainsString('source=' . $run->uuid(), $source->getAttribute('href'));
    $this->assertStringContainsString('file=' . $files[0]->id(), $source->getAttribute('href'));
  }

  /**
   * Tests that images show while history is off, without stored links.
   */
  public function testHistoryOff(): void {
    $this->config('ai_api_explorer.settings')->set('history.enabled', FALSE)->save();
    $this->generate('Not kept', ['count' => 2]);
    $session = $this->assertSession();
    $session->elementsCount('css', '#text-to-image-results .aie-run .aie-image', 2);
    $session->elementTextContains('css', '#text-to-image-results', 'History is off');
    // Links that need a stored run are left out; Use as source passes only
    // the file.
    $session->elementNotExists('css', '#text-to-image-results a[href*="source="]');
    $session->elementExists('css', '#text-to-image-results a[href*="image_to_image_generator"][href*="file="]');
    $session->elementNotExists('css', '#text-to-image-results a[href*="run="]');
    $this->assertEmpty(\Drupal::entityTypeManager()->getStorage('ai_api_explorer_run')->loadMultiple());

    // An image of a run kept in the form can be saved as media too.
    $this->container->get('module_installer')->install(['media']);
    $this->rebuildContainer();
    $this->createMediaType('image', ['id' => 'picture', 'label' => 'Picture']);
    $this->drupalLogin($this->drupalCreateUser(['access ai prompt', 'administer media']));
    $this->generate('Not kept');
    $fid = (int) $session->elementExists('css', '#text-to-image-results button[data-aie-t2i-media]')->getAttribute('data-aie-t2i-media');
    $this->saveToMedia($fid);
    $session->elementExists('css', '#text-to-image-results a[data-aie-t2i-media-saved="' . $fid . '"]');
    $this->assertCount(1, Media::loadMultiple());
    $this->assertEmpty(\Drupal::entityTypeManager()->getStorage('ai_api_explorer_run')->loadMultiple());
  }

  /**
   * Tests that transparent images sit on a checkerboard, opaque ones not.
   *
   * The old explorer never passed what the image file holds to the viewer.
   */
  public function testTransparentImageOnChecker(): void {
    $this->generate('Opaque');
    $session = $this->assertSession();
    $session->elementExists('css', '#text-to-image-results .aie-image');
    $session->elementNotExists('css', '#text-to-image-results .aie-image.aie-checker');

    // A run whose image has an alpha channel.
    $image = imagecreatetruecolor(8, 8);
    imagesavealpha($image, TRUE);
    imagefill($image, 0, 0, (int) imagecolorallocatealpha($image, 0, 0, 0, 127));
    ob_start();
    imagepng($image);
    $manager = \Drupal::service('ai_api_explorer.run_manager');
    $file = $manager->saveFile((string) ob_get_clean(), 'clear.png', 'image/png');
    $manager->create('text_to_image_generator', [
      'uid' => $this->loggedInUser->id(),
      'label' => 'Clear',
      'status' => ExplorerRunStatus::Success->value,
      'input' => ['prompt' => 'Clear'],
      'output' => ['images' => [['fid' => (int) $file->id(), 'mime' => 'image/png', 'width' => 8, 'height' => 8]]],
      'files' => [['target_id' => $file->id()]],
      // Newer than the run of the browser, whose clock is ahead.
      'created' => time() + 60,
    ])->save();
    $this->drupalGet(self::PATH);
    $session->elementExists('css', '#text-to-image-results .aie-run:first-child .aie-image.aie-checker');
    $session->elementExists('css', '#text-to-image-results .aie-run:first-child .aie-lightbox__stage.aie-checker');
    $session->elementNotExists('css', '#text-to-image-results .aie-run:last-child .aie-image.aie-checker');
  }

  /**
   * Presses the hidden button that "Save to media" of an image presses.
   *
   * @param int $fid
   *   The file ID of the image.
   * @param string $type
   *   The media type, or empty for the first.
   */
  private function saveToMedia(int $fid, string $type = ''): void {
    $driver = $this->getSession()->getDriver();
    $driver->setValue('//input[@name="media_fid"]', (string) $fid);
    $driver->setValue('//input[@name="media_type"]', $type);
    $this->getSession()->getPage()->pressButton('aie_t2i_media');
  }

  /**
   * Tests saving an image as media from its preview, in its real format.
   */
  public function testSaveAsMedia(): void {
    $this->container->get('module_installer')->install(['media']);
    $this->rebuildContainer();
    $this->createMediaType('image', ['id' => 'picture', 'label' => 'Picture']);
    $owner = $this->drupalCreateUser(['access ai prompt', 'administer media']);
    $this->drupalLogin($owner);

    // Nothing is saved before it is asked for; each image offers it.
    $this->generate('Media', ['format' => 'jpeg', 'count' => 2]);
    $session = $this->assertSession();
    $this->assertEmpty(Media::loadMultiple());
    $session->fieldNotExists('save_media');
    $session->elementsCount('css', '#text-to-image-results .aie-lightbox button[data-aie-t2i-media]', 2);
    $session->elementNotExists('css', '#text-to-image-results select[data-aie-t2i-media-type-for]');
    $files = $this->newestRun()->getFiles();
    $code = $this->codeFromElement($session->elementExists('css', '#text-to-image-results .aie-run .aie-code__pre'));
    $this->assertStringContainsString("// Or \$image->getAsMediaEntity('image') when Media is enabled.", $code);

    $this->saveToMedia((int) $files[1]->id());
    $session->elementExists('css', '#text-to-image-results .aie-lightbox a[data-aie-t2i-media-saved="' . $files[1]->id() . '"][href*="/media/"]');
    $session->elementsCount('css', '#text-to-image-results .aie-lightbox button[data-aie-t2i-media]', 1);
    $media = Media::loadMultiple();
    $this->assertCount(1, $media);
    $media = reset($media);
    $this->assertSame('picture', $media->bundle());
    $file = File::load($media->getSource()->getSourceFieldValue($media));
    $this->assertSame('media-2.jpg', $file->getFilename());
    $code = $this->codeFromElement($session->elementExists('css', '#text-to-image-results .aie-run .aie-code__pre'));
    $this->assertValidCodeExample($code, ['image' => ImageFile::class]);
    $this->assertStringContainsString("getAsMediaEntity('picture', '', 'image-' . \$i . '.jpg');", $code);

    // Saving it again makes no second media.
    $this->saveToMedia((int) $files[1]->id());
    $this->assertCount(1, Media::loadMultiple());

    // A run file that is gone makes no empty media, and says so.
    unlink($files[0]->getFileUri());
    $this->saveToMedia((int) $files[0]->id());
    $this->assertCount(1, Media::loadMultiple());
    $error = '#text-to-image-results [data-aie-t2i-media-failed="' . $files[0]->id() . '"] .aie-notice--error[role="alert"]';
    $session->elementTextContains('css', $error, 'Saving as media failed');
    $session->elementTextContains('css', $error, 'The image file of this run is gone.');
    // Put a JPEG back for the saves below.
    file_put_contents($files[0]->getFileUri(), file_get_contents($file->getFileUri()));

    // With more image media types, each image has a type to pick.
    $this->createMediaType('image', ['id' => 'photo', 'label' => 'Photo']);
    $this->drupalGet(self::PATH);
    $session->elementsCount('css', '#text-to-image-results select[data-aie-t2i-media-type-for="' . $files[0]->id() . '"] option', 2);
    $this->saveToMedia((int) $files[0]->id(), 'photo');
    $this->assertSame(['picture', 'photo'], array_values(array_map(fn (Media $media) => $media->bundle(), Media::loadMultiple())));

    // Images of another user's runs cannot be saved.
    $this->drupalLogin($this->drupalCreateUser(['access ai prompt', 'administer media']));
    $this->drupalGet(self::PATH);
    $this->saveToMedia((int) $files[0]->id());
    $this->assertCount(2, Media::loadMultiple());

    // Without permission to create media, saving is off with the reason.
    $this->drupalLogin($this->drupalCreateUser(['access ai prompt']));
    $this->generate('No media');
    $session->elementExists('css', '#text-to-image-results .aie-lightbox button[disabled]');
    $session->elementTextContains('css', '#text-to-image-results .aie-lightbox', 'You may not create image media.');
    $session->elementNotExists('css', 'input[name="aie_t2i_media"]');
  }

}
