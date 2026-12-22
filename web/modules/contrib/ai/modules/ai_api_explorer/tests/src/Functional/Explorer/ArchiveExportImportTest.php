<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_api_explorer\Functional\Explorer;

use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\ai_api_explorer\Traits\ArchiveAssertionsTrait;
use Drupal\ai_api_explorer\ExplorerRunArchive;
use Drupal\file\Entity\File;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests Export and Import as .tar.gz on the explorers that use files.
 *
 * One explorer that takes an image and one that takes audio stand for the
 * rest: the archive is built and read by the shared code, so what differs
 * between the explorers is only which input key holds the file.
 *
 * @see \Drupal\ai_api_explorer\ExplorerRunArchive
 */
#[Group('ai_api_explorer')]
#[RunTestsInSeparateProcesses]
final class ArchiveExportImportTest extends BrowserTestBase {

  use ArchiveAssertionsTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['ai', 'ai_test', 'ai_api_explorer', 'ai_api_explorer_test'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'default_admin';

  /**
   * The Image Classification explorer.
   */
  private const IMAGE_PATH = 'admin/config/ai/explorers/image_classification_generator';

  /**
   * The test model that classifies an image.
   */
  private const IMAGE_MODEL = 'ai_api_explorer_test_image_classification__tagger';

  /**
   * The Speech to Text explorer.
   */
  private const AUDIO_PATH = 'admin/config/ai/explorers/speech_to_text_generator';

  /**
   * The test model that transcribes audio.
   */
  private const AUDIO_MODEL = 'ai_api_explorer_test_speech_to_text__scribe';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->config('ai_api_explorer.settings')->set('history.enabled', TRUE)->save();
    $this->drupalLogin($this->drupalCreateUser(['access ai prompt']));
  }

  /**
   * Tests that an archive import keeps the model picked on the page.
   *
   * With "Also use the provider and model saved in the file" not checked,
   * the picked model stays. The JSON import used to clear it, so the form fell
   * back to the default model (#3586880). An archive import ends in the same
   * code, so it is checked here too.
   */
  public function testArchiveImportKeepsPickedProvider(): void {
    $png = (string) file_get_contents($this->imageFixture());
    $path = \Drupal::service('file_system')->getTempDirectory() . '/' . $this->randomMachineName() . '.tar.gz';
    $in_archive = ExplorerRunArchive::INPUT_DIRECTORY . '0-cat.png';
    ExplorerRunArchive::write($path, [
      'format' => 'ai_api_explorer_image_classification',
      'version' => 1,
      'title' => 'A cat',
      'input' => [
        'image' => ['path' => $in_archive, 'filename' => 'cat.png', 'mime_type' => 'image/png'],
      ],
      // Taken, this would set the form to the default model.
      'settings' => ['provider' => ['use_default' => TRUE]],
    ], [$in_archive => $png]);

    $this->drupalGet(self::IMAGE_PATH);
    $this->submitForm(['files[explorer_import_archive]' => $path], 'explorer_import_archive_upload_button');
    $this->submitForm([
      'provider[provider_model]' => self::IMAGE_MODEL,
      'explorer_import_settings' => FALSE,
    ], 'Import');

    $session = $this->assertSession();
    $session->pageTextContains('Imported the run from the file.');
    $session->fieldValueEquals('provider[provider_model]', self::IMAGE_MODEL);
    $this->assertSame('cat.png', $this->chosenArchiveFile('#edit-image')->getFilename());
  }

