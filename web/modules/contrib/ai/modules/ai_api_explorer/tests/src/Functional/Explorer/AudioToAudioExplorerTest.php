<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_api_explorer\Functional\Explorer;

use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\ai_api_explorer\Traits\CodeExampleAssertionsTrait;
use Drupal\ai\OperationType\AudioToAudio\AudioToAudioOutput;
use Drupal\ai\OperationType\GenericType\AudioFile;
use Drupal\ai_api_explorer\Entity\ExplorerRunInterface;
use Drupal\ai_api_explorer_test\Plugin\AiProvider\TestAudioToAudioProvider;
use Drupal\file\FileInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the Audio to Audio explorer.
 */
#[Group('ai_api_explorer')]
#[RunTestsInSeparateProcesses]
final class AudioToAudioExplorerTest extends BrowserTestBase {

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
  private const PATH = 'admin/config/ai/explorers/audio_to_audio_generator';

  /**
   * The test model with settings for every option.
   */
  private const CLEANER = 'ai_api_explorer_test_audio_to_audio__cleaner';

  /**
   * The test model whose settings take 16 or 48 kHz, and MP3 or WAV.
   */
  private const NARROW = 'ai_api_explorer_test_audio_to_audio__narrow';

  /**
   * The test model without settings, which calls its WAV audio/mpeg.
   */
  private const ISOLATOR = 'ai_api_explorer_test_audio_to_audio__isolator';

  /**
   * The newest run card.
   */
  private const RUN = '#audio-to-audio-results .aie-run';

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
   * Returns the path of an audio file with the given name.
   *
   * The test provider reacts to the name, not the contents.
   */
  private function audioFile(string $name): string {
    $path = \Drupal::service('file_system')->getTempDirectory() . '/' . $this->randomMachineName() . '-' . $name;
    $sample = \Drupal::service('extension.list.module')->getPath('ai_api_explorer_test') . '/assets/sample.wav';
    file_put_contents($path, file_get_contents($sample));
    return $path;
  }

