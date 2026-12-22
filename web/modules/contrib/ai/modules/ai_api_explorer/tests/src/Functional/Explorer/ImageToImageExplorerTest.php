<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_api_explorer\Functional\Explorer;

use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\ai_api_explorer\Traits\CodeExampleAssertionsTrait;
use Drupal\Tests\ai_api_explorer\Traits\StoredFileNameTrait;
use Drupal\Tests\ai_api_explorer\Traits\XssAssertionsTrait;
use Drupal\ai\OperationType\GenericType\ImageFile;
use Drupal\ai\OperationType\ImageToImage\ImageToImageInput;
use Drupal\ai\OperationType\ImageToImage\ImageToImageInterface;
use Drupal\ai\OperationType\ImageToImage\ImageToImageOutput;
use Drupal\ai_api_explorer\Entity\ExplorerRunInterface;
use Drupal\ai_api_explorer\Entity\ExplorerRunStatus;
use Drupal\file\Entity\File;
use Drupal\file\FileInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the Image to Image explorer.
 */
#[Group('ai_api_explorer')]
#[RunTestsInSeparateProcesses]
final class ImageToImageExplorerTest extends BrowserTestBase {

  use CodeExampleAssertionsTrait;
  use XssAssertionsTrait;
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
  private const PATH = 'admin/config/ai/explorers/image_to_image_generator';

  /**
   * The test provider.
   */
  private const PROVIDER = 'ai_api_explorer_test_image_to_image';

  /**
   * The results region.
   */
  private const RESULTS = '#image-to-image-results';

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
   * Writes a 60 × 40 PNG, red on the left and blue on the right.
   *
   * @param string $name
   *   The file name.
   * @param bool $transparent
   *   Whether the top left quarter is transparent.
   * @param int $width
   *   The width.
   * @param int $height
   *   The height.
   *
   * @return string
   *   The real path of the file.
   */
  private function createImage(string $name, bool $transparent = FALSE, int $width = 60, int $height = 40): string {
    $image = imagecreatetruecolor($width, $height);
    imagealphablending($image, FALSE);
    imagesavealpha($image, TRUE);
    imagefilledrectangle($image, 0, 0, intdiv($width, 2) - 1, $height - 1, (int) imagecolorallocate($image, 220, 30, 30));
    imagefilledrectangle($image, intdiv($width, 2), 0, $width - 1, $height - 1, (int) imagecolorallocate($image, 30, 30, 220));
    if ($transparent) {
      imagefilledrectangle($image, 0, 0, intdiv($width, 2) - 1, intdiv($height, 2) - 1, (int) imagecolorallocatealpha($image, 0, 0, 0, 127));
    }
    $path = $this->container->get('file_system')->realpath('public://') . '/' . $name;
    imagepng($image, $path);
    return $path;
  }

  /**
   * Returns a mask as a data URL: opaque, with a transparent area to fill.
   */
  private function maskDataUrl(int $width = 60, int $height = 40): string {
    $image = imagecreatetruecolor($width, $height);
    imagealphablending($image, FALSE);
    imagesavealpha($image, TRUE);
    imagefill($image, 0, 0, (int) imagecolorallocate($image, 0, 0, 0));
    imagefilledrectangle($image, 10, 10, 20, 20, (int) imagecolorallocatealpha($image, 0, 0, 0, 127));
    ob_start();
    imagepng($image);
    return 'data:image/png;base64,' . base64_encode((string) ob_get_clean());
  }

