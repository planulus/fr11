<?php

namespace Drupal\Tests\ai_integration_eca\Kernel\Plugin\Action;

use Drupal\ai\Event\PreGenerateResponseEvent;
use Drupal\ai\OperationType\ImageToImage\ImageToImageInput;
use Drupal\ai_integration_eca\Service\AiFileHelperInterface;
use Drupal\Core\Form\FormState;
use Drupal\file\Entity\File;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the "Mask" field of the "image to image" action.
 *
 * The field names an ECA token, holds a Drupal token, or holds a literal
 * value, the same three shapes as every other file field in this module.
 *
 * @group ai
 */
#[Group('ai')]
#[RunTestsInSeparateProcesses]
class ImageToImageMaskTest extends AiActionTestBase {

  /**
   * A 1x1 PNG, base64 encoded.
   */
  protected const PNG_BASE64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installSchema('file', ['file_usage']);
  }

  /**
   * Writes a PNG to the public stream and returns its URI.
   */
  protected function writePng(string $name): string {
    $uri = 'public://' . $name;
    file_put_contents($uri, base64_decode(self::PNG_BASE64));
    return $uri;
  }

  /**
   * Runs the action and returns the input the provider was handed.
   *
   * @param string $mask
   *   The value to configure in "Mask".
   * @param string $inputType
   *   The configured input source.
   *
   * @return \Drupal\ai\OperationType\ImageToImage\ImageToImageInput
   *   The captured input.
   */
  protected function captureInput(string $mask, string $inputType = AiFileHelperInterface::INPUT_PATH): ImageToImageInput {
    $captured = NULL;
    $this->container->get('event_dispatcher')->addListener(
      PreGenerateResponseEvent::EVENT_NAME,
      static function (PreGenerateResponseEvent $event) use (&$captured): void {
        $captured = $event->getInput();
      }
    );

    /** @var \Drupal\ai_integration_eca\Plugin\Action\ImageToImage $action */
    $action = $this->actionManager->createInstance('ai_integration_eca_execute_image_to_image', [
      'token_input' => $this->writePng('source.png'),
      'token_mask' => $mask,
      'token_result' => 'image_result',
      'model' => 'echoai__ai',
      'input_type' => $inputType,
      'output_type' => AiFileHelperInterface::OUTPUT_MANAGED_FILE,
      'destination' => 'public://ai',
    ]);
    $action->execute();

    $this->assertInstanceOf(ImageToImageInput::class, $captured);
    return $captured;
  }

  /**
   * Without a mask the request carries none.
   */
  public function testNoMaskConfigured(): void {
    $input = $this->captureInput('');
    $this->assertNull($input->getMask());
    // The main image still went out.
    $this->assertSame('source.png', $input->getImageFile()->getFilename());
  }

  /**
   * A bracketed token holding a path is used as the mask.
   */
  public function testMaskFromBracketedTokenName(): void {
    $this->tokenService->addTokenData('my_mask', $this->writePng('bracketed_mask.png'));

    $mask = $this->captureInput('[my_mask]')->getMask();
    $this->assertNotNull($mask);
    $this->assertSame('bracketed_mask.png', $mask->getFilename());
  }

  /**
   * A bare token name is accepted too.
   */
  public function testMaskFromBareTokenName(): void {
    $this->tokenService->addTokenData('my_mask', $this->writePng('bare_mask.png'));

    $mask = $this->captureInput('my_mask')->getMask();
    $this->assertNotNull($mask);
    $this->assertSame('bare_mask.png', $mask->getFilename());
  }

  /**
   * A token holding a managed file is read by its ID.
   */
  public function testMaskFromFileEntityToken(): void {
    $file = File::create([
      'uri' => $this->writePng('managed_mask.png'),
      'filename' => 'managed_mask.png',
      'status' => 1,
    ]);
    $file->save();
    $this->tokenService->addTokenData('my_mask', $file);

    // With "fid" as the input source, the main image is a managed file too.
    $source = File::create([
      'uri' => $this->writePng('managed_source.png'),
      'filename' => 'managed_source.png',
      'status' => 1,
    ]);
    $source->save();
    $this->tokenService->addTokenData('my_source', (string) $source->id());

    $captured = NULL;
    $this->container->get('event_dispatcher')->addListener(
      PreGenerateResponseEvent::EVENT_NAME,
      static function (PreGenerateResponseEvent $event) use (&$captured): void {
        $captured = $event->getInput();
      }
    );
    /** @var \Drupal\ai_integration_eca\Plugin\Action\ImageToImage $action */
    $action = $this->actionManager->createInstance('ai_integration_eca_execute_image_to_image', [
      'token_input' => 'my_source',
      'token_mask' => 'my_mask',
      'token_result' => 'image_result',
      'model' => 'echoai__ai',
      'input_type' => AiFileHelperInterface::INPUT_FID,
      'output_type' => AiFileHelperInterface::OUTPUT_MANAGED_FILE,
      'destination' => 'public://ai',
    ]);
    $action->execute();

    $this->assertInstanceOf(ImageToImageInput::class, $captured);
    $this->assertNotNull($captured->getMask());
    $this->assertSame('managed_mask.png', $captured->getMask()->getFilename());
  }

  /**
   * A path typed straight into the field is used as the mask.
   *
   * The field used to be read by asking the ECA token stack whether it held
   * the configured value, which answers no for a literal path, and the mask
   * was then dropped without a word.
   */
  public function testMaskFromLiteralPath(): void {
    $uri = $this->writePng('literal_mask.png');

    $mask = $this->captureInput($uri)->getMask();
    $this->assertNotNull($mask);
    $this->assertSame('literal_mask.png', $mask->getFilename());
  }

  /**
   * A literal value may itself contain tokens.
   */
  public function testMaskFromLiteralValueWithEmbeddedToken(): void {
    $this->writePng('embedded_mask.png');
    $this->tokenService->addTokenData('name', 'embedded_mask');

    $mask = $this->captureInput('public://[name].png')->getMask();
    $this->assertNotNull($mask);
    $this->assertSame('embedded_mask.png', $mask->getFilename());
  }

  /**
   * A mask that cannot be read is skipped, and the request still goes out.
   */
  public function testUnreadableMaskIsIgnored(): void {
    $input = $this->captureInput('public://does-not-exist.png');
    $this->assertNull($input->getMask());
    $this->assertSame('source.png', $input->getImageFile()->getFilename());
  }

  /**
   * The mask field takes tokens as replacement rather than as a reference.
   *
   * @see \Drupal\Tests\ai_integration_eca\Kernel\Plugin\Action\EcaModelTokenFieldTest
   */
  public function testMaskFieldUsesTokenReplacement(): void {
    /** @var \Drupal\ai_integration_eca\Plugin\Action\ImageToImage $action */
    $action = $this->actionManager->createInstance('ai_integration_eca_execute_image_to_image', [
      'model' => 'echoai__ai',
    ]);
    $form = $action->buildConfigurationForm([], new FormState());

    $this->assertSame('textfield', $form['token_mask']['#type']);
    $this->assertTrue($form['token_mask']['#eca_token_replacement']);
    $this->assertArrayNotHasKey('#eca_token_reference', $form['token_mask']);
  }

}
