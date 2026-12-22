<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_api_explorer\Functional\Explorer;

use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\ai_api_explorer\Traits\CodeExampleAssertionsTrait;
use Drupal\Tests\ai_api_explorer\Traits\StoredFileNameTrait;
use Drupal\Tests\ai_api_explorer\Traits\XssAssertionsTrait;
use Drupal\ai\OperationType\ImageClassification\ImageClassificationInterface;
use Drupal\ai\OperationType\ImageClassification\ImageClassificationItem;
use Drupal\ai\OperationType\ImageClassification\ImageClassificationOutput;
use Drupal\ai_api_explorer\Entity\ExplorerRunInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the Image Classification explorer.
 */
#[Group('ai_api_explorer')]
#[RunTestsInSeparateProcesses]
final class ImageClassificationExplorerTest extends BrowserTestBase {

  use CodeExampleAssertionsTrait;
  use XssAssertionsTrait;
  use StoredFileNameTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['ai', 'ai_test', 'ai_api_explorer', 'ai_api_explorer_test'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'default_admin';

  /**
   * The explorer path.
   */
  private const PATH = 'admin/config/ai/explorers/image_classification_generator';

  /**
   * The newest run card.
   */
  private const RUN = '#image-classification-results .aie-run';

  /**
   * The test provider and model.
   */
  private const MODEL = 'ai_api_explorer_test_image_classification__tagger';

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
   * Classifies an image, uploading one unless the edit picks another.
   *
   * @param array $edit
   *   Form values that differ from the defaults.
   * @param string $fixture
   *   The core test image to upload.
   */
  private function classify(array $edit = [], string $fixture = 'image-test.png'): void {
    $this->drupalGet(self::PATH);
    if (!isset($edit['image[choice]'])) {
      $edit['image[choice]'] = 'upload';
      $edit['files[image_upload]'] = $this->root . '/core/tests/fixtures/files/' . $fixture;
    }
    $this->submitForm($edit + ['provider[provider_model]' => self::MODEL], 'Classify image');
  }

  /**
   * Returns the labels and shown scores of the bars of the newest run.
   *
   * @return string[]
   *   Shown scores keyed by label, in the order of the bars.
   */
  private function bars(): array {
    $bars = [];
    foreach ($this->getSession()->getPage()->findAll('css', self::RUN . ':first-child .aie-bar') as $bar) {
      $bars[$bar->find('css', '.aie-bar__label')->getText()] = $bar->find('css', '.aie-bar__value')->getText();
    }
    return $bars;
  }

  /**
   * Returns the code of the newest run.
   */
  private function code(): string {
    return $this->codeFromElement($this->assertSession()->elementExists('css', self::RUN . ':first-child .aie-code__pre'));
  }

  /**
   * Returns the newest run.
   */
  private function newestRun(): ExplorerRunInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('ai_api_explorer_run');
    $ids = $storage->getQuery()->accessCheck(FALSE)->sort('id', 'DESC')->range(0, 1)->execute();
    $storage->resetCache();
    $run = $storage->load(reset($ids));
    $this->assertInstanceOf(ExplorerRunInterface::class, $run);
    return $run;
  }

  /**
   * Tests the form: the picker, label chips, the model and the cut-off.
   */
  public function testForm(): void {
    $this->drupalGet(self::PATH);
    $session = $this->assertSession();
    $session->pageTextNotContains('counts against your API usage');
    $session->elementExists('css', 'fieldset.aie-file input[name="image[choice]"][value="upload"]');
    $session->elementTextContains('css', '.aie-section-title', 'Image');
    // Your labels are the default, as a textarea without JavaScript.
    $session->checkboxChecked('edit-label-mode-mine');
    $session->checkboxNotChecked('edit-label-mode-model');
    $session->elementExists('css', '.aie-seg.aie-seg--full input[name="label_mode"]');
    $labels = $session->fieldExists('labels');
    $this->assertSame('textarea', $labels->getTagName());
    $this->assertSame("Illustration\nLandscape photo\nProduct photo\nPortrait", $labels->getValue());
    // The shared label chips show them as chips with JavaScript.
    $this->assertTrue($labels->hasAttribute('data-aie-label-chips'));
    $session->responseContains('js/explorer-label-chips.js');
    $session->elementTextEquals('css', '[data-aie-image-classification-count]', '4');
    $session->pageTextContains('One label per line.');
    $session->pageTextContains('The model picks from its own label set and returns its best matches.');
    // The cut-off starts at 0.05 and only changes what is shown.
    $range = $session->fieldExists('min_score');
    $this->assertSame('range', $range->getAttribute('type'));
    $this->assertSame('0.05', $range->getValue());
    $session->pageTextContains('Only changes what you see here. Every score stays in the response.');
    $session->fieldExists('provider[provider_model]');
    $session->buttonExists('Classify image');
    $session->responseContains('js/explorers/image_classification.js');
    $session->elementTextContains('css', '#image-classification-results', 'No runs yet');
  }

