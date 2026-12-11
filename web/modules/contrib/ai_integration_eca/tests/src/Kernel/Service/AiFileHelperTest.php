<?php

namespace Drupal\Tests\ai_integration_eca\Kernel\Service;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Drupal\ai\OperationType\GenericType\ImageFile;
use Drupal\ai_integration_eca\Service\AiFileHelperInterface;
use Drupal\Core\File\FileSystemInterface;
use Drupal\file\Entity\File;
use Drupal\file\FileInterface;
use Drupal\KernelTests\KernelTestBase;

/**
 * Kernel tests for the AiFileHelper service.
 *
 * @group ai
 */
#[Group('ai')]
#[RunTestsInSeparateProcesses]
class AiFileHelperTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'ai',
    'ai_integration_eca',
    'eca',
    'file',
    'file_test',
    'key',
    'modeler_api',
    'system',
    'user',
  ];

  /**
   * The helper under test.
   *
   * @var \Drupal\ai_integration_eca\Service\AiFileHelperInterface
   */
  protected AiFileHelperInterface $helper;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('file');
    $this->installSchema('file', ['file_usage']);
    $this->helper = $this->container->get('ai_integration_eca.file_helper');
  }

  /**
   * Write a known binary to public:// and return [binary, uri].
   */
  protected function writeTestFile(string $name = 'in.png'): array {
    $binary = 'BINARY-' . $this->randomMachineName();
    $uri = 'public://' . $name;
    file_put_contents($uri, $binary);
    return [$binary, $uri];
  }

  /**
   * Input mode "binary" stores the raw bytes verbatim.
   */
  public function testResolveInputBinary(): void {
    $binary = 'rawbytes-' . $this->randomMachineName();
    $file = $this->helper->resolveInput($binary, AiFileHelperInterface::INPUT_BINARY, ImageFile::class);
    $this->assertInstanceOf(ImageFile::class, $file);
    $this->assertSame($binary, $file->getBinary());
  }

  /**
   * Input mode "path" reads the bytes from the URI.
   */
  public function testResolveInputPath(): void {
    [$binary, $uri] = $this->writeTestFile();
    $file = $this->helper->resolveInput($uri, AiFileHelperInterface::INPUT_PATH, ImageFile::class);
    $this->assertSame($binary, $file->getBinary());
  }

  /**
   * Input mode "fid" loads the managed file and reads its bytes.
   */
  public function testResolveInputFid(): void {
    [$binary, $uri] = $this->writeTestFile('managed.png');
    $entity = File::create(['uri' => $uri, 'status' => 1]);
    $entity->save();
    $file = $this->helper->resolveInput((string) $entity->id(), AiFileHelperInterface::INPUT_FID, ImageFile::class);
    $this->assertSame($binary, $file->getBinary());
  }

  /**
   * An unknown input type throws.
   */
  public function testResolveInputUnknownType(): void {
    $this->expectException(\InvalidArgumentException::class);
    $this->helper->resolveInput('x', 'nonsense', ImageFile::class);
  }

  /**
   * A file class that is not an AbstractFileBase subclass throws.
   */
  public function testResolveInputInvalidFileClass(): void {
    $this->expectException(\InvalidArgumentException::class);
    $this->helper->resolveInput('x', AiFileHelperInterface::INPUT_BINARY, \stdClass::class);
  }

  /**
   * Input mode "path" with a non-existent path throws.
   */
  public function testResolveInputPathMissing(): void {
    $this->expectException(\InvalidArgumentException::class);
    $this->helper->resolveInput('public://does-not-exist.png', AiFileHelperInterface::INPUT_PATH, ImageFile::class);
  }

  /**
   * Input mode "path" reads temporary:// as well as public://.
   */
  public function testResolveInputPathTemporary(): void {
    $binary = 'BINARY-' . $this->randomMachineName();
    $directory = 'temporary://';
    $this->container->get('file_system')->prepareDirectory($directory, FileSystemInterface::CREATE_DIRECTORY);
    $uri = 'temporary://in.png';
    file_put_contents($uri, $binary);
    $file = $this->helper->resolveInput($uri, AiFileHelperInterface::INPUT_PATH, ImageFile::class);
    $this->assertSame($binary, $file->getBinary());
  }

  /**
   * Input mode "path" only takes URIs in the site's own file storage.
   *
   * The value is an ECA token, so the flow decides what it holds. Anything
   * outside the wrappers Drupal manages is declined before it is opened.
   *
   * @dataProvider providerRejectedPathInput
   */
  #[DataProvider('providerRejectedPathInput')]
  public function testResolveInputPathRejected(string $value): void {
    $this->expectException(\InvalidArgumentException::class);
    $this->helper->resolveInput($value, AiFileHelperInterface::INPUT_PATH, ImageFile::class);
  }

  /**
   * Path inputs that are not read.
   *
   * @return array<string, array{string}>
   *   Test cases keyed by the shape of value they stand for.
   */
  public static function providerRejectedPathInput(): array {
    return [
      'empty' => [''],
      'php wrapper' => ['php://temp'],
      'php wrapper with a target' => ['php://filter/resource=notes.txt'],
      'http url' => ['http://example.com/notes.txt'],
      'https url' => ['https://example.com/notes.txt'],
      'ftp url' => ['ftp://example.com/notes.txt'],
      'data url' => ['data:text/plain;base64,SGVsbG8='],
      'phar archive' => ['phar://archive.phar/notes.txt'],
      'zip archive' => ['zip://archive.zip#notes.txt'],
      'absolute path' => ['/usr/local/share/notes.txt'],
      'relative path' => ['share/notes.txt'],
      'leading dot segments' => ['public://../../elsewhere/notes.txt'],
      'dot segments mid-path' => ['public://images/../../../notes.txt'],
      'scheme with no target' => ['public://'],
      'unregistered scheme' => ['not-a-wrapper://notes.txt'],
      'registered wrapper the site has not listed' => ['dummy-remote://notes.txt'],
    ];
  }

  /**
   * A site can add its own storage scheme in settings.php.
   *
   * Not every site keeps its files on local disk, so the default three are a
   * starting point rather than the whole story. settings.php is the place for
   * it: the list decides what the site will open, so it stays out of the UI and
   * out of imported configuration.
   */
  public function testResolveInputPathAllowsConfiguredScheme(): void {
    $binary = 'BINARY-' . $this->randomMachineName();
    $uri = 'dummy-remote://configured.png';
    file_put_contents($uri, $binary);

    // Not listed yet, so it is declined even though the wrapper is registered
    // and the file is readable.
    try {
      $this->helper->resolveInput($uri, AiFileHelperInterface::INPUT_PATH, ImageFile::class);
      $this->fail('Expected the unlisted scheme to be declined.');
    }
    catch (\InvalidArgumentException) {
      // Expected.
    }

    $this->setSetting('ai_integration_eca_allowed_schemes', ['dummy-remote']);
    $file = $this->helper->resolveInput($uri, AiFileHelperInterface::INPUT_PATH, ImageFile::class);
    $this->assertSame($binary, $file->getBinary());
  }

  /**
   * Adding a scheme does not drop the ones that work by default.
   */
  public function testResolveInputPathKeepsDefaultSchemes(): void {
    $this->setSetting('ai_integration_eca_allowed_schemes', ['dummy-remote']);
    [$binary, $uri] = $this->writeTestFile('still-public.png');
    $file = $this->helper->resolveInput($uri, AiFileHelperInterface::INPUT_PATH, ImageFile::class);
    $this->assertSame($binary, $file->getBinary());
  }

  /**
   * A scheme listed in settings.php still has to be a registered wrapper.
   */
  public function testResolveInputPathConfiguredSchemeMustExist(): void {
    $this->setSetting('ai_integration_eca_allowed_schemes', ['not-a-wrapper']);
    $this->expectException(\InvalidArgumentException::class);
    $this->helper->resolveInput('not-a-wrapper://notes.txt', AiFileHelperInterface::INPUT_PATH, ImageFile::class);
  }

  /**
   * A malformed setting is ignored rather than widening or breaking anything.
   */
  public function testResolveInputPathIgnoresMalformedSetting(): void {
    $this->setSetting('ai_integration_eca_allowed_schemes', 'dummy-remote');
    [$binary, $uri] = $this->writeTestFile('malformed-setting.png');
    $this->assertSame($binary, $this->helper->resolveInput($uri, AiFileHelperInterface::INPUT_PATH, ImageFile::class)->getBinary());

    $this->expectException(\InvalidArgumentException::class);
    $this->helper->resolveInput('dummy-remote://notes.txt', AiFileHelperInterface::INPUT_PATH, ImageFile::class);
  }

  /**
   * A path that exists on disk is still declined when it carries no scheme.
   *
   * Kept apart from the data provider because the file has to be written
   * first: it is the scheme check that settles this one, not the readability
   * check after it.
   */
  public function testResolveInputPathRejectsRealAbsolutePath(): void {
    [, $uri] = $this->writeTestFile('absolute.png');
    $real = $this->container->get('file_system')->realpath($uri);
    $this->assertFileExists($real);
    $this->expectException(\InvalidArgumentException::class);
    $this->helper->resolveInput($real, AiFileHelperInterface::INPUT_PATH, ImageFile::class);
  }

  /**
   * A directory is not a readable file.
   */
  public function testResolveInputPathRejectsDirectory(): void {
    $dir = 'public://a-directory';
    $this->container->get('file_system')->prepareDirectory($dir, FileSystemInterface::CREATE_DIRECTORY);
    $this->expectException(\InvalidArgumentException::class);
    $this->helper->resolveInput($dir, AiFileHelperInterface::INPUT_PATH, ImageFile::class);
  }

  /**
   * Build an ImageFile value object with known bytes.
   */
  protected function makeImageFile(): ImageFile {
    $image = new ImageFile();
    $image->setBinary('out-' . $this->randomMachineName());
    $image->setFilename('out.png');
    $image->setMimeType('image/png');
    return $image;
  }

  /**
   * Output mode "binary" returns the raw bytes as a list.
   */
  public function testBuildOutputBinary(): void {
    $image = $this->makeImageFile();
    $out = $this->helper->buildOutput([$image], AiFileHelperInterface::OUTPUT_BINARY);
    $this->assertSame([$image->getBinary()], $out);
  }

  /**
   * Output mode "path" writes an unmanaged file and returns its URI.
   */
  public function testBuildOutputPath(): void {
    $image = $this->makeImageFile();
    $out = $this->helper->buildOutput([$image], AiFileHelperInterface::OUTPUT_PATH, 'public://ai');
    $this->assertCount(1, $out);
    $this->assertStringStartsWith('public://ai/', $out[0]);
    $this->assertSame($image->getBinary(), file_get_contents($out[0]));
    // No managed file entity was created.
    $this->assertEmpty(\Drupal::entityTypeManager()->getStorage('file')->loadMultiple());
  }

  /**
   * Output mode "managed_file" creates a File entity and returns its ID.
   */
  public function testBuildOutputManagedFile(): void {
    $image = $this->makeImageFile();
    $out = $this->helper->buildOutput([$image], AiFileHelperInterface::OUTPUT_MANAGED_FILE, 'public://ai');
    $this->assertCount(1, $out);
    $this->assertIsInt($out[0]);
    $entity = \Drupal::entityTypeManager()->getStorage('file')->load($out[0]);
    $this->assertInstanceOf(FileInterface::class, $entity);
    $this->assertSame($image->getBinary(), file_get_contents($entity->getFileUri()));
  }

  /**
   * Multiple files always produce a list, regardless of mode.
   */
  public function testBuildOutputAlwaysList(): void {
    $out = $this->helper->buildOutput([$this->makeImageFile(), $this->makeImageFile()], AiFileHelperInterface::OUTPUT_BINARY);
    $this->assertCount(2, $out);
  }

  /**
   * A configured filename is used for managed file output.
   */
  public function testBuildOutputManagedFilename(): void {
    $out = $this->helper->buildOutput([$this->makeImageFile()], AiFileHelperInterface::OUTPUT_MANAGED_FILE, 'public://ai', 'custom-name.png');
    $this->assertCount(1, $out);
    $entity = \Drupal::entityTypeManager()->getStorage('file')->load($out[0]);
    $this->assertInstanceOf(FileInterface::class, $entity);
    $this->assertSame('custom-name.png', $entity->getFilename());
  }

  /**
   * A configured filename is used for unmanaged path output.
   */
  public function testBuildOutputPathFilename(): void {
    $image = $this->makeImageFile();
    $out = $this->helper->buildOutput([$image], AiFileHelperInterface::OUTPUT_PATH, 'public://ai', 'custom.bin');
    $this->assertSame('public://ai/custom.bin', $out[0]);
    $this->assertSame($image->getBinary(), file_get_contents($out[0]));
  }

  /**
   * A filename may not carry a directory part out of the destination.
   *
   * It is run through the token service before it reaches the helper, so the
   * flow decides what is in it, and writes still have to land in the
   * configured directory.
   */
  public function testBuildOutputPathFilenameCannotTraverse(): void {
    $image = $this->makeImageFile();
    $out = $this->helper->buildOutput([$image], AiFileHelperInterface::OUTPUT_PATH, 'public://ai', '../../moved.bin');
    $this->assertSame('public://ai/moved.bin', $out[0]);
    $this->assertSame($image->getBinary(), file_get_contents($out[0]));
  }

  /**
   * The same holds for managed file output.
   */
  public function testBuildOutputManagedFilenameCannotTraverse(): void {
    $out = $this->helper->buildOutput([$this->makeImageFile()], AiFileHelperInterface::OUTPUT_MANAGED_FILE, 'public://ai', '../../moved.png');
    $entity = \Drupal::entityTypeManager()->getStorage('file')->load($out[0]);
    $this->assertInstanceOf(FileInterface::class, $entity);
    $this->assertSame('public://ai/moved.png', $entity->getFileUri());
  }

  /**
   * A directory part in the provider's own filename is dropped too.
   */
  public function testBuildOutputProviderFilenameCannotTraverse(): void {
    $image = $this->makeImageFile();
    $image->setFilename('../../provider-named.png');
    $out = $this->helper->buildOutput([$image], AiFileHelperInterface::OUTPUT_PATH, 'public://ai');
    $this->assertSame('public://ai/provider-named.png', $out[0]);
  }

  /**
   * An unknown output type throws.
   */
  public function testBuildOutputUnknownType(): void {
    $this->expectException(\InvalidArgumentException::class);
    $this->helper->buildOutput([$this->makeImageFile()], 'nonsense');
  }

}
