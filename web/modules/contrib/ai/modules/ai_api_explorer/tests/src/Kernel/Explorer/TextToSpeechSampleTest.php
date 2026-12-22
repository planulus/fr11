<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_api_explorer\Kernel\Explorer;

use Drupal\Core\Form\FormState;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\ai_api_explorer\Plugin\AiApiExplorer\TextToSpeechGenerator;
use Drupal\file\Entity\File;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the voice samples of the Text to Speech explorer.
 */
#[Group('ai_api_explorer')]
#[RunTestsInSeparateProcesses]
final class TextToSpeechSampleTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'file',
    'key',
    'ai',
    'ai_api_explorer',
    'ai_api_explorer_test',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('file');
    $this->installSchema('file', ['file_usage']);
    $this->installConfig(['system', 'ai', 'ai_api_explorer']);
    // Runs are checked in storage, and the history is off by default.
    $this->config('ai_api_explorer.settings')->set('history.enabled', TRUE)->save();
    $this->setUpCurrentUser([], ['access ai prompt']);
  }

  /**
   * Asks for the sample of a voice, as the play button of its chip does.
   *
   * @param string $model
   *   The provider__model option.
   * @param string $voice
   *   The voice.
   *
   * @return array
   *   The command: voice, and url and mime or error.
   */
  private function sample(string $model, string $voice): array {
    $form = [
      'setup' => [
        'provider' => [
          '#parents' => ['provider'],
          '#operation_type' => 'text_to_speech',
        ],
      ],
    ];
    $form_state = (new FormState())
      ->setUserInput(['provider' => ['provider_model' => $model]])
      ->setTriggeringElement(['#aie_voice' => $voice]);
    $commands = TextToSpeechGenerator::ajaxSample($form, $form_state)->getCommands();
    $this->assertCount(1, $commands);
    $this->assertSame('aieTtsSample', $commands[0]['command']);
    $this->assertSame($voice, $commands[0]['voice']);
    return $commands[0];
  }

  /**
   * Tests that a sample is made once per model and voice.
   */
  public function testSampleIsKept(): void {
    $first = $this->sample('ai_api_explorer_test_text_to_speech__studio', 'nova');
    $this->assertArrayNotHasKey('error', $first);
    // The test speaker calls every format audio/mpeg; MP3 was asked for.
    $this->assertSame('audio/mpeg', $first['mime']);
    $this->assertMatchesRegularExpression('/sample-nova(_\d+)?\.mp3$/', $first['url']);
    $this->assertCount(1, File::loadMultiple());

    // The same voice again plays the same file.
    $this->assertSame($first, $this->sample('ai_api_explorer_test_text_to_speech__studio', 'nova'));
    $this->assertCount(1, File::loadMultiple());

    // Another model or voice gets a sample of its own.
    $this->assertNotSame($first['url'], $this->sample('ai_api_explorer_test_text_to_speech__tts-1', 'nova')['url']);
    $this->sample('ai_api_explorer_test_text_to_speech__studio', 'onyx');
    $this->assertCount(3, File::loadMultiple());

    // A sample whose file is gone is made again.
    $file = File::load(1);
    unlink($file->getFileUri());
    $again = $this->sample('ai_api_explorer_test_text_to_speech__studio', 'nova');
    $this->assertArrayNotHasKey('error', $again);
    $this->assertFileExists($file->getFileUri());
  }

  /**
   * Tests voices that have no sample.
   */
  public function testNoSample(): void {
    // The provider fails for this voice.
    $this->assertSame('No sample of Verse: Verse is busy.', $this->sample('ai_api_explorer_test_text_to_speech__studio', 'verse')['error']);
    // tts-1 does not speak ballad, so it is not asked.
    $this->assertSame('No sample of Ballad: The model does not speak this voice.', $this->sample('ai_api_explorer_test_text_to_speech__tts-1', 'ballad')['error']);
    $this->assertCount(0, File::loadMultiple());
  }

}