  /**
   * Tests that an import never reads or deletes another user's file.
   *
   * The import field is a managed file, whose value callback accepts a
   * permanent file anyone may download, such as a public image. So the
   * file ID posted with Import can name a file the user did not upload.
   * Such a file is not an archive, and the import used to delete it on
   * the way out.
   *
   * @param string $path
   *   The explorer.
   * @param string $field
   *   The name of its archive field.
   *
   * @dataProvider importFieldProvider
   */
  #[DataProvider('importFieldProvider')]
  public function testImportLeavesAnotherUsersFileAlone(string $path, string $field): void {
    $owner = $this->drupalCreateUser();
    $uri = 'public://' . $this->randomMachineName() . '.png';
    file_put_contents($uri, (string) file_get_contents($this->imageFixture()));
    $file = File::create(['uri' => $uri, 'uid' => (int) $owner->id()]);
    $file->setPermanent();
    $file->save();

    $this->drupalGet($path);
    $fids = $this->getSession()->getPage()->find('css', 'input[name="' . $field . '[fids]"]');
    $this->assertNotNull($fids, 'The archive field has its hidden file IDs.');
    $fids->setValue((string) $file->id());
    $this->submitForm([], 'Import');

    $this->assertSession()->pageTextNotContains('Imported');
    \Drupal::entityTypeManager()->getStorage('file')->resetCache();
    $this->assertInstanceOf(File::class, File::load($file->id()), 'The file entity was not deleted.');
    $this->assertFileExists($uri, 'The file itself was not deleted.');
  }

  /**
   * Tests that an import never reads or deletes the user's other uploads.
   *
   * @param string $path
   *   The explorer.
   * @param string $field
   *   The name of its archive field.
   *
   * @dataProvider importFieldProvider
   */
  #[DataProvider('importFieldProvider')]
  public function testImportLeavesOwnUploadAlone(string $path, string $field): void {
    // With run history on, the stored run makes the upload permanent.
    $this->config('ai_api_explorer.settings')->set('history.enabled', FALSE)->save();
    $this->drupalGet(self::IMAGE_PATH);
    $this->submitForm([
      'image[choice]' => 'upload',
      'files[image_upload]' => $this->imageFixture(),
      'provider[provider_model]' => self::IMAGE_MODEL,
    ], 'Classify image');
    $upload = $this->chosenUpload();
    $uri = $upload->getFileUri();
    $this->assertTrue($upload->isTemporary(), 'The upload is a temporary file.');
    $this->assertFileExists($uri);

    $this->drupalGet($path);
    $fids = $this->getSession()->getPage()->find('css', 'input[name="' . $field . '[fids]"]');
    $this->assertNotNull($fids, 'The archive field has its hidden file IDs.');
    $fids->setValue((string) $upload->id());
    $this->submitForm([], 'Import');

    $this->assertSession()->pageTextNotContains('Imported');
    \Drupal::entityTypeManager()->getStorage('file')->resetCache();
    $this->assertInstanceOf(File::class, File::load($upload->id()), 'The file entity was not deleted.');
    $this->assertFileExists($uri, 'The file itself was not deleted.');
  }

  /**
   * Returns the newest file the current user uploaded in the input picker.
   *
   * @return \Drupal\file\Entity\File
   *   The file.
   */
  private function chosenUpload(): File {
    $ids = \Drupal::entityQuery('file')
      ->accessCheck(FALSE)
      ->condition('uid', (int) $this->loggedInUser->id())
      ->condition('uri', '%/uploads/%', 'LIKE')
      ->sort('fid', 'DESC')
      ->range(0, 1)
      ->execute();
    $this->assertNotEmpty($ids, 'The image was uploaded.');
    $file = File::load((int) reset($ids));
    $this->assertInstanceOf(File::class, $file);
    return $file;
  }

