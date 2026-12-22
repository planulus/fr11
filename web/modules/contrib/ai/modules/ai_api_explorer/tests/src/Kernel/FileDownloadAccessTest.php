<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_api_explorer\Kernel;

use Drupal\Core\Session\AnonymousUserSession;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests storage of and access to the files of explorer runs.
 *
 * @group ai_api_explorer
 */
#[Group('ai_api_explorer')]
#[RunTestsInSeparateProcesses]
class FileDownloadAccessTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'file', 'ai', 'ai_api_explorer'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('file');
    $this->installSchema('file', ['file_usage']);
    $this->installEntitySchema('ai_api_explorer_run');
    $this->installConfig(['system', 'ai_api_explorer']);
    // Create the root user so test users don't bypass permissions.
    $this->createUser();
  }

  /**
   * Run files are only served to their owner.
   */
  public function testFileDownloadAccess(): void {
    $owner = $this->setUpCurrentUser([], ['access ai prompt']);
    $uri = $this->saveFile();

    // The owner can download it.
    $headers = $this->download($uri);
    $this->assertIsArray($headers);
    $this->assertSame('image/png', $headers['Content-Type']);

    // Another explorer user cannot.
    $this->setUpCurrentUser([], ['access ai prompt']);
    $this->assertNull($this->download($uri));

    // Anonymous visitors cannot.
    $this->setCurrentUser(new AnonymousUserSession());
    $this->assertNull($this->download($uri));

    // The owner cannot once they lose the explorer permission.
    $this->setCurrentUser($this->createUser([]));
    $own_uri = $this->saveFile();
    $this->assertNull($this->download($own_uri));

    // A file in the directory without a file entity is not served.
    $this->setCurrentUser($owner);
    file_put_contents('temporary://ai_api_explorer/unmanaged.png', 'data');
    $this->assertNull($this->download('temporary://ai_api_explorer/unmanaged.png'));

    // Files outside the explorer directory are left to other modules.
    $this->assertNull(ai_api_explorer_file_download('temporary://other.png'));
    $this->assertNull(ai_api_explorer_file_download('temporary://ai_api_explorer_other/output.png'));
    $this->assertNull(ai_api_explorer_file_download('public://ai_api_explorer/output.png'));
  }

  /**
   * Without a private file path, run files go to the temporary directory.
   */
  public function testTemporaryWithoutPrivatePath(): void {
    $owner = $this->setUpCurrentUser([], ['access ai prompt']);
    $run_manager = $this->container->get('ai_api_explorer.run_manager');
    $this->assertFalse($run_manager->usesPrivateFiles());
    $this->assertSame('temporary://ai_api_explorer', $run_manager->getDirectory());

    $file = $run_manager->saveFile('data', 'output.png');
    $this->assertStringStartsWith('temporary://ai_api_explorer/', $file->getFileUri());
    $this->assertStringContainsString('/system/temporary?file=ai_api_explorer/', $run_manager->fileUrl($file));
    $this->assertTrue($file->isTemporary());
    $this->assertEquals($owner->id(), $file->getOwnerId());
  }

  /**
   * Run files go to the private file system when one is configured.
   */
  public function testPrivatePath(): void {
    $this->setSetting('file_private_path', $this->siteDirectory . '/private');
    $this->container->get('kernel')->rebuildContainer();
    $this->container = $this->container->get('kernel')->getContainer();
    $this->container->get('stream_wrapper_manager')->register();

    $this->setUpCurrentUser([], ['access ai prompt']);
    $run_manager = $this->container->get('ai_api_explorer.run_manager');
    $file = $run_manager->saveFile('data', 'output.mp3');

    $this->assertStringStartsWith('private://ai_api_explorer/', $file->getFileUri());
    $this->assertStringContainsString('/system/files/ai_api_explorer/', $run_manager->fileUrl($file));
    $this->assertSame('data', file_get_contents($file->getFileUri()));
    $this->assertIsArray($this->download($file->getFileUri()));
  }

  /**
   * Explorer administrators get the runs of others deleted, not downloaded.
   *
   * With history on, a run file is referenced by its run, and the file module
   * only serves it with view access to that run, which only the owner has.
   * With history off, nothing references the file, so this module's hook is
   * the only check, and it must say the same.
   */
  public function testAdminCannotDownloadOtherUsersFiles(): void {
    $owner = $this->setUpCurrentUser([], ['access ai prompt']);
    $run_manager = $this->container->get('ai_api_explorer.run_manager');
    $unreferenced = $run_manager->saveFile('data', 'loose.png')->getFileUri();
    $this->config('ai_api_explorer.settings')->set('history.enabled', TRUE)->save();
    $referenced = $run_manager->saveFile('data', 'kept.png');
    $run_manager->record($run_manager->create('a', ['label' => 'Run', 'files' => [$referenced]]));
    $this->assertIsArray($this->download($unreferenced));
    $this->assertIsArray($this->download($referenced->getFileUri()));

    foreach ([['administer ai api explorer'], ['administer ai api explorer', 'access ai prompt']] as $permissions) {
      $this->setUpCurrentUser([], $permissions);
      $this->assertNull($this->download($unreferenced), implode(', ', $permissions));
      $this->assertNull($this->download($referenced->getFileUri()), implode(', ', $permissions));
      // The file module denies these too, so ask this module's hook itself.
      $this->assertSame(-1, ai_api_explorer_file_download($unreferenced), implode(', ', $permissions));
      $this->assertSame(-1, ai_api_explorer_file_download($referenced->getFileUri()), implode(', ', $permissions));
    }
    $this->setCurrentUser($owner);
    $this->assertIsArray($this->download($referenced->getFileUri()));
  }

  /**
   * Output of explorers not yet on run history keeps its unguessable name.
   */
  public function testLegacyOutputUsesTemporaryWithoutPrivatePath(): void {
    $owner = $this->setUpCurrentUser([], ['access ai prompt']);
    $url = $this->container->get('ai_api_explorer.output_files')->save('data', 'png');

    $this->assertStringContainsString('/system/temporary?file=ai-explorers/', $url);
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
    $this->assertMatchesRegularExpression('#^ai-explorers/[A-Za-z0-9_-]{43}\.png$#', $query['file']);

    $uri = 'temporary://' . $query['file'];
    $file = $this->container->get('file.repository')->loadByUri($uri);
    $this->assertNotNull($file);
    $this->assertTrue($file->isTemporary());
    $this->assertEquals($owner->id(), $file->getOwnerId());
    $this->assertIsArray($this->download($uri));
    $this->setUpCurrentUser([], ['access ai prompt']);
    $this->assertNull($this->download($uri));

    // Cron removes the file once it is older than the temporary file age.
    $this->container->get('database')->update('file_managed')
      ->fields(['changed' => \Drupal::time()->getRequestTime() - 86400])
      ->condition('fid', $file->id())
      ->execute();
    $this->container->get('cron')->run();
    $this->assertNull($this->container->get('file.repository')->loadByUri($uri));
    $this->assertFileDoesNotExist($uri);
  }

  /**
   * Legacy output goes to the private file system when one is configured.
   */
  public function testLegacyOutputUsesPrivatePath(): void {
    $this->setSetting('file_private_path', $this->siteDirectory . '/private');
    $this->container->get('kernel')->rebuildContainer();
    $this->container = $this->container->get('kernel')->getContainer();
    $this->container->get('stream_wrapper_manager')->register();

    $this->setUpCurrentUser([], ['access ai prompt']);
    $url = $this->container->get('ai_api_explorer.output_files')->save('data', 'mp3');

    $this->assertMatchesRegularExpression('#/system/files/ai-explorers/[A-Za-z0-9_-]{43}\.mp3$#', $url);
    $uri = 'private://ai-explorers/' . basename($url);
    $this->assertSame('data', file_get_contents($uri));
    $this->assertIsArray($this->download($uri));
  }

  /**
   * Saves a run file as the current user.
   *
   * @return string
   *   The URI of the saved file.
   */
  protected function saveFile(): string {
    return $this->container->get('ai_api_explorer.run_manager')->saveFile('data', 'output.png')->getFileUri();
  }

  /**
   * Resolves a download the way the file download controller does.
   *
   * @param string $uri
   *   The URI being accessed.
   *
   * @return array|null
   *   The headers if the file is served, NULL if access is denied.
   */
  protected function download(string $uri): ?array {
    $headers = $this->container->get('module_handler')->invokeAll('file_download', [$uri]);
    if (!$headers || in_array(-1, $headers, TRUE)) {
      return NULL;
    }
    return $headers;
  }

}
