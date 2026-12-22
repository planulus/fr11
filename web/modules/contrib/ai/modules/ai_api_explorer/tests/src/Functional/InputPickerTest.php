<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_api_explorer\Functional;

use Drupal\Component\Serialization\Json;
use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\TestFileCreationTrait;
use Drupal\Tests\ai_api_explorer\Traits\StoredFileNameTrait;
use Drupal\Tests\ai_api_explorer\Traits\XssAssertionsTrait;
use Drupal\ai\OperationType\GenericType\ImageFile;
use Drupal\ai_api_explorer\Entity\ExplorerRunInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the explorer input picker: uploads, recent results and sources.
 */
#[Group('ai_api_explorer')]
#[RunTestsInSeparateProcesses]
final class InputPickerTest extends BrowserTestBase {

  use TestFileCreationTrait;
  use XssAssertionsTrait;
  use StoredFileNameTrait;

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
   * The explorer path.
   */
  private const PATH = 'admin/config/ai/explorers/picker_test';

  /**
   * Uploads an image and runs the explorer.
   */
  private function uploadAndRun(): void {
    $png = array_values(array_filter($this->getTestFiles('image'), fn ($file) => str_ends_with($file->filename, '.png')))[0];
    $this->drupalGet(self::PATH);
    $this->submitForm([
      'image[choice]' => 'upload',
      'files[image_upload]' => \Drupal::service('file_system')->realpath($png->uri),
    ], 'Inspect');
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // Runs are checked in storage, and the history is off by default.
    $this->config('ai_api_explorer.settings')->set('history.enabled', TRUE)->save();
  }

  /**
   * Tests uploading a file and picking it again from recent results.
   */
  public function testUploadThenRecent(): void {
    $this->drupalLogin($this->drupalCreateUser(['access ai prompt']));
    $this->drupalGet(self::PATH);
    $session = $this->assertSession();
    $session->elementExists('css', 'fieldset.aie-file input[name="image[choice]"][value="upload"]');
    $session->elementTextContains('css', '.aie-file__note', 'Media is off on this site');

    $this->uploadAndRun();
    $session->elementTextContains('css', '#picker-results .aie-output', ImageFile::class . ' image/png');
    $session->elementTextContains('css', '#picker-results .aie-output', 'from upload');
    $runs = \Drupal::entityTypeManager()->getStorage('ai_api_explorer_run')->loadMultiple();
    $run = reset($runs);
    $this->assertInstanceOf(ExplorerRunInterface::class, $run);
    $file = current($run->getFiles());
    $this->assertTrue($file->isPermanent());
    $this->assertStringStartsWith('private://ai_api_explorer/uploads/', $file->getFileUri());

    // The file is offered as a recent result now.
    $this->drupalGet(self::PATH);
    $recent = 'recent:' . $file->id();
    $session->elementExists('css', '.aie-file__recent input[value="' . $recent . '"]');
    $session->elementExists('css', '.aie-file__recent label img');
    $this->submitForm(['image[choice]' => $recent], 'Inspect');
    $session->elementTextContains('css', '#picker-results .aie-run:first-child .aie-output', 'from recent');

    // Another user does not get it.
    $this->drupalLogin($this->drupalCreateUser(['access ai prompt']));
    $this->drupalGet(self::PATH);
    $session->elementNotExists('css', '.aie-file__recent');
  }

  /**
   * Tests that a file name that runs script shows as text in the picker.
   */
  public function testFileNameShowsAsText(): void {
    $this->drupalLogin($this->drupalCreateUser(['access ai prompt']));
    // Browsers send no quotes in file names.
    $name = '<img src=x onerror=alert(1)><svg onload=alert(1)>.png';
    $png = array_values(array_filter($this->getTestFiles('image'), fn ($file) => str_ends_with($file->filename, '.png')))[0];
    $path = \Drupal::service('file_system')->getTempDirectory() . '/' . $name;
    copy(\Drupal::service('file_system')->realpath($png->uri), $path);
    $this->drupalGet(self::PATH);
    $this->submitForm(['image[choice]' => 'upload', 'files[image_upload]' => $path], 'Inspect');
    $session = $this->assertSession();
    $name = $this->storedFileName($name);
    $session->elementTextEquals('css', '#picker-results .aie-run .aie-run__title', $name);
    $this->assertNoXss();

    // The recent file shows its name, and the preview gets it as data.
    $this->drupalGet(self::PATH);
    $recent = $session->elementExists('css', '.aie-file__recent');
    $this->assertStringContainsString($name, $recent->getText());
    $this->assertSame($name, Json::decode($recent->getAttribute('data-aie-file-preview'))['name']);
    $this->assertNoXss();
  }

