<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_api_explorer\Functional\Explorer;

use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\TestFileCreationTrait;
use Drupal\Tests\ai_api_explorer\Traits\ArchiveAssertionsTrait;
use Drupal\Tests\ai_api_explorer\Traits\CodeExampleAssertionsTrait;
use Drupal\Tests\ai_api_explorer\Traits\XssAssertionsTrait;
use Drupal\ai\OperationType\Embeddings\EmbeddingsInterface;
use Drupal\ai\OperationType\Embeddings\EmbeddingsOutput;
use Drupal\ai_api_explorer\Entity\ExplorerRunInterface;
use Drupal\ai_api_explorer\ExplorerRunArchive;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the Embeddings explorer.
 */
#[Group('ai_api_explorer')]
#[RunTestsInSeparateProcesses]
final class EmbeddingsExplorerTest extends BrowserTestBase {

  use CodeExampleAssertionsTrait;
  use ArchiveAssertionsTrait;
  use TestFileCreationTrait;
  use XssAssertionsTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['ai', 'ai_api_explorer', 'ai_api_explorer_test', 'ai_test'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'default_admin';

  /**
   * The explorer path.
   */
  private const PATH = 'admin/config/ai/explorers/embeddings_generator';

  /**
   * The test provider, which counts the letters a, b and c.
   */
  private const PROVIDER = 'ai_api_explorer_test_embeddings';

  /**
   * The results region.
   */
  private const RESULTS = '#embeddings-results';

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
   * Opens the explorer and runs it.
   *
   * @param array $edit
   *   Field values.
   * @param string $model
   *   The model of the test provider.
   */
  private function embed(array $edit, string $model = 'letters'): void {
    $this->drupalGet(self::PATH);
    $this->submitForm($edit + ['provider[provider_model]' => self::PROVIDER . '__' . $model], 'Embed');
  }

  /**
   * Returns the newest stored run.
   */
  private function newestRun(): ExplorerRunInterface {
    $storage = \Drupal::entityTypeManager()->getStorage('ai_api_explorer_run');
    $storage->resetCache();
    $ids = $storage->getQuery()->accessCheck(FALSE)->sort('id', 'DESC')->range(0, 1)->execute();
    $run = $storage->load(reset($ids));
    $this->assertInstanceOf(ExplorerRunInterface::class, $run);
    return $run;
  }

  /**
   * Tests one text: its vector, facts, copy, download and code.
   */
  public function testOneText(): void {
    $this->drupalGet(self::PATH);
    $session = $this->assertSession();
    $session->checkboxChecked('edit-mode-one');
    $session->fieldExists('texts[0]');
    $session->fieldExists('texts[9]');
    // One text takes an optional image; each model says if it reads images.
    $session->elementExists('css', '[data-aie-embeddings-image] fieldset.aie-file input[name="image[choice]"][value="upload"]');
    $facts = json_decode($session->elementExists('css', '[data-aie-embeddings-models]')->getAttribute('data-aie-embeddings-models'), TRUE);
    $this->assertFalse($facts[self::PROVIDER . '__letters']['image']);
    $this->assertTrue($facts[self::PROVIDER . '__pixels']['image']);
    $session->elementAttributeContains('css', '[data-aie-embeddings-image-hint]', 'data-aie-off', '@model reads text only, so images are off.');
    $session->elementAttributeContains('css', '[data-aie-embeddings-image-hint]', 'data-aie-unknown', '@model does not say that it reads images, so images are off.');
    // A model that does not say whether it reads images, as real providers
    // today, gets no image either.
    $this->assertNull($facts['echoai__gpt-test']['image']);

    $this->embed(['texts[0]' => "It's a cab"]);
    $card = self::RESULTS . ' .aie-run';
    $session->elementTextContains('css', "$card .aie-badge", 'One text');
    $session->elementTextContains('css', "$card .aie-run__title", "It's a cab");
    $meta = $session->elementExists('css', "$card .aie-run__meta")->getText();
    $this->assertStringContainsString('Test embedder · letters', $meta);
    $this->assertStringContainsString('4 dimensions', $meta);
    $this->assertStringContainsString('3 tokens', $meta);
    // Dimensions and a preview instead of the whole vector in a paragraph.
    $session->elementTextContains('css', "$card .aie-embeddings__vector", '[2.0000, 1.0000, 1.0000, 0.0000]');
    $session->elementTextContains('css', "$card .aie-embeddings__vector", 'Length 2.449.');
    // The vector stays available to copy and download.
    $copy = $session->elementExists('css', "$card [data-aie-copy][aria-label='Copy the vector']");
    $this->assertSame('[2.0,1.0,1.0,0.0]', $this->codeFromElement($session->elementExists('css', "$card " . $copy->getAttribute('data-aie-copy'))));
    $session->elementExists('css', "$card a[download][aria-label='Download the vectors as JSON']");
    // The full vector is one click away.
    $session->elementTextContains('css', "$card [aria-controls^='aie-embeddings-full']", 'Full vector');
    $session->elementTextContains('css', "$card .aie-embeddings__full .aie-code__pre", '[2.0,1.0,1.0,0.0]');
    // The card holds the vector once: the copy button reads it from the full
    // vector block instead of carrying its own copy.
    $this->assertFalse($copy->hasAttribute('data-aie-copy-text'));
    $this->assertSame(1, substr_count($session->elementExists('css', $card)->getHtml(), '2.0,1.0,1.0,0.0'));
    $files = $this->newestRun()->getFiles();
    $json = json_decode((string) file_get_contents(reset($files)->getFileUri()), TRUE);
    $this->assertSame('letters', $json['model']);
    $this->assertSame([2.0, 1.0, 1.0, 0.0], $json['items'][0]['vector']);

    $code = $this->codeFromElement($session->elementExists('css', "$card [data-aie-run-code] .aie-code__pre"));
    // The old example called getRaw(), which does not exist.
    $this->assertValidCodeExample($code, [
      'provider' => EmbeddingsInterface::class,
      'output' => EmbeddingsOutput::class,
    ]);
    $this->assertStringContainsString("->createInstance('ai_api_explorer_test_embeddings');", $code);
    $this->assertStringContainsString("\$input = new EmbeddingsInput('It\\'s a cab');", $code);
    $this->assertStringContainsString("embeddings(\$input, 'letters', ['my_module']);", $code);
    $this->assertStringContainsString('$raw = $output->getRawOutput();', $code);
    $this->assertStringNotContainsString('getRaw()', $code);

    // The site now knows the size of the model's vectors.
    $this->drupalGet(self::PATH);
    $this->assertStringContainsString('"ai_api_explorer_test_embeddings__letters":{"chips":["4 dimensions"]', (string) $session->elementExists('css', '[data-aie-embeddings-models]')->getAttribute('data-aie-embeddings-models'));
  }

  /**
   * Tests that texts that run script show as text, alone and compared.
   */
  public function testMarkupShowsAsText(): void {
    $this->embed(['texts[0]' => self::xssText()]);
    $card = self::RESULTS . ' .aie-run:first-child';
    $this->assertXssShownAsText("$card .aie-run__title");
    $this->assertNoXss();

    $texts = [...self::xssPayloads(), self::xssUrl()];
    $this->embed(['mode' => 'compare'] + array_combine(['texts[0]', 'texts[1]', 'texts[2]', 'texts[3]'], $texts));
    $session = $this->assertSession();
    $this->assertXssShownAsText("$card .aie-embeddings__legend", $texts);
    $this->assertXssShownAsText("$card [data-aie-embeddings-near]", array_slice($texts, 1));
    foreach ($texts as $index => $text) {
      $session->elementTextContains('css', "$card [data-aie-embeddings-anchor] option[value=\"$index\"]", $text);
    }
    $this->assertNoXss();
  }

  /**
   * Tests comparing texts: matrix, nearest texts, vectors and code.
   */
  public function testCompare(): void {
    $this->embed([
      'mode' => 'compare',
      'texts[0]' => 'a',
      'texts[1]' => 'ab',
      'texts[2]' => ' ',
      'texts[3]' => 'c',
    ]);
    $session = $this->assertSession();
    $card = self::RESULTS . ' .aie-run';
    $session->elementTextContains('css', "$card .aie-badge", 'Compared 3 texts');
    $session->elementNotExists('css', "$card .aie-run__title");
    $session->elementTextContains('css', "$card .aie-run__meta", 'over 3 requests');
    $session->elementTextContains('css', "$card .aie-run__meta", '4 dimensions');

    // Cosine similarity of every pair: "a" and "ab" are 1/√2 apart.
    $session->elementsCount('css', "$card .aie-embeddings__matrix tbody tr", 3);
    $session->elementTextEquals('css', "$card .aie-embeddings__matrix tbody tr:nth-child(1) td:nth-of-type(2)", '0.71');
    $session->elementTextEquals('css', "$card .aie-embeddings__matrix tbody tr:nth-child(1) td:nth-of-type(3)", '0.00');
    $session->elementTextEquals('css', "$card .aie-embeddings__matrix tbody tr:nth-child(2) td:nth-of-type(2)", '1');
    $session->elementAttributeContains('css', "$card .aie-embeddings__matrix tbody tr:nth-child(1) td:nth-of-type(2)", 'title', 'T1 and T2: 0.707');
    $session->elementTextContains('css', "$card .aie-embeddings__legend", 'T3');

    // Nearest to the first text, ranked; the other lists wait for the select.
    // The text of a label sits between a first strong isolate and a pop
    // directional isolate, so a right-to-left text keeps "T2" on its left.
    $label = "T2 · \u{2068}ab\u{2069}";
    $session->optionExists('aie-embeddings-anchor-' . $this->newestRun()->uuid(), $label);
    $nearest = "$card [data-aie-embeddings-near='0']";
    $session->elementAttributeNotExists('css', $nearest, 'hidden');
    $session->elementTextContains('css', "$nearest .aie-bar--top .aie-bar__label", $label);
    $session->elementTextContains('css', "$nearest .aie-bar--top .aie-bar__value", '0.707');
    $session->elementsCount('css', "$nearest .aie-bar", 2);
    $session->elementAttributeExists('css', "$card [data-aie-embeddings-near='1']", 'hidden');

    $session->elementsCount('css', "$card .aie-embeddings__vectors tbody tr", 3);
    $session->elementTextContains('css', "$card .aie-embeddings__vectors", 'First 4 of 4 values');
    // The full embeddings matrix: one row per text, to copy or to read.
    $copy = $session->elementExists('css', "$card [data-aie-copy][aria-label='Copy the embeddings matrix']");
    $this->assertFalse($copy->hasAttribute('data-aie-copy-text'));
    $matrix = json_decode($this->codeFromElement($session->elementExists('css', "$card " . $copy->getAttribute('data-aie-copy'))), TRUE);
    $this->assertCount(3, $matrix);
    $this->assertCount(4, $matrix[0]);
    $this->assertSame($matrix, $this->newestRun()->getOutput()['vectors']);
    $session->elementTextContains('css', "$card [aria-controls^='aie-embeddings-full']", 'Full embeddings matrix');
    $this->assertSame($matrix, json_decode($this->codeFromElement($session->elementExists('css', "$card .aie-embeddings__full .aie-code__pre")), TRUE));
    // Each vector is in the card once.
    $this->assertSame(1, substr_count($session->elementExists('css', $card)->getHtml(), json_encode($matrix[0], JSON_PRESERVE_ZERO_FRACTION)));
    $session->elementExists('css', "$card a[download]");
    $json = json_decode((string) file_get_contents(current($this->newestRun()->getFiles())->getFileUri()), TRUE);
    $this->assertSame(['a', 'ab', 'c'], array_column($json['items'], 'text'));
    $this->assertEqualsWithDelta(0.7071, $json['similarity'][0][1], 0.0001);

    $code = $this->codeFromElement($session->elementExists('css', "$card [data-aie-run-code] .aie-code__pre"));
    $this->assertValidCodeExample($code, [
      'provider' => EmbeddingsInterface::class,
      'output' => EmbeddingsOutput::class,
    ]);
    $this->assertStringContainsString("\$texts = ['a', 'ab', 'c'];", $code);
    $this->assertStringContainsString("\$provider->embeddings(new EmbeddingsInput(\$text), 'letters', ['my_module']);", $code);
    $this->assertStringContainsString('$similarity = $cosine($vectors[0], $vectors[1]);', $code);
  }

  /**
   * Tests that a run needs a text, and Compare two.
   */
  public function testNothingToEmbed(): void {
    $this->embed(['texts[0]' => '  ']);
    $this->assertSession()->pageTextContains('Enter a text or pick an image.');
    $this->embed(['mode' => 'compare', 'texts[0]' => 'a']);
    $this->assertSession()->pageTextContains('Enter at least two texts to compare.');
    $this->assertSession()->elementNotExists('css', self::RESULTS . ' .aie-run');
  }

  /**
   * Tests an image embedded with the text, and models that read text only.
   */
  public function testImage(): void {
    $image = $this->root . '/core/tests/fixtures/files/image-1.png';
    $session = $this->assertSession();
    $this->embed(['texts[0]' => 'a cab', 'image[choice]' => 'upload', 'files[image_upload]' => $image], 'pixels');
    $card = self::RESULTS . ' .aie-run';
    $session->elementTextContains('css', "$card .aie-badge", 'Text and image');
    // The test model sets the last value for an image.
    $session->elementTextContains('css', "$card .aie-embeddings__vector", '[2.0000, 1.0000, 1.0000, 1.0000]');
    $session->elementExists('css', "$card .aie-embeddings__run-image img");
    $run = $this->newestRun();
    $file = \Drupal::entityTypeManager()->getStorage('file')->load($run->getInput()['image']);
    $this->assertSame('image-1.png', $file->getFilename());
    $code = $this->codeFromElement($session->elementExists('css', "$card [data-aie-run-code] .aie-code__pre"));
    $this->assertValidCodeExample($code);
    $this->assertStringContainsString('$binary = file_get_contents(' . var_export($file->getFileUri(), TRUE) . ');', $code);
    $this->assertStringContainsString("\$input->setImage(new ImageFile(\$binary, 'image/png', 'image-1.png'));", $code);

    // An image alone is enough to embed.
    $this->embed(['image[choice]' => 'recent:' . $file->id()], 'pixels');
    $session->elementTextContains('css', "$card .aie-badge", 'One image');
    $session->elementTextContains('css', "$card .aie-run__title", 'image-1.png');

    // A model that reads text only does not get the image.
    $this->embed(['texts[0]' => 'a cab', 'image[choice]' => 'recent:' . $file->id()], 'letters');
    $session->elementTextContains('css', self::RESULTS . ' .aie-run--error', 'The model letters reads text only.');

    // Nor does a model that does not say: such providers drop the image and
    // would embed the text alone.
    $this->drupalGet(self::PATH);
    $this->submitForm([
      'texts[0]' => 'a cab',
      'image[choice]' => 'recent:' . $file->id(),
      'provider[provider_model]' => 'echoai__gpt-test',
    ], 'Embed');
    $session->elementTextContains('css', self::RESULTS . ' .aie-run--error', 'The model gpt-test does not say that it reads images.');

    // Compare sends no image.
    $this->embed(['mode' => 'compare', 'texts[0]' => 'a', 'texts[1]' => 'b', 'image[choice]' => 'recent:' . $file->id()], 'pixels');
    $this->assertNull($this->newestRun()->getInput()['image']);
  }

  /**
   * Tests failed runs: provider errors and vectors that are not vectors.
   */
  public function testErrors(): void {
    $session = $this->assertSession();
    $this->embed(['texts[0]' => 'fail']);
    $session->elementTextContains('css', self::RESULTS . ' .aie-run--error', 'The test embedder is down.');
    $session->elementExists('css', self::RESULTS . ' .aie-run--error [data-aie-rerun]');

    $this->embed(['mode' => 'compare', 'texts[0]' => 'a', 'texts[1]' => 'empty']);
    $session->elementTextContains('css', self::RESULTS . ' .aie-run--error', 'The provider returned an empty vector for text 2.');

    // The echo provider of ai_test answers with text instead of numbers.
    $this->drupalGet(self::PATH);
    $this->submitForm(['texts[0]' => 'Hello', 'provider[provider_model]' => 'echoai__gpt-test'], 'Embed');
    $session->elementTextContains('css', self::RESULTS . ' .aie-run--error', 'The provider returned a vector that is not a list of numbers.');
    $session->elementTextContains('css', self::RESULTS . ' .aie-run--error .aie-run__meta', 'EchoAI · gpt-test');
  }

  /**
   * Tests that provider_id and model_id in the URL pick the model.
   *
   * They used to be written to the fields of the Text to speech explorer.
   */
  public function testProviderFromQuery(): void {
    $this->drupalGet(self::PATH, [
      'query' => ['provider_id' => self::PROVIDER, 'model_id' => 'pixels', 'input' => 'Hello'],
    ]);
    $session = $this->assertSession();
    $session->fieldValueEquals('provider[provider_model]', self::PROVIDER . '__pixels');
    $session->fieldValueEquals('texts[0]', 'Hello');

    // A JSON list of texts opens Compare.
    $this->drupalGet(self::PATH, ['query' => ['input' => '["a","b"]']]);
    $session->checkboxChecked('edit-mode-compare');
    $session->fieldValueEquals('texts[1]', 'b');
  }

  /**
   * Tests that editing a run restores its texts, mode and model.
   */
  public function testEditRun(): void {
    $this->embed(['mode' => 'compare', 'texts[0]' => 'a', 'texts[1]' => 'ab', 'texts[2]' => 'c'], 'pixels');
    $edit = $this->getSession()->getPage()->find('css', self::RESULTS . ' .aie-run a[aria-label="Edit and run again"]');
    $this->drupalGet($this->getAbsoluteUrl($edit->getAttribute('href')));
    $session = $this->assertSession();
    $session->checkboxChecked('edit-mode-compare');
    $session->fieldValueEquals('texts[0]', 'a');
    $session->fieldValueEquals('texts[1]', 'ab');
    $session->fieldValueEquals('texts[2]', 'c');
    $session->fieldValueEquals('texts[3]', '');
    $session->elementAttributeNotExists('css', '[data-aie-embeddings-row="2"]', 'hidden');
    $session->elementAttributeExists('css', '[data-aie-embeddings-row="3"]', 'hidden');
    $session->fieldValueEquals('provider[provider_model]', self::PROVIDER . '__pixels');
  }

  /**
   * Tests that the explorer works with run history off.
   */
  public function testHistoryOff(): void {
    $this->config('ai_api_explorer.settings')->set('history.enabled', FALSE)->save();
    $this->embed(['texts[0]' => 'abc']);
    $session = $this->assertSession();
    $session->elementTextContains('css', self::RESULTS . ' .aie-run .aie-embeddings__vector', '[1.0000, 1.0000, 1.0000, 0.0000]');
    $session->pageTextContains('History is off');
    $this->assertSame(0, (int) \Drupal::entityTypeManager()->getStorage('ai_api_explorer_run')->getQuery()->accessCheck(FALSE)->count()->execute());
  }

  /**
   * Tests Export and Import as an archive, with and without an image.
   */
  public function testExportAndImport(): void {
    $this->assertArchiveImportOffered(self::PATH);
    $session = $this->assertSession();

    $this->embed(['mode' => 'compare', 'texts[0]' => 'A cab', 'texts[1]' => 'A taxi']);
    $path = $this->exportArchive();
    $archive = ExplorerRunArchive::open($path, 'ai_api_explorer_embeddings');
    $input = $archive->getInput();
    $this->assertSame(['A cab', 'A taxi'], $input['texts']);
    $this->assertSame('compare', $input['mode']);
    // Nothing was picked, so no image is named and no file ID leaks out.
    $this->assertArrayNotHasKey('image', $input);
    $this->assertArrayNotHasKey('provider', $input);

    $this->drupalGet(self::PATH);
    $this->importArchive($path);
    $session->pageTextContains('Imported the run from the file.');
    $session->fieldValueEquals('texts[0]', 'A cab');
    $session->fieldValueEquals('texts[1]', 'A taxi');
    $session->fieldValueEquals('provider[provider_model]', self::PROVIDER . '__letters');

    // A run with an image: the archive carries the image itself, so the
    // import brings it back rather than only naming it.
    $fixture = $this->root . '/core/tests/fixtures/files/image-1.png';
    $this->embed([
      'texts[0]' => 'a cab',
      'image[choice]' => 'upload',
      'files[image_upload]' => $fixture,
    ], 'pixels');
    $path = $this->exportArchive();
    $archive = ExplorerRunArchive::open($path, 'ai_api_explorer_embeddings');
    $input = $archive->getInput();
    $this->assertSame(['path', 'filename', 'mime_type'], array_keys($input['image']));
    $this->assertSame('image-1.png', $input['image']['filename']);
    $this->assertSame((string) file_get_contents($fixture), $archive->read($input['image']['path']));

    $this->drupalGet(self::PATH);
    $this->importArchive($path);
    $session->pageTextContains('Imported the run from the file.');
    $session->fieldValueEquals('texts[0]', 'a cab');
    $file = $this->chosenArchiveFile('#edit-image');
    $this->assertSame('image-1.png', $file->getFilename());
    $this->assertSame((string) file_get_contents($fixture), (string) file_get_contents($file->getFileUri()));
  }

}
