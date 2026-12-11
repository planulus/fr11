<?php

namespace Drupal\Tests\ai_integration_eca\Kernel\Plugin\Action;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Drupal\Core\Form\FormState;

/**
 * Kernel tests for the "ai_integration_eca_execute_translate_text" action.
 *
 * @group ai
 */
#[Group('ai')]
#[RunTestsInSeparateProcesses]
class TranslateTextTest extends AiActionTestBase {

  /**
   * The form exposes source/target language and persists them.
   */
  public function testFormAndConfig(): void {
    /** @var \Drupal\ai_integration_eca\Plugin\Action\TranslateText $action */
    $action = $this->actionManager->createInstance('ai_integration_eca_execute_translate_text', [
      'source_language' => 'en',
      'target_language' => 'sv',
    ]);
    $form = $action->buildConfigurationForm([], new FormState());
    $this->assertArrayHasKey('text', $form);
    $this->assertTrue($form['text']['#eca_token_replacement']);
    $this->assertArrayHasKey('source_language', $form);
    $this->assertArrayHasKey('target_language', $form);
    $this->assertSame('sv', $form['target_language']['#default_value']);

    $method = new \ReflectionMethod($action, 'getOperationType');
    $this->assertSame('translate_text', $method->invoke($action));
  }

}
