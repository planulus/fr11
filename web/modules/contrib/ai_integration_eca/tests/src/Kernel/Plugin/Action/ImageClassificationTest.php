<?php

namespace Drupal\Tests\ai_integration_eca\Kernel\Plugin\Action;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Drupal\ai_integration_eca\Service\AiFileHelperInterface;

/**
 * Tests the "ai_integration_eca_execute_image_classification" action.
 *
 * @group ai
 */
#[Group('ai')]
#[RunTestsInSeparateProcesses]
class ImageClassificationTest extends AiActionTestBase {

  /**
   * Classification items are stored as a numeric list of {label, confidence}.
   */
  public function testNumericRecordOutput(): void {
    $tokenInputName = $this->randomMachineName();
    $tokenResultName = $this->randomMachineName();
    $this->tokenService->addTokenData($tokenInputName, 'IMG-' . $this->randomMachineName());

    /** @var \Drupal\ai_integration_eca\Plugin\Action\ImageClassification $action */
    $action = $this->actionManager->createInstance('ai_integration_eca_execute_image_classification', [
      'token_input' => $tokenInputName,
      'token_result' => $tokenResultName,
      'model' => 'echoai__ai',
      'input_type' => AiFileHelperInterface::INPUT_BINARY,
      'labels' => "cat\ndog",
    ]);
    $this->assertTrue($action->access(NULL));
    $action->execute();

    $result = $this->tokenService->getTokenData($tokenResultName)->toArray();
    // The output is a numeric list of records so that labels with spaces or
    // punctuation remain token-addressable and duplicates are preserved.
    $this->assertSame([
      ['label' => 'cat', 'confidence' => 0.5],
      ['label' => 'dog', 'confidence' => 0.5],
    ], $result);
  }

}
