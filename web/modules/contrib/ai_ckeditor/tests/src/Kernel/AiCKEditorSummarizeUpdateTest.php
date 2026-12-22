<?php

namespace Drupal\Tests\ai_ckeditor\Kernel;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the ai_ckeditor update hooks.
 *
 * @group ai_ckeditor
 */
#[RunTestsInSeparateProcesses]
class AiCKEditorSummarizeUpdateTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'ai', 'ai_ckeditor'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['ai_ckeditor']);
    include_once dirname(__DIR__, 3) . '/ai_ckeditor.install';
  }

  /**
   * Tests that a customized summarize prompt is not overwritten.
   *
   * @covers ::ai_ckeditor_update_10002
   */
  public function testCustomizedSummarizePromptIsUntouched(): void {
    $custom_prompt = 'Keep my custom summary instructions.';
    $prompt = \Drupal::entityTypeManager()
      ->getStorage('ai_prompt')
      ->load('ai_ckeditor_summarize__default');
    $prompt->setPrompt($custom_prompt);
    $prompt->save();

    ai_ckeditor_update_10002();

    $this->assertSame(
      $custom_prompt,
      \Drupal::entityTypeManager()
        ->getStorage('ai_prompt')
        ->load('ai_ckeditor_summarize__default')
        ->getPrompt(),
      'The update must preserve a summarize prompt that was customized before the update.'
    );
  }

}
