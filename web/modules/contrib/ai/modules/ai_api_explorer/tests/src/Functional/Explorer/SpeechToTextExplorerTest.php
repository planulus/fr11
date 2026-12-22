<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_api_explorer\Functional\Explorer;

use Drupal\Core\File\FileSystemInterface;
use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\ai_api_explorer\Traits\CodeExampleAssertionsTrait;
use Drupal\Tests\ai_api_explorer\Traits\XssAssertionsTrait;
use Drupal\ai\OperationType\SpeechToText\SpeechToTextOutput;
use Drupal\ai_api_explorer\Entity\ExplorerRunInterface;
use Drupal\ai_api_explorer\Entity\ExplorerRunStatus;
use Drupal\ai_api_explorer_test\Plugin\AiProvider\TestSpeechToTextProvider;
use Drupal\file\Entity\File;
use Drupal\file\FileInterface;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the Speech to Text explorer.
 */
#[Group('ai_api_explorer')]
#[RunTestsInSeparateProcesses]
final class SpeechToTextExplorerTest extends BrowserTestBase {

  use CodeExampleAssertionsTrait;
  use XssAssertionsTrait;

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
  private const PATH = 'admin/config/ai/explorers/speech_to_text_generator';

  /**
   * The test transcriber model that honours the response format.
   */
  private const SCRIBE = 'ai_api_explorer_test_speech_to_text__scribe';