  /**
   * Tests that Export refuses a run with a file an import would refuse.
   */
  public function testOversizedExportFails(): void {
    $this->drupalGet(self::IMAGE_PATH);
    $this->submitForm([
      'image[choice]' => 'upload',
      'files[image_upload]' => $this->imageFixture(),
      'provider[provider_model]' => self::IMAGE_MODEL,
    ], 'Classify image');
    // Grow the image past the limit as a sparse file.
    $upload = $this->chosenUpload();
    $handle = fopen(\Drupal::service('file_system')->realpath($upload->getFileUri()), 'r+');
    ftruncate($handle, ExplorerRunArchive::MAX_BYTES + 1);
    fclose($handle);
    $upload->setSize(ExplorerRunArchive::MAX_BYTES + 1);
    $upload->save();

    $this->submitForm([], 'Export');
    $disposition = $this->getSession()->getResponseHeader('Content-Disposition') ?? '';
    $this->assertStringNotContainsString('attachment', $disposition, 'No archive is downloaded.');
    $session = $this->assertSession();
    $session->pageTextContains('cannot be exported');
    $session->pageTextContains($upload->getFilename());
    $session->pageTextContains('larger than 32 MB');
    $session->elementExists('css', '[name^="aie_explorer_export_archive__"]');
  }

  /**
   * Provides each archive import field, per explorer.
   *
   * @return array
   *   The explorer path and the name of its archive field.
   */
  public static function importFieldProvider(): array {
    return [
      'shared import' => [self::IMAGE_PATH, 'explorer_import_archive'],
      'Decision import' => ['admin/config/ai/explorers/decision_generator', 'decision_import_archive'],
    ];
  }

  /**
   * Tests that each explorer that imports an archive says so in its header.
   *
   * The header button said "Import JSON" while the dialog it opens imports
   * an archive.
   *
   * @param string $plugin_id
   *   The explorer.
   *
   * @dataProvider archiveExplorerProvider
   */
  #[DataProvider('archiveExplorerProvider')]
  public function testHeaderNamesTheArchiveImport(string $plugin_id): void {
    $this->assertArchiveImportOffered('admin/config/ai/explorers/' . $plugin_id);
    $this->assertSession()->pageTextNotContains('Import JSON');
  }

  /**
   * Provides the explorers that import an archive through the shared dialog.
   *
   * Decision brings its own import dialog.
   *
   * @return array
   *   The plugin IDs.
   */
  public static function archiveExplorerProvider(): array {
    $ids = [
      'audio_to_audio_generator',
      'embeddings_generator',
      'image_and_audio_to_video_generator',
      'image_classification_generator',
      'image_to_image_generator',
      'image_to_video_generator',
      'object_detection_generator',
      'speech_to_speech_generator',
      'speech_to_text_generator',
      'text_to_image_generator',
      'text_to_speech_generator',
    ];
    return array_combine($ids, array_map(static fn (string $id): array => [$id], $ids));
  }

  /**
   * Returns the path of a copy of a file, so the original is left alone.
   */
  private function copyFixture(string $source, string $name): string {
    $path = \Drupal::service('file_system')->getTempDirectory() . '/' . $this->randomMachineName() . '-' . $name;
    file_put_contents($path, (string) file_get_contents($source));
    return $path;
  }

  /**
   * Returns a copy of the core test image.
   */
  private function imageFixture(): string {
    return $this->copyFixture($this->root . '/core/tests/fixtures/files/image-test.png', 'image-test.png');
  }

  /**
   * Returns a copy of the sample recording of the test module.
   */
  private function audioFixture(): string {
    $assets = \Drupal::service('extension.list.module')->getPath('ai_api_explorer_test') . '/assets/sample.wav';
    return $this->copyFixture($assets, 'sample.wav');
  }

