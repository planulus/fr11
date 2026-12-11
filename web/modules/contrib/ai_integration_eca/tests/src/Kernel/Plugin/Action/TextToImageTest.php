<?php

namespace Drupal\Tests\ai_integration_eca\Kernel\Plugin\Action;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Drupal\ai\Event\PreGenerateResponseEvent;
use Drupal\ai\OperationType\TextToImage\TextToImageInput;
use Drupal\ai_integration_eca\Service\AiFileHelperInterface;
use Drupal\eca\Plugin\DataType\DataTransferObject;

/**
 * Kernel tests for the "ai_integration_eca_execute_text_to_image" action.
 *
 * @group ai
 */
#[Group('ai')]
#[RunTestsInSeparateProcesses]
class TextToImageTest extends AiActionTestBase {

  /**
   * EchoAI returns two images; output is always a list of managed file IDs.
   */
  public function testManagedFileOutput(): void {
    $tokenResultName = $this->randomMachineName();
    /** @var \Drupal\ai_integration_eca\Plugin\Action\TextToImage $action */
    $action = $this->actionManager->createInstance('ai_integration_eca_execute_text_to_image', [
      'token_result' => $tokenResultName,
      'model' => 'echoai__ai',
      'prompt' => 'A cat',
      'output_type' => AiFileHelperInterface::OUTPUT_MANAGED_FILE,
      'destination' => 'public://ai',
    ]);
    $this->assertTrue($action->access(NULL));
    $action->execute();

    $ids = $this->tokenService->getTokenData($tokenResultName)->toArray();
    $this->assertCount(2, $ids);
    $files = \Drupal::entityTypeManager()->getStorage('file')->loadMultiple($ids);
    $this->assertCount(2, $files);
  }

  /**
   * The configured prompt reaches the provider as the text-to-image input.
   *
   * Captures the input on the PreGenerateResponseEvent (what the provider
   * actually receives) and asserts it is the resolved prompt.
   */
  public function testPromptReachesProvider(): void {
    $captured = NULL;
    \Drupal::service('event_dispatcher')->addListener(
      PreGenerateResponseEvent::EVENT_NAME,
      function (PreGenerateResponseEvent $event) use (&$captured): void {
        if ($event->getOperationType() === 'text_to_image') {
          $captured = $event->getInput();
        }
      }
    );

    $prompt = 'A purple ' . $this->randomMachineName() . ' on the moon';
    /** @var \Drupal\ai_integration_eca\Plugin\Action\TextToImage $action */
    $action = $this->actionManager->createInstance('ai_integration_eca_execute_text_to_image', [
      'token_result' => $this->randomMachineName(),
      'model' => 'echoai__ai',
      'prompt' => $prompt,
      'output_type' => AiFileHelperInterface::OUTPUT_BINARY,
    ]);
    $action->execute();

    $this->assertInstanceOf(TextToImageInput::class, $captured);
    $this->assertSame($prompt, $captured->getText());
  }

  /**
   * Tokens embedded in the prompt are resolved before sending to the provider.
   */
  public function testPromptResolvesToken(): void {
    $captured = NULL;
    \Drupal::service('event_dispatcher')->addListener(
      PreGenerateResponseEvent::EVENT_NAME,
      function (PreGenerateResponseEvent $event) use (&$captured): void {
        if ($event->getOperationType() === 'text_to_image') {
          $captured = $event->getInput();
        }
      }
    );

    $dto = DataTransferObject::create();
    $dto->set('token', 'a friendly dragon');
    $this->tokenService->addTokenData('some', $dto);
    /** @var \Drupal\ai_integration_eca\Plugin\Action\TextToImage $action */
    $action = $this->actionManager->createInstance('ai_integration_eca_execute_text_to_image', [
      'token_result' => $this->randomMachineName(),
      'model' => 'echoai__ai',
      'prompt' => 'An image that looks like [some:token]',
      'output_type' => AiFileHelperInterface::OUTPUT_BINARY,
    ]);
    $action->execute();

    $this->assertInstanceOf(TextToImageInput::class, $captured);
    $this->assertSame('An image that looks like a friendly dragon', $captured->getText());
  }

}
