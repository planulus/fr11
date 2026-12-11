<?php

namespace Drupal\Tests\ai_integration_eca\Kernel\Plugin\Action;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Drupal\ai\OperationType\ObjectDetection\ObjectDetectionItem;
use Drupal\ai\OperationType\ObjectDetection\ObjectDetectionOutput;
use Drupal\ai_integration_eca\Service\AiFileHelperInterface;
use Drupal\Core\Form\FormState;

/**
 * Kernel tests for the "ai_integration_eca_execute_object_detection" action.
 *
 * @group ai
 */
#[Group('ai')]
#[RunTestsInSeparateProcesses]
class ObjectDetectionTest extends AiActionTestBase {

  /**
   * The form exposes the input-source select and persists config.
   */
  public function testFormAndConfig(): void {
    /** @var \Drupal\ai_integration_eca\Plugin\Action\ObjectDetection $action */
    $action = $this->actionManager->createInstance('ai_integration_eca_execute_object_detection', [
      'input_type' => AiFileHelperInterface::INPUT_FID,
    ]);
    $form = $action->buildConfigurationForm([], new FormState());
    $this->assertArrayHasKey('input_type', $form);
    $this->assertSame('object_detection', $this->invokeOperationType($action));
  }

  /**
   * Detection items map to a list of {label, confidence, box}.
   */
  public function testNormalizeOutput(): void {
    /** @var \Drupal\ai_integration_eca\Plugin\Action\ObjectDetection $action */
    $action = $this->actionManager->createInstance('ai_integration_eca_execute_object_detection', []);
    $output = new ObjectDetectionOutput([
      new ObjectDetectionItem('cat', ['xmin' => 1, 'ymin' => 2, 'xmax' => 3, 'ymax' => 4], 0.9),
      new ObjectDetectionItem('dog', ['xmin' => 5, 'ymin' => 6, 'xmax' => 7, 'ymax' => 8], 0.8),
    ], [], []);

    $method = new \ReflectionMethod($action, 'normalizeOutput');
    $result = $method->invoke($action, $output);

    $this->assertSame([
      ['label' => 'cat', 'confidence' => 0.9, 'box' => ['xmin' => 1, 'ymin' => 2, 'xmax' => 3, 'ymax' => 4]],
      ['label' => 'dog', 'confidence' => 0.8, 'box' => ['xmin' => 5, 'ymin' => 6, 'xmax' => 7, 'ymax' => 8]],
    ], $result);
  }

  /**
   * Read the protected getOperationType() via reflection.
   */
  protected function invokeOperationType(object $action): string {
    $method = new \ReflectionMethod($action, 'getOperationType');
    return $method->invoke($action);
  }

}