  /**
   * Uploads an image and runs a task on it.
   *
   * @param string $button
   *   The run button of the task.
   * @param string $model
   *   The model of the test provider.
   * @param array $edit
   *   Other form values.
   * @param string|null $path
   *   The image to upload; a new opaque image by default.
   */
  private function runTask(string $button, string $model, array $edit = [], ?string $path = NULL): void {
    $path ??= $this->createImage("it's.png");
    $this->drupalGet(self::PATH);
    $this->submitForm($edit + [
      'image[choice]' => 'upload',
      'files[image_upload]' => $path,
      'provider[provider_model]' => self::PROVIDER . '__' . $model,
    ], $button);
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
   * Returns what the test provider got last.
   */
  private function providerRequest(): array {
    $state = $this->container->get('state');
    $state->resetCache();
    return (array) $state->get('ai_api_explorer_test.image_to_image', []);
  }

  /**
   * Returns the PHP of the newest run.
   */
  private function runCode(): string {
    $code = $this->codeFromElement($this->assertSession()->elementExists('css', self::RESULTS . ' .aie-run:first-child .aie-code__pre'));
    $this->assertValidCodeExample($code, [
      'provider' => ImageToImageInterface::class,
      'output' => ImageToImageOutput::class,
      'input' => ImageToImageInput::class,
      'result' => ImageFile::class,
    ]);
    return $code;
  }

  /**
   * Tests an edit: before and after, the result file, actions and the code.
   */
  public function testEdit(): void {
    $this->drupalGet(self::PATH);
    $session = $this->assertSession();
    // The upload no longer says it makes a classification.
    $session->pageTextNotContains('classification');
    $session->elementExists('css', 'fieldset.aie-file input[name="image[choice]"][value="upload"]');
    $session->checkboxChecked('edit-task-edit');
    $session->checkboxChecked('flatten');
    $session->elementTextContains('css', self::RESULTS, 'No runs yet');

    $prompt = "Make it a stormy night with <b>heavy</b> rain, isn't it?";
    $this->runTask('Edit image', 'greyscale', ['edit_prompt' => $prompt, 'fidelity' => 'low']);
    $card = self::RESULTS . ' .aie-run';
    $session->elementTextEquals('css', "$card .aie-badge", 'Edit with a prompt');
    $session->elementTextEquals('css', "$card .aie-run__title", $prompt);
    $session->elementNotExists('css', "$card .aie-run__title b");
    $session->elementTextContains('css', "$card .aie-run__meta", 'Test image editor · greyscale');
    $session->elementTextContains('css', "$card .aie-run__meta", '60 × 40');
    $session->elementTextContains('css', "$card .aie-run__meta", 'PNG');

    // The provider got the prompt and the task setting, but none of the
    // configuration the form left empty.
    $request = $this->providerRequest();
    $this->assertSame($prompt, $request['prompt']);
    $this->assertNull($request['mask']);
    $this->assertSame(['input_fidelity' => 'low'], $request['config']);

    // Before and after: the source and the saved greyscale result.
    $run = $this->latestRun();
    $files = array_values($run->getFiles());
    $this->assertCount(2, $files);
    [$result, $source] = $files;
    $this->assertSame('it-s-edit.png', $result->getFilename());
    $name = $this->storedFileName("it's.png");
    $this->assertSame($name, $source->getFilename());
    $this->assertTrue($result->isPermanent());
    $url_generator = \Drupal::service('file_url_generator');
    $before = $session->elementExists('css', "$card .aie-compare__before img");
    $this->assertSame($url_generator->generateString($source->getFileUri()), $before->getAttribute('src'));
    $after = $session->elementExists('css', "$card [data-aie-compare-slider] > img");
    $this->assertSame($url_generator->generateString($result->getFileUri()), $after->getAttribute('src'));
    $this->assertSame("Result of: $prompt", $after->getAttribute('alt'));
    $session->elementAttributeContains('css', "$card [data-aie-compare-slider]", 'style', 'aspect-ratio: 60 / 40');
    $session->elementNotExists('css', "$card .aie-checker");
    $pixel = imagecolorat(imagecreatefromstring((string) file_get_contents($result->getFileUri())), 5, 5);
    $this->assertSame(($pixel >> 16) & 0xFF, $pixel & 0xFF, 'The result is the greyscale copy.');

    // Use as source opens the result in this explorer; it can be downloaded.
    $link = $session->elementExists('css', "$card .aie-run__actions a:contains('Use as source')");
    $this->assertStringContainsString('source=' . $run->uuid(), $link->getAttribute('href'));
    $this->assertStringContainsString('file=' . $result->id(), $link->getAttribute('href'));
    $this->assertStringContainsString('/image_to_image_generator', $link->getAttribute('href'));
    $session->elementAttributeContains('css', "$card a[aria-label='Download the result']", 'download', 'it-s-edit.png');
    $session->elementExists('css', self::RESULTS . ' [data-aie-view-switch=i2i-compare] button[data-aie-view=side]');

    // The code reads the source from its own name, sets the configuration
    // once and calls only methods that exist.
    $code = $this->runCode();
    $quoted = addcslashes($name, "'\\");
    $this->assertStringContainsString("\$image = new ImageFile(file_get_contents('path/to/$quoted'), 'image/png', '$quoted');", $code);
    $this->assertStringContainsString("\$input->setPrompt('Make it a stormy night with <b>heavy</b> rain, isn\\'t it?');", $code);
    $this->assertStringContainsString("->createInstance('ai_api_explorer_test_image_to_image');", $code);
    $this->assertSame(1, substr_count($code, 'setConfiguration('));
    $this->assertStringContainsString("\$provider->setConfiguration([\n  'input_fidelity' => 'low',\n]);", $code);
    $this->assertStringContainsString("\$output = \$provider->imageToImage(\$input, 'greyscale', ['my_module']);", $code);
    $this->assertStringContainsString("getAsFileEntity('public://ai-images/', 'it-s-edit-' . \$delta . '.png');", $code);
    $this->assertStringContainsString('$raw = $output->getRawOutput();', $code);
    $this->assertStringNotContainsString('textToImage', $code);
    $this->assertStringNotContainsString('getRaw()', $code);
    $this->assertStringNotContainsString('$mask', $code);
  }

  /**
   * Tests filling a painted area: the mask, its checks and the code.
   */
  public function testFillWithPaintedMask(): void {
    $session = $this->assertSession();
    // A mask is required, and it must fit the image.
    $this->runTask('Fill the painted area', 'inpainter', ['task' => 'fill', 'fill_prompt' => 'A balloon']);
    $session->pageTextContains('Paint the area to fill, or upload a mask.');
    $fill = ['task' => 'fill', 'fill_prompt' => 'A balloon'];
    $this->runTask('Fill the painted area', 'inpainter', $fill + ['mask_data' => $this->maskDataUrl(30, 20)]);
    $session->pageTextContains('The mask is 30 × 20 but the image is 60 × 40.');
    $this->runTask('Fill the painted area', 'inpainter', $fill + ['mask_data' => 'data:image/png;base64,bm90IGEgcG5n']);
    $session->pageTextContains('The painted mask could not be read. Paint it again.');
    $this->runTask('Fill the painted area', 'inpainter', ['task' => 'fill', 'mask_data' => $this->maskDataUrl()]);
    $session->pageTextContains('Describe what should appear in the painted area.');
    $this->assertCount(0, \Drupal::entityTypeManager()->getStorage('ai_api_explorer_run')->loadMultiple());

    $this->runTask('Fill the painted area', 'inpainter', [
      'task' => 'fill',
      'fill_prompt' => 'A small hot air balloon',
      'mask_data' => $this->maskDataUrl(),
    ]);
    $card = self::RESULTS . ' .aie-run';
    $session->elementTextEquals('css', "$card .aie-badge", 'Fill an area');
    $session->elementTextContains('css', "$card .aie-run__meta", 'Painted mask');
    $request = $this->providerRequest();
    $this->assertSame('A small hot air balloon', $request['prompt']);
    $this->assertSame(['filename' => 'mask.png', 'mime' => 'image/png', 'width' => 60, 'height' => 40], $request['mask']);

    // The mask is kept with the run, after the result and the source.
    $run = $this->latestRun();
    $files = array_values($run->getFiles());
    $this->assertCount(3, $files);
    $this->assertSame('mask.png', $files[2]->getFilename());
    $this->assertSame((int) $files[2]->id(), $run->getInput()['mask_fid']);

    // The code reads the mask from its own file, not from the source.
    $code = $this->runCode();
    // The failed attempts above uploaded the image too, so it was renamed.
    $name = $files[1]->getFilename();
    $this->assertStringContainsString("\$image = new ImageFile(file_get_contents('path/to/" . addslashes($name) . "'), 'image/png', '" . addslashes($name) . "');", $code);
    $this->assertStringContainsString("\$mask = new ImageFile(file_get_contents('path/to/mask.png'), 'image/png', 'mask.png');", $code);
    $this->assertStringContainsString('$input->setMask($mask);', $code);
    $this->assertStringNotContainsString('setConfiguration(', $code);

    // Editing the run brings back the task, prompt, model and mask.
    $edit = $session->elementExists('css', "$card a[aria-label='Edit and run again']");
    $this->drupalGet($this->getAbsoluteUrl($edit->getAttribute('href')));
    $session->checkboxChecked('edit-task-fill');
    $session->fieldValueEquals('fill_prompt', 'A small hot air balloon');
    $session->fieldValueEquals('provider[provider_model]', self::PROVIDER . '__inpainter');
    $session->checkboxChecked('edit-image-choice-recent' . $files[1]->id());
    $mask = (string) $session->fieldExists('mask_data')->getValue();
    $this->assertSame(base64_encode((string) file_get_contents($files[2]->getFileUri())), substr($mask, strlen('data:image/png;base64,')));
    $this->submitForm([], 'Fill the painted area');
    $this->assertSame((int) $files[1]->id(), $this->latestRun()->getInput()['fid']);
    $this->assertSame(60, $this->providerRequest()['mask']['width']);

    // An uploaded mask works too.
    $this->runTask('Fill the painted area', 'inpainter', [
      'task' => 'fill',
      'fill_prompt' => 'A kite',
      'mask[choice]' => 'upload',
      'files[mask_upload]' => $this->createImage('my-mask.png', TRUE),
    ]);
    $session->elementTextContains('css', self::RESULTS . ' .aie-run:first-child .aie-run__meta', 'Uploaded mask');
    $this->assertSame('my-mask.png', $this->providerRequest()['mask']['filename']);
  }

  /**
   * Tests models that need a mask or cannot take one.
   */
  public function testMaskSupport(): void {
    $this->runTask('Edit image', 'inpainter', ['edit_prompt' => 'A balloon']);
    $session = $this->assertSession();
    $session->elementTextContains('css', self::RESULTS . ' .aie-run--error', 'This model needs a mask. Pick "Fill an area" and paint the area to change.');

    $this->runTask('Fill the painted area', 'upscaler', [
      'task' => 'fill',
      'fill_prompt' => 'A balloon',
      'mask_data' => $this->maskDataUrl(),
    ]);
    $session->elementTextContains('css', self::RESULTS . ' .aie-run--error', 'This model cannot take a mask. Pick a model that can fill an area.');
  }

  /**
   * Tests removing the background: settings, prompt and transparency.
   */
  public function testRemoveBackground(): void {
    $session = $this->assertSession();
    $this->runTask('Remove background', 'greyscale', ['task' => 'nobg', 'format' => 'jpeg']);
    $session->pageTextContains('JPEG cannot store transparency. Pick PNG or WebP, or a white background.');
    $this->assertCount(0, \Drupal::entityTypeManager()->getStorage('ai_api_explorer_run')->loadMultiple());

    $this->runTask('Remove background', 'greyscale', ['task' => 'nobg']);
    $request = $this->providerRequest();
    $this->assertSame('Remove the background and keep only the main subject. Make the background transparent.', $request['prompt']);
    $this->assertSame(['background' => 'transparent', 'output_format' => 'png'], $request['config']);
    $card = self::RESULTS . ' .aie-run:first-child';
    $session->elementTextEquals('css', "$card .aie-badge", 'Remove background');
    $session->elementTextContains('css', "$card .aie-run__meta", 'PNG, transparent');
    // A transparent result sits on a checkerboard.
    $session->elementExists('css', "$card .aie-compare.aie-checker");
    $this->assertStringEndsWith('-cutout.png', current($this->latestRun()->getFiles())->getFilename());

    $this->runTask('Remove background', 'greyscale', [
      'task' => 'nobg',
      'background' => 'white',
      'format' => 'jpeg',
      'nobg_prompt' => 'Keep the shadow',
    ]);
    $request = $this->providerRequest();
    $this->assertSame('Keep the shadow. Put the subject on a plain white background.', $request['prompt']);
    $this->assertSame(['background' => 'opaque', 'output_format' => 'jpeg'], $request['config']);
    $session->elementTextContains('css', "$card .aie-run__meta", 'JPEG');
    $session->elementNotExists('css', "$card .aie-checker");
    $this->assertStringEndsWith('-cutout.jpg', current($this->latestRun()->getFiles())->getFilename());
    $this->assertStringContainsString("\$provider->setConfiguration([\n  'background' => 'opaque',\n  'output_format' => 'jpeg',\n]);", $this->runCode());
  }

  /**
   * Tests upscaling: scale, creativity, no prompt and the detail view.
   */
  public function testUpscale(): void {
    $session = $this->assertSession();
    $this->runTask('Upscale', 'upscaler', ['task' => 'upscale', 'scale' => '4', 'creativity' => '40']);
    $request = $this->providerRequest();
    $this->assertNull($request['prompt']);
    $this->assertSame(['scale' => 4, 'creativity' => 0.2], $request['config']);
    $card = self::RESULTS . ' .aie-run:first-child';
    $session->elementTextEquals('css', "$card .aie-badge", 'Upscale 4×');
    $session->elementTextEquals('css', "$card .aie-run__title", 'No prompt');
    $session->elementTextContains('css', "$card .aie-run__meta", '60 × 40 to 240 × 160');
    $session->elementTextContains('css', "$card .aie-image-to-image__detail", 'Source, enlarged 4×');
    // Both open full size in the shared image viewer; the source is shown
    // enlarged to the size of the result.
    $session->elementsCount('css', "$card .aie-image-to-image__detail .aie-image dialog.aie-lightbox", 2);
    $session->elementAttributeContains('css', "$card .aie-image-to-image__detail-item:first-child", 'style', '--aie-i2i-scale: 4;');
    $session->elementAttributeContains('css', "$card .aie-image-to-image__detail-item:last-child", 'style', '--aie-i2i-scale: 1;');
    $this->assertSame('it-s-4x.png', current($this->latestRun()->getFiles())->getFilename());
    $code = $this->runCode();
    $this->assertStringNotContainsString('setPrompt', $code);
    $this->assertStringContainsString("'scale' => 4,", $code);

    // A prompt for a model without one, and settings the model does not
    // have, are not sent and the run says so.
    $this->runTask('Upscale', 'upscaler', ['task' => 'upscale', 'upscale_prompt' => 'A mug']);
    $session->elementTextContains('css', "$card .aie-image-to-image__skipped", 'Not sent, because this model has no such setting: prompt.');
    $this->runTask('Upscale', 'greyscale', ['task' => 'upscale']);
    $session->elementTextContains('css', "$card .aie-image-to-image__skipped", 'Not sent, because this model has no such setting: scale, creativity.');
    $session->elementTextEquals('css', "$card .aie-badge", 'Upscale');
  }

  /**
   * Tests that a transparent source is flattened onto white, unless not.
   */
  public function testFlatten(): void {
    $path = $this->createImage('cutout.png', TRUE);
    $this->runTask('Edit image', 'greyscale', ['edit_prompt' => 'Add a shadow'], $path);
    $request = $this->providerRequest();
    $this->assertFalse($request['image']['transparent']);
    $this->assertSame('image/png', $request['image']['mime']);
    $session = $this->assertSession();
    $session->elementTextContains('css', self::RESULTS . ' .aie-run:first-child .aie-run__meta', 'Flattened onto white');
    $this->assertStringContainsString('// The explorer flattened the transparency of this image onto white before sending it.', $this->runCode());

    $this->runTask('Edit image', 'greyscale', ['edit_prompt' => 'Add a shadow', 'flatten' => FALSE], $path);
    $this->assertTrue($this->providerRequest()['image']['transparent']);
    $session->elementTextNotContains('css', self::RESULTS . ' .aie-run:first-child .aie-run__meta', 'Flattened');
  }

  /**
   * Tests failed runs: provider set up, provider errors and no image.
   */
  public function testFailures(): void {
    $session = $this->assertSession();
    $this->runTask('Edit image', 'greyscale', []);
    $session->pageTextContains('Describe the change.');
    $this->assertCount(0, \Drupal::entityTypeManager()->getStorage('ai_api_explorer_run')->loadMultiple());

    // A provider that fails while it is set up gives a failed run, not a
    // broken page.
    $this->drupalGet(self::PATH, ['query' => ['provider_id' => self::PROVIDER, 'model_id' => 'greyscale']]);
    $this->submitForm([
      'image[choice]' => 'upload',
      'files[image_upload]' => $this->createImage('photo.png'),
      'edit_prompt' => 'Make it night',
      'provider[config][quality]' => 'broken',
    ], 'Edit image');
    $error = self::RESULTS . ' .aie-run--error';
    $session->elementTextContains('css', $error, 'The test editor does not know the quality "broken".');
    $session->elementExists('css', "$error [data-aie-rerun]");
    $session->elementTextEquals('css', "$error .aie-run__title", 'Make it night');

    $this->runTask('Edit image', 'greyscale', ['edit_prompt' => 'fail']);
    $session->elementTextContains('css', self::RESULTS . ' .aie-run--error', 'The test editor could not change the image.');
    // The failed run keeps its source, for Edit and Retry.
    $failed = $this->latestRun();
    $this->assertSame(ExplorerRunStatus::Error, $failed->getStatus());
    $this->assertSame([$failed->getInput()['fid']], array_map(fn ($file) => (int) $file->id(), array_values($failed->getFiles())));
    $this->runTask('Edit image', 'greyscale', ['edit_prompt' => 'empty']);
    $session->elementTextContains('css', self::RESULTS . ' .aie-run--error', 'The provider returned no image.');
  }

  /**
   * Tests that a prompt and a result that run script stay harmless.
   */
  public function testMarkupShowsAsText(): void {
    // The provider answers this prompt with SVG that claims to be an image.
    $this->runTask('Edit image', 'greyscale', ['edit_prompt' => self::xssText()]);
    $run = self::RESULTS . ' .aie-run:first-child';
    $this->assertXssShownAsText("$run .aie-run__title");
    $this->assertNoXss();

    // The result is not kept as SVG, so the browser never runs it.
    $files = array_values($this->latestRun()->getFiles());
    $this->assertSame('image/png', $files[0]->getMimeType());
    $this->assertStringEndsWith('.png', $files[0]->getFilename());
    $this->drupalGet(\Drupal::service('file_url_generator')->generateAbsoluteString($files[0]->getFileUri()));
    $this->assertSession()->responseHeaderEquals('Content-Type', 'image/png');
    $this->assertSession()->responseHeaderEquals('X-Content-Type-Options', 'nosniff');
  }

  /**
   * Tests "Use as source" from this and other explorers.
   */
  public function testUseAsSource(): void {
    $this->runTask('Edit image', 'greyscale', ['edit_prompt' => 'Make it night']);
    $first = $this->latestRun();
    $result = current($first->getFiles());
    $this->assertInstanceOf(FileInterface::class, $result);
    $this->drupalGet(self::PATH, ['query' => ['source' => $first->uuid(), 'file' => $result->id()]]);
    $session = $this->assertSession();
    $session->checkboxChecked('edit-image-choice-recent' . $result->id());
    $this->submitForm([
      'edit_prompt' => 'Add rain',
      'provider[provider_model]' => self::PROVIDER . '__greyscale',
    ], 'Edit image');
    $second = $this->latestRun();
    $this->assertSame($first->id(), $second->getSource()?->id());
    $this->assertSame((int) $result->id(), $second->getInput()['fid']);
    $this->assertSame('it-s-edit.png', $this->providerRequest()['image']['filename']);

    // Text to image links its images here the same way.
    $uri = $this->container->get('file_system')->copy($this->createImage('generated.png'), 'public://generated-copy.png');
    $file = File::create([
      'uri' => $uri,
      'filename' => 'generated.png',
      'filemime' => 'image/png',
      'uid' => $this->loggedInUser->id(),
    ]);
    $file->setPermanent();
    $file->save();
    $generated = \Drupal::entityTypeManager()->getStorage('ai_api_explorer_run')->create([
      'explorer' => 'text_to_image_generator',
      'uid' => $this->loggedInUser->id(),
      'status' => ExplorerRunStatus::Success->value,
      'label' => 'A lighthouse',
      'files' => [$file],
    ]);
    $generated->save();
    $this->drupalGet(self::PATH, ['query' => ['source' => $generated->uuid(), 'file' => $file->id()]]);
    $session->checkboxChecked('edit-image-choice-recent' . $file->id());
    $this->submitForm([
      'edit_prompt' => 'Add rain',
      'provider[provider_model]' => self::PROVIDER . '__greyscale',
    ], 'Edit image');
    $this->assertSame($generated->id(), $this->latestRun()->getSource()?->id());
    $this->assertSame('generated.png', $this->providerRequest()['image']['filename']);
  }

  /**
   * Tests that the explorer works with run history off.
   */
  public function testHistoryOff(): void {
    $this->config('ai_api_explorer.settings')->set('history.enabled', FALSE)->save();
    $this->runTask('Edit image', 'greyscale', ['edit_prompt' => 'Make it night']);
    $session = $this->assertSession();
    $session->elementTextEquals('css', self::RESULTS . ' .aie-run .aie-badge', 'Edit with a prompt');
    $session->elementExists('css', self::RESULTS . ' .aie-run .aie-compare');
    $session->elementNotExists('css', self::RESULTS . ' .aie-run a[aria-label="Edit and run again"]');
    // Use as source passes only the file, as the run is not stored.
    $link = $session->elementExists('css', self::RESULTS . " .aie-run a:contains('Use as source')");
    $this->assertStringContainsString('file=', $link->getAttribute('href'));
    $this->assertStringNotContainsString('source=', $link->getAttribute('href'));
    $this->assertCount(0, \Drupal::entityTypeManager()->getStorage('ai_api_explorer_run')->loadMultiple());
  }

}
