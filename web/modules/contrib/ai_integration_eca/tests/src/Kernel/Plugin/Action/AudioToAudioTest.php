<?php

namespace Drupal\Tests\ai_integration_eca\Kernel\Plugin\Action;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Drupal\ai_integration_eca\Service\AiFileHelperInterface;
use Drupal\Core\Form\FormState;

/**
 * Kernel tests for the "ai_integration_eca_execute_audio_to_audio" action.
 *
 * @group ai
 */
#[Group('ai')]
#[RunTestsInSeparateProcesses]
class AudioToAudioTest extends AiActionTestBase {

  /**
   * The form exposes input/output/destination and reports the operation type.
   */
  public function testFormAndConfig(): void {
    /** @var \Drupal\ai_integration_eca\Plugin\Action\AudioToAudio $action */
    $action = $this->actionManager->createInstance('ai_integration_eca_execute_audio_to_audio', [
      'input_type' => AiFileHelperInterface::INPUT_BINARY,
      'output_type' => AiFileHelperInterface::OUTPUT_BINARY,
    ]);
    $form = $action->buildConfigurationForm([], new FormState());
    $this->assertArrayHasKey('input_type', $form);
    $this->assertArrayHasKey('output_type', $form);
    $this->assertArrayHasKey('destination', $form);

    $method = new \ReflectionMethod($action, 'getOperationType');
    $this->assertSame('audio_to_audio', $method->invoke($action));
  }

}
