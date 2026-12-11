<?php

namespace Drupal\Tests\ai_integration_eca\Kernel\Plugin\Action;

use Drupal\ai\Event\PreGenerateResponseEvent;
use Drupal\ai\OperationType\Chat\ChatInput;
use Drupal\ai\OperationType\GenericType\GenericFile;
use Drupal\ai\OperationType\GenericType\ImageFile;
use Drupal\ai_integration_eca\Service\AiFileHelperInterface;
use Drupal\Core\Form\FormState;
use Drupal\eca\Plugin\DataType\DataTransferObject;
use Drupal\entity_test\Entity\EntityTest;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\file\Entity\File;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests attaching files to the "ai_integration_eca_execute_chat" action.
 *
 * @group ai
 */
#[Group('ai')]
#[RunTestsInSeparateProcesses]
class ChatFilesTest extends AiActionTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'entity_test',
    'field',
  ];

  /**
   * A 1x1 PNG, base64 encoded.
   *
   * Small enough to inline, and real enough for the MIME type of a raw binary
   * attachment to be detectable.
   */
  protected const PNG_BASE64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('entity_test');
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
   * Creates a managed file holding a PNG.
   */
  protected function createManagedPng(string $name): File {
    $file = File::create([
      'uri' => $this->writePng($name),
      'filename' => $name,
      'status' => 1,
    ]);
    $file->save();
    return $file;
  }

  /**
   * Runs the chat action and returns the request the provider was handed.
   *
   * The Echo provider does not echo attachments back, so the request itself is
   * captured from the AI module's pre-generate event.
   *
   * @param array $configuration
   *   Action configuration, merged over the working defaults.
   *
   * @return \Drupal\ai\OperationType\Chat\ChatInput|null
   *   The captured input, or NULL when the action never reached the provider.
   */
  protected function captureChatInput(array $configuration): ?ChatInput {
    $captured = NULL;
    $this->container->get('event_dispatcher')->addListener(
      PreGenerateResponseEvent::EVENT_NAME,
      static function (PreGenerateResponseEvent $event) use (&$captured): void {
        $captured = $event->getInput();
      }
    );

    /** @var \Drupal\ai_integration_eca\Plugin\Action\Chat $action */
    $action = $this->actionManager->createInstance('ai_integration_eca_execute_chat', $configuration + [
      'token_result' => 'chat_result',
      'model' => 'echoai__ai',
      'prompt' => 'Describe this.',
    ]);
    $action->execute();

    return $captured;
  }

  /**
   * Returns the files attached to the user message of a captured request.
   *
   * @param \Drupal\ai\OperationType\Chat\ChatInput|null $input
   *   The captured input.
   *
   * @return \Drupal\ai\OperationType\GenericType\FileBaseInterface[]
   *   The attached files.
   */
  protected function attachedFiles(?ChatInput $input): array {
    $this->assertInstanceOf(ChatInput::class, $input);
    return $input->getMessages()[0]->getFiles();
  }

  /**
   * Without a "files" value the request carries no attachments.
   */
  public function testNoFilesConfigured(): void {
    $input = $this->captureChatInput([]);
    $this->assertSame([], $this->attachedFiles($input));
    // The chat itself still runs.
    $this->assertStringContainsString('Hello world!', $this->tokenService->replace('[chat_result]'));
  }

  /**
   * A path typed straight into the field is attached.
   */
  public function testLiteralPathIsAttached(): void {
    $uri = $this->writePng('literal.png');

    $files = $this->attachedFiles($this->captureChatInput([
      'files' => $uri,
      'files_input_type' => AiFileHelperInterface::INPUT_PATH,
    ]));

    $this->assertCount(1, $files);
    $this->assertSame(base64_decode(self::PNG_BASE64), $files[0]->getBinary());
    $this->assertSame('literal.png', $files[0]->getFilename());
  }

  /**
   * A literal value may itself contain tokens.
   */
  public function testLiteralValueWithEmbeddedTokenIsAttached(): void {
    $this->writePng('embedded.png');
    $this->tokenService->addTokenData('name', 'embedded');

    $files = $this->attachedFiles($this->captureChatInput([
      'files' => 'public://[name].png',
      'files_input_type' => AiFileHelperInterface::INPUT_PATH,
    ]));

    $this->assertCount(1, $files);
    $this->assertSame('embedded.png', $files[0]->getFilename());
  }

  /**
   * A lone token holding a single path is attached.
   */
  public function testTokenHoldingPathIsAttached(): void {
    $uri = $this->writePng('token.png');
    $this->tokenService->addTokenData('my_file', $uri);

    $files = $this->attachedFiles($this->captureChatInput([
      'files' => '[my_file]',
      'files_input_type' => AiFileHelperInterface::INPUT_PATH,
    ]));

    $this->assertCount(1, $files);
    $this->assertSame('token.png', $files[0]->getFilename());
  }

  /**
   * A bare token name is accepted, not only the bracketed spelling.
   *
   * Every other token-reference field in ECA is filled in without brackets, so
   * that is what site builders type here; accepting only "[my_file]" made the
   * field fail silently.
   */
  public function testBareTokenNameIsAccepted(): void {
    $this->tokenService->addTokenData('my_file', $this->writePng('bare.png'));

    $files = $this->attachedFiles($this->captureChatInput([
      'files' => 'my_file',
      'files_input_type' => AiFileHelperInterface::INPUT_PATH,
    ]));

    $this->assertCount(1, $files);
    $this->assertSame('bare.png', $files[0]->getFilename());
  }

  /**
   * A bare, chained token name resolves through the chain.
   */
  public function testBareChainedTokenNameIsAccepted(): void {
    FieldStorageConfig::create([
      'field_name' => 'field_files',
      'entity_type' => 'entity_test',
      'type' => 'file',
      'cardinality' => FieldStorageConfig::CARDINALITY_UNLIMITED,
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_files',
      'entity_type' => 'entity_test',
      'bundle' => 'entity_test',
    ])->save();

    $entity = EntityTest::create([
      'name' => 'host',
      'field_files' => [
        ['target_id' => $this->createManagedPng('bare_field.png')->id()],
      ],
    ]);
    $entity->save();
    $this->tokenService->addTokenData('host', $entity);

    $files = $this->attachedFiles($this->captureChatInput([
      'files' => 'host:field_files',
      'files_input_type' => AiFileHelperInterface::INPUT_FID,
    ]));

    $this->assertCount(1, $files);
    $this->assertSame('bare_field.png', $files[0]->getFilename());
  }

  /**
   * A literal path is never mistaken for a bare token name.
   */
  public function testLiteralPathIsNotTreatedAsTokenName(): void {
    $uri = $this->writePng('not-a-token.png');
    // A token that would win if the path were looked up by name.
    $this->tokenService->addTokenData('public', 'public://wrong.png');

    $files = $this->attachedFiles($this->captureChatInput([
      'files' => $uri,
      'files_input_type' => AiFileHelperInterface::INPUT_PATH,
    ]));

    $this->assertCount(1, $files);
    $this->assertSame('not-a-token.png', $files[0]->getFilename());
  }

  /**
   * A token holding a file entity is attached by its ID.
   *
   * ECA unwraps a managed-file token to the File entity itself rather than to
   * the scalar file ID.
   */
  public function testTokenHoldingFileEntityIsAttached(): void {
    $file = $this->createManagedPng('managed.png');
    $this->tokenService->addTokenData('my_file', $file);

    $files = $this->attachedFiles($this->captureChatInput([
      'files' => '[my_file]',
      'files_input_type' => AiFileHelperInterface::INPUT_FID,
    ]));

    $this->assertCount(1, $files);
    $this->assertSame('managed.png', $files[0]->getFilename());
  }

  /**
   * A token holding a list of file IDs attaches every one, in order.
   */
  public function testTokenHoldingListOfFileIdsIsAttached(): void {
    $first = $this->createManagedPng('first.png');
    $second = $this->createManagedPng('second.png');
    $this->tokenService->addTokenData('my_files', [$first->id(), $second->id()]);

    $files = $this->attachedFiles($this->captureChatInput([
      'files' => '[my_files]',
      'files_input_type' => AiFileHelperInterface::INPUT_FID,
    ]));

    $this->assertCount(2, $files);
    $this->assertSame(['first.png', 'second.png'], array_map(
      static fn ($file) => $file->getFilename(),
      $files
    ));
  }

  /**
   * A token holding a list of paths attaches every one.
   */
  public function testTokenHoldingListOfPathsIsAttached(): void {
    $this->tokenService->addTokenData('my_files', [
      $this->writePng('one.png'),
      $this->writePng('two.png'),
    ]);

    $files = $this->attachedFiles($this->captureChatInput([
      'files' => '[my_files]',
      'files_input_type' => AiFileHelperInterface::INPUT_PATH,
    ]));

    $this->assertSame(['one.png', 'two.png'], array_map(
      static fn ($file) => $file->getFilename(),
      $files
    ));
  }

  /**
   * A list built as an ECA data transfer object is attached.
   */
  public function testDataTransferObjectListIsAttached(): void {
    $this->tokenService->addTokenData('my_files', DataTransferObject::create([
      $this->writePng('dto_one.png'),
      $this->writePng('dto_two.png'),
    ]));

    $files = $this->attachedFiles($this->captureChatInput([
      'files' => '[my_files]',
      'files_input_type' => AiFileHelperInterface::INPUT_PATH,
    ]));

    $this->assertSame(['dto_one.png', 'dto_two.png'], array_map(
      static fn ($file) => $file->getFilename(),
      $files
    ));
  }

  /**
   * A multi-value file field on an entity is attached item by item.
   *
   * Guards the field-item branch: a file field item stringifies to all of its
   * properties at once, so the referenced ID has to be read explicitly.
   */
  public function testEntityFileFieldIsAttached(): void {
    FieldStorageConfig::create([
      'field_name' => 'field_files',
      'entity_type' => 'entity_test',
      'type' => 'file',
      'cardinality' => FieldStorageConfig::CARDINALITY_UNLIMITED,
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_files',
      'entity_type' => 'entity_test',
      'bundle' => 'entity_test',
    ])->save();

    $entity = EntityTest::create([
      'name' => 'host',
      'field_files' => [
        ['target_id' => $this->createManagedPng('field_one.png')->id()],
        ['target_id' => $this->createManagedPng('field_two.png')->id()],
      ],
    ]);
    $entity->save();
    $this->tokenService->addTokenData('host', $entity);

    $files = $this->attachedFiles($this->captureChatInput([
      'files' => '[host:field_files]',
      'files_input_type' => AiFileHelperInterface::INPUT_FID,
    ]));

    $this->assertSame(['field_one.png', 'field_two.png'], array_map(
      static fn ($file) => $file->getFilename(),
      $files
    ));
  }

  /**
   * An image is attached as an ImageFile so providers send it as an image.
   */
  public function testImageIsAttachedAsImageFile(): void {
    $this->tokenService->addTokenData('my_file', $this->writePng('typed.png'));

    $files = $this->attachedFiles($this->captureChatInput([
      'files' => '[my_file]',
      'files_input_type' => AiFileHelperInterface::INPUT_PATH,
    ]));

    $this->assertInstanceOf(ImageFile::class, $files[0]);
    $this->assertSame('image/png', $files[0]->getMimeType());
  }

  /**
   * A non-image keeps the generic class and its own MIME type.
   */
  public function testNonImageIsAttachedAsGenericFile(): void {
    $uri = 'public://notes.txt';
    file_put_contents($uri, 'Some notes.');
    $this->tokenService->addTokenData('my_file', $uri);

    $files = $this->attachedFiles($this->captureChatInput([
      'files' => '[my_file]',
      'files_input_type' => AiFileHelperInterface::INPUT_PATH,
    ]));

    $this->assertInstanceOf(GenericFile::class, $files[0]);
    $this->assertNotInstanceOf(ImageFile::class, $files[0]);
    $this->assertSame('text/plain', $files[0]->getMimeType());
  }

  /**
   * Raw binary is attached with a MIME type detected from its contents.
   *
   * Binary carries no filename to guess a type from, and every provider needs
   * one to decide how the file is sent.
   */
  public function testBinaryIsAttachedWithDetectedMimeType(): void {
    if (!function_exists('finfo_open')) {
      $this->markTestSkipped('The fileinfo extension is not available.');
    }
    $binary = base64_decode(self::PNG_BASE64);
    $this->tokenService->addTokenData('my_file', $binary);

    $files = $this->attachedFiles($this->captureChatInput([
      'files' => '[my_file]',
      'files_input_type' => AiFileHelperInterface::INPUT_BINARY,
    ]));

    $this->assertCount(1, $files);
    $this->assertSame($binary, $files[0]->getBinary());
    $this->assertSame('image/png', $files[0]->getMimeType());
    $this->assertInstanceOf(ImageFile::class, $files[0]);
  }

  /**
   * A file that cannot be read stops the action before the request is sent.
   *
   * A prompt written to talk about a file is misleading without it, so the
   * action must not fall back to a text-only request.
   */
  public function testUnreadableFileAbortsTheRequest(): void {
    $input = $this->captureChatInput([
      'files' => 'public://does-not-exist.png',
      'files_input_type' => AiFileHelperInterface::INPUT_PATH,
    ]);

    $this->assertNull($input);
    $this->assertFalse($this->tokenService->hasTokenData('chat_result'));
  }

  /**
   * The file fields are on the form and round-trip through submission.
   */
  public function testFileFieldsAreConfigurable(): void {
    /** @var \Drupal\ai_integration_eca\Plugin\Action\Chat $action */
    $action = $this->actionManager->createInstance('ai_integration_eca_execute_chat', [
      'model' => 'echoai__ai',
      'prompt' => 'Describe this.',
    ]);

    $form = $action->buildConfigurationForm([], new FormState());
    $this->assertSame('textfield', $form['files']['#type']);
    // The field takes tokens, so the modeler has to offer token assistance -
    // as replacement rather than reference, since a bracketed token and a
    // literal value are both valid here.
    // @see \Drupal\Tests\ai_integration_eca\Kernel\Plugin\Action\ModelerTokenFieldTest
    $this->assertTrue($form['files']['#eca_token_replacement']);
    $this->assertArrayNotHasKey('#eca_token_reference', $form['files']);
    $this->assertSame('select', $form['files_input_type']['#type']);
    $this->assertSame(AiFileHelperInterface::INPUT_PATH, $form['files_input_type']['#default_value']);

    $form_state = new FormState();
    $form_state->setValues([
      'model' => 'echoai__ai',
      'prompt' => 'Describe this.',
      'schema' => '',
      'config' => '',
      'token_input' => '',
      'token_result' => '',
      'files' => '[my_files]',
      'files_input_type' => AiFileHelperInterface::INPUT_FID,
    ]);
    $action->submitConfigurationForm($form, $form_state);

    $configuration = $action->getConfiguration();
    $this->assertSame('[my_files]', $configuration['files']);
    $this->assertSame(AiFileHelperInterface::INPUT_FID, $configuration['files_input_type']);
  }

}
