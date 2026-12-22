<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_api_explorer\Functional\Explorer;

use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\ai_api_explorer\Traits\CodeExampleAssertionsTrait;
use Drupal\ai\OperationType\GenericType\AudioFile;
use Drupal\ai\OperationType\SpeechToSpeech\SpeechToSpeechOutput;
use Drupal\ai_api_explorer\Entity\ExplorerRunInterface;
use Drupal\ai_api_explorer_test\Plugin\AiProvider\TestSpeechToSpeechProvider;
use Drupal\file\FileInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the Speech to Speech explorer.
 */
#[Group('ai_api_explorer')]
#[RunTestsInSeparateProcesses]
final class SpeechToSpeechExplorerTest extends BrowserTestBase {

  use CodeExampleAssertionsTrait;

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
  private const PATH = 'admin/config/ai/explorers/speech_to_speech_generator';

  /**
   * The results region.
   */
  private const RESULTS = '#speech-to-speech-results';

  /**
   * The test model with voices.
   */
  private const CHANGER = 'ai_api_explorer_test_speech_to_speech__changer';

  /**
   * The test model that translates.
   */
  private const DUBBER = 'ai_api_explorer_test_speech_to_speech__dubber';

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
   * Makes a test model the default, so the form shows its settings.
   */
  private function useModel(string $model_id): void {
    $this->config('ai.settings')->set('default_providers.speech_to_speech', [
      'provider_id' => 'ai_api_explorer_test_speech_to_speech',
      'model_id' => $model_id,
    ])->save();
  }

  /**
   * Returns the path of a recording with the given name.
   *
   * The test provider reacts to the name, not the contents.
   */
  private function recording(string $name): string {
    $path = \Drupal::service('file_system')->getTempDirectory() . '/' . $this->randomMachineName() . '-' . $name;
    $sample = \Drupal::service('extension.list.module')->getPath('ai_api_explorer_test') . '/assets/sample.wav';
    file_put_contents($path, file_get_contents($sample));
    return $path;
  }

  /**
   * Uploads a recording and runs the explorer.
   *
   * @param string $name
   *   The file name of the recording.
   * @param string $model
   *   The provider__model option.
   * @param array $edit
   *   Other field values.
   * @param string $button
   *   The run button: "Change voice" or "Translate speech".
   */
  private function convert(string $name, string $model, array $edit, string $button = 'Change voice'): void {
    $this->drupalGet(self::PATH);
    $this->submitForm($edit + [
      'audio[choice]' => 'upload',
      'files[audio_upload]' => $this->recording($name),
      'provider[provider_model]' => $model,
    ], $button);
  }

  /**
   * Uploads a recording and translates it with the dubber.
   */
  private function translate(string $name, string $language, string $format): void {
    $this->convert($name, self::DUBBER, [
      'task' => 'translate',
      'target_language' => $language,
      'output_format' => $format,
    ], 'Translate speech');
  }

  /**
   * Returns the newest run.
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
   * Returns the result file of a run.
   */
  private function resultFile(ExplorerRunInterface $run): FileInterface {
    $files = $run->getFiles();
    $this->assertCount(2, $files);
    // Results come first, then the recording the run was given.
    return reset($files);
  }

  /**
   * Returns the recording a run was given.
   */
  private function originalFile(ExplorerRunInterface $run): FileInterface {
    $files = $run->getFiles();
    $this->assertCount(2, $files);
    $this->assertSame((int) end($files)->id(), $run->getInput()['fid']);
    return end($files);
  }