  /**
   * The logged in user.
   */
  private UserInterface $user;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // Runs are checked in storage, and the history is off by default.
    $this->config('ai_api_explorer.settings')->set('history.enabled', TRUE)->save();
    $this->user = $this->drupalCreateUser(['access ai prompt']);
    $this->drupalLogin($this->user);
  }

  /**
   * Returns the path of an audio file with the given name.
   *
   * The test transcriber reacts to the name, not the contents.
   */
  private function audioFile(string $name): string {
    $path = \Drupal::service('file_system')->getTempDirectory() . '/' . $this->randomMachineName() . '-' . $name;
    $sample = \Drupal::service('extension.list.module')->getPath('ai_api_explorer_test') . '/assets/sample.wav';
    file_put_contents($path, file_get_contents($sample));
    return $path;
  }

  /**
   * Uploads an audio file and transcribes it.
   */
  private function transcribe(string $name, string $format = 'timestamps', string $expected = '', string $model = self::SCRIBE): void {
    $this->drupalGet(self::PATH);
    $this->submitForm([
      'audio[choice]' => 'upload',
      'files[audio_upload]' => $this->audioFile($name),
      'format' => $format,
      'expected' => $expected,
      'provider[provider_model]' => $model,
    ], 'Transcribe');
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
   * Tests timed lines, the player and the code example.
   */
  public function testTimestamps(): void {
    $this->transcribe('welcome.wav');
    $session = $this->assertSession();
    $run = '#speech-to-text-results .aie-run';
    $session->elementTextEquals('css', "$run .aie-badge", 'Timestamps');
    $session->elementTextContains('css', "$run .aie-run__title", 'Welcome to the Drupal AI module. This explorer turns text into speech.');
    $session->elementTextContains('css', "$run .aie-run__meta", 'welcome.wav');
    $session->elementTextContains('css', "$run .aie-run__meta", 'Test transcriber · scribe');
    $session->elementTextContains('css', "$run .aie-run__meta", 'English, detected');

    // The source audio plays in the shared player.
    $session->elementExists('css', "$run .aie-player audio[data-aie-audio]");

    // Each timed line plays the audio from its start.
    $lines = $this->getSession()->getPage()->findAll('css', "$run [data-aie-stt-segments] button");
    $this->assertCount(2, $lines);
    $this->assertSame('2', $lines[1]->getAttribute('data-aie-stt-start'));
    $this->assertSame('5.5', $lines[1]->getAttribute('data-aie-stt-end'));
    $this->assertSame('Play from 0:02: This explorer turns text into speech.', $lines[1]->getAttribute('aria-label'));
    $this->assertStringContainsString('0:02 – 0:05', $lines[1]->getText());

    $stored = $this->newestRun();
    $this->assertSame('verbose_json', $stored->getOutput()['response_format']);
    $this->assertSame('welcome.wav', substr(current($stored->getFiles())->getFilename(), -11));

    // The example uses the output object, not a string. Its provider is
    // configured too, so the methods are checked on a speech to text
    // provider class rather than on the operation interface alone.
    $code = $this->codeFromElement($session->elementExists('css', "$run .aie-code__pre"));
    $this->assertValidCodeExample($code, [
      'provider' => TestSpeechToTextProvider::class,
      'output' => SpeechToTextOutput::class,
    ]);
    $this->assertStringContainsString("->createInstance('ai_api_explorer_test_speech_to_text');", $code);
    $this->assertStringContainsString("'response_format' => 'verbose_json',", $code);
    $this->assertStringContainsString("\$output = \$provider->speechToText(new SpeechToTextInput(\$audio), 'scribe', ['my_module']);", $code);
    $this->assertStringContainsString('$text = $output->getNormalized();', $code);
    $this->assertStringContainsString("\$segments = \$output->getRawOutput()['segments'] ?? [];", $code);
    $this->assertStringNotContainsString('will be a string', $code);
  }

  /**
   * Tests that SRT and VTT keep their line breaks and can be downloaded.
   */
  public function testSubtitles(): void {
    $this->transcribe('clip.mp3', 'srt');
    $session = $this->assertSession();
    $run = '#speech-to-text-results .aie-run';
    $session->elementTextEquals('css', "$run .aie-badge", 'SRT subtitles');
    // The title is the spoken text, without numbers and timings.
    $session->elementTextEquals('css', "$run .aie-run__title", 'Welcome to the Drupal AI module. This explorer turns text into speech.');
    $pre = $session->elementExists('css', "$run .aie-speech-to-text__file pre");
    $this->assertStringContainsString("1\n00:00:00,000 --&gt; 00:00:02,000\nWelcome to the Drupal AI module.\n\n2\n", $pre->getHtml());

    $link = $session->elementExists('css', "$run .aie-speech-to-text__file-actions a[download]");
    $this->assertSame('Download .srt', $link->getText());
    $this->assertStringEndsWith('.srt', $link->getAttribute('download'));
    $this->drupalGet($this->getAbsoluteUrl($link->getAttribute('href')));
    $session->statusCodeEquals(200);
    $this->assertStringStartsWith("1\n00:00:00,000 --> 00:00:02,000\n", $this->getSession()->getPage()->getContent());

    $code = $this->codeFromElement($this->newestRunCode());
    $this->assertValidCodeExample($code, ['output' => SpeechToTextOutput::class]);
    $this->assertStringContainsString("'response_format' => 'srt',", $code);
    $this->assertStringContainsString('$subtitles = $output->getNormalized();', $code);

    $this->transcribe('clip.mp3', 'vtt');
    $session->elementTextEquals('css', "$run .aie-badge", 'VTT subtitles');
    $pre = $session->elementExists('css', "$run .aie-speech-to-text__file pre");
    $this->assertStringContainsString("WEBVTT\n\n00:00:00.000 --&gt; 00:00:02.000\n", $pre->getHtml());
    $session->elementTextEquals('css', "$run .aie-speech-to-text__file-actions a[download]", 'Download .vtt');
    // The subtitles come first, then the audio the run was given.
    $files = $this->newestRun()->getFiles();
    $this->assertSame('text/vtt', reset($files)->getMimeType());
  }

  /**
   * Tests the text of subtitles: cue tags go, other "<" stay.
   */
  public function testSubtitleText(): void {
    $session = $this->assertSession();
    $title = '#speech-to-text-results .aie-run:first-child .aie-run__title';
    foreach (['srt', 'vtt'] as $format) {
      $this->transcribe('less.wav', $format);
      $session->elementTextEquals('css', $title, 'Is 3<4 and a<b true? This explorer turns text into speech.');
      $this->transcribe('cue.wav', $format);
      $session->elementTextEquals('css', $title, 'Welcome to the Drupal AI module. This explorer turns text into speech.');
    }
    // The subtitle file keeps the cue as it came.
    $pre = $session->elementExists('css', '#speech-to-text-results .aie-run:first-child .aie-speech-to-text__file pre');
    $this->assertStringContainsString('&lt;v.loud Roger&gt;&lt;i&gt;Welcome&lt;/i&gt;', $pre->getHtml());
  }

  /**
   * Returns the code panel of the newest run.
   */
  private function newestRunCode(): mixed {
    $this->drupalGet(self::PATH);
    return $this->assertSession()->elementExists('css', '#speech-to-text-results .aie-run [data-aie-run-code] .aie-code__pre');
  }

  /**
   * Tests that the usual audio formats are accepted, not only MP3.
   */
  public function testAudioFormats(): void {
    $this->drupalGet(self::PATH);
    $session = $this->assertSession();
    $session->pageTextContains('Accepted: MP3, M4A, MP4, WAV, WEBM, OGG, FLAC.');
    foreach (['speech.m4a', 'speech.flac', 'speech.webm', 'speech.ogg', 'speech.mp4'] as $name) {
      $this->transcribe($name, 'text');
      $session->elementTextContains('css', '#speech-to-text-results .aie-run:first-child .aie-run__meta', $name);
      $session->elementNotExists('css', '#speech-to-text-results .aie-run--error');
    }
    $this->assertCount(5, \Drupal::entityTypeManager()->getStorage('ai_api_explorer_run')->loadMultiple());

    $this->transcribe('notes.txt', 'text');
    $session->pageTextContains('Only files with the following extensions are allowed');
    $this->assertCount(5, \Drupal::entityTypeManager()->getStorage('ai_api_explorer_run')->loadMultiple());
  }

  /**
   * Tests that the Output choice overrides the configured response format.
   */
  public function testOutputChoice(): void {
    $this->drupalGet(self::PATH);
    $session = $this->assertSession();
    $session->fieldExists('format');
    $session->elementTextContains('css', '[data-aie-stt-format-hint]', 'The transcript in timed lines');

    // A short plain transcript is the title of the run.
    $this->transcribe('clip.mp3', 'text');
    $session->elementTextEquals('css', '#speech-to-text-results .aie-run .aie-badge', 'Text');
    $session->elementTextEquals('css', '#speech-to-text-results .aie-run .aie-run__title', 'Welcome to the Drupal AI module. This explorer turns text into speech.');
    $session->elementNotExists('css', '#speech-to-text-results .aie-run [data-aie-stt-segments]');
    $this->assertSame('json', $this->newestRun()->getOutput()['response_format']);
    // The example of plain text reads the transcript as a string, with no
    // segments or subtitles.
    $code = $this->codeFromElement($session->elementExists('css', '#speech-to-text-results .aie-run .aie-code__pre'));
    $this->assertValidCodeExample($code, [
      'provider' => TestSpeechToTextProvider::class,
      'output' => SpeechToTextOutput::class,
    ]);
    $this->assertStringContainsString("'response_format' => 'json',", $code);
    $this->assertStringContainsString("// The transcript as a string.\n\$text = \$output->getNormalized();", $code);
    $this->assertStringNotContainsString('getRawOutput', $code);
    $this->assertStringNotContainsString('$subtitles', $code);
    // The provider settings leave the response format to the Output choice.
    $session->fieldExists('provider[config][language]');
    $session->fieldNotExists('provider[config][response_format]');

    // A model without the asked output gives text and says why.
    $this->transcribe('clip.mp3', 'srt', '', 'ai_api_explorer_test_speech_to_text__plain');
    $session->elementTextEquals('css', '#speech-to-text-results .aie-run .aie-badge', 'Text');
    $session->elementTextContains('css', '#speech-to-text-results .aie-run .aie-notice', 'This model returns plain text only');
    $session->elementTextContains('css', '#speech-to-text-results .aie-run .aie-notice', 'Pick another model for SRT subtitles.');
    $session->elementTextContains('css', '#speech-to-text-results .aie-run .aie-run__title', 'Welcome to the Drupal AI module.');
    $code = $this->codeFromElement($session->elementExists('css', '#speech-to-text-results .aie-run .aie-code__pre'));
    $this->assertStringNotContainsString('response_format', $code);
    $this->assertEmpty($this->newestRun()->getOutput()['response_format'] ?? NULL);
  }

  /**
   * Tests the word by word comparison with the expected text.
   */
  public function testExpectedText(): void {
    $this->transcribe('clip.mp3', 'timestamps', 'Welcome to the Drupal AI module! This explorer turns text into speech');
    $session = $this->assertSession();
    $check = '#speech-to-text-results .aie-run .aie-speech-to-text__check';
    $session->elementTextEquals('css', "$check .aie-speech-to-text__acc--ok", 'Matches the expected text: 0 of 12 words differ.');
    $session->elementNotExists('css', "$check del");

    $this->transcribe('clip.mp3', 'timestamps', 'Welcome to Drupal AI modules. This explorer turns <b>text</b> into speech.');
    $session->elementTextEquals('css', "$check .aie-speech-to-text__acc--diff", '3 words differ from the expected text (11 words, 72% match).');
    $page = $this->getSession()->getPage();
    $text = fn (array $elements) => array_map(fn ($element) => $element->getText(), $elements);
    $this->assertSame(['expected: modules.', 'expected: <b>text</b>'], $text($page->findAll('css', "$check .aie-speech-to-text__diff del")));
    $this->assertSame(['heard: the', 'heard: module.', 'heard: text'], $text($page->findAll('css', "$check .aie-speech-to-text__diff ins")));
    // Markup in the expected text is shown, not rendered.
    $session->elementNotExists('css', "$check .aie-speech-to-text__diff b");

    // The comparison is stored with the run, so the page does not redo it
    // for every card.
    $run = $this->newestRun();
    $output = $run->getOutput();
    $this->assertSame(3, $output['comparison']['errors']);
    $this->assertSame(11, $output['comparison']['total']);
    $output['comparison'] = ['words' => [['same', 'stored']], 'total' => 1, 'errors' => 0];
    $run->set('output', $output)->save();
    $this->drupalGet(self::PATH);
    $session->elementTextEquals('css', "$check .aie-speech-to-text__acc--ok", 'Matches the expected text: no word differs.');
  }

  /**
   * Tests that markup in the transcript shows as text.
   */
  public function testMarkupIsEscaped(): void {
    $this->transcribe('markup.wav');
    $session = $this->assertSession();
    $run = '#speech-to-text-results .aie-run';
    $session->elementNotExists('css', "$run .aie-run__title em");
    $session->elementNotExists('css', "$run [data-aie-stt-segments] em");
    $session->elementNotExists('css', "$run script");
    $session->elementTextContains('css', "$run [data-aie-stt-segments]", '<em>Welcome</em> to the <script>alert(1)</script> module.');

    // Markup that runs script shows as text in the timed lines, the plain
    // transcript, the comparison with the expected text and the subtitles.
    $this->transcribe('xss.wav', 'timestamps', self::xssText());
    $this->assertXssShownAsText("$run:first-child [data-aie-stt-segments]");
    $this->assertXssShownAsText("$run:first-child .aie-speech-to-text__diff");
    $this->assertNoXss();
    $this->transcribe('xss.wav', 'text');
    // A short transcript is the title of the run.
    $this->assertXssShownAsText("$run:first-child .aie-run__title");
    $copy = $session->elementExists('css', "$run:first-child [data-aie-copy-text]");
    $this->assertStringStartsWith(implode(' ', [...self::xssPayloads(), self::xssUrl()]), $copy->getAttribute('data-aie-copy-text'));
    $this->assertNoXss();
    $this->transcribe('xss.wav', 'srt');
    $this->assertXssShownAsText("$run:first-child .aie-speech-to-text__file .aie-code__pre");
    $this->assertNoXss();
  }

  /**
   * Tests failed runs: provider errors, no transcript and no file.
   */
  public function testErrors(): void {
    $this->transcribe('fail.wav');
    $session = $this->assertSession();
    $session->elementTextContains('css', '#speech-to-text-results .aie-run--error', 'The test transcriber could not read the file.');
    $session->elementExists('css', '#speech-to-text-results .aie-run--error [data-aie-rerun]');
    $session->elementTextContains('css', '#speech-to-text-results .aie-run--error .aie-run__title', 'fail.wav');

    $this->transcribe('empty.wav');
    $session->elementTextContains('css', '#speech-to-text-results .aie-run--error', 'The provider returned no transcript.');

    $this->drupalGet(self::PATH);
    $this->submitForm(['audio[choice]' => 'upload', 'provider[provider_model]' => self::SCRIBE], 'Transcribe');
    $session->pageTextContains('Audio: pick or upload a file.');
    $this->assertCount(2, \Drupal::entityTypeManager()->getStorage('ai_api_explorer_run')->loadMultiple());
  }

  /**
   * Tests running a stored run again after its audio left the disk.
   */
  public function testAudioFileGone(): void {
    $this->transcribe('welcome.wav', 'text');
    $first = $this->newestRun();
    $files = $first->getFiles();
    // The file entity stays, as after a clean up of the temporary files.
    $this->assertTrue(unlink(end($files)->getFileUri()));

    $edit = $this->getSession()->getPage()->find('css', '#speech-to-text-results .aie-run a[aria-label="Edit and run again"]');
    $this->drupalGet($this->getAbsoluteUrl($edit->getAttribute('href')));
    $this->submitForm([], 'Transcribe');
    // The run fails with a reason, and no empty audio goes to the provider.
    $this->assertSession()->elementTextContains('css', '#speech-to-text-results .aie-run--error', 'The audio file is no longer available. Pick it again.');
    $run = $this->newestRun();
    $this->assertNotSame($first->id(), $run->id());
    $this->assertSame('The audio file is no longer available. Pick it again.', $run->getError());
  }

  /**
   * Tests that the errors the explorer writes itself are translated.
   */
  public function testErrorIsTranslated(): void {
    // Custom strings stand in for a translation, without the locale module.
    $this->writeSettings([
      'settings' => [
        'locale_custom_strings_en' => (object) [
          'value' => ['' => ['The provider returned no transcript.' => 'No text came back.']],
          'required' => TRUE,
        ],
      ],
    ]);
    $this->transcribe('empty.wav');
    $this->assertSession()->elementTextContains('css', '#speech-to-text-results .aie-run--error', 'No text came back.');
    $this->assertSame('No text came back.', $this->newestRun()->getError());
  }

  /**
   * Tests that editing a run restores its input.
   */
  public function testEditRun(): void {
    $this->transcribe('welcome.wav', 'vtt', 'Welcome');
    $fid = $this->newestRun()->getInput()['fid'];
    $edit = $this->getSession()->getPage()->find('css', '#speech-to-text-results .aie-run a[aria-label="Edit and run again"]');
    $this->drupalGet($this->getAbsoluteUrl($edit->getAttribute('href')));
    $session = $this->assertSession();
    $session->checkboxChecked('edit-audio-choice-recent' . $fid);
    $session->fieldValueEquals('format', 'vtt');
    $session->fieldValueEquals('expected', 'Welcome');
    $session->fieldValueEquals('provider[provider_model]', self::SCRIBE);
    // A run being edited keeps its own expected text.
    $session->elementNotExists('css', '[data-aie-stt-expected-fill]');

    // Running it again uses the same file.
    $this->submitForm([], 'Transcribe');
    $this->assertSame($fid, $this->newestRun()->getInput()['fid']);
    $files = $this->newestRun()->getFiles();
    $this->assertEquals($fid, end($files)->id());
  }

  /**
   * Tests that audio from Text to speech brings its text as expected text.
   */
  public function testTextToSpeechSource(): void {
    $directory = 'public://speech';
    \Drupal::service('file_system')->prepareDirectory($directory, FileSystemInterface::CREATE_DIRECTORY);
    file_put_contents($directory . '/hello.mp3', 'audio');
    $file = File::create([
      'uri' => $directory . '/hello.mp3',
      'filename' => 'hello.mp3',
      'filemime' => 'audio/mpeg',
      'uid' => $this->user->id(),
      'status' => FileInterface::STATUS_PERMANENT,
    ]);
    $file->save();
    $tts = \Drupal::entityTypeManager()->getStorage('ai_api_explorer_run')->create([
      'explorer' => 'text_to_speech_generator',
      'uid' => $this->user->id(),
      'status' => ExplorerRunStatus::Success->value,
      'label' => 'Hello from text to speech.',
      'input' => ['text' => 'Hello from text to speech.'],
      'files' => [$file->id()],
    ]);
    $tts->save();

    $this->drupalGet(self::PATH, ['query' => ['source' => $tts->uuid(), 'file' => $file->id()]]);
    $session = $this->assertSession();
    $session->checkboxChecked('edit-audio-choice-recent' . $file->id());
    $session->fieldValueEquals('expected', 'Hello from text to speech.');
    $texts = json_decode($session->elementExists('css', '[data-aie-stt-expected]')->getAttribute('data-aie-stt-expected'), TRUE);
    $this->assertSame(['recent:' . $file->id() => 'Hello from text to speech.'], $texts);

    $this->submitForm(['provider[provider_model]' => self::SCRIBE], 'Transcribe');
    $run = $this->newestRun();
    $this->assertSame($tts->id(), $run->getSource()?->id());
    $this->assertSame('Hello from text to speech.', $run->getInput()['expected']);
  }

  /**
   * Tests that MP4 audio picked again from Recent brings its expected text.
   */
  public function testExpectedTextOfRecentVideoContainer(): void {
    $this->transcribe('talk.mp4', 'text', 'Welcome to the talk.');
    $file = current($this->newestRun()->getFiles());
    $this->assertSame('video/mp4', $file->getMimeType());

    $this->drupalGet(self::PATH);
    $session = $this->assertSession();
    $session->checkboxChecked('edit-audio-choice-recent' . $file->id());
    $texts = json_decode($session->elementExists('css', '[data-aie-stt-expected]')->getAttribute('data-aie-stt-expected'), TRUE);
    $this->assertSame(['recent:' . $file->id() => 'Welcome to the talk.'], $texts);
  }

  /**
   * Tests that the explorer works with run history off.
   */
  public function testHistoryOff(): void {
    $this->config('ai_api_explorer.settings')->set('history.enabled', FALSE)->save();
    $this->transcribe('welcome.wav', 'srt');
    $session = $this->assertSession();
    $session->elementTextEquals('css', '#speech-to-text-results .aie-run .aie-badge', 'SRT subtitles');
    $session->elementExists('css', '#speech-to-text-results .aie-speech-to-text__file-actions a[download]');
    $session->pageTextContains('History is off');
    $this->assertCount(0, \Drupal::entityTypeManager()->getStorage('ai_api_explorer_run')->loadMultiple());
  }

}
