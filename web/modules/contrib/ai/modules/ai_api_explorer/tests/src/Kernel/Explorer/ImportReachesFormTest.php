<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_api_explorer\Kernel\Explorer;

use Drupal\Component\Utility\NestedArray;
use Drupal\Core\Form\FormState;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\ai_api_explorer\AiApiExplorerPluginBase;
use Drupal\ai_api_explorer\Form\AiApiExplorerForm;
use Drupal\file\Entity\File;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that an imported run fills the form of each explorer that imports.
 *
 * An import puts the run in the form state, where getEditedRunInput() reads
 * it. An explorer that calls it without the form state ignores the import
 * and fills its form from the ?run= parameter, or not at all.
 *
 * @group ai_api_explorer
 */
#[Group('ai_api_explorer')]
#[RunTestsInSeparateProcesses]
final class ImportReachesFormTest extends KernelTestBase {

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
    $this->installEntitySchema('ai_api_explorer_run');
    $this->installSchema('file', ['file_usage']);
    $this->installConfig(['system', 'ai', 'ai_api_explorer']);
    $this->config('ai_api_explorer.settings')->set('history.enabled', FALSE)->save();
    $this->setUpCurrentUser([], ['access ai prompt']);
  }

  /**
   * Tests that the imported files and text are the form's defaults.
   *
   * @param string $plugin_id
   *   The explorer.
   * @param array $files
   *   The pickers to check, keyed by the input key that holds the file ID.
   * @param array $text
   *   Text fields to check, keyed by input key, valued by the imported text.
   *
   * @dataProvider explorerProvider
   */
  #[DataProvider('explorerProvider')]
  public function testImportedRunFillsTheForm(string $plugin_id, array $files, array $text): void {
    $input = $text;
    foreach (array_keys($files) as $key) {
      $input[$key] = (int) $this->ownUpload($key . '.bin')->id();
    }

    $form_state = (new FormState())->addBuildInfo('args', [$plugin_id]);
    $form_state->set($this->importKey(), $input);
    $form = $this->container->get('form_builder')->buildForm(AiApiExplorerForm::class, $form_state);

    foreach ($files as $key => $picker) {
      $this->assertSame(
        $input[$key],
        (int) NestedArray::getValue($form, ['setup', $picker, '#default_value']),
        "$plugin_id shows the imported file in the $picker picker.",
      );
    }
    foreach ($text as $key => $value) {
      $this->assertSame(
        $value,
        NestedArray::getValue($form, ['setup', $key, '#default_value']),
        "$plugin_id shows the imported $key.",
      );
    }
  }

  /**
   * Provides the ten explorers that import a run with files, per the issue.
   *
   * @return array
   *   The plugin ID, the pickers by input key, and text fields by input key.
   */
  public static function explorerProvider(): array {
    return [
      'Audio to Audio' => ['audio_to_audio_generator', ['fid' => 'audio'], []],
      'Image and Audio to Video' => [
        'image_and_audio_to_video_generator',
        ['image_fid' => 'image', 'audio_fid' => 'audio'],
        [],
      ],
      'Image Classification' => ['image_classification_generator', ['image' => 'image'], []],
      'Image to Image' => ['image_to_image_generator', ['fid' => 'image'], []],
      'Image to Video' => ['image_to_video_generator', ['image_fid' => 'image'], []],
      'Object Detection' => ['object_detection_generator', ['fid' => 'image'], []],
      'Speech to Speech' => ['speech_to_speech_generator', ['fid' => 'audio'], []],
      'Speech to Text' => ['speech_to_text_generator', ['fid' => 'audio'], []],
      'Text to Image' => ['text_to_image_generator', [], ['prompt' => 'A red kite over a field']],
      'Text to Speech' => ['text_to_speech_generator', [], ['text' => 'Read this sentence aloud.']],
    ];
  }

  /**
   * Saves a temporary file owned by the current user, as an upload is.
   */
  private function ownUpload(string $name): File {
    $uri = 'temporary://' . $this->randomMachineName() . '-' . $name;
    file_put_contents($uri, 'test file contents');
    $file = File::create([
      'uri' => $uri,
      'filename' => $name,
      'uid' => (int) $this->container->get('current_user')->id(),
    ]);
    $file->setTemporary();
    $file->save();
    return $file;
  }

  /**
   * Returns the form state key an import is stored under.
   */
  private function importKey(): string {
    return (string) (new \ReflectionClassConstant(AiApiExplorerPluginBase::class, 'IMPORT_KEY'))->getValue();
  }

}
