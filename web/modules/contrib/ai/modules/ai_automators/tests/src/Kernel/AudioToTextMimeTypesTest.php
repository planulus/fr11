<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_automators\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\file\Entity\File;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests which audio files the Audio to Text automators hand to a provider.
 *
 * Drupal names the mime types after the file extension, and those names are
 * not always what a format is commonly called, so a .wav upload arrives as
 * audio/x-wav, .m4a as audio/mp4 and .ogg as audio/ogg.
 *
 * @group ai_automators
 * @coversDefaultClass \Drupal\ai_automators\PluginBaseClasses\AudioToText
 */
#[Group('ai_automators')]
#[RunTestsInSeparateProcesses]
class AudioToTextMimeTypesTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'file',
    'node',
    'text',
    'token',
    'filter',
    'key',
    'ai',
    'ai_automators',
    'ai_test',
    'dblog',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('file');
    $this->installEntitySchema('ai_mock_provider_result');
    $this->installSchema('file', ['file_usage']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'field', 'node', 'filter']);

    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();

    FieldStorageConfig::create([
      'field_name' => 'field_audio',
      'entity_type' => 'node',
      'type' => 'file',
      'cardinality' => FieldStorageConfig::CARDINALITY_UNLIMITED,
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_audio',
      'entity_type' => 'node',
      'bundle' => 'article',
      'label' => 'Audio',
    ])->save();

    FieldStorageConfig::create([
      'field_name' => 'field_transcript',
      'entity_type' => 'node',
      'type' => 'string_long',
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_transcript',
      'entity_type' => 'node',
      'bundle' => 'article',
      'label' => 'Transcript',
    ])->save();

    $this->config('ai.settings')
      ->set('default_providers', [
        'speech_to_text' => ['provider_id' => 'echoai', 'model_id' => 'gpt-test'],
      ])
      ->save();
  }

  /**
   * Creates a managed file with an explicit mime type.
   *
   * @param string $name
   *   The file name.
   * @param string $mime
   *   The mime type to store on the file.
   *
   * @return \Drupal\file\Entity\File
   *   The saved file.
   */
  protected function createFileWithMime(string $name, string $mime): File {
    $uri = 'public://' . $name;
    file_put_contents($uri, 'not really audio, the provider is an echo');
    $file = File::create([
      'uri' => $uri,
      'filename' => $name,
      'filemime' => $mime,
      'status' => 1,
    ]);
    $file->save();
    return $file;
  }

  /**
   * Runs the automator over one file and returns the generated values.
   *
   * @param string $name
   *   The file name.
   * @param string $mime
   *   The mime type to store on the file.
   *
   * @return array
   *   The values the rule generated.
   */
  protected function generateFor(string $name, string $mime): array {
    $file = $this->createFileWithMime($name, $mime);
    $node = Node::create([
      'type' => 'article',
      'title' => 'With audio',
      'field_audio' => [['target_id' => $file->id()]],
    ]);
    $node->save();

    $instance = \Drupal::service('plugin.manager.ai_automator')->createInstance('llm_audio_to_text_long');
    $config = [
      'base_field' => 'field_audio',
      'ai_provider' => 'echoai',
      'ai_model' => 'gpt-test',
    ];

    return $instance->generate($node, $node->getFieldDefinition('field_transcript'), $config);
  }

  /**
   * The mime types Drupal gives these uploads are all transcribed.
   */
  public function testDrupalsOwnAudioMimeTypesAreAccepted(): void {
    $cases = [
      'talk.mp3' => 'audio/mpeg',
      'talk.aac' => 'audio/aac',
      'talk.wav' => 'audio/x-wav',
      'talk.m4a' => 'audio/mp4',
      'talk.ogg' => 'audio/ogg',
      'talk.flac' => 'audio/flac',
      'talk.weba' => 'audio/webm',
    ];
    foreach ($cases as $name => $mime) {
      $values = $this->generateFor($name, $mime);
      $this->assertCount(1, $values, $mime . ' should be transcribed.');
      $this->assertStringContainsString('Hello world!', (string) $values[0], $mime . ' should reach the provider.');
    }
  }

  /**
   * A file that is not audio is skipped, and the skip is logged.
   */
  public function testNonAudioFileIsSkippedAndLogged(): void {
    $values = $this->generateFor('handbook.pdf', 'application/pdf');
    $this->assertSame([], $values);

    $log = \Drupal::database()->select('watchdog', 'w')
      ->fields('w', ['message', 'variables'])
      ->condition('type', 'ai_automators')
      ->execute()
      ->fetchAll();
    $this->assertNotEmpty($log, 'The skipped file is written to the log.');
    $found = FALSE;
    foreach ($log as $row) {
      $variables = (array) unserialize($row->variables, ['allowed_classes' => FALSE]);
      if (($variables['@mime'] ?? '') === 'application/pdf') {
        $found = TRUE;
        $this->assertSame('handbook.pdf', $variables['%file']);
        $this->assertSame('field_transcript', $variables['@field']);
      }
    }
    $this->assertTrue($found, 'The log entry names the mime type that was refused.');
  }

  /**
   * The accepted list matches what Drupal actually guesses for these files.
   *
   * This is the regression guard: the old list held audio/wav, which Drupal
   * never produces, so every .wav upload was passed over in silence.
   */
  public function testAcceptedListMatchesCoreMimeGuesses(): void {
    $guesser = \Drupal::service('file.mime_type.guesser');
    $instance = \Drupal::service('plugin.manager.ai_automator')->createInstance('llm_audio_to_text_long');
    $accepted = (new \ReflectionMethod($instance, 'allowedMimeTypes'))->invoke($instance);

    foreach (['speech.mp3', 'speech.wav', 'speech.m4a', 'speech.ogg', 'speech.aac', 'speech.flac'] as $file) {
      $this->assertContains(
        $guesser->guessMimeType($file),
        $accepted,
        $file . ' is guessed as ' . $guesser->guessMimeType($file) . ', which the rule has to accept.'
      );
    }
  }

}