  /**
   * Tests changing the voice: the run, both players and the code.
   */
  public function testChangeVoice(): void {
    $this->useModel('changer');
    $this->drupalGet(self::PATH);
    $session = $this->assertSession();
    $session->pageTextContains('Accepted: MP3, M4A, MP4, WAV, WEBM, OGG, FLAC.');
    $session->checkboxChecked('edit-task-voice');
    $session->buttonExists('Change voice');
    $session->buttonExists('Translate speech');
    // The voice is a field of its own, not one of the configuration.
    $session->optionExists('target_voice', 'Sarah :: sarah-id');
    $session->fieldValueEquals('target_voice', 'Roger :: roger-id');
    $session->fieldNotExists('provider[config][voice]');
    $session->fieldExists('provider[config][stability]');
    $session->pageTextContains('This model has no language setting.');
    $session->pageTextContains('The model decides the format.');

    $this->convert('welcome.wav', self::CHANGER, ['task' => 'voice', 'target_voice' => 'Sarah :: sarah-id']);
    $run = self::RESULTS . ' .aie-run';
    $session->elementNotExists('css', self::RESULTS . ' .aie-run--error');
    $session->elementTextEquals('css', "$run .aie-badge", 'Change voice');
    $session->elementTextContains('css', "$run .aie-run__title", 'welcome.wav in another voice');
    // The file name is isolated, so a right-to-left name keeps the words
    // after it in the direction of the interface.
    $session->elementTextContains('css', "$run .aie-run__title bdi", 'welcome.wav');
    // The selected provider and model were used: the form once read them
    // with another prefix than it wrote them, so nothing could run.
    $session->elementTextContains('css', "$run .aie-run__meta", 'Test speech changer · changer');
    $session->elementTextContains('css', "$run .aie-run__meta", 'Sarah');
    $session->elementTextContains('css', "$run .aie-run__meta", 'WAV');
    $stored = $this->newestRun();
    $this->assertSame('ai_api_explorer_test_speech_to_speech', $stored->getProvider());
    $this->assertSame('changer', $stored->getModel());

    // The original and the result play one above the other.
    $session->elementTextContains('css', "$run .aie-audio-compare__row:first-child .aie-audio-compare__label", 'Original');
    $session->elementExists('css', "$run .aie-audio-compare__row:first-child audio[data-aie-audio]");
    $session->elementTextContains('css', "$run .aie-audio-compare__row--result .aie-audio-compare__label", 'Result');
    $session->elementExists('css', "$run .aie-audio-compare__row--result button[aria-label='Play result']");
    $session->elementNotExists('css', "$run .aie-speech-to-speech__texts");

    // The provider calls its WAV audio/mpeg; the file follows the audio.
    $source = $session->elementExists('css', "$run .aie-audio-compare__row--result audio source");
    $this->assertSame('audio/wav', $source->getAttribute('type'));
    $this->assertStringEndsWith('-welcome-sarah.wav', $source->getAttribute('src'));
    $result = $this->resultFile($stored);
    $this->assertSame('audio/wav', $result->getMimeType());
    $this->assertStringEndsWith('-welcome-sarah.wav', $result->getFilename());
    $this->assertSame(TestSpeechToSpeechProvider::wav(), file_get_contents($result->getFileUri()));

    // The result can be transcribed.
    $transcribe = $session->elementExists('css', "$run a[aria-label='Transcribe the result in Speech to text']");
    $this->assertStringContainsString('/speech_to_text_generator?source=' . $stored->uuid() . '&file=' . $result->id(), $transcribe->getAttribute('href'));

    $code = $this->codeFromElement($session->elementExists('css', "$run [data-aie-run-code] .aie-code__pre"));
    $this->assertValidCodeExample($code, [
      'provider' => TestSpeechToSpeechProvider::class,
      'output' => SpeechToSpeechOutput::class,
      'audio' => AudioFile::class,
      'result' => AudioFile::class,
    ]);
    $original = $this->originalFile($stored);
    $this->assertStringContainsString("\$audio = new AudioFile(file_get_contents('path/to/" . $original->getFilename() . "'), 'audio/x-wav', '" . $original->getFilename() . "');", $code);
    $this->assertStringContainsString("->createInstance('ai_api_explorer_test_speech_to_speech');", $code);
    $this->assertStringContainsString("'voice' => 'Sarah :: sarah-id',", $code);
    $this->assertStringContainsString("'stability' => 0.5,", $code);
    $this->assertStringContainsString("\$output = \$provider->speechToSpeech(new SpeechToSpeechInput(\$audio), 'changer', ['my_module']);", $code);
    $this->assertStringContainsString("getAsFileEntity('public://ai-audio/', '" . $result->getFilename() . "');", $code);
    $this->assertStringContainsString('$raw = $output->getRawOutput();', $code);
    $this->assertStringNotContainsString('getMetadata', $code);
  }