  /**
   * Tests that an image explorer exports and imports a run with its image.
   */
  public function testImageRoundTrip(): void {
    $fixture = $this->imageFixture();
    $this->drupalGet(self::IMAGE_PATH);
    $this->submitForm([
      'image[choice]' => 'upload',
      'files[image_upload]' => $fixture,
      'provider[provider_model]' => self::IMAGE_MODEL,
    ], 'Classify image');
    $this->assertSession()->elementExists('css', '[name^="aie_explorer_export_archive__"]');

    $path = $this->exportArchive();
    $archive = ExplorerRunArchive::open($path, 'ai_api_explorer_image_classification');
    $input = $archive->getInput();
    $this->assertIsArray($input['image'] ?? NULL, 'The image is named in run.json.');
    $this->assertStringStartsWith(ExplorerRunArchive::INPUT_DIRECTORY, $input['image']['path']);
    $this->assertSame(basename($fixture), $input['image']['filename']);
    $this->assertSame('image/png', $input['image']['mime_type']);
    $this->assertTrue($archive->has($input['image']['path']), 'The archive holds the image.');
    $this->assertSame(file_get_contents($fixture), $archive->read($input['image']['path']));
    // A file ID means nothing on another site, so the entry carries the
    // path, the name and the type, and nothing else.
    $this->assertSame(['path', 'filename', 'mime_type'], array_keys($input['image']));

    // Import as someone else. The user who ran it still has the upload in
    // the picker's recent files, which would be chosen whether or not the
    // import reached the form.
    $importer = $this->drupalCreateUser(['access ai prompt']);
    $this->drupalLogin($importer);
    $this->drupalGet(self::IMAGE_PATH);
    $this->importArchive($path);
    $this->assertSession()->pageTextContains('Imported the run from the file.');
    $file = $this->chosenArchiveFile('#edit-image');
    $this->assertSame((int) $importer->id(), (int) $file->getOwnerId(), 'The imported file belongs to the importer.');
    $this->assertSame(basename($fixture), $file->getFilename());
    $this->assertSame(file_get_contents($fixture), file_get_contents($file->getFileUri()));
  }

  /**
   * Tests that an audio explorer exports and imports a run with its audio.
   */
  public function testAudioRoundTrip(): void {
    $fixture = $this->audioFixture();
    $this->drupalGet(self::AUDIO_PATH);
    $this->submitForm([
      'audio[choice]' => 'upload',
      'files[audio_upload]' => $fixture,
      'provider[provider_model]' => self::AUDIO_MODEL,
    ], 'Transcribe');

    $path = $this->exportArchive();
    $archive = ExplorerRunArchive::open($path, 'ai_api_explorer_speech_to_text');
    $input = $archive->getInput();
    $this->assertIsArray($input['fid'] ?? NULL, 'The recording is named in run.json.');
    $this->assertStringStartsWith(ExplorerRunArchive::INPUT_DIRECTORY, $input['fid']['path']);
    $this->assertSame(basename($fixture), $input['fid']['filename']);
    $this->assertSame(file_get_contents($fixture), $archive->read($input['fid']['path']));

    // Import as someone else. The user who ran it still has the upload in
    // the picker's recent files, which would be chosen whether or not the
    // import reached the form.
    $importer = $this->drupalCreateUser(['access ai prompt']);
    $this->drupalLogin($importer);
    $this->drupalGet(self::AUDIO_PATH);
    $this->importArchive($path);
    $this->assertSession()->pageTextContains('Imported the run from the file.');
    $file = $this->chosenArchiveFile('#edit-audio');
    $this->assertSame((int) $importer->id(), (int) $file->getOwnerId(), 'The imported file belongs to the importer.');
    $this->assertSame(basename($fixture), $file->getFilename());
    $this->assertSame(file_get_contents($fixture), file_get_contents($file->getFileUri()));
  }

  /**
   * Tests that Export works when runs are never stored.
   *
   * Run history is off by default, so this is what most sites do.
   */
  public function testExportWithoutRunHistory(): void {
    $this->config('ai_api_explorer.settings')->set('history.enabled', FALSE)->save();
    $fixture = $this->imageFixture();
    $this->drupalGet(self::IMAGE_PATH);
    $this->submitForm([
      'image[choice]' => 'upload',
      'files[image_upload]' => $fixture,
      'provider[provider_model]' => self::IMAGE_MODEL,
    ], 'Classify image');
    // The run was never saved, so there is no Edit link to reach it by.
    $this->assertSession()->elementNotExists('css', '.aie-run a[href*="run="]');
    $archive = ExplorerRunArchive::open($this->exportArchive(), 'ai_api_explorer_image_classification');
    $this->assertSame(file_get_contents($fixture), $archive->read($archive->getInput()['image']['path']));
  }

