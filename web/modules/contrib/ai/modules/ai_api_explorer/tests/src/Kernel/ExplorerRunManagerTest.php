<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_api_explorer\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\Entity\Role;
use Drupal\user\RoleInterface;
use Drupal\ai_api_explorer\Controller\ExplorerRunController;
use Drupal\ai_api_explorer\Entity\ExplorerRunInterface;
use Drupal\ai_api_explorer\Entity\ExplorerRunStatus;
use Drupal\ai_api_explorer\ExplorerRunManager;
use Drupal\file\Entity\File;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests the run history: limits, clean-up and files.
 *
 * @group ai_api_explorer
 */
#[Group('ai_api_explorer')]
#[RunTestsInSeparateProcesses]
final class ExplorerRunManagerTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'file',
    'key',
    'ai',
    'ai_api_explorer',
  ];

  /**
   * The run manager.
   */
  private ExplorerRunManager $manager;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('file');
    $this->installEntitySchema('ai_api_explorer_run');
    $this->installSchema('file', ['file_usage']);
    $this->installSchema('user', ['users_data']);
    $this->installConfig(['ai_api_explorer']);
    // Runs are checked in storage, and the history is off by default.
    $this->config('ai_api_explorer.settings')->set('history.enabled', TRUE)->save();
    $this->setUpCurrentUser([], ['access ai prompt']);
    $this->manager = $this->container->get('ai_api_explorer.run_manager');
  }

  /**
   * Stores a run that was last changed when it was created.
   */
  private function storeRun(string $explorer, int $created, array $values = []): ExplorerRunInterface {
    $run = $this->manager->create($explorer, $values + [
      'created' => $created,
      'changed' => $created,
      'status' => ExplorerRunStatus::Success->value,
    ]);
    $this->manager->record($run);
    return $run;
  }

  /**
   * Tests that a new run deletes the oldest past the count limit.
   */
  public function testCountLimit(): void {
    $this->config('ai_api_explorer.settings')->set('history.max_runs', 2)->save();
    $now = \Drupal::time()->getRequestTime();
    $first = $this->storeRun('a', $now - 30);
    $this->storeRun('a', $now - 20);
    $this->storeRun('b', $now - 15);
    $this->storeRun('a', $now - 10);
    $this->assertNull(\Drupal::entityTypeManager()->getStorage('ai_api_explorer_run')->load($first->id()));
    $this->assertCount(2, $this->manager->getRuns('a'));
    $this->assertCount(1, $this->manager->getRuns('b'));
  }

  /**
   * Tests that a run that goes on, such as a chat, counts from its change.
   */
  public function testCountLimitUsesChange(): void {
    $this->config('ai_api_explorer.settings')->set('history.max_runs', 2)->save();
    $now = \Drupal::time()->getRequestTime();
    $continued = $this->storeRun('chat', $now - 30, ['changed' => $now - 5]);
    $older = $this->storeRun('chat', $now - 20);
    $this->assertSame([$continued->id(), $older->id()], array_map(fn ($run) => $run->id(), $this->manager->getRuns('chat', NULL, 20, 'changed')));
    $this->assertSame([$older->id(), $continued->id()], array_map(fn ($run) => $run->id(), $this->manager->getRuns('chat')));

    $this->storeRun('chat', $now - 10);
    $storage = \Drupal::entityTypeManager()->getStorage('ai_api_explorer_run');
    $this->assertNotNull($storage->load($continued->id()));
    $this->assertNull($storage->load($older->id()));
  }

  /**
   * Tests that cron deletes runs past the age and count limits.
   */
  public function testPurge(): void {
    $now = \Drupal::time()->getRequestTime();
    $old_file = $this->manager->saveFile('old', 'old.txt', 'text/plain');
    $old = $this->storeRun('a', $now - 40 * 86400, ['files' => [$old_file]]);
    $recent_file = $this->manager->saveFile('recent', 'recent.txt', 'text/plain');
    $recent = $this->storeRun('a', $now - 86400, ['files' => [$recent_file]]);
    // Cron runs the purge once.
    \Drupal::service('cron')->run();
    $storage = \Drupal::entityTypeManager()->getStorage('ai_api_explorer_run');
    $this->assertNull($storage->load($old->id()));
    $this->assertNotNull($storage->load($recent->id()));
    // The files of the purged run go with it, from disk too.
    $file_storage = \Drupal::entityTypeManager()->getStorage('file');
    $this->assertNull($file_storage->loadUnchanged($old_file->id()));
    $this->assertFileDoesNotExist($old_file->getFileUri());
    $this->assertNotNull($file_storage->loadUnchanged($recent_file->id()));
    $this->assertFileExists($recent_file->getFileUri());

    // Lowering the count limit takes effect on cron.
    $this->storeRun('a', $now - 60);
    $this->storeRun('a', $now - 30);
    $this->config('ai_api_explorer.settings')->set('history.max_runs', 1)->save();
    $this->assertSame(2, $this->manager->purge());
    $this->assertCount(1, $this->manager->getRuns('a'));

    // Zero means no limit.
    $this->config('ai_api_explorer.settings')->set('history.max_runs', 0)->set('history.max_age', 0)->save();
    $this->storeRun('a', $now - 400 * 86400);
    $this->assertSame(0, $this->manager->purge());
  }

  /**
   * Tests that runs and their files go with the user.
   */
  public function testUserDeletion(): void {
    $run = $this->storeRun('a', \Drupal::time()->getRequestTime());
    $file = $this->manager->saveFile('data', 'out.txt', 'text/plain');
    $run->get('files')->appendItem($file);
    $run->save();
    $file = \Drupal::entityTypeManager()->getStorage('file')->loadUnchanged($file->id());
    $this->assertTrue($file->isPermanent());

    $user = \Drupal::entityTypeManager()->getStorage('user')->load(\Drupal::currentUser()->id());
    $user->delete();
    $this->assertNull(\Drupal::entityTypeManager()->getStorage('ai_api_explorer_run')->load($run->id()));
    $this->assertNull(\Drupal::entityTypeManager()->getStorage('file')->loadUnchanged($file->id()));
  }

  /**
   * Tests that a cancelled account keeps or loses its runs by method.
   */
  public function testUserCancel(): void {
    $account = \Drupal::entityTypeManager()->getStorage('user')->load(\Drupal::currentUser()->id());
    $run = $this->storeRun('a', \Drupal::time()->getRequestTime());
    $storage = \Drupal::entityTypeManager()->getStorage('ai_api_explorer_run');

    // A blocked account keeps its runs.
    foreach (['user_cancel_block', 'user_cancel_block_unpublish'] as $method) {
      \Drupal::moduleHandler()->invokeAll('user_cancel', [[], $account, $method]);
      $this->assertNotNull($storage->load($run->id()), $method);
    }
    // Reassigned content goes to the anonymous user, but private runs are
    // deleted.
    \Drupal::moduleHandler()->invokeAll('user_cancel', [[], $account, 'user_cancel_reassign']);
    $this->assertNull($storage->load($run->id()));
  }

  /**
   * Tests that each hook runs once, not also through its .module function.
   */
  public function testHooksRunOnce(): void {
    foreach (['cron', 'user_predelete', 'user_cancel', 'theme'] as $hook) {
      $count = 0;
      \Drupal::moduleHandler()->invokeAllWith($hook, function (callable $hook, string $module) use (&$count): void {
        $count += $module === 'ai_api_explorer' ? 1 : 0;
      });
      $this->assertSame(1, $count, $hook);
    }
  }

  /**
   * Tests that input files given up front stay with a failed run.
   */
  public function testFailedRunKeepsInputFiles(): void {
    $file = $this->manager->saveFile('png', 'in.png', 'image/png');
    $file->setTemporary();
    $file->save();
    $run = $this->manager->create('picker_test', ['label' => 'Failed', 'files' => [$file]]);
    $run->setStatus(ExplorerRunStatus::Error);
    $this->manager->record($run);
    $this->assertSame([$file->id()], array_map(fn ($item) => $item->id(), $run->getFiles()));
    $file = \Drupal::entityTypeManager()->getStorage('file')->loadUnchanged($file->id());
    $this->assertTrue($file->isPermanent());
  }

  /**
   * Tests recent files across explorers, newest first and of one kind.
   */
  public function testRecentFiles(): void {
    $now = \Drupal::time()->getRequestTime();
    $image = $this->manager->saveFile('png', 'a.png', 'image/png');
    $audio = $this->manager->saveFile('mp3', 'a.mp3', 'audio/mpeg');
    $newer = $this->manager->saveFile('png', 'b.png', 'image/png');
    $this->storeRun('text_to_image_generator', $now - 20, ['files' => [$image]]);
    $this->storeRun('text_to_speech_generator', $now - 10, ['files' => [$audio]]);
    $this->storeRun('image_to_image_generator', $now - 5, ['files' => [$newer]]);
    $this->storeRun('image_to_image_generator', $now - 1, ['status' => ExplorerRunStatus::Error->value]);
    $recent = $this->manager->getRecentFiles('image/');
    $this->assertSame([$newer->id(), $image->id()], array_map(fn ($item) => $item['file']->id(), $recent));

    // A run that reads a file moves it up, but the run that made it still
    // names it.
    $this->storeRun('object_detection_generator', $now, ['files' => [$image]]);
    $recent = $this->manager->getRecentFiles('image/');
    $this->assertSame([$image->id(), $newer->id()], array_map(fn ($item) => $item['file']->id(), $recent));
    $this->assertSame('text_to_image_generator', $recent[0]['run']->getExplorer());

    // Files a run hides, such as a mask, are not offered.
    $mask = $this->manager->saveFile('png', 'mask.png', 'image/png');
    $this->storeRun('image_to_image_generator', $now, [
      'files' => [$mask],
      'input' => ['hidden_fids' => [(int) $mask->id()]],
    ]);
    $this->assertNotContains($mask->id(), array_map(fn ($item) => $item['file']->id(), $this->manager->getRecentFiles('image/')));

    $this->config('ai_api_explorer.settings')->set('history.enabled', FALSE)->save();
    $this->assertSame([], $this->manager->getRecentFiles('image/'));
  }

  /**
   * Tests that runs are only loaded for their owner.
   */
  public function testLoadOwnRun(): void {
    $run = $this->storeRun('a', \Drupal::time()->getRequestTime());
    $this->assertSame($run->id(), $this->manager->loadOwnRun($run->uuid())?->id());
    $this->assertNull($this->manager->loadOwnRun($run->uuid(), 'b'));
    $this->assertTrue($run->access('delete'));
    $other = $this->setUpCurrentUser([], ['access ai prompt']);
    $this->assertNull($this->container->get('ai_api_explorer.run_manager')->loadOwnRun($run->uuid()));
    $this->assertFalse($run->access('view', $other));
    $this->assertFalse($run->access('delete', $other));
    $admin = $this->createUser(['administer ai api explorer']);
    $this->assertTrue($run->access('delete', $admin));
    $this->assertFalse($run->access('view', $admin));
  }

  /**
   * Deleting a run only deletes the owner's files stored by the explorers.
   */
  public function testDeleteKeepsOtherFiles(): void {
    $repository = $this->container->get('file.repository');
    $storage = $this->container->get('entity_type.manager')->getStorage('file');
    // Another user's public file without usage, and the user's own file
    // outside the explorer directory.
    $other = $repository->writeData('x', 'public://other.png');
    $other->setOwnerId($this->createUser()->id());
    $other->save();
    $mine = $repository->writeData('x', 'public://mine.png');
    $own = $this->manager->saveFile('png', 'out.png', 'image/png');
    $this->assertFalse($this->manager->isRunFile($other));
    $this->assertFalse($this->manager->isRunFile($mine));
    $this->assertTrue($this->manager->isRunFile($own));

    $run = $this->manager->create('picker_test', ['label' => 'Run', 'files' => [$other, $mine, $own]]);
    $this->manager->record($run);
    $this->manager->clear('picker_test');
    $this->assertNotNull($storage->loadUnchanged($other->id()));
    $this->assertFileExists($other->getFileUri());
    $this->assertNotNull($storage->loadUnchanged($mine->id()));
    $this->assertNull($storage->loadUnchanged($own->id()));
    $this->assertFileDoesNotExist($own->getFileUri());
  }

  /**
   * Tests that the age limit counts from the last change, not the start.
   *
   * A run is saved again when one of its files is taken out of it, so an old
   * run that changed since then must stay.
   */
  public function testPurgeKeepsRunsStillInUse(): void {
    $now = \Drupal::time()->getRequestTime();
    $old = $now - 40 * 86400;
    $idle = $this->storeRun('image_to_image_generator', $old);
    $kept = $this->manager->saveFile('kept', 'kept.txt', 'text/plain');
    $forgotten = $this->manager->saveFile('forgotten', 'forgotten.txt', 'text/plain');
    $active = $this->storeRun('image_to_image_generator', $old, ['files' => [$kept, $forgotten]]);

    // Taking a file out of the run saves the run again.
    $fid = (int) $forgotten->id();
    $token = $this->container->get('csrf_token')->get(ExplorerRunController::forgetTokenValue($fid));
    $response = ExplorerRunController::create($this->container)
      ->forgetFile($forgotten, Request::create('/', 'POST', ['token' => $token]));
    $this->assertSame(['removed' => TRUE], json_decode((string) $response->getContent(), TRUE));
    $storage = \Drupal::entityTypeManager()->getStorage('ai_api_explorer_run');
    $active = $storage->loadUnchanged($active->id());
    $this->assertSame([(int) $kept->id()], array_map('intval', array_column($active->get('files')->getValue(), 'target_id')));
    $this->assertSame($old, (int) $active->get('created')->value);
    $this->assertSame($now, (int) $active->get('changed')->value);

    $this->assertSame(1, $this->manager->purge());
    $this->assertNull($storage->load($idle->id()));
    $this->assertNotNull($storage->load($active->id()));
  }

  /**
   * Tests that anonymous visitors never share a stored history.
   *
   * Runs are keyed by user ID, and every anonymous visitor is user 0.
   */
  public function testAnonymousKeepsNothing(): void {
    $this->installConfig(['user']);
    Role::load(RoleInterface::ANONYMOUS_ID)->grantPermission('access ai prompt')->save();
    $this->setCurrentUser(new AnonymousUserSession());
    $manager = $this->container->get('ai_api_explorer.run_manager');
    $this->assertTrue($this->container->get('current_user')->isAnonymous());
    $this->assertFalse($manager->isEnabled());

    // Nothing is stored; the run only lives in the form state of the visit.
    $form_state = new FormState();
    $run = $manager->create('a', ['label' => 'Anonymous']);
    $manager->record($run, $form_state);
    $this->assertSame(0, $manager->countAll());
    $this->assertTrue($run->isNew());
    $this->assertCount(1, $manager->getRuns('a', $form_state));
    $this->assertSame([], $manager->getRecentFiles('image/'));

    // A stored run owned by user 0 is not visible to anonymous visitors.
    $stored = \Drupal::entityTypeManager()->getStorage('ai_api_explorer_run')->create([
      'explorer' => 'a',
      'uid' => 0,
      'status' => ExplorerRunStatus::Success->value,
    ]);
    $stored->save();
    $this->assertFalse($stored->access('view'));
    $this->assertFalse($stored->access('delete'));
    $this->assertNull($manager->loadOwnRun($stored->uuid()));

    // Clear empties the visit's list but deletes no stored user 0 run.
    $manager->clear('a', $form_state);
    $this->assertSame([], $manager->getRuns('a', $form_state));
    $this->assertNotNull(\Drupal::entityTypeManager()->getStorage('ai_api_explorer_run')->loadUnchanged($stored->id()));
  }

  /**
   * Tests that Clear without the history leaves the stored runs alone.
   */
  public function testClearWithoutHistoryKeepsStoredRuns(): void {
    $stored = $this->storeRun('a', \Drupal::time()->getRequestTime());
    $this->config('ai_api_explorer.settings')->set('history.enabled', FALSE)->save();
    $form_state = new FormState();
    $this->manager->record($this->manager->create('a', ['label' => 'Visit']), $form_state);
    $this->assertCount(1, $this->manager->getRuns('a', $form_state));

    $this->manager->clear('a', $form_state);
    $this->assertSame([], $this->manager->getRuns('a', $form_state));
    $this->assertNotNull(\Drupal::entityTypeManager()->getStorage('ai_api_explorer_run')->loadUnchanged($stored->id()));

    // With the history on, Clear deletes them.
    $this->config('ai_api_explorer.settings')->set('history.enabled', TRUE)->save();
    $this->manager->clear('a');
    $this->assertNull(\Drupal::entityTypeManager()->getStorage('ai_api_explorer_run')->loadUnchanged($stored->id()));
  }

  /**
   * Tests that only the current user's own temporary upload is loaded.
   *
   * An import deletes the file it read, so a file ID posted with the form
   * must not reach a file of someone else, or a permanent file.
   */
  public function testLoadOwnUpload(): void {
    $me = (int) $this->container->get('current_user')->id();
    $other = (int) $this->createUser()->id();
    $imports = $this->manager->getDirectory() . '/imports';
    $file = function (int $uid, bool $temporary, ?string $directory = NULL) use ($imports): int {
      $entity = File::create([
        'uri' => ($directory ?? $imports) . '/' . $this->randomMachineName() . '.tar.gz',
        'uid' => $uid,
      ]);
      $temporary ? $entity->setTemporary() : $entity->setPermanent();
      $entity->save();
      return (int) $entity->id();
    };

    $own = $file($me, TRUE);
    $this->assertSame($own, (int) $this->manager->loadOwnUpload($own)?->id(), 'Own temporary upload.');
    $this->assertNull($this->manager->loadOwnUpload($file($me, FALSE)), 'Own permanent file.');
    $this->assertNull($this->manager->loadOwnUpload($file($other, TRUE)), 'Temporary file of another user.');
    $this->assertNull($this->manager->loadOwnUpload($file($other, FALSE)), 'Permanent file of another user.');
    $this->assertNull($this->manager->loadOwnUpload(0), 'No file.');
    $this->assertNull($this->manager->loadOwnUpload(987654), 'A file that does not exist.');

    // The user's other temporary files are not imports.
    $this->assertNull($this->manager->loadOwnUpload($file($me, TRUE, $this->manager->getDirectory() . '/2026-11')), 'Own run file.');
    $this->assertNull($this->manager->loadOwnUpload($file($me, TRUE, $this->manager->getDirectory() . '/uploads')), 'Own upload in the input picker.');
    $this->assertNull($this->manager->loadOwnUpload($file($me, TRUE, 'temporary:/')), 'Own temporary file elsewhere.');
    $this->assertNull($this->manager->loadOwnUpload($file($me, TRUE, $imports . '/nested')), 'Own file below the import folder.');
    $this->assertNull($this->manager->loadOwnUpload($file($me, TRUE, $imports . '/../2026-11')), 'Own file outside the import folder by a relative path.');
  }

}