  /**
   * Tests translating: languages, transcripts and the output format.
   */
  public function testTranslate(): void {
    $this->useModel('dubber');
    $this->drupalGet(self::PATH);
    $session = $this->assertSession();
    $this->assertSame('Dutch (nl)', $session->optionExists('target_language', 'nl')->getText());
    $session->fieldValueEquals('target_language', 'es');
    $session->fieldValueEquals('output_format', 'mp3');
    $session->fieldNotExists('target_voice');
    $session->pageTextContains('This model has no voices to choose from.');
    // Every setting of the model has a field of its own.
    $session->fieldNotExists('provider[config][target_language]');
    $session->fieldNotExists('provider[config][output_format]');

    $this->translate('welcome.wav', 'nl', 'wav');
    $run = self::RESULTS . ' .aie-run';
    $session->elementNotExists('css', self::RESULTS . ' .aie-run--error');
    $session->elementTextEquals('css', "$run .aie-badge", 'Translate speech');
    $session->elementTextContains('css', "$run .aie-run__title", 'welcome.wav to Dutch');
    $session->elementTextContains('css', "$run .aie-run__meta", 'English to Dutch');
    $session->elementTextContains('css', "$run .aie-run__meta", 'WAV');

    // Both transcripts, each in its language.
    $texts = $this->getSession()->getPage()->findAll('css', "$run .aie-speech-to-speech__text");
    $this->assertCount(2, $texts);
    $this->assertSame('Original · English', $texts[0]->find('css', '.aie-speech-to-speech__text-label')->getText());
    $this->assertSame(TestSpeechToSpeechProvider::TRANSCRIPT, $texts[0]->find('css', 'p[lang="en"]')->getText());
    $this->assertSame('Result · Dutch', $texts[1]->find('css', '.aie-speech-to-speech__text-label')->getText());
    $this->assertSame(TestSpeechToSpeechProvider::TRANSLATIONS['nl'], $texts[1]->find('css', 'p[lang="nl"]')->getText());

    $result = $this->resultFile($this->newestRun());
    $this->assertSame('audio/wav', $result->getMimeType());
    $this->assertStringEndsWith('-welcome-nl.wav', $result->getFilename());
    $code = $this->codeFromElement($session->elementExists('css', "$run [data-aie-run-code] .aie-code__pre"));
    $this->assertValidCodeExample($code, ['output' => SpeechToSpeechOutput::class, 'result' => AudioFile::class]);
    $this->assertStringContainsString("'target_language' => 'nl',", $code);
    $this->assertStringContainsString("'output_format' => 'wav',", $code);
    $this->assertStringContainsString('$metadata = $output->getMetadata();', $code);

    // MP3 is saved as MP3: the old explorer called every file .mp3.
    $this->translate('welcome.wav', 'de', 'mp3');
    $session->elementTextContains('css', "$run .aie-run__title", 'welcome.wav to German');
    $session->elementTextContains('css', "$run .aie-run__meta", 'MP3');
    $this->assertSame('audio/mpeg', $session->elementExists('css', "$run .aie-audio-compare__row--result audio source")->getAttribute('type'));
    $result = $this->resultFile($this->newestRun());
    $this->assertSame('audio/mpeg', $result->getMimeType());
    $this->assertStringEndsWith('-welcome-de.mp3', $result->getFilename());
    $this->assertSame(TestSpeechToSpeechProvider::mp3(), file_get_contents($result->getFileUri()));
  }

  /**
   * Tests that markup in a transcript is shown, not rendered.
   */
  public function testMarkupIsEscaped(): void {
    $this->useModel('dubber');
    $this->convert('markup.wav', self::DUBBER, ['task' => 'translate'], 'Translate speech');
    $session = $this->assertSession();
    $session->elementTextContains('css', self::RESULTS . ' .aie-speech-to-speech__text', 'Welcome to <b>Drupal</b>.');
    $session->elementNotExists('css', self::RESULTS . ' .aie-speech-to-speech__text b');
  }

  /**
   * Tests failed runs: provider errors, no audio and no recording.
   */
  public function testErrors(): void {
    $this->useModel('changer');
    $this->convert('fail.wav', self::CHANGER, []);
    $session = $this->assertSession();
    $error = self::RESULTS . ' .aie-run--error';
    $session->elementTextContains('css', $error, 'The test speech changer failed.');
    $session->elementExists('css', "$error [data-aie-rerun]");
    $session->elementTextEquals('css', "$error .aie-badge", 'Change voice');
    $session->elementTextContains('css', "$error .aie-run__title", 'fail.wav in another voice');
    $session->elementNotExists('css', "$error a[aria-label='Transcribe the result in Speech to text']");

    $this->convert('empty.wav', self::CHANGER, []);
    $session->elementTextContains('css', $error, 'The provider returned no audio.');

    $this->drupalGet(self::PATH);
    $this->submitForm(['audio[choice]' => 'upload', 'provider[provider_model]' => self::CHANGER], 'Change voice');
    $session->pageTextContains('Recording: pick or upload a file.');
    $this->assertCount(2, \Drupal::entityTypeManager()->getStorage('ai_api_explorer_run')->loadMultiple());
  }

  /**
   * Tests that the errors the explorer writes itself are translated.
   */
  public function testErrorIsTranslated(): void {
    // Custom strings stand in for a translation, without the locale module.
    $this->writeSettings([
      'settings' => [
        'locale_custom_strings_en' => (object) [
          'value' => ['' => ['The provider returned no audio.' => 'No audio came back.']],
          'required' => TRUE,
        ],
      ],
    ]);
    $this->useModel('changer');
    $this->convert('empty.wav', self::CHANGER, []);
    $this->assertSession()->elementTextContains('css', self::RESULTS . ' .aie-run--error', 'No audio came back.');
    $this->assertSame('No audio came back.', $this->newestRun()->getError());
  }