  /**
   * Tests that Export works again after the first download.
   *
   * Without run history, the runs live in the cached form. A form that
   * answers a submit with a response is removed from the cache, so the
   * second Export on the same page found no run and no button to press.
   */
  public function testExportTwiceWithoutRunHistory(): void {
    $this->config('ai_api_explorer.settings')->set('history.enabled', FALSE)->save();
    $fixture = $this->imageFixture();
    $this->drupalGet(self::IMAGE_PATH);
    $this->submitForm([
      'image[choice]' => 'upload',
      'files[image_upload]' => $fixture,
      'provider[provider_model]' => self::IMAGE_MODEL,
    ], 'Classify image');

    // The page stays open in the browser while the archive downloads, so the
    // second Export posts the same form again.
    $page = $this->getSession()->getPage();
    $post = [];
    foreach (['form_build_id', 'form_token', 'form_id'] as $name) {
      $field = $page->find('css', 'input[name="' . $name . '"]');
      $this->assertNotNull($field, "The form has its $name.");
      $post[$name] = (string) $field->getValue();
    }
    $button = $this->assertSession()->elementExists('css', '[name^="aie_explorer_export_archive__"]');
    $post[(string) $button->getAttribute('name')] = (string) $button->getValue();

    $first = ExplorerRunArchive::open($this->exportArchive(), 'ai_api_explorer_image_classification');
    $this->assertSame(file_get_contents($fixture), $first->read($first->getInput()['image']['path']));

    $response = $this->getHttpClient()->request('POST', $this->buildUrl(self::IMAGE_PATH), [
      'form_params' => $post,
      'cookies' => $this->getSessionCookies(),
      'http_errors' => FALSE,
    ]);
    $this->assertSame(200, $response->getStatusCode());
    $this->assertStringContainsString('attachment;', $response->getHeaderLine('Content-Disposition'), 'The second Export is a download too.');
    $path = \Drupal::service('file_system')->getTempDirectory() . '/' . $this->randomMachineName() . '.tar.gz';
    file_put_contents($path, (string) $response->getBody());
    $second = ExplorerRunArchive::open($path, 'ai_api_explorer_image_classification');
    $this->assertSame(file_get_contents($fixture), $second->read($second->getInput()['image']['path']));
  }

  /**
   * Tests that an import fills the fields named unlike the input they hold.
   *
   * The Import button posts the whole form, so each field arrives with the
   * value it showed. A field whose name is not the key of its input kept
   * that value: "Which labels to use" is label_mode in the form and mode in
   * the run, and the prompt of Image to Image is one field per task.
   *
   * @param string $path
   *   The explorer.
   * @param string $format
   *   The format name of its export.
   * @param string $file_key
   *   The input key that holds the image.
   * @param array $input
   *   The rest of the input in the archive.
   * @param array $shown
   *   What the form shows while Import is pressed, keyed by field name.
   * @param array $expected
   *   What the form shows after the import, keyed by field name.
   *
   * @dataProvider renamedFieldProvider
   */
  #[DataProvider('renamedFieldProvider')]
  public function testImportFillsFieldsNamedUnlikeTheirInput(string $path, string $format, string $file_key, array $input, array $shown, array $expected): void {
    $archive = \Drupal::service('file_system')->getTempDirectory() . '/' . $this->randomMachineName() . '.tar.gz';
    $in_archive = ExplorerRunArchive::INPUT_DIRECTORY . '0-cat.png';
    ExplorerRunArchive::write($archive, [
      'format' => $format,
      'version' => 1,
      'title' => 'A cat',
      'input' => $input + [
        $file_key => ['path' => $in_archive, 'filename' => 'cat.png', 'mime_type' => 'image/png'],
      ],
      'settings' => [],
    ], [$in_archive => (string) file_get_contents($this->imageFixture())]);

    $this->drupalGet($path);
    $this->submitForm(['files[explorer_import_archive]' => $archive], 'explorer_import_archive_upload_button');
    $this->submitForm($shown, 'Import');

    $session = $this->assertSession();
    $session->pageTextContains('Imported the run from the file.');
    foreach ($expected as $field => $value) {
      $session->fieldValueEquals($field, $value);
    }
  }