  /**
   * Tests a run: the image, the verdict and ranked, rounded score bars.
   *
   * The old explorer printed the scores as raw numbers.
   */
  public function testClassify(): void {
    $this->classify(['labels' => "Illustration\nLandscape photo\nProduct photo\nPortrait"]);
    $session = $this->assertSession();
    $run = $this->newestRun();
    $file = current($run->getFiles());
    $this->assertSame('image/png', $file->getMimeType());

    $session->elementTextEquals('css', self::RUN . ' .aie-badge', 'Your 4 labels');
    $session->elementTextEquals('css', self::RUN . ' .aie-run__title', $file->getFilename());
    $meta = $session->elementExists('css', self::RUN . ' .aie-run__meta')->getText();
    $this->assertStringContainsString('Test image classifier · tagger', $meta);
    $this->assertStringContainsString('40 × 20', $meta);
    $session->elementAttributeContains('css', self::RUN . ' .aie-image img', 'src', $file->getFilename());
    $session->elementTextEquals('css', self::RUN . ' .aie-image-classification__top', 'Landscape photo');
    $session->elementTextEquals('css', self::RUN . ' .aie-image-classification__likely', '0.91 · most likely');

    // The provider scores 0.06, 0.9134, 0.02 and 0.01; the bars rank them and
    // show two decimals.
    $this->assertSame([
      'Landscape photo' => '0.91',
      'Illustration' => '0.06',
      'Product photo' => '0.02',
      'Portrait' => '0.01',
    ], $this->bars());
    $session->pageTextNotContains('0.9134');
    $session->elementsCount('css', self::RUN . ' .aie-bar--top', 1);
    $session->elementTextEquals('css', self::RUN . ' .aie-bar--top .aie-bar__label', 'Landscape photo');
    $session->elementAttributeContains('css', self::RUN . ' .aie-bar--top .aie-bar__fill', 'style', 'width: 91.3%');
    $session->elementNotExists('css', self::RUN . ' .aie-bars__foot');

    // The server shows every score; the script hides the low ones.
    $session->elementNotExists('css', self::RUN . ' .aie-bar[hidden]');
    $scores = $session->elementExists('css', self::RUN . ' [data-aie-image-classification-scores]');
    $this->assertSame([0.9134, 0.06, 0.02, 0.01], json_decode($scores->getAttribute('data-aie-image-classification-scores'), TRUE));
    $session->elementAttributeExists('css', self::RUN . ' [data-aie-image-classification-hidden]', 'hidden');

    // The scores can be copied as JSON.
    $copy = $session->elementExists('css', self::RUN . ' button[aria-label="Copy the scores as JSON"]');
    $this->assertSame([
      ['label' => 'Landscape photo', 'score' => 0.9134],
      ['label' => 'Illustration', 'score' => 0.06],
      ['label' => 'Product photo', 'score' => 0.02],
      ['label' => 'Portrait', 'score' => 0.01],
    ], json_decode($copy->getAttribute('data-aie-copy-text'), TRUE));

    $code = $this->code();
    $this->assertValidCodeExample($code, [
      'provider' => ImageClassificationInterface::class,
      'output' => ImageClassificationOutput::class,
      'item' => ImageClassificationItem::class,
    ]);
    $this->assertStringContainsString("->createInstance('ai_api_explorer_test_image_classification');", $code);
    $this->assertStringContainsString("\$input = new ImageClassificationInput(\$image, ['Illustration', 'Landscape photo', 'Product photo', 'Portrait']);", $code);
    $this->assertStringContainsString("imageClassification(\$input, 'tagger', ['my_module']);", $code);
    // The cut-off of the run filters the labels in the example.
    $this->assertStringContainsString("  if (\$item->getConfidenceScore() >= 0.05) {\n    \$tags[] = \$item->getLabel();\n  }", $code);
  }

