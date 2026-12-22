<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_api_explorer\Functional\Explorer;

use Drupal\Core\File\FileExists;
use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\ai_api_explorer\Traits\CodeExampleAssertionsTrait;
use Drupal\Tests\ai_api_explorer\Traits\StoredFileNameTrait;
use Drupal\Tests\ai_api_explorer\Traits\XssAssertionsTrait;
use Drupal\ai\OperationType\ObjectDetection\ObjectDetectionInterface;
use Drupal\ai\OperationType\ObjectDetection\ObjectDetectionOutput;
use Drupal\ai_api_explorer\Entity\ExplorerRunInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the Object Detection explorer.
 */
#[Group('ai_api_explorer')]
#[RunTestsInSeparateProcesses]
final class ObjectDetectionExplorerTest extends BrowserTestBase {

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
  private const PATH = 'admin/config/ai/explorers/object_detection_generator';

  /**
   * The test provider and model.
   */
  private const MODEL = 'ai_api_explorer_test_object_detection__detector';

  /**
   * The results region.
   */
  private const RESULTS = '#object-detection-results';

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
   * Uploads a 360 × 240 PNG under a name and detects objects in it.
   *
   * The name picks the answer of the test provider.
   */
  private function detect(string $name, array $edit = []): void {
    $file_system = \Drupal::service('file_system');
    $uri = $file_system->copy($this->root . '/core/tests/fixtures/files/image-1.png', 'public://' . $name, FileExists::Replace);
    $this->drupalGet(self::PATH);
    $this->submitForm($edit + [
      'image[choice]' => 'upload',
      'files[image_upload]' => $file_system->realpath($uri),
      'provider[provider_model]' => self::MODEL,
    ], 'Detect objects');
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
   * Tests that the boxes are drawn on the image, with a table and the code.
   */
  public function testDetect(): void {
    $this->drupalGet(self::PATH);
    $session = $this->assertSession();
    $session->elementExists('css', 'fieldset.aie-file input[name="image[choice]"][value="upload"]');
    $session->fieldValueEquals('min_score', '0.5');

    $this->detect("it's.png");
    $name = $this->storedFileName("it's.png");
    $card = self::RESULTS . ' .aie-run';
    $session->elementTextEquals('css', "$card .aie-badge", '3 objects');
    $session->elementTextEquals('css', "$card .aie-run__title", $name);
    $session->elementTextContains('css', "$card .aie-run__meta", 'Test object detector · detector');
    $session->elementTextContains('css', "$card .aie-run__meta", '360 × 240');

    // The image is shown with the boxes on it, not only numbers in a table.
    $run = $this->latestRun();
    $file = current($run->getFiles());
    $this->assertTrue($file->isPermanent());
    $image = $session->elementExists('css', "$card [data-aie-view-pane='od-result:boxes'] .aie-boxes img");
    $this->assertSame(\Drupal::service('file_url_generator')->generateString($file->getFileUri()), $image->getAttribute('src'));
    $this->assertSame("$name with 3 boxes: person, bicycle", $image->getAttribute('alt'));
    $boxes = $this->getSession()->getPage()->findAll('css', "$card .aie-bbox");
    $this->assertCount(3, $boxes);
    $this->assertSame('person', $boxes[0]->getAttribute('data-label'));
    $this->assertSame('0.97', $boxes[0]->getAttribute('data-score'));
    $this->assertStringContainsString('left: 10%; top: 20%; width: 40%; height: 70%;', $boxes[0]->getAttribute('style'));
    $this->assertSame('person 0.97', $boxes[0]->find('css', '.aie-bbox__tag')->getText());
    // Label toggles with their counts and the minimum confidence.
    $session->elementTextEquals('css', "$card [data-aie-box-label=person]", 'person2');
    $session->elementTextEquals('css', "$card [data-aie-box-label=bicycle]", 'bicycle1');
    $session->elementAttributeContains('css', "$card [data-aie-box-label=person]", 'aria-pressed', 'true');
    $session->elementAttributeContains('css', "$card input[data-aie-box-min]", 'value', '50');

    // The table lists the boxes as the provider returned them.
    $session->elementAttributeExists('css', "$card [data-aie-view-pane='od-result:table']", 'hidden');
    $headers = array_map(fn ($th) => $th->getText(), $this->getSession()->getPage()->findAll('css', "$card [data-aie-view-pane='od-result:table'] th"));
    $this->assertSame(['Label', 'Confidence', 'xmin', 'ymin', 'xmax', 'ymax'], $headers);
    $cells = array_map(fn ($td) => $td->getText(), $this->getSession()->getPage()->findAll('css', "$card [data-aie-view-pane='od-result:table'] tbody tr:first-child td"));
    $this->assertSame(['person', '0.97', '36', '48', '180', '216'], $cells);
    // The label is model text, so it is laid out in its own direction.
    $session->elementTextEquals('css', "$card [data-aie-view-pane='od-result:table'] tbody tr:first-child .aie-object-detection__label", 'person');
    $session->elementExists('css', self::RESULTS . ' [data-aie-view-switch=od-result] button[data-aie-view=table]');

    // The boxes can be copied as JSON.
    $copy = $session->elementExists('css', "$card button[aria-label='Copy the boxes as JSON']");
    $json = json_decode($copy->getAttribute('data-aie-copy-text'), TRUE);
    $this->assertSame([
      'label' => 'person',
      'score' => 0.97,
      'box' => ['xmin' => 36, 'ymin' => 48, 'xmax' => 180, 'ymax' => 216],
    ], $json[0]);

    $code = $this->codeFromElement($session->elementExists('css', "$card .aie-code__pre"));
    $this->assertValidCodeExample($code, [
      'provider' => ObjectDetectionInterface::class,
      'output' => ObjectDetectionOutput::class,
    ]);
    $quoted = addcslashes($name, "'\\");
    $this->assertStringContainsString("\$image = new ImageFile(file_get_contents('path/to/$quoted'), 'image/png', '$quoted');", $code);
    $this->assertStringContainsString("->createInstance('ai_api_explorer_test_object_detection');", $code);
    $this->assertStringContainsString("objectDetection(new ObjectDetectionInput(\$image), 'detector', ['my_module']);", $code);
    $this->assertStringContainsString('$box = $object->getBox();', $code);
  }

  /**
   * Tests boxes in fractions of the image and boxes as lists.
   */
  public function testOtherBoxFormats(): void {
    $this->detect('relative.png');
    $session = $this->assertSession();
    $card = self::RESULTS . ' .aie-run:first-child';
    $style = $session->elementExists('css', "$card .aie-bbox")->getAttribute('style');
    $this->assertStringContainsString('left: 10%; top: 20%; width: 40%; height: 70%;', $style);
    $cells = array_map(fn ($td) => $td->getText(), $this->getSession()->getPage()->findAll('css', "$card [data-aie-view-pane='od-result:table'] tbody tr:first-child td"));
    $this->assertSame(['person', '0.97', '0.1', '0.2', '0.5', '0.9'], $cells);

    $this->detect('list.png');
    $this->assertCount(3, $this->getSession()->getPage()->findAll('css', "$card .aie-bbox"));
    $headers = array_map(fn ($th) => $th->getText(), $this->getSession()->getPage()->findAll('css', "$card [data-aie-view-pane='od-result:table'] th"));
    $this->assertSame(['Label', 'Confidence', 'Box'], $headers);
    $session->elementTextContains('css', "$card [data-aie-view-pane='od-result:table'] tbody tr:first-child", '[36,48,180,216]');
  }

  /**
   * Tests that markup in a label shows as text.
   */
  public function testMarkupIsEscaped(): void {
    $this->detect('markup.png');
    $session = $this->assertSession();
    $session->elementNotExists('css', self::RESULTS . ' .aie-run b');
    $session->elementTextContains('css', self::RESULTS . ' .aie-bbox__tag', '<b>cat</b> 0.97');
    $session->elementTextContains('css', self::RESULTS . " [data-aie-view-pane='od-result:table'] td", '<b>cat</b>');

    // Labels that run script show as text: on the boxes, the label filter,
    // the table and in the alt text.
    $this->detect('xss.png');
    $run = self::RESULTS . ' .aie-run:first-child';
    $this->assertXssShownAsText("$run .aie-boxes__labels", self::xssPayloads());
    $this->assertXssShownAsText("$run .aie-boxes", self::xssPayloads());
    $this->assertXssShownAsText("$run [data-aie-view-pane='od-result:table']", self::xssPayloads());
    $alt = $session->elementExists('css', "$run .aie-boxes img")->getAttribute('alt');
    foreach (self::xssPayloads() as $payload) {
      $this->assertStringContainsString($payload, $alt);
      $session->elementExists('css', "$run [data-aie-box-label=\"" . addcslashes($payload, '"\\') . "\"]");
    }
    $this->assertNoXss();
  }

  /**
   * Tests a run that finds nothing: the image shows with a note.
   */
  public function testNothingFound(): void {
    $this->detect('empty.png');
    $session = $this->assertSession();
    $session->elementTextEquals('css', self::RESULTS . ' .aie-run .aie-badge', '0 objects');
    $session->elementTextContains('css', self::RESULTS . ' .aie-run .aie-notice', 'No objects found');
    $session->elementExists('css', self::RESULTS . ' .aie-run img[alt="empty.png"]');
    $session->elementNotExists('css', self::RESULTS . ' .aie-run--error');
  }

  /**
   * Tests that a failed run keeps its message next to it, with Retry.
   */
  public function testFailure(): void {
    $this->detect('fail.png');
    $session = $this->assertSession();
    $session->elementTextContains('css', self::RESULTS . ' .aie-run--error', 'The test detector could not read the image.');
    $session->elementExists('css', self::RESULTS . ' .aie-run--error [data-aie-rerun]');
    $session->elementTextEquals('css', self::RESULTS . ' .aie-run--error .aie-run__title', 'fail.png');
  }

  /**
   * Tests that the image is required.
   */
  public function testImageRequired(): void {
    $this->drupalGet(self::PATH);
    $this->submitForm([
      'image[choice]' => 'upload',
      'provider[provider_model]' => self::MODEL,
    ], 'Detect objects');
    $this->assertSession()->pageTextContains('Image: pick or upload a file.');
    $this->assertCount(0, \Drupal::entityTypeManager()->getStorage('ai_api_explorer_run')->loadMultiple());
  }

  /**
   * Tests that editing a run restores its image, model and confidence.
   */
  public function testEditRun(): void {
    $this->detect('photo.png', ['min_score' => '0.3']);
    $session = $this->assertSession();
    $session->elementAttributeContains('css', self::RESULTS . ' input[data-aie-box-min]', 'value', '30');
    $fid = current($this->latestRun()->getFiles())->id();

    $edit = $this->getSession()->getPage()->find('css', self::RESULTS . ' .aie-run a[aria-label="Edit and run again"]');
    $this->drupalGet($this->getAbsoluteUrl($edit->getAttribute('href')));
    $session->checkboxChecked('edit-image-choice-recent' . $fid);
    $session->fieldValueEquals('min_score', '0.3');
    $session->fieldValueEquals('provider[provider_model]', self::MODEL);

    // Running it again uses the same image.
    $this->submitForm([], 'Detect objects');
    $this->assertSame((int) $fid, (int) current($this->latestRun()->getFiles())->id());
    $this->assertCount(2, $this->getSession()->getPage()->findAll('css', self::RESULTS . ' .aie-run'));
  }

  /**
   * Tests "Use as source" links from other explorers.
   */
  public function testUseAsSource(): void {
    $this->detect('photo.png');
    $first = $this->latestRun();
    $file = current($first->getFiles());
    $this->drupalGet(self::PATH, ['query' => ['source' => $first->uuid(), 'file' => $file->id()]]);
    $this->assertSession()->checkboxChecked('edit-image-choice-recent' . $file->id());
    $this->submitForm(['provider[provider_model]' => self::MODEL], 'Detect objects');
    $this->assertSame($first->id(), $this->latestRun()->getSource()?->id());
  }

  /**
   * Tests that the explorer works with run history off.
   */
  public function testHistoryOff(): void {
    $this->config('ai_api_explorer.settings')->set('history.enabled', FALSE)->save();
    $this->detect('photo.png');
    $session = $this->assertSession();
    $session->elementTextEquals('css', self::RESULTS . ' .aie-run .aie-badge', '3 objects');
    $session->elementExists('css', self::RESULTS . ' .aie-run .aie-boxes img');
    $session->elementNotExists('css', self::RESULTS . ' .aie-run a[aria-label="Edit and run again"]');
    $this->assertCount(0, \Drupal::entityTypeManager()->getStorage('ai_api_explorer_run')->loadMultiple());
  }

}