  /**
   * Tests that an uploaded file is listed once, not twice.
   *
   * The preview card names the file and gives its size, so the row the
   * managed file element renders would say it again, with the size rounded
   * differently.
   */
  public function testUploadedFileIsListedOnce(): void {
    $this->drupalLogin($this->drupalCreateUser(['access ai prompt']));
    $png = array_values(array_filter($this->getTestFiles('image'), fn ($file) => str_ends_with($file->filename, '.png')))[0];
    $name = basename($png->uri);
    $this->drupalGet(self::PATH);
    $this->submitForm([
      'image[choice]' => 'upload',
      'files[image_upload]' => \Drupal::service('file_system')->realpath($png->uri),
    ], 'Upload');

    $session = $this->assertSession();
    // The upload carries the preview data the card is built from.
    $upload = $session->elementExists('css', '[data-aie-file-part="upload"]');
    $this->assertSame($name, Json::decode($upload->getAttribute('data-aie-file-preview'))['name']);
    // The managed file element no longer repeats the name and size.
    $session->elementNotExists('css', '[data-aie-file-part="upload"] .file');
    $this->assertStringNotContainsString($name, $upload->getText());
    // Its Remove button stays, so the upload can still be cleared.
    $session->elementExists('css', '[data-aie-file-part="upload"] input[value="Remove"]');
  }

  /**
   * Tests that explorer files that could run script are only downloaded.
   */
  public function testFileDownloadHeaders(): void {
    $account = $this->drupalCreateUser(['access ai prompt']);
    $this->drupalLogin($account);
    $this->uploadAndRun();
    $runs = \Drupal::entityTypeManager()->getStorage('ai_api_explorer_run')->loadMultiple();
    $png = current(reset($runs)->getFiles());
    $urls = \Drupal::service('file_url_generator');
    $this->drupalGet($urls->generateAbsoluteString($png->getFileUri()));
    $session = $this->assertSession();
    $session->statusCodeEquals(200);
    $session->responseHeaderContains('Content-Disposition', 'inline;');
    $session->responseHeaderEquals('X-Content-Type-Options', 'nosniff');

    $svg = \Drupal::service('ai_api_explorer.run_manager')->saveFile('<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"/>', 'result.svg', 'image/svg+xml');
    $svg->setOwnerId((int) $account->id())->save();
    $this->drupalGet($urls->generateAbsoluteString($svg->getFileUri()));
    $session->statusCodeEquals(200);
    $session->responseHeaderContains('Content-Disposition', 'attachment;');
    $session->responseHeaderEquals('X-Content-Type-Options', 'nosniff');
  }

  /**
   * Tests "Use as source", which picks a file of an earlier run.
   */
  public function testUseAsSource(): void {
    $this->drupalLogin($this->drupalCreateUser(['access ai prompt']));
    $this->uploadAndRun();
    $runs = \Drupal::entityTypeManager()->getStorage('ai_api_explorer_run')->loadMultiple();
    $first = reset($runs);
    $file = current($first->getFiles());

    $this->clickLink('Use as source');
    $this->assertStringEndsWith('picker_test?source=' . $first->uuid() . '&file=' . $file->id(), $this->getUrl());
    $this->assertSession()->checkboxChecked('edit-image-choice-recent' . $file->id());
    $this->submitForm([], 'Inspect');

    $storage = \Drupal::entityTypeManager()->getStorage('ai_api_explorer_run');
    $ids = $storage->getQuery()->accessCheck(FALSE)->sort('id', 'DESC')->range(0, 1)->execute();
    $second = $storage->load(reset($ids));
    $this->assertSame($first->id(), $second->getSource()?->id());

    // A run of another user cannot be used as a source.
    $this->drupalLogin($this->drupalCreateUser(['access ai prompt']));
    $this->drupalGet(self::PATH, ['query' => ['source' => $first->uuid(), 'file' => $file->id()]]);
    $this->assertSession()->elementNotExists('css', '.aie-file__recent');
  }

  /**
   * Tests "Use as source" with history off: the link passes only the file.
   */
  public function testUseAsSourceWithoutHistory(): void {
    $this->config('ai_api_explorer.settings')->set('history.enabled', FALSE)->save();
    $this->drupalLogin($this->drupalCreateUser(['access ai prompt']));
    $this->uploadAndRun();
    $this->assertCount(0, $this->loadRuns());
    $fids = \Drupal::entityQuery('file')->accessCheck(FALSE)->execute();
    $fid = (int) reset($fids);

    $this->clickLink('Use as source');
    $this->assertStringEndsWith('picker_test?file=' . $fid, $this->getUrl());
    $session = $this->assertSession();
    $session->checkboxChecked('edit-image-choice-recent' . $fid);
    // The optional mask is not filled with it.
    $session->checkboxChecked('edit-mask-choice-none');
    $this->submitForm([], 'Inspect');
    $session->elementTextContains('css', '#picker-results .aie-run:first-child .aie-output', 'from recent');
  }

