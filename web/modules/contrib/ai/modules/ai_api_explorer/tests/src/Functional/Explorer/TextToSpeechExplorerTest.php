<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_api_explorer\Functional\Explorer;

use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\ai_api_explorer\Traits\CodeExampleAssertionsTrait;
use Drupal\Tests\media\Traits\MediaTypeCreationTrait;
use Drupal\ai\OperationType\GenericType\AudioFile;
use Drupal\ai\OperationType\TextToSpeech\TextToSpeechOutput;
use Drupal\ai_test\Plugin\AiProvider\EchoProvider;
use Drupal\file\Entity\File;
use Drupal\media\Entity\Media;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the Text to Speech explorer.
 */
#[Group('ai_api_explorer')]
#[RunTestsInSeparateProcesses]
final class TextToSpeechExplorerTest extends BrowserTestBase {

  use CodeExampleAssertionsTrait;
  use MediaTypeCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['ai', 'ai_api_explorer', 'ai_test', 'ai_api_explorer_test'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'default_admin';

  /**
   * The explorer path.
   */
  private const PATH = 'admin/config/ai/explorers/text_to_speech_generator';

  /**
   * The results region.
   */
  private const RESULTS = '#text-to-speech-results';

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
   * Makes a provider and model the default, so the form shows its voices.
   */
  private function useModel(string $provider_id, string $model_id): void {
    $this->config('ai.settings')->set('default_providers.text_to_speech', [
      'provider_id' => $provider_id,
      'model_id' => $model_id,
    ])->save();
  }

  /**
   * Generates speech.
   *
   * @param string $text
   *   The text.
   * @param string[] $voices
   *   The voices to pick; more than one compares them.
   * @param string $format
   *   The format.
   * @param string $model
   *   The provider__model option.
   * @param array $edit
   *   Other field values.
   */
  private function speak(string $text, array $voices, string $format, string $model, array $edit = []): void {
    $this->drupalGet(self::PATH);
    $edit += [
      'text' => $text,
      'compare' => count($voices) > 1,
      'format' => $format,
      'provider[provider_model]' => $model,
    ];
    foreach ($this->getSession()->getPage()->findAll('css', 'input[name^="voices["]') as $box) {
      if (!$box->hasAttribute('disabled')) {
        $edit[$box->getAttribute('name')] = in_array($box->getAttribute('value'), $voices, TRUE);
      }
    }
    $this->submitForm($edit, 'Generate speech');
  }

  /**
   * Tests comparing two voices: one version each, in the run's format.
   */
  public function testCompareVoices(): void {
    $this->useModel('echoai', 'gpt-test');
    $this->speak("It's <b>loud</b>", ['nova', 'onyx'], 'opus', 'echoai__gpt-test');
    $session = $this->assertSession();
    $session->elementsCount('css', self::RESULTS . ' .aie-run', 1);
    $session->elementTextContains('css', self::RESULTS . ' .aie-run .aie-badge', 'Compared 2 voices');
    $session->elementTextContains('css', self::RESULTS . ' .aie-run .aie-run__meta', 'EchoAI · gpt-test');
    $session->elementTextContains('css', self::RESULTS . ' .aie-run__title', "It's <b>loud</b>");
    $session->elementNotExists('css', self::RESULTS . ' .aie-run__title b');

    $versions = $this->getSession()->getPage()->findAll('css', self::RESULTS . ' .aie-text-to-speech__version');
    $this->assertCount(2, $versions);
    foreach (['Onyx' => 'onyx', 'Nova' => 'nova'] as $name => $voice) {
      $version = array_shift($versions);
      $this->assertSame($name, $version->find('css', '.aie-text-to-speech__voice')->getText());
      $this->assertStringContainsString('Opus', $version->find('css', '.aie-text-to-speech__version-head')->getText());
      // Opus is saved as .opus and plays as audio/ogg, not as MP3.
      $source = $version->find('css', '[data-aie-player] audio source');
      $this->assertSame('audio/ogg', $source->getAttribute('type'));
      $this->assertStringEndsWith("speech-$voice.opus", $source->getAttribute('src'));
      $this->assertSame("speech-$voice.opus", $version->find('css', '[data-aie-player] a[download]')->getAttribute('download'));

      $code = $this->codeFromElement($version->find('css', '[data-aie-run-code] .aie-code__pre'));
      $this->assertValidCodeExample($code, [
        'provider' => EchoProvider::class,
        'output' => TextToSpeechOutput::class,
        'audio' => AudioFile::class,
      ]);
      $this->assertStringContainsString("->createInstance('echoai');", $code);
      $this->assertStringContainsString("'voice' => '$voice',", $code);
      $this->assertStringContainsString("'response_format' => 'opus',", $code);
      $this->assertStringContainsString("textToSpeech('It\\'s <b>loud</b>', 'gpt-test', ['my_module']);", $code);
      $this->assertStringContainsString("getAsFileEntity('public://ai-audio/', 'speech-$voice.opus');", $code);
      // The old example called getRaw(), which does not exist.
      $this->assertStringContainsString('$raw = $output->getRawOutput();', $code);
      $this->assertStringNotContainsString('getRaw()', $code);
    }

    $files = File::loadMultiple();
    $this->assertCount(2, $files);
    foreach ($files as $file) {
      $this->assertStringEndsWith('.opus', $file->getFilename());
      $this->assertSame('audio/ogg', $file->getMimeType());
    }
  }

  /**
   * Tests that each format is saved with its own extension and MIME type.
   */
  public function testFormats(): void {
    $this->useModel('echoai', 'gpt-test');
    $formats = [
      'mp3' => 'audio/mpeg',
      'aac' => 'audio/aac',
      'flac' => 'audio/flac',
      'wav' => 'audio/wav',
    ];
    foreach ($formats as $format => $mime) {
      $this->speak('Hello', ['alloy'], $format, 'echoai__gpt-test');
      $source = $this->assertSession()->elementExists('css', self::RESULTS . ' .aie-run [data-aie-player] audio source');
      $this->assertSame($mime, $source->getAttribute('type'));
      $this->assertStringEndsWith("speech-alloy.$format", $source->getAttribute('src'));
    }

    // Browsers cannot play raw PCM: the player offers a download instead.
    $this->speak('Hello', ['alloy'], 'pcm', 'echoai__gpt-test');
    $session = $this->assertSession();
    $session->elementTextContains('css', self::RESULTS . ' .aie-run .aie-player--unplayable', 'Browsers cannot play audio/pcm audio.');
    $session->elementAttributeContains('css', self::RESULTS . ' .aie-run .aie-player--unplayable a[download]', 'download', 'speech-alloy.pcm');
    // PCM cannot be transcribed in a browser either, so it gets no link.
    $session->elementNotExists('css', self::RESULTS . ' .aie-runs > .aie-run:first-child .aie-text-to-speech__links');
    $session->elementExists('css', self::RESULTS . ' .aie-runs > .aie-run:nth-child(2) .aie-text-to-speech__links');
  }

  /**
   * Tests the voice and format settings of the form.
   */
  public function testForm(): void {
    $this->useModel('echoai', 'gpt-test');
    $this->drupalGet(self::PATH);
    $session = $this->assertSession();
    // The voices come from the model's configuration, as chips.
    foreach (['alloy', 'echo', 'fable', 'onyx', 'nova', 'shimmer'] as $voice) {
      $session->fieldEnabled("voices[$voice]");
    }
    $session->checkboxChecked('voices[alloy]');
    $session->checkboxNotChecked('compare');
    // Each voice has a button that plays a short sample of it.
    $sample = $session->elementExists('css', '#text-to-speech-voices input[data-aie-tts-sample="nova"]');
    $this->assertSame('Play a sample of Nova', $sample->getAttribute('aria-label'));
    $session->elementTextContains('css', '#text-to-speech-voices', 'Turn on Compare voices to hear up to 3 voices side by side.');
    // The provider configuration no longer repeats them.
    $session->fieldNotExists('provider[config][voice]');
    $session->fieldNotExists('provider[config][response_format]');
    $session->elementNotExists('css', 'details#edit-provider-config');
    // Formats are a segmented control with a hint per format.
    $session->fieldValueEquals('format', 'mp3');
    $session->elementTextContains('css', '#text-to-speech-format', 'Plays everywhere.');
    $hints = json_decode((string) $session->elementExists('css', '[data-aie-tts-format-hint]')->getAttribute('data-aie-tts-format-hint'), TRUE);
    $this->assertSame('Raw samples without a header. Browsers cannot play it, so there is no preview.', $hints['pcm']);
    // Without the Media module, saving as media is off and says why.
    $session->fieldDisabled('save_media');
    $session->pageTextContains('Turn on the Media module to save the audio as media.');
  }

  /**
   * Tests that voices the model rejects are disabled.
   */
  public function testRejectedVoices(): void {
    $this->useModel('ai_api_explorer_test_text_to_speech', 'tts-1');
    $this->drupalGet(self::PATH);
    $session = $this->assertSession();
    $session->fieldDisabled('voices[ballad]');
    $session->fieldDisabled('voices[verse]');
    $session->fieldEnabled('voices[nova]');
    $session->elementTextContains('css', '#text-to-speech-voices', 'tts-1 does not speak: Ballad, Verse.');
    $session->elementAttributeContains('css', 'label[for="edit-voices-ballad"]', 'title', 'Not available for tts-1');
    // Voices the model does not speak have no sample.
    $session->elementNotExists('css', 'input[data-aie-tts-sample="ballad"]');
    $session->elementExists('css', 'input[data-aie-tts-sample="nova"]');

    // A model that speaks every voice it lists has none disabled.
    $this->speak('Hello', ['nova'], 'mp3', 'ai_api_explorer_test_text_to_speech__studio');
    $session->fieldEnabled('voices[ballad]');
    $session->fieldEnabled('voices[verse]');
    $session->elementTextNotContains('css', '#text-to-speech-voices', 'does not speak');

    // A form that still holds a voice the submitted model rejects, such as
    // Ballad picked for Studio before the model became tts-1, is refused
    // instead of asking tts-1 for Ballad.
    $runs = \Drupal::entityTypeManager()->getStorage('ai_api_explorer_run');
    $count = count($runs->loadMultiple());
    $this->useModel('ai_api_explorer_test_text_to_speech', 'studio');
    $this->drupalGet(self::PATH);
    $this->submitForm([
      'text' => 'Hello',
      'voices[ballad]' => TRUE,
      'voices[alloy]' => FALSE,
      'provider[provider_model]' => 'ai_api_explorer_test_text_to_speech__tts-1',
    ], 'Generate speech');
    $session->pageTextContains('tts-1 does not speak Ballad. Pick another voice.');
    $session->pageTextNotContains('Pick a voice.');
    $runs->resetCache();
    $this->assertCount($count, $runs->loadMultiple());
  }

  /**
   * Tests that speech is made and shown with the run history off.
   */
  public function testHistoryOff(): void {
    $this->config('ai_api_explorer.settings')->set('history.enabled', FALSE)->save();
    $this->useModel('ai_api_explorer_test_text_to_speech', 'studio');
    $this->speak('Hello', ['nova'], 'mp3', 'ai_api_explorer_test_text_to_speech__studio');
    $session = $this->assertSession();
    $session->elementsCount('css', self::RESULTS . ' .aie-run', 1);
    $session->elementExists('css', self::RESULTS . ' .aie-run [data-aie-player] audio');
    $session->pageTextContains('History is off');
    $this->assertCount(0, \Drupal::entityTypeManager()->getStorage('ai_api_explorer_run')->loadMultiple());
  }

  /**
   * Tests a voice that fails while another one works.
   */
  public function testOneVoiceFails(): void {
    $this->useModel('ai_api_explorer_test_text_to_speech', 'studio');
    $this->speak('Hello', ['alloy', 'verse'], 'wav', 'ai_api_explorer_test_text_to_speech__studio');
    $session = $this->assertSession();
    $session->elementNotExists('css', self::RESULTS . ' .aie-run--error');
    $versions = $this->getSession()->getPage()->findAll('css', self::RESULTS . ' .aie-text-to-speech__version');
    $this->assertCount(2, $versions);
    $this->assertNotNull($versions[0]->find('css', '[data-aie-player]'));
    $this->assertStringContainsString('Verse is busy.', $versions[1]->getText());
    $this->assertNull($versions[1]->find('css', '[data-aie-player]'));
  }

  /**
   * Tests failed runs: kept with the error and a Retry button.
   */
  public function testFailedRuns(): void {
    $this->useModel('ai_api_explorer_test_text_to_speech', 'studio');
    $this->speak('fail', ['nova'], 'mp3', 'ai_api_explorer_test_text_to_speech__studio');
    $session = $this->assertSession();
    $session->elementTextContains('css', self::RESULTS . ' .aie-run--error', 'The test speaker failed.');
    $session->elementTextContains('css', self::RESULTS . ' .aie-run--error .aie-run__meta', 'Nova');
    $session->elementExists('css', self::RESULTS . ' .aie-run--error [data-aie-rerun]');

    $this->speak('empty', ['nova'], 'mp3', 'ai_api_explorer_test_text_to_speech__studio');
    $session->elementTextContains('css', self::RESULTS . ' .aie-run--error', 'The provider returned no audio.');

    $this->speak('fail', ['nova', 'onyx'], 'mp3', 'ai_api_explorer_test_text_to_speech__studio');
    $session->elementTextContains('css', self::RESULTS . ' .aie-run--error', 'Every voice failed. The test speaker failed.');
  }

  /**
   * Tests that comparing is limited to three voices.
   */
  public function testVoiceLimit(): void {
    $this->useModel('ai_api_explorer_test_text_to_speech', 'studio');
    $this->speak('Hello', ['alloy', 'ballad', 'nova', 'onyx'], 'mp3', 'ai_api_explorer_test_text_to_speech__studio');
    $this->assertSession()->pageTextContains('Pick up to 3 voices to compare.');
    $this->assertSession()->elementNotExists('css', self::RESULTS . ' .aie-run');

    // Without Compare voices, only the first voice is spoken.
    $this->speak('Hello', ['nova', 'onyx'], 'mp3', 'ai_api_explorer_test_text_to_speech__studio', ['compare' => FALSE]);
    $this->assertSession()->elementsCount('css', self::RESULTS . ' .aie-text-to-speech__version', 1);
    $this->assertSession()->elementTextContains('css', self::RESULTS . ' .aie-run .aie-badge', '1 voice');
  }

  /**
   * Tests that editing a run restores its input.
   */
  public function testEditRun(): void {
    $this->useModel('echoai', 'gpt-test');
    $this->speak('Hej', ['fable', 'shimmer'], 'flac', 'echoai__gpt-test');
    $edit = $this->getSession()->getPage()->find('css', self::RESULTS . ' .aie-run a[aria-label="Edit and run again"]');
    $this->drupalGet($this->getAbsoluteUrl($edit->getAttribute('href')));
    $session = $this->assertSession();
    $session->fieldValueEquals('text', 'Hej');
    $session->checkboxChecked('compare');
    $session->checkboxChecked('voices[fable]');
    $session->checkboxChecked('voices[shimmer]');
    $session->checkboxNotChecked('voices[alloy]');
    $session->fieldValueEquals('format', 'flac');
    $session->fieldValueEquals('provider[provider_model]', 'echoai__gpt-test');
  }

  /**
   * Tests saving the audio as media, with the extension of its format.
   */
  public function testSaveAsMedia(): void {
    $this->container->get('module_installer')->install(['media']);
    $this->rebuildContainer();
    $this->createMediaType('audio_file', ['id' => 'audio', 'label' => 'Audio']);
    $this->useModel('echoai', 'gpt-test');

    $this->drupalGet(self::PATH);
    $this->assertSession()->fieldEnabled('save_media');
    $this->assertSession()->pageTextContains('Each version becomes Audio media.');
    $this->speak('Hello', ['nova'], 'opus', 'echoai__gpt-test', ['save_media' => TRUE]);
    $this->assertSession()->linkExists('Open the media');

    $media = Media::loadMultiple();
    $this->assertCount(1, $media);
    $file = File::load(reset($media)->getSource()->getSourceFieldValue(reset($media)));
    // It used to be saved as text-to-speech.mp3, whatever the format.
    $this->assertSame('speech-nova.opus', $file->getFilename());

    $code = $this->codeFromElement($this->assertSession()->elementExists('css', self::RESULTS . ' [data-aie-run-code] .aie-code__pre'));
    $this->assertStringContainsString("\$media = \$audio->getAsMediaEntity('audio', '', 'speech-nova.opus');", $code);
    // The media saves the file, so it is not saved a second time.
    $this->assertStringNotContainsString('getAsFileEntity', $code);
  }

}
