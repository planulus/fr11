<?php

namespace Drupal\Tests\ai_integration_eca\Kernel\Plugin\Action;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Drupal\ai_integration_eca\Service\AiFileHelperInterface;
use Drupal\file\Entity\File;

/**
 * Kernel tests for the "ai_integration_eca_execute_image_to_image" action.
 *
 * @group ai
 */
#[Group('ai')]
#[RunTestsInSeparateProcesses]
class ImageToImageTest extends AiActionTestBase {

  /**
   * Binary input is echoed back and stored as a managed file.
   */
  public function testBinaryInManagedOut(): void {
    $binary = 'IMG-' . $this->randomMachineName();
    $tokenInputName = $this->randomMachineName();
    $tokenResultName = $this->randomMachineName();
    $this->tokenService->addTokenData($tokenInputName, $binary);

    /** @var \Drupal\ai_integration_eca\Plugin\Action\ImageToImage $action */
    $action = $this->actionManager->createInstance('ai_integration_eca_execute_image_to_image', [
      'token_input' => $tokenInputName,
      'token_result' => $tokenResultName,
      'model' => 'echoai__ai',
      'input_type' => AiFileHelperInterface::INPUT_BINARY,
      'output_type' => AiFileHelperInterface::OUTPUT_MANAGED_FILE,
      'destination' => 'public://ai',
    ]);
    $this->assertTrue($action->access(NULL));
    $action->execute();

    $ids = $this->tokenService->getTokenData($tokenResultName)->toArray();
    $this->assertCount(1, $ids);
    $entity = \Drupal::entityTypeManager()->getStorage('file')->load($ids[0]);
    $this->assertSame($binary, file_get_contents($entity->getFileUri()));
  }

  /**
   * A file ID supplied through a token (input_type "fid") is resolved.
   *
   * The token service wraps the scalar ID in a typed-data object, so reading it
   * must go through getString() rather than assuming a bare scalar.
   */
  public function testFidInputFromToken(): void {
    $binary = 'IMG-' . $this->randomMachineName();
    $uri = 'public://source-' . $this->randomMachineName() . '.png';
    file_put_contents($uri, $binary);
    $sourceFile = File::create(['uri' => $uri, 'status' => 1]);
    $sourceFile->save();

    $tokenInputName = $this->randomMachineName();
    $tokenResultName = $this->randomMachineName();
    $this->tokenService->addTokenData($tokenInputName, (string) $sourceFile->id());

    /** @var \Drupal\ai_integration_eca\Plugin\Action\ImageToImage $action */
    $action = $this->actionManager->createInstance('ai_integration_eca_execute_image_to_image', [
      'token_input' => $tokenInputName,
      'token_result' => $tokenResultName,
      'model' => 'echoai__ai',
      'input_type' => AiFileHelperInterface::INPUT_FID,
      'output_type' => AiFileHelperInterface::OUTPUT_MANAGED_FILE,
      'destination' => 'public://ai',
    ]);
    $this->assertTrue($action->access(NULL));
    $action->execute();

    $ids = $this->tokenService->getTokenData($tokenResultName)->toArray();
    $this->assertCount(1, $ids);
    $entity = \Drupal::entityTypeManager()->getStorage('file')->load($ids[0]);
    $this->assertSame($binary, file_get_contents($entity->getFileUri()));
  }

}