  /**
   * Provides explorers with a field named unlike the input it holds.
   *
   * @return array
   *   The explorer, its format, the image key, the input, what the form
   *   shows before and what it shows after.
   */
  public static function renamedFieldProvider(): array {
    return [
      'Image Classification: which labels to use' => [
        self::IMAGE_PATH,
        'ai_api_explorer_image_classification',
        'image',
        ['mode' => 'model', 'labels' => ['cat', 'dog'], 'min_score' => 0.25],
        ['label_mode' => 'mine', 'min_score' => '0.05'],
        ['label_mode' => 'model', 'min_score' => '0.25'],
      ],
      'Image to Image: the prompt of the task' => [
        'admin/config/ai/explorers/image_to_image_generator',
        'ai_api_explorer_image_to_image',
        'fid',
        ['task' => 'edit', 'prompt' => 'Make the cat blue'],
        ['edit_prompt' => 'What was typed before'],
        ['edit_prompt' => 'Make the cat blue'],
      ],
    ];
  }

  /**
   * Tests the archives an import refuses, and what each one says.
   */
  public function testArchivesRefused(): void {
    $session = $this->assertSession();
    $image = $this->imageFixture();
    $directory = \Drupal::service('file_system')->getTempDirectory();
    $run = [
      'format' => 'ai_api_explorer_image_classification',
      'version' => 1,
      'title' => 'A picture',
    ];

    $cases = [];

    // An archive another explorer wrote.
    $path = $directory . '/' . $this->randomMachineName() . '.tar.gz';
    ExplorerRunArchive::write($path, ['format' => 'ai_api_explorer_chat'] + $run + ['input' => ['messages' => ['hi']]], []);
    $cases[$path] = 'This file is for another explorer: its format is "ai_api_explorer_chat".';

    // A file type this explorer does not take.
    $path = $directory . '/' . $this->randomMachineName() . '.tar.gz';
    ExplorerRunArchive::write($path, $run + [
      'input' => [
        'image' => [
          'path' => ExplorerRunArchive::INPUT_DIRECTORY . '0-run.exe',
          'filename' => 'run.exe',
          'mime_type' => 'application/octet-stream',
        ],
      ],
    ], [ExplorerRunArchive::INPUT_DIRECTORY . '0-run.exe' => 'MZ']);
    $cases[$path] = 'The archive holds "run.exe", which this explorer does not take.';

    // The right extension, but the bytes are not an image.
    $path = $directory . '/' . $this->randomMachineName() . '.tar.gz';
    ExplorerRunArchive::write($path, $run + [
      'input' => [
        'image' => [
          'path' => ExplorerRunArchive::INPUT_DIRECTORY . '0-fake.png',
          'filename' => 'fake.png',
          'mime_type' => 'image/png',
        ],
      ],
    ], [ExplorerRunArchive::INPUT_DIRECTORY . '0-fake.png' => 'not an image at all']);
    $cases[$path] = 'The file "fake.png" in the archive is not an image.';

    // A file that is named but not carried.
    $path = $directory . '/' . $this->randomMachineName() . '.tar.gz';
    ExplorerRunArchive::write($path, $run + [
      'input' => [
        'image' => [
          'path' => ExplorerRunArchive::INPUT_DIRECTORY . '0-gone.png',
          'filename' => 'gone.png',
          'mime_type' => 'image/png',
        ],
      ],
    ], []);
    $cases[$path] = 'The archive names "' . ExplorerRunArchive::INPUT_DIRECTORY . '0-gone.png" but does not hold it.';

    // Something that is not an archive at all.
    $path = $directory . '/' . $this->randomMachineName() . '.tar.gz';
    file_put_contents($path, (string) file_get_contents($image));
    $cases[$path] = 'The archive cannot be read. It is damaged, or it is not a .tar.gz file made with Export.';

    foreach ($cases as $archive => $error) {
      $this->drupalGet(self::IMAGE_PATH);
      $this->importArchive($archive);
      $session->pageTextContains($error);
    }
  }