  /**
   * Tests running a stored run again after its recording left the disk.
   */
  public function testRecordingFileGone(): void {
    $this->useModel('changer');
    $this->convert('welcome.wav', self::CHANGER, []);
    $first = $this->newestRun();
    // The file entity stays, as after a clean up of the temporary files.
    $this->assertTrue(unlink($this->originalFile($first)->getFileUri()));

    $edit = $this->getSession()->getPage()->find('css', self::RESULTS . ' .aie-run a[aria-label="Edit and run again"]');
    $this->drupalGet($this->getAbsoluteUrl($edit->getAttribute('href')));
    $this->submitForm([], 'Change voice');
    // The run fails with a reason, and no empty audio goes to the provider.
    $this->assertSession()->elementTextContains('css', self::RESULTS . ' .aie-run--error', 'The recording is no longer available. Pick it again.');
    $run = $this->newestRun();
    $this->assertNotSame($first->id(), $run->id());
    $this->assertSame('The recording is no longer available. Pick it again.', $run->getError());
    $this->assertCount(1, $run->getFiles());
  }

  /**
   * Tests that editing a run restores its input.
   */
  public function testEditRun(): void {
    $this->useModel('dubber');
    $this->translate('welcome.wav', 'nl', 'wav');
    $original = $this->originalFile($this->newestRun());
    $this->useModel('changer');
    $edit = $this->getSession()->getPage()->find('css', self::RESULTS . ' .aie-run a[aria-label="Edit and run again"]');
    $this->drupalGet($this->getAbsoluteUrl($edit->getAttribute('href')));
    $session = $this->assertSession();
    $session->checkboxChecked('edit-audio-choice-recent' . $original->id());
    $session->checkboxChecked('edit-task-translate');
    $session->fieldValueEquals('provider[provider_model]', self::DUBBER);
    // The settings of the run's model show, not those of the default.
    $session->fieldValueEquals('target_language', 'nl');
    $session->fieldValueEquals('output_format', 'wav');

    // Running it again uses the same recording.
    $this->submitForm([], 'Translate speech');
    $run = $this->newestRun();
    $this->assertSame($original->id(), $this->originalFile($run)->id());
    $this->assertSame('nl', $run->getOutput()['target_language']);
    $this->assertStringEndsWith('.wav', $this->resultFile($run)->getFilename());
  }

  /**
   * Tests using a result as the recording of a new run.
   */
  public function testUseAsSource(): void {
    $this->useModel('changer');
    $this->convert('welcome.wav', self::CHANGER, ['target_voice' => 'Aria :: aria-id']);
    $first = $this->newestRun();
    $result = $this->resultFile($first);

    $this->drupalGet(self::PATH, ['query' => ['source' => $first->uuid(), 'file' => $result->id()]]);
    $session = $this->assertSession();
    $session->checkboxChecked('edit-audio-choice-recent' . $result->id());
    $this->submitForm(['provider[provider_model]' => self::CHANGER, 'target_voice' => 'Roger :: roger-id'], 'Change voice');
    $run = $this->newestRun();
    $this->assertSame($first->id(), $run->getSource()?->id());
    $this->assertSame($result->id(), $this->originalFile($run)->id());
    $this->assertStringEndsWith('-welcome-aria-roger.wav', $this->resultFile($run)->getFilename());
  }

  /**
   * Tests that the explorer works with run history off.
   */
  public function testHistoryOff(): void {
    $this->config('ai_api_explorer.settings')->set('history.enabled', FALSE)->save();
    $this->useModel('changer');
    $this->convert('welcome.wav', self::CHANGER, []);
    $session = $this->assertSession();
    $run = self::RESULTS . ' .aie-run';
    $session->elementTextEquals('css', "$run .aie-badge", 'Change voice');
    $session->elementTextContains('css', "$run .aie-run__meta", 'Roger');
    $session->elementsCount('css', "$run audio[data-aie-audio]", 2);
    // Unsaved runs link the file itself.
    $transcribe = $session->elementExists('css', "$run a[aria-label='Transcribe the result in Speech to text']");
    $this->assertStringContainsString('file=', $transcribe->getAttribute('href'));
    $session->pageTextContains('History is off');
    $this->assertCount(0, \Drupal::entityTypeManager()->getStorage('ai_api_explorer_run')->loadMultiple());
  }

}
