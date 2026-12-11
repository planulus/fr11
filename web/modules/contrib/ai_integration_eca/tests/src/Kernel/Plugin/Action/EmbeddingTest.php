<?php

namespace Drupal\Tests\ai_integration_eca\Kernel\Plugin\Action;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Kernel tests for the "ai_integration_eca_execute_embedding"-action plugin.
 *
 * @group ai
 */
#[Group('ai')]
#[RunTestsInSeparateProcesses]
class EmbeddingTest extends AiActionTestBase {

  /**
   * Test action-plugin with all options provided.
   */
  public function testAllOptions(): void {
    // Token result name.
    $tokenResultName = $this->randomMachineName();
    // Token input name.
    $tokenInputName = $this->randomMachineName();
    $tokenInputValue = [$this->randomMachineName() => $this->randomMachineName()];
    $this->tokenService->addTokenData($tokenInputName, $tokenInputValue);

    /** @var \Drupal\ai_integration_eca\Plugin\Action\Embedding $action */
    $action = $this->actionManager->createInstance('ai_integration_eca_execute_embedding', [
      'token_result' => $tokenResultName,
      'token_input' => $tokenInputName,
      'model' => 'echoai__ai',
    ]);
    $this->assertTrue($action->access(NULL));
    $action->execute();

    $output = $this->tokenService->replace(sprintf('[%s:input]', $tokenResultName));
    // Assert that the hardcoded string of Echo AI is present.
    $this->assertStringContainsString('Hello world!', $output);
    // Assert that the given data is present.
    $this->assertStringContainsString(reset($tokenInputValue), $output);
    // Assert that the input token name is not present.
    $this->assertStringNotContainsString($tokenInputName, $output);
  }

}