  /**
   * Tests that one file the archive cannot deliver fails the whole import.
   *
   * Image and Audio to Video takes two files. The image is valid and is read
   * first; the audio is not. The import used to save the image, fill the form
   * with it, report the audio and still say the run was imported.
   *
   * @param array|string $audio
   *   The audio entry as run.json holds it.
   * @param array $files
   *   The files the archive carries besides the image, keyed by path.
   * @param string $error
   *   The error the import shows.
   *
   * @dataProvider partialArchiveProvider
   */
  #[DataProvider('partialArchiveProvider')]
  public function testPartialArchiveIsNotImported(array|string $audio, array $files, string $error): void {
    $image = ExplorerRunArchive::INPUT_DIRECTORY . '0-cat.png';
    $path = \Drupal::service('file_system')->getTempDirectory() . '/' . $this->randomMachineName() . '.tar.gz';
    ExplorerRunArchive::write($path, [
      'format' => 'ai_api_explorer_image_and_audio_to_video',
      'version' => 1,
      'title' => 'A cat that talks',
      'input' => [
        'image_fid' => ['path' => $image, 'filename' => 'cat.png', 'mime_type' => 'image/png'],
        'audio_fid' => $audio,
      ],
    ], [$image => (string) file_get_contents($this->imageFixture())] + $files);
    $storage = \Drupal::entityTypeManager()->getStorage('file');
    $before = array_keys($storage->loadMultiple());

    $this->drupalGet('admin/config/ai/explorers/image_and_audio_to_video_generator');
    $this->importArchive($path);

    $session = $this->assertSession();
    $session->pageTextContains($error);
    $session->pageTextNotContains('Imported the run from the file.');
    // The image was valid and saved before the audio failed. It is deleted
    // again, so the picker cannot offer it as part of a run that never came
    // in, and the uploaded archive is gone as well.
    $storage->resetCache();
    $this->assertSame($before, array_keys($storage->loadMultiple()), 'The import left no file behind.');
    $session->elementNotExists('css', '#edit-image .aie-file__choices input:checked[value^="recent:"]');
  }

  /**
   * Provides audio entries that an archive cannot deliver.
   *
   * @return array
   *   The audio entry, the other files of the archive and the error.
   */
  public static function partialArchiveProvider(): array {
    $wav = ExplorerRunArchive::INPUT_DIRECTORY . '1-voice.wav';
    $entry = ['path' => $wav, 'filename' => 'voice.wav', 'mime_type' => 'audio/wav'];
    return [
      'named but not held' => [$entry, [], 'The archive names "' . $wav . '" but does not hold it.'],
      'type not taken' => [
        ['path' => ExplorerRunArchive::INPUT_DIRECTORY . '1-voice.exe', 'filename' => 'voice.exe'] + $entry,
        [ExplorerRunArchive::INPUT_DIRECTORY . '1-voice.exe' => 'MZ'],
        'The archive holds "voice.exe", which this explorer does not take.',
      ],
      'empty' => [$entry, [$wav => ''], 'The file "voice.wav" in the archive is empty.'],
      'no path' => ['voice.wav', [], 'The archive names a file for "audio_fid" without saying where it is.'],
    ];
  }

}