  /**
   * Tests that the PHP uses the MIME type of the image.
   *
   * The old example always said image/jpeg.
   */
  public function testCodeUsesTheMimeType(): void {
    $this->classify(['labels' => 'file']);
    $png = current($this->newestRun()->getFiles());
    // The provider got the real MIME type and file name.
    $this->assertSame(['image/png' => '0.50', $png->getFilename() => '0.40'], $this->bars());
    $code = $this->code();
    $this->assertStringContainsString("\$image = new ImageFile(file_get_contents('path/to/" . $png->getFilename() . "'), 'image/png', '" . $png->getFilename() . "');", $code);
    $this->assertStringNotContainsString('image/jpeg', $code);

    $this->classify(['labels' => 'file'], 'image-test.jpg');
    $jpeg = current($this->newestRun()->getFiles());
    $this->assertSame(['image/jpeg' => '0.50', $jpeg->getFilename() => '0.40'], $this->bars());
    $this->assertStringContainsString("'image/jpeg', '" . $jpeg->getFilename() . "');", $this->code());

    // A deleted image keeps the type stored with its run.
    $jpeg->delete();
    $this->drupalGet(self::PATH);
    $this->assertStringContainsString("'image/jpeg', '" . $jpeg->getFilename() . "');", $this->code());
  }

  /**
   * Tests that the PHP escapes the labels, and the page shows them as text.
   *
   * The old example pasted the labels into PHP strings unescaped.
   */
  public function testLabelsAreEscaped(): void {
    $this->classify(['labels' => "it's\n<b>bold</b>\nC:\\path\n\$var"]);
    $session = $this->assertSession();
    $this->assertSame(['<b>bold</b>' => '0.91', "it's" => '0.06', 'C:\\path' => '0.02', '$var' => '0.01'], $this->bars());
    $session->elementTextEquals('css', self::RUN . ' .aie-image-classification__top', '<b>bold</b>');
    $session->elementNotExists('css', self::RUN . ' .aie-image-classification__top b');
    $session->elementNotExists('css', self::RUN . ' .aie-bars b');

    $code = $this->code();
    $this->assertValidCodeExample($code, ['provider' => ImageClassificationInterface::class]);
    $this->assertStringContainsString("['it\\'s', '<b>bold</b>', 'C:\\\\path', '\$var']", $code);
  }

  /**
   * Tests that labels and file names that run script show as text.
   */
  public function testMarkupShowsAsText(): void {
    $labels = [...self::xssPayloads(), self::xssUrl()];
    $this->classify(['labels' => implode("\n", $labels)]);
    $session = $this->assertSession();
    // The provider sends the labels back; the second one scores highest.
    $this->assertEqualsCanonicalizing($labels, array_keys($this->bars()));
    $session->elementTextEquals('css', self::RUN . ' .aie-image-classification__top', $labels[1]);
    $this->assertNoXss();

    // The label "file" makes the provider answer with the file name. Browsers
    // send no quotes in file names.
    $name = '<img src=x onerror=alert(1)><svg onload=alert(1)>.png';
    $path = \Drupal::service('file_system')->getTempDirectory() . '/' . $name;
    copy($this->root . '/core/tests/fixtures/files/image-test.png', $path);
    $this->classify(['labels' => 'file', 'image[choice]' => 'upload', 'files[image_upload]' => $path]);
    $name = $this->storedFileName($name);
    $this->assertArrayHasKey($name, $this->bars());
    $session->elementTextEquals('css', self::RUN . ':first-child .aie-image__info', $name);
    $session->elementTextEquals('css', self::RUN . ':first-child .aie-lightbox__title', $name);
    $this->assertNoXss();
  }