  /**
   * Tests that an optional file starts at "No file", also with recent files.
   */
  public function testOptionalFile(): void {
    $this->drupalLogin($this->drupalCreateUser(['access ai prompt']));
    $this->uploadAndRun();
    $session = $this->assertSession();
    $session->elementTextContains('css', '#picker-results .aie-output', 'mask none');

    $this->drupalGet(self::PATH);
    // The required image has no "No file" choice.
    $session->elementNotExists('css', 'input[name="image[choice]"][value="none"]');
    $session->checkboxChecked('edit-mask-choice-none');
    $session->elementExists('css', 'input[name="mask[choice]"][value^="recent:"]');
    $runs = \Drupal::entityTypeManager()->getStorage('ai_api_explorer_run')->loadMultiple();
    $file = current(reset($runs)->getFiles());
    $this->submitForm(['image[choice]' => 'recent:' . $file->id()], 'Inspect');
    $session->elementTextContains('css', '#picker-results .aie-run:first-child .aie-output', 'mask none');

    $this->submitForm(['image[choice]' => 'recent:' . $file->id(), 'mask[choice]' => 'recent:' . $file->id()], 'Inspect');
    $session->elementTextContains('css', '#picker-results .aie-run:first-child .aie-output', 'mask ' . $file->id());
  }

  /**
   * Tests taking a file out of the recent files.
   */
  public function testForgetRecentFile(): void {
    $owner = $this->drupalCreateUser(['access ai prompt']);
    $this->drupalLogin($owner);
    $this->uploadAndRun();
    $run = $this->loadRuns()[0];
    $file = current($run->getFiles());
    $this->drupalGet(self::PATH);
    $item = $this->assertSession()->elementExists('css', '.aie-file__recent[data-aie-file-forget]');
    $url = $this->getAbsoluteUrl($item->getAttribute('data-aie-file-forget'));
    $token = (string) $item->getAttribute('data-aie-file-token');

    // A wrong token, and another user, cannot remove it.
    $this->assertSame(403, $this->forget($url, 'wrong'));
    $other = $this->drupalCreateUser(['access ai prompt']);
    $this->drupalLogin($other);
    $this->assertSame(403, $this->forget($url, $token));
    $this->assertNotNull(\Drupal::entityTypeManager()->getStorage('file')->loadUnchanged($file->id()));

    // The owner can: the file leaves the run and is deleted.
    $this->drupalLogin($owner);
    $this->drupalGet(self::PATH);
    $token = (string) $this->assertSession()->elementExists('css', '.aie-file__recent[data-aie-file-forget]')->getAttribute('data-aie-file-token');
    $this->assertSame(200, $this->forget($url, $token));
    $this->assertSame([], \Drupal::entityTypeManager()->getStorage('ai_api_explorer_run')->loadUnchanged($run->id())->getFiles());
    $this->assertNull(\Drupal::entityTypeManager()->getStorage('file')->loadUnchanged($file->id()));
    $this->drupalGet(self::PATH);
    $this->assertSession()->elementNotExists('css', '.aie-file__recent');
  }

  /**
   * Posts to the forget URL of a recent file as the logged in user.
   *
   * @return int
   *   The status code.
   */
  private function forget(string $url, string $token): int {
    return $this->getHttpClient()->post($url, [
      'form_params' => ['token' => $token],
      'cookies' => $this->getSessionCookies(),
      'http_errors' => FALSE,
    ])->getStatusCode();
  }

  /**
   * Returns the stored runs.
   *
   * @return \Drupal\ai_api_explorer\Entity\ExplorerRunInterface[]
   *   The runs.
   */
  private function loadRuns(): array {
    return array_values(\Drupal::entityTypeManager()->getStorage('ai_api_explorer_run')->loadMultiple());
  }

  /**
   * Tests that the file is required.
   */
  public function testRequired(): void {
    $this->drupalLogin($this->drupalCreateUser(['access ai prompt']));
    $this->drupalGet(self::PATH);
    $this->submitForm(['image[choice]' => 'upload'], 'Inspect');
    $this->assertSession()->pageTextContains('Source image: pick or upload a file.');
    $this->assertCount(0, \Drupal::entityTypeManager()->getStorage('ai_api_explorer_run')->loadMultiple());
  }

}
