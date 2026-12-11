<?php

namespace Drupal\Tests\ai_integration_eca\Kernel\Plugin\Action;

use Drupal\ai_integration_eca\Service\AiFileHelperInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\Yaml\Yaml;

/**
 * Kernel tests for the "ai_integration_eca_execute_stt"-action plugin.
 *
 * @group ai
 */
#[Group('ai')]
#[RunTestsInSeparateProcesses]
class SpeechToTextTest extends AiActionTestBase {

  /**
   * Text the ai_integration_eca_execute_stt-plugin.
   *
   * @throws \Drupal\Component\Plugin\Exception\PluginException
   */
  public function testAction(): void {
    // Token result name.
    $tokenResultName = $this->randomMachineName();
    // Token input name.
    $tokenInputName = $this->randomMachineName();
    $this->tokenService->addTokenData($tokenInputName, 'public://audio.mp3');
    // Model config.
    $config = [
      'language' => $this->randomMachineName(),
      'response_format' => 'text',
    ];

    $fileRepository = $this->container->get('file.repository');
    $fileRepository->writeData($this->randomMachineName(), 'public://audio.mp3');

    /** @var \Drupal\ai_integration_eca\Plugin\Action\Embedding $action */
    $action = $this->actionManager->createInstance('ai_integration_eca_execute_stt', [
      'token_input' => $tokenInputName,
      'token_result' => $tokenResultName,
      'model' => 'echoai__ai',
      'config' => Yaml::dump($config),
    ]);
    $this->assertTrue($action->access(NULL));
    $action->execute();

    $output = $this->tokenService->replaceClear(sprintf('[%s]', $tokenResultName));
    // Assert that the hardcoded string of Echo AI is present.
    $this->assertStringContainsString('Hello world!', $output);
    // Assert that the input token name is not present.
    $this->assertStringNotContainsString($tokenInputName, $output);
    // Assert that config is present.
    $this->assertStringContainsString(json_encode($config), $output);
  }

  /**
   * The action takes the same path inputs as the other file-based actions.
   *
   * A value the helper does not accept produces no result at all, rather than
   * a partial one, matching how these actions handle every other failure.
   *
   * @throws \Drupal\Component\Plugin\Exception\PluginException
   *
   * @dataProvider providerRejectedInput
   */
  #[DataProvider('providerRejectedInput')]
  public function testRejectedInput(string $tokenValue): void {
    $tokenResultName = $this->randomMachineName();
    $tokenInputName = $this->randomMachineName();
    $this->tokenService->addTokenData($tokenInputName, $tokenValue);

    $action = $this->actionManager->createInstance('ai_integration_eca_execute_stt', [
      'token_input' => $tokenInputName,
      'token_result' => $tokenResultName,
      'model' => 'echoai__ai',
      'config' => Yaml::dump(['response_format' => 'text']),
      'input_type' => AiFileHelperInterface::INPUT_PATH,
    ]);
    $this->assertTrue($action->access(NULL));
    $action->execute();

    $this->assertSame('', $this->tokenService->replaceClear(sprintf('[%s]', $tokenResultName)));
  }

  /**
   * Token values that are not read.
   *
   * @return array<string, array{string}>
   *   Test cases keyed by the shape of value they stand for.
   */
  public static function providerRejectedInput(): array {
    return [
      'php wrapper' => ['php://filter/resource=audio.mp3'],
      'http url' => ['http://example.com/audio.mp3'],
      'https url' => ['https://example.com/audio.mp3'],
      'absolute path' => ['/usr/local/share/audio.mp3'],
      'leading dot segments' => ['public://../../elsewhere/audio.mp3'],
      'empty' => [''],
    ];
  }

  /**
   * A managed file ID is accepted as input.
   *
   * @throws \Drupal\Component\Plugin\Exception\PluginException
   */
  public function testManagedFileInput(): void {
    $tokenResultName = $this->randomMachineName();
    $tokenInputName = $this->randomMachineName();

    $binary = $this->randomMachineName();
    /** @var \Drupal\file\FileRepositoryInterface $fileRepository */
    $fileRepository = $this->container->get('file.repository');
    $file = $fileRepository->writeData($binary, 'public://managed-audio.mp3');
    $this->tokenService->addTokenData($tokenInputName, (string) $file->id());

    $action = $this->actionManager->createInstance('ai_integration_eca_execute_stt', [
      'token_input' => $tokenInputName,
      'token_result' => $tokenResultName,
      'model' => 'echoai__ai',
      'config' => Yaml::dump(['response_format' => 'text']),
      'input_type' => AiFileHelperInterface::INPUT_FID,
    ]);
    $this->assertTrue($action->access(NULL));
    $action->execute();

    $this->assertStringContainsString('Hello world!', $this->tokenService->replaceClear(sprintf('[%s]', $tokenResultName)));
  }

}