  /**
   * Tests that blank lines, spaces and repeated labels are dropped.
   */
  public function testLabelsAreCleanedUp(): void {
    $this->classify(['labels' => "  cat \n\nCat\ndog\n\n"]);
    $this->assertSame(['dog' => '0.91', 'cat' => '0.06'], $this->bars());
    $this->assertSession()->elementTextEquals('css', self::RUN . ' .aie-badge', 'Your 2 labels');
  }

  /**
   * Tests the model's own labels: no labels go to the provider.
   */
  public function testModelLabels(): void {
    $this->classify(['label_mode' => 'model', 'labels' => "cat\ndog"]);
    $session = $this->assertSession();
    $session->elementTextEquals('css', self::RUN . ' .aie-badge', 'Model labels');
    $this->assertSame(['coffee mug' => '0.87', 'cup' => '0.08', 'espresso' => '0.02', 'teapot' => '0.01'], $this->bars());
    $session->elementNotExists('css', self::RUN . ' .aie-bars__foot');
    $code = $this->code();
    $this->assertValidCodeExample($code, ['provider' => ImageClassificationInterface::class]);
    $this->assertStringContainsString("// Without labels the model uses its own label set.\n\$input = new ImageClassificationInput(\$image);", $code);
    $this->assertStringNotContainsString("'cat'", $code);

    // The typed labels are kept for the next run.
    $this->clickLink('Edit and run again');
    $session->checkboxChecked('edit-label-mode-model');
    $session->fieldValueEquals('labels', "cat\ndog");
    $session->elementTextEquals('css', '[data-aie-image-classification-count]', 'Model');
  }

  /**
   * Tests a model that answers with its own labels instead of yours.
   */
  public function testModelIgnoresLabels(): void {
    $this->classify(['labels' => "ignore\nhorse"]);
    $session = $this->assertSession();
    $this->assertSame('coffee mug', array_key_first($this->bars()));
    $session->elementTextEquals('css', self::RUN . ' .aie-bars__foot', 'The model used its own labels instead of yours.');
  }

  /**
   * Tests labels without a score and labels the provider left out.
   */
  public function testPartialScores(): void {
    $this->classify(['labels' => "partial\nunsure\nleft out"]);
    $session = $this->assertSession();
    $this->assertSame(['partial' => '0.60', 'unsure' => 'no score'], $this->bars());
    $session->elementTextEquals('css', self::RUN . ' .aie-bars__foot', 'Not scored: left out');
    $scores = $session->elementExists('css', self::RUN . ' [data-aie-image-classification-scores]');
    $this->assertSame([0.6, NULL], json_decode($scores->getAttribute('data-aie-image-classification-scores'), TRUE));
  }

  /**
   * Tests that the cut-off of a run goes into its PHP, and none leaves it out.
   */
  public function testCutOff(): void {
    $this->classify(['min_score' => '0']);
    $session = $this->assertSession();
    // Every bar is there, whatever the cut-off.
    $this->assertCount(4, $this->bars());
    $code = $this->code();
    $this->assertValidCodeExample($code, ['item' => ImageClassificationItem::class]);
    $this->assertStringContainsString("foreach (\$output->getNormalized() as \$item) {\n  \$tags[] = \$item->getLabel();\n}", $code);
    $this->assertStringNotContainsString('getConfidenceScore', $code);

    $this->classify(['min_score' => '0.2']);
    $this->assertCount(4, $this->bars());
    $this->assertStringContainsString('getConfidenceScore() >= 0.2) {', $this->code());
    $this->clickLink('Edit and run again');
    $session->fieldValueEquals('min_score', '0.2');
  }

  /**
   * Tests that your labels need at least one label.
   */
  public function testLabelsRequired(): void {
    $this->classify(['labels' => " \n "]);
    $session = $this->assertSession();
    $session->pageTextContains("Add at least one label, or use the model's labels.");
    $session->elementNotExists('css', self::RUN);
  }