  /**
   * Uploads an audio file and runs the explorer on it.
   *
   * The button keeps the label of the task the page started with; the
   * server reads the task from the form.
   */
  private function process(string $name, array $edit = [], string $model = self::CLEANER): void {
    $this->drupalGet(self::PATH);
    $this->submitForm($edit + [
      'audio[choice]' => 'upload',
      'files[audio_upload]' => $this->audioFile($name),
      'provider[provider_model]' => $model,
    ], 'Remove noise');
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
   * Returns the files of a run, results first.
   *
   * @return \Drupal\file\FileInterface[]
   *   The files.
   */
  private function runFiles(ExplorerRunInterface $run): array {
    \Drupal::entityTypeManager()->getStorage('file')->resetCache();
    return array_values($run->getFiles());
  }

  /**
   * Tests removing noise: the players, the result file and the code.
   */
  public function testRemoveNoise(): void {
    $this->process('noisy.wav', ['task' => 'denoise', 'strength' => '80', 'keep_room' => TRUE, 'format' => 'wav']);
    $session = $this->assertSession();
    // Every run used to fail: the result array went to saveData() and the
    // TypeError showed as a configuration error.
    $session->pageTextNotContains('Configuration Error');
    $session->elementNotExists('css', '#audio-to-audio-results .aie-run--error');
    $session->elementTextEquals('css', self::RUN . ' .aie-badge', 'Remove noise');
    $session->elementTextContains('css', self::RUN . ' .aie-run__title', 'noisy.wav');
    foreach (['Test audio cleaner · cleaner', 'Strength 80%', 'Room sound kept', 'WAV'] as $chip) {
      $session->elementTextContains('css', self::RUN . ' .aie-run__meta', $chip);
    }
    $session->elementNotExists('css', self::RUN . ' .aie-notice');

    // The original and the result play next to each other.
    $rows = $this->getSession()->getPage()->findAll('css', self::RUN . ' .aie-audio-compare__row');
    $this->assertCount(2, $rows);
    $this->assertStringStartsWith('Original', $rows[0]->find('css', '.aie-audio-compare__label')->getText());
    $this->assertStringStartsWith('Result', $rows[1]->find('css', '.aie-audio-compare__label')->getText());
    $this->assertStringContainsString('WAV ·', $rows[1]->find('css', '.aie-audio-compare__label small')->getText());
    $this->assertTrue($rows[1]->hasClass('aie-audio-compare__row--result'));
    $this->assertSame('Play original', $rows[0]->find('css', '[data-aie-play]')->getAttribute('aria-label'));
    $this->assertStringEndsWith('noisy-clean.wav', $rows[1]->find('css', 'audio[data-aie-audio]')->getAttribute('src'));
    $session->elementTextContains('css', self::RUN . ' .aie-run__body', 'noise shows as a raised floor');

    // The result is saved as a file of the run, before the original.
    $run = $this->newestRun();
    [$result, $original] = $this->runFiles($run);
    $this->assertStringEndsWith('noisy-clean.wav', $result->getFilename());
    $this->assertSame('audio/wav', $result->getMimeType());
    $binary = (string) file_get_contents($result->getFileUri());
    $this->assertStringStartsWith('RIFF', $binary);
    $this->assertSame('WAVE', substr($binary, 8, 4));
    $this->assertSame($run->getInput()['fid'], (int) $original->id());
    $this->assertSame(['key' => 'output_format', 'value' => 'wav_24000'], $run->getOutput()['applied']['format']);

    // The result can be cleaned up further.
    $link = $session->elementExists('css', self::RUN . ' .aie-run__actions a[href*="source="]');
    $this->assertSame('Use as source', $link->getText());
    $this->assertStringContainsString('file=' . $result->id(), $link->getAttribute('href'));

    $code = $this->codeFromElement($session->elementExists('css', self::RUN . ' [data-aie-run-code] .aie-code__pre'));
    $this->assertValidCodeExample($code, [
      'provider' => TestAudioToAudioProvider::class,
      'output' => AudioToAudioOutput::class,
      'result' => AudioFile::class,
    ]);
    $this->assertStringContainsString("->createInstance('ai_api_explorer_test_audio_to_audio');", $code);
    $this->assertStringContainsString("'strength' => 80,", $code);
    $this->assertStringContainsString("'keep_room_sound' => TRUE,", $code);
    $this->assertStringContainsString("'output_format' => 'wav_24000',", $code);
    // The model's own target loudness is not an option, so it is sent as set.
    $this->assertStringContainsString("'target' => '-16 LUFS',", $code);
    $this->assertStringContainsString("\$output = \$provider->audioToAudio(new AudioToAudioInput(\$audio), 'cleaner', ['my_module']);", $code);
    $this->assertStringContainsString("\$file = \$result->getAsFileEntity('public://ai-audio/', '" . $result->getFilename() . "');", $code);
    // The code used getRaw(), which does not exist, and the made up MIME
    // type audio/mp3.
    $this->assertStringContainsString('$raw = $output->getRawOutput();', $code);
    $this->assertStringNotContainsString('getRaw()', $code);
    $this->assertStringNotContainsString('audio/mp3', $code);
    $this->assertStringContainsString("'" . $run->getInput()['mime'] . "'", $code);
    $this->assertStringContainsString('noisy.wav', $code);
  }

  /**
   * Tests that the saved file follows the audio, not the label.
   */
  public function testFormatFollowsAudio(): void {
    // The cleaner calls anything but WAV audio/mpeg, yet sends WAV.
    $this->process('voice.wav', ['format' => 'mp3']);
    $session = $this->assertSession();
    $session->elementTextContains('css', self::RUN . ' .aie-run__meta', 'WAV');
    $session->elementTextContains('css', self::RUN . ' .aie-run__body', 'Saved as WAV, not MP3');
    $session->elementTextContains('css', self::RUN . ' .aie-run__body', 'The provider sent WAV audio.');
    [$result] = $this->runFiles($this->newestRun());
    $this->assertStringEndsWith('voice-clean.wav', $result->getFilename());
    $this->assertSame('audio/wav', $result->getMimeType());

    // A model without settings gets none, and the run says so.
    $this->process('voice.wav', ['strength' => '30', 'keep_room' => TRUE, 'format' => 'flac'], self::ISOLATOR);
    $session->elementTextContains('css', self::RUN . ' .aie-run__body', 'This model has no setting for strength, room sound, so it used its own.');
    $session->elementTextContains('css', self::RUN . ' .aie-run__body', 'This model has no format setting');
    $session->elementTextNotContains('css', self::RUN . ' .aie-run__meta', 'Strength');
    $run = $this->newestRun();
    $this->assertSame([], $run->getOutput()['applied']);
    $this->assertSame(['strength', 'keep_room', 'format'], $run->getOutput()['ignored']);
    $code = $this->codeFromElement($session->elementExists('css', self::RUN . ' [data-aie-run-code] .aie-code__pre'));
    $this->assertStringNotContainsString('setConfiguration', $code);
  }

  /**
   * Tests a value the setting of the model does not take.
   */
  public function testValueTheModelDoesNotTake(): void {
    $this->process('call.wav', ['task' => 'enhance', 'sample_rate' => '24000', 'format' => 'flac'], self::NARROW);
    $session = $this->assertSession();
    $session->elementNotExists('css', '#audio-to-audio-results .aie-run--error');
    $run = $this->newestRun();
    $this->assertSame([], $run->getOutput()['applied']);
    $this->assertSame(['sample_rate', 'format'], $run->getOutput()['ignored']);
    $this->assertContains('sample_rate', $run->getOutput()['owned']);
    $this->assertContains('output_format', $run->getOutput()['owned']);
    // The model has both settings, so the run does not say it has none.
    $session->elementTextContains('css', self::RUN . ' .aie-run__body', 'The setting this model has for sample rate does not take the value you picked, so it used its own.');
    $session->elementTextContains('css', self::RUN . ' .aie-run__body', 'The format setting of this model does not offer FLAC');
    $session->elementTextNotContains('css', self::RUN . ' .aie-run__body', 'has no setting for');
    $session->elementTextNotContains('css', self::RUN . ' .aie-run__body', 'has no format setting');
    $session->elementTextNotContains('css', self::RUN . ' .aie-run__meta', 'kHz');
    $code = $this->codeFromElement($session->elementExists('css', self::RUN . ' [data-aie-run-code] .aie-code__pre'));
    $this->assertStringNotContainsString("'sample_rate'", $code);
    $this->assertStringNotContainsString("'output_format'", $code);

    // A value the setting takes is sent.
    $this->process('call.wav', ['task' => 'enhance', 'sample_rate' => '48000', 'format' => 'wav'], self::NARROW);
    $output = $this->newestRun()->getOutput();
    $this->assertSame([], $output['ignored']);
    $this->assertSame(['key' => 'sample_rate', 'value' => 48000], $output['applied']['sample_rate']);
    $this->assertSame(['key' => 'output_format', 'value' => 'wav_24000'], $output['applied']['format']);
  }

  /**
   * Tests splitting audio into the part to keep and the rest.
   */
  public function testIsolate(): void {
    $this->process('song.wav', ['task' => 'isolate', 'keep' => 'music', 'format' => 'wav']);
    $session = $this->assertSession();
    $session->elementTextEquals('css', self::RUN . ' .aie-badge', 'Isolate voice');
    $session->elementTextContains('css', self::RUN . ' .aie-run__meta', 'Keeps music');
    // Each label is followed by the format and size.
    $labels = array_map(fn ($label) => trim(str_replace($label->find('css', 'small')->getText(), '', $label->getText())), $this->getSession()->getPage()->findAll('css', self::RUN . ' .aie-audio-compare__label'));
    $this->assertSame(['Original', 'Music', 'The rest'], $labels);

    $run = $this->newestRun();
    $this->assertSame(['key' => 'stem', 'value' => 'accompaniment'], $run->getOutput()['applied']['keep']);
    $names = array_map(fn (FileInterface $file) => $file->getFilename(), $this->runFiles($run));
    $this->assertCount(3, $names);
    $this->assertStringEndsWith('song-music.wav', $names[0]);
    $this->assertStringEndsWith('song-rest.wav', $names[1]);

    $code = $this->codeFromElement($session->elementExists('css', self::RUN . ' [data-aie-run-code] .aie-code__pre'));
    $this->assertValidCodeExample($code, ['output' => AudioToAudioOutput::class]);
    $this->assertStringContainsString("'stem' => 'accompaniment',", $code);
    $this->assertStringContainsString('$rest = $output->getNormalized()[1];', $code);
  }

  /**
   * Tests restoring phone audio, and that editing a run restores it.
   */
  public function testRestoreAndEdit(): void {
    $this->process('call.wav', ['task' => 'enhance', 'sample_rate' => '48000', 'format' => 'wav']);
    $session = $this->assertSession();
    $session->elementTextEquals('css', self::RUN . ' .aie-badge', 'Restore phone audio');
    $session->elementTextContains('css', self::RUN . ' .aie-run__meta', '48 kHz');
    $run = $this->newestRun();
    [$result, $original] = $this->runFiles($run);
    $this->assertStringEndsWith('call-restored.wav', $result->getFilename());
    // The provider got the sample rate: the WAV header says 48 kHz.
    $this->assertSame(48000, unpack('V', substr((string) file_get_contents($result->getFileUri()), 24, 4))[1]);

    $edit = $session->elementExists('css', self::RUN . ' a[aria-label="Edit and run again"]');
    $this->drupalGet($this->getAbsoluteUrl($edit->getAttribute('href')));
    $session->checkboxChecked('edit-audio-choice-recent' . $original->id());
    $session->fieldValueEquals('task', 'enhance');
    $session->fieldValueEquals('sample_rate', '48000');
    $session->fieldValueEquals('format', 'wav');
    $session->fieldValueEquals('provider[provider_model]', self::CLEANER);
    // The options replace the model's fields for the keys it has; its
    // other settings stay.
    foreach (['strength', 'keep_room_sound', 'sample_rate', 'stem', 'output_format'] as $key) {
      $session->fieldNotExists("provider[config][$key]");
    }
    $session->fieldValueEquals('provider[config][target]', '-16 LUFS');
    // The run button says what the task does.
    $session->buttonExists('Restore audio');
    $session->elementTextContains('css', '[data-aie-ata-hint]', 'Pick an enhancement model.');
    $tasks = json_decode($session->elementExists('css', '[data-aie-ata-tasks]')->getAttribute('data-aie-ata-tasks'), TRUE);
    $this->assertSame([
      'action' => 'Split audio',
      'running' => 'Splitting audio',
      'hint' => 'Pick a source separation model. Some also return the rest as a second file.',
    ], $tasks['isolate']);

    // Running it again uses the same file.
    $this->submitForm([], 'Restore audio');
    $again = $this->newestRun();
    $this->assertNotSame($run->id(), $again->id());
    $this->assertSame((int) $original->id(), $again->getInput()['fid']);
    $this->assertSame('enhance', $again->getInput()['task']);
    // The stored provider value still holds the default of the model's own
    // strength field. That field is hidden, so the value is not sent with a
    // task that has no strength.
    $this->assertArrayHasKey('strength', $again->getInput()['provider']['config']);
    $code = $this->codeFromElement($session->elementExists('css', self::RUN . ' [data-aie-run-code] .aie-code__pre'));
    $this->assertStringContainsString("'sample_rate' => 48000,", $code);
    $this->assertStringNotContainsString("'strength'", $code);
  }

  /**
   * Tests "Use as source": the result is the next original.
   */
  public function testUseAsSource(): void {
    $this->process('noisy.wav', ['format' => 'wav']);
    $first = $this->newestRun();
    [$result] = $this->runFiles($first);
    $link = $this->assertSession()->elementExists('css', self::RUN . ' .aie-run__actions a[href*="source="]');
    $this->drupalGet($this->getAbsoluteUrl($link->getAttribute('href')));
    $session = $this->assertSession();
    $session->checkboxChecked('edit-audio-choice-recent' . $result->id());

    $this->submitForm(['task' => 'isolate', 'provider[provider_model]' => self::CLEANER], 'Remove noise');
    $second = $this->newestRun();
    $this->assertSame($first->id(), $second->getSource()?->id());
    $this->assertSame((int) $result->id(), $second->getInput()['fid']);
    $this->assertStringEndsWith('noisy-clean-voice.wav', $this->runFiles($second)[0]->getFilename());
  }

  /**
   * Tests failed runs: provider errors, no audio and no file.
   */
  public function testErrors(): void {
    $this->process('fail.wav');
    $session = $this->assertSession();
    $session->elementTextContains('css', '#audio-to-audio-results .aie-run--error', 'The test cleaner could not read the audio.');
    $session->elementExists('css', '#audio-to-audio-results .aie-run--error [data-aie-rerun]');
    $session->elementTextContains('css', '#audio-to-audio-results .aie-run--error .aie-run__title', 'fail.wav');
    $session->elementNotExists('css', '#audio-to-audio-results .aie-run--error a[href*="source="]');

    $this->process('empty.wav');
    $session->elementTextContains('css', '#audio-to-audio-results .aie-run--error', 'The provider returned no audio.');

    $this->drupalGet(self::PATH);
    $this->submitForm(['audio[choice]' => 'upload', 'provider[provider_model]' => self::CLEANER], 'Remove noise');
    $session->pageTextContains('Audio: pick or upload a file.');
    $this->assertCount(2, \Drupal::entityTypeManager()->getStorage('ai_api_explorer_run')->loadMultiple());

    $this->process('notes.txt');
    $session->pageTextContains('Only files with the following extensions are allowed');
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
    $this->process('empty.wav');
    $this->assertSession()->elementTextContains('css', '#audio-to-audio-results .aie-run--error', 'No audio came back.');
    $this->assertSame('No audio came back.', $this->newestRun()->getError());
  }

  /**
   * Tests that the explorer works with run history off.
   */
  public function testHistoryOff(): void {
    $this->config('ai_api_explorer.settings')->set('history.enabled', FALSE)->save();
    $this->process('noisy.wav', ['format' => 'wav']);
    $session = $this->assertSession();
    $session->elementTextEquals('css', self::RUN . ' .aie-badge', 'Remove noise');
    $session->elementsCount('css', self::RUN . ' .aie-audio-compare__row audio[data-aie-audio]', 2);
    // Unsaved runs cannot be opened again, so there is nothing to chain.
    $session->elementNotExists('css', self::RUN . ' a[href*="source="]');
    $session->pageTextContains('History is off');
    $this->assertCount(0, \Drupal::entityTypeManager()->getStorage('ai_api_explorer_run')->loadMultiple());
  }

}