  /**
   * Tests that the image is required.
   */
  public function testImageRequired(): void {
    $this->classify(['image[choice]' => 'upload']);
    $session = $this->assertSession();
    $session->pageTextContains('Image: pick or upload a file.');
    $session->elementNotExists('css', self::RUN);
  }

  /**
   * Tests that a provider error is kept next to its run with Retry.
   */
  public function testProviderError(): void {
    $this->classify(['labels' => "fail\nok"]);
    $session = $this->assertSession();
    $session->elementTextContains('css', self::RUN . '.aie-run--error', 'The test image classifier failed.');
    $session->elementExists('css', self::RUN . '.aie-run--error [data-aie-rerun]');
    $session->elementNotExists('css', self::RUN . ' .aie-code__pre');
    $session->elementNotExists('css', self::RUN . ' button[aria-label="Copy the scores as JSON"]');
  }

  /**
   * Tests that no labels back is a failed run, not an empty card.
   */
  public function testNoLabelsReturned(): void {
    $this->classify(['labels' => "empty\nok"]);
    $session = $this->assertSession();
    $session->elementTextContains('css', self::RUN . '.aie-run--error', 'The provider returned no labels.');
    $session->elementNotExists('css', self::RUN . ' .aie-bars');
  }

  /**
   * Tests runs against the ai_test provider.
   */
  public function testEchoProvider(): void {
    $this->classify(['labels' => "cat\ndog", 'provider[provider_model]' => 'echoai__gpt-test']);
    $session = $this->assertSession();
    $session->elementTextContains('css', self::RUN . ' .aie-run__meta', 'EchoAI · gpt-test');
    // Equal scores keep the order of the provider.
    $this->assertSame(['cat' => '0.50', 'dog' => '0.50'], $this->bars());

    // It has no labels of its own, so it needs yours.
    $this->classify(['label_mode' => 'model', 'provider[provider_model]' => 'echoai__gpt-test']);
    $session->elementTextContains('css', self::RUN . '.aie-run--error', 'This model may need labels: switch to My labels.');
  }

  /**
   * Tests that editing a run restores its input, image included.
   */
  public function testEditRun(): void {
    $this->classify(['labels' => "cat\ndog", 'min_score' => '0.1']);
    $file = current($this->newestRun()->getFiles());
    $this->clickLink('Edit and run again');
    $session = $this->assertSession();
    $session->checkboxChecked('edit-image-choice-recent' . $file->id());
    $session->checkboxChecked('edit-label-mode-mine');
    $session->fieldValueEquals('labels', "cat\ndog");
    $session->fieldValueEquals('min_score', '0.1');
    $session->fieldValueEquals('provider[provider_model]', self::MODEL);

    // Running it again classifies the same file, picked from recent results.
    $this->submitForm([], 'Classify image');
    $this->assertSame(['dog' => '0.91', 'cat' => '0.06'], $this->bars());
    $this->assertSame($file->id(), current($this->newestRun()->getFiles())->id());
  }

  /**
   * Tests "Use as source": an image of an earlier run is picked.
   */
  public function testUseAsSource(): void {
    $this->classify(['labels' => "cat\ndog"]);
    $first = $this->newestRun();
    $file = current($first->getFiles());

    $this->drupalGet(self::PATH, ['query' => ['source' => $first->uuid(), 'file' => $file->id()]]);
    $session = $this->assertSession();
    $session->checkboxChecked('edit-image-choice-recent' . $file->id());
    $this->submitForm(['labels' => "cat\ndog", 'provider[provider_model]' => self::MODEL], 'Classify image');
    $this->assertSame(['dog' => '0.91', 'cat' => '0.06'], $this->bars());
    $this->assertSame($first->id(), $this->newestRun()->getSource()?->id());

    // A run of another user cannot be used as a source.
    $this->drupalLogin($this->drupalCreateUser(['access ai prompt']));
    $this->drupalGet(self::PATH, ['query' => ['source' => $first->uuid(), 'file' => $file->id()]]);
    $session->elementNotExists('css', '.aie-file__recent');
  }

}
