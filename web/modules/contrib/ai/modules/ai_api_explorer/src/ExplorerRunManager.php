<?php

declare(strict_types=1);

namespace Drupal\ai_api_explorer;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileExists;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\File\FileUrlGeneratorInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StreamWrapper\StreamWrapperManager;
use Drupal\Core\StreamWrapper\StreamWrapperManagerInterface;
use Drupal\ai_api_explorer\Entity\ExplorerRunInterface;
use Drupal\ai_api_explorer\Entity\ExplorerRunStatus;
use Drupal\file\FileInterface;
use Drupal\file\FileRepositoryInterface;

/**
 * Keeps explorer runs for the user who made them.
 *
 * With history on, runs are stored as ai_api_explorer_run entities. With
 * history off, the same unsaved entities live in the form state, so an
 * explorer shows the runs of the current page visit and keeps nothing.
 */
class ExplorerRunManager {

  /**
   * The form state key of runs kept while history is off.
   */
  public const FORM_STATE_KEY = 'ai_api_explorer_runs';

  /**
   * The most runs kept in the form state while history is off.
   */
  public const FORM_STATE_LIMIT = 20;

  /**
   * How many runs one cron run deletes at most.
   */
  protected const PURGE_BATCH = 200;

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected ConfigFactoryInterface $configFactory,
    protected AccountInterface $currentUser,
    protected FileSystemInterface $fileSystem,
    protected FileRepositoryInterface $fileRepository,
    protected FileUrlGeneratorInterface $fileUrlGenerator,
    protected StreamWrapperManagerInterface $streamWrapperManager,
    protected TimeInterface $time,
  ) {
  }

  /**
   * Whether runs of the current user are kept after the page is left.
   *
   * Runs belong to a user ID, and every anonymous visitor is user 0, so
   * nothing is stored for them even with the history on.
   */
  public function isEnabled(): bool {
    return $this->currentUser->isAuthenticated()
      && (bool) $this->configFactory->get('ai_api_explorer.settings')->get('history.enabled');
  }

  /**
   * Creates a new run owned by the current user. It is not saved.
   *
   * @param string $explorer
   *   The explorer plugin ID.
   * @param array $values
   *   Field values, such as label, provider, model and input.
   *
   * @return \Drupal\ai_api_explorer\Entity\ExplorerRunInterface
   *   The run.
   */
  public function create(string $explorer, array $values = []): ExplorerRunInterface {
    $run = $this->storage()->create(['explorer' => $explorer] + $values + [
      'uid' => $this->currentUser->id(),
      'status' => ExplorerRunStatus::Running->value,
      'created' => $this->time->getRequestTime(),
    ]);
    assert($run instanceof ExplorerRunInterface);
    return $run;
  }

  /**
   * Keeps a finished run: saved with history on, in the form state if off.
   *
   * @param \Drupal\ai_api_explorer\Entity\ExplorerRunInterface $run
   *   The run.
   * @param \Drupal\Core\Form\FormStateInterface|null $form_state
   *   The form state of the explorer, to keep runs while history is off.
   */
  public function record(ExplorerRunInterface $run, ?FormStateInterface $form_state = NULL): void {
    if ($this->isEnabled()) {
      $run->save();
      $this->enforceLimit((int) $run->getOwnerId(), $run->getExplorer());
      return;
    }
    if ($form_state) {
      $runs = $form_state->get(self::FORM_STATE_KEY) ?? [];
      array_unshift($runs, $run);
      $form_state->set(self::FORM_STATE_KEY, array_slice($runs, 0, self::FORM_STATE_LIMIT));
    }
  }

  /**
   * Returns the current user's runs of an explorer, newest first.
   *
   * @param string $explorer
   *   The explorer plugin ID.
   * @param \Drupal\Core\Form\FormStateInterface|null $form_state
   *   The form state, for runs kept while history is off.
   * @param int $limit
   *   The most runs to return.
   * @param string $sort
   *   Either "created", or "changed" for runs that go on, such as chats.
   *
   * @return \Drupal\ai_api_explorer\Entity\ExplorerRunInterface[]
   *   The runs.
   */
  public function getRuns(string $explorer, ?FormStateInterface $form_state = NULL, int $limit = 20, string $sort = 'created'): array {
    if (!$this->isEnabled()) {
      $runs = $form_state ? ($form_state->get(self::FORM_STATE_KEY) ?? []) : [];
      return array_slice(array_values(array_filter($runs, fn ($run) => $run instanceof ExplorerRunInterface && $run->getExplorer() === $explorer)), 0, $limit);
    }
    $ids = $this->storage()->getQuery()
      ->accessCheck(FALSE)
      ->condition('uid', $this->currentUser->id())
      ->condition('explorer', $explorer)
      ->sort($sort === 'changed' ? 'changed' : 'created', 'DESC')
      ->sort('id', 'DESC')
      ->range(0, $limit)
      ->execute();
    return array_values($this->storage()->loadMultiple($ids));
  }

  /**
   * Returns the current user's recent files of a kind, from every explorer.
   *
   * @param string|string[] $mime_prefix
   *   The start of the MIME type, such as "image/" or "audio/", or a list
   *   of them.
   * @param int $limit
   *   The most files to return.
   *
   * @return array
   *   Arrays with the file and the run it came from, newest first.
   */
  public function getRecentFiles(string|array $mime_prefix, int $limit = 12): array {
    if (!$this->isEnabled()) {
      return [];
    }
    $ids = $this->storage()->getQuery()
      ->accessCheck(FALSE)
      ->condition('uid', $this->currentUser->id())
      ->condition('status', ExplorerRunStatus::Success->value)
      ->exists('files')
      ->sort('created', 'DESC')
      ->range(0, 50)
      ->execute();
    $prefixes = (array) $mime_prefix;
    $recent = [];
    foreach ($this->storage()->loadMultiple($ids) as $run) {
      assert($run instanceof ExplorerRunInterface);
      // Runs list files they keep but that are no input of their own, such
      // as a mask, under hidden_fids.
      $hidden = array_map('intval', (array) ($run->getInput()['hidden_fids'] ?? []));
      foreach ($run->getFiles() as $file) {
        $mime = (string) $file->getMimeType();
        $kind = array_filter($prefixes, fn (string $prefix) => str_starts_with($mime, $prefix));
        if (!$kind || in_array((int) $file->id(), $hidden, TRUE)) {
          continue;
        }
        // Runs come newest first. A file keeps the place of its newest use
        // but names the oldest run: the one that made or uploaded it, not
        // the last one that read it.
        $recent[$file->id()] ??= ['file' => $file];
        $recent[$file->id()]['run'] = $run;
      }
    }
    return array_slice(array_values($recent), 0, $limit);
  }

  /**
   * Loads one of the current user's runs by UUID.
   *
   * @param string $uuid
   *   The run UUID.
   * @param string|null $explorer
   *   Only return the run when it belongs to this explorer.
   *
   * @return \Drupal\ai_api_explorer\Entity\ExplorerRunInterface|null
   *   The run, or NULL when it does not exist or is not the user's.
   */
  public function loadOwnRun(string $uuid, ?string $explorer = NULL): ?ExplorerRunInterface {
    if ($uuid === '') {
      return NULL;
    }
    $runs = $this->storage()->loadByProperties(['uuid' => $uuid]);
    $run = reset($runs);
    if (!$run instanceof ExplorerRunInterface || !$run->access('view', $this->currentUser)) {
      return NULL;
    }
    if ($explorer !== NULL && $run->getExplorer() !== $explorer) {
      return NULL;
    }
    return $run;
  }

  /**
   * Deletes the current user's runs of an explorer.
   *
   * @param string $explorer
   *   The explorer plugin ID.
   * @param \Drupal\Core\Form\FormStateInterface|null $form_state
   *   The form state, for runs kept while history is off.
   */
  public function clear(string $explorer, ?FormStateInterface $form_state = NULL): void {
    if ($form_state) {
      $form_state->set(self::FORM_STATE_KEY, []);
    }
    // Clear removes what the list shows. Without the history, or for an
    // anonymous visitor, that is only the runs of this visit; stored runs
    // are left alone.
    if (!$this->isEnabled()) {
      return;
    }
    $ids = $this->storage()->getQuery()
      ->accessCheck(FALSE)
      ->condition('uid', $this->currentUser->id())
      ->condition('explorer', $explorer)
      ->execute();
    $this->deleteIds($ids);
  }

  /**
   * Saves data as a file for an explorer run.
   *
   * The file starts temporary. A saved run that references it makes it
   * permanent through file usage; otherwise cron removes it.
   *
   * @param string $data
   *   The file contents.
   * @param string $filename
   *   The file name, with the extension that matches the contents.
   * @param string|null $mime_type
   *   The MIME type, when it is known better than the extension tells.
   *
   * @return \Drupal\file\FileInterface
   *   The file entity.
   */
  public function saveFile(string $data, string $filename, ?string $mime_type = NULL): FileInterface {
    $directory = $this->getDirectory() . '/' . date('Y-m', $this->time->getRequestTime());
    $this->fileSystem->prepareDirectory($directory, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS);
    $name = basename($filename) ?: 'file';
    $file = $this->fileRepository->writeData($data, $directory . '/' . $name, FileExists::Rename);
    $file->setTemporary();
    if ($mime_type) {
      $file->setMimeType($mime_type);
    }
    $file->setOwnerId((int) $this->currentUser->id());
    $file->save();
    return $file;
  }

  /**
   * Loads a file the current user has just uploaded.
   *
   * An import reads the file and then deletes it, so it must be the user's
   * own upload. A managed file field accepts the ID of any permanent file
   * the user may download, such as a public image of someone else, so the
   * ID alone proves nothing. Only a temporary file owned by the current user
   * is returned. Core already refuses another user's temporary file, and an
   * anonymous user's one without its token.
   *
   * The file must also be in the import folder, so the user's other
   * temporary files, such as run files, are refused.
   *
   * @param int $fid
   *   The file ID.
   *
   * @return \Drupal\file\FileInterface|null
   *   The file, or NULL when it is not this user's temporary upload in the
   *   import folder.
   */
  public function loadOwnUpload(int $fid): ?FileInterface {
    $file = $fid !== 0 ? $this->entityTypeManager->getStorage('file')->load($fid) : NULL;
    if (!$file instanceof FileInterface || !$file->isTemporary()) {
      return NULL;
    }
    if ((int) $file->getOwnerId() !== (int) $this->currentUser->id()) {
      return NULL;
    }
    // Only a file directly in the import folder.
    $prefix = $this->getImportDirectory() . '/';
    $uri = (string) $file->getFileUri();
    if (!str_starts_with($uri, $prefix)) {
      return NULL;
    }
    $name = substr($uri, strlen($prefix));
    return $name !== '' && !str_contains($name, '/') && !str_contains($name, '\\') ? $file : NULL;
  }

  /**
   * Returns the local path of a file.
   *
   * Code that hands a file to a library which cannot open a stream wrapper,
   * such as the tar archiver, needs the real path.
   *
   * @param \Drupal\file\FileInterface $file
   *   The file.
   *
   * @return string|null
   *   The path, or NULL when the file is not on a local file system.
   */
  public function filePath(FileInterface $file): ?string {
    $path = $this->fileSystem->realpath($file->getFileUri());
    return is_string($path) && $path !== '' ? $path : NULL;
  }

  /**
   * Returns a path to write a temporary file to.
   *
   * The file is not created, so a library that refuses to write over one
   * can use the path.
   *
   * @param string $prefix
   *   The start of the file name.
   *
   * @return string|null
   *   The path, or NULL when no temporary file could be named.
   */
  public function temporaryPath(string $prefix): ?string {
    $uri = $this->fileSystem->tempnam('temporary://', $prefix);
    $path = is_string($uri) ? $this->fileSystem->realpath($uri) : FALSE;
    if (!is_string($path) || $path === '') {
      return NULL;
    }
    @unlink($path);
    return $path;
  }

  /**
   * Returns the URL of a run file for the browser.
   *
   * @param \Drupal\file\FileInterface $file
   *   The file.
   *
   * @return string
   *   The URL.
   */
  public function fileUrl(FileInterface $file): string {
    return $this->fileUrlGenerator->generateString($file->getFileUri());
  }

  /**
   * Returns where run files are stored.
   *
   * @return string
   *   A stream wrapper URI: private when it is set up, temporary otherwise.
   *   Both are served only through hook_file_download(), so a run's files
   *   stay private to its owner.
   */
  public function getDirectory(): string {
    return ($this->usesPrivateFiles() ? 'private' : 'temporary') . '://ai_api_explorer';
  }

  /**
   * Returns the folder an imported archive is uploaded to.
   *
   * @return string
   *   A stream wrapper URI.
   */
  public function getImportDirectory(): string {
    return $this->getDirectory() . '/imports';
  }

  /**
   * Whether run files are stored in the private file system.
   */
  public function usesPrivateFiles(): bool {
    return $this->streamWrapperManager->isValidScheme('private');
  }

  /**
   * Whether a file was stored by the explorers.
   *
   * Only these files are deleted with their runs. A run can also reference
   * a media item's file, which belongs to the media item.
   *
   * @param \Drupal\file\FileInterface $file
   *   The file.
   *
   * @return bool
   *   TRUE for a file in the explorer directory, in either scheme.
   */
  public function isRunFile(FileInterface $file): bool {
    $uri = (string) $file->getFileUri();
    return in_array(StreamWrapperManager::getScheme($uri), ['private', 'temporary'], TRUE)
      && str_starts_with((string) StreamWrapperManager::getTarget($uri), 'ai_api_explorer/');
  }

  /**
   * Deletes runs past the configured age and count limits.
   *
   * The age counts from the last change, not from when the run was created.
   * A run that is saved again, for example when one of its files is taken
   * out of it, counts from that change.
   *
   * @return int
   *   The number of deleted runs.
   */
  public function purge(): int {
    $settings = $this->configFactory->get('ai_api_explorer.settings');
    $deleted = 0;
    $max_age = (int) $settings->get('history.max_age');
    if ($max_age > 0) {
      $ids = $this->storage()->getQuery()
        ->accessCheck(FALSE)
        ->condition('changed', $this->time->getRequestTime() - $max_age * 86400, '<')
        ->range(0, self::PURGE_BATCH)
        ->execute();
      $deleted += $this->deleteIds($ids);
    }
    if ((int) $settings->get('history.max_runs') > 0) {
      $groups = $this->storage()->getAggregateQuery()
        ->accessCheck(FALSE)
        ->groupBy('uid')
        ->groupBy('explorer')
        ->aggregate('id', 'COUNT')
        ->conditionAggregate('id', 'COUNT', (int) $settings->get('history.max_runs'), '>')
        ->execute();
      foreach ($groups as $group) {
        $deleted += $this->enforceLimit((int) $group['uid'], (string) $group['explorer']);
      }
    }
    return $deleted;
  }

  /**
   * Deletes the least recently changed runs past the count limit.
   *
   * Like the age, this counts from the last change: a chat that goes on
   * stays.
   *
   * @param int $uid
   *   The user ID.
   * @param string $explorer
   *   The explorer plugin ID.
   *
   * @return int
   *   The number of deleted runs.
   */
  public function enforceLimit(int $uid, string $explorer): int {
    $max_runs = (int) $this->configFactory->get('ai_api_explorer.settings')->get('history.max_runs');
    if ($max_runs <= 0) {
      return 0;
    }
    $ids = $this->storage()->getQuery()
      ->accessCheck(FALSE)
      ->condition('uid', $uid)
      ->condition('explorer', $explorer)
      ->sort('changed', 'DESC')
      ->sort('id', 'DESC')
      ->range($max_runs, self::PURGE_BATCH)
      ->execute();
    return $this->deleteIds($ids);
  }

  /**
   * Deletes every run of a user.
   *
   * @param int $uid
   *   The user ID.
   *
   * @return int
   *   The number of deleted runs.
   */
  public function deleteForUser(int $uid): int {
    $ids = $this->storage()->getQuery()
      ->accessCheck(FALSE)
      ->condition('uid', $uid)
      ->execute();
    return $this->deleteIds($ids);
  }

  /**
   * Deletes every stored run, in chunks.
   *
   * @return int
   *   The number of deleted runs.
   */
  public function deleteAll(): int {
    $deleted = 0;
    do {
      $ids = $this->storage()->getQuery()
        ->accessCheck(FALSE)
        ->range(0, self::PURGE_BATCH)
        ->execute();
      $deleted += $this->deleteIds($ids);
    } while ($ids);
    return $deleted;
  }

  /**
   * Counts the stored runs of every user.
   */
  public function countAll(): int {
    return (int) $this->storage()->getQuery()->accessCheck(FALSE)->count()->execute();
  }

  /**
   * Deletes runs by ID.
   *
   * @param array $ids
   *   The run IDs.
   *
   * @return int
   *   The number of deleted runs.
   */
  protected function deleteIds(array $ids): int {
    if (!$ids) {
      return 0;
    }
    $runs = $this->storage()->loadMultiple($ids);
    $this->storage()->delete($runs);
    return count($runs);
  }

  /**
   * Returns the file storage, for explorers that load uploaded files.
   *
   * @return \Drupal\Core\Entity\EntityStorageInterface
   *   The storage.
   */
  public function fileStorage(): EntityStorageInterface {
    return $this->entityTypeManager->getStorage('file');
  }

  /**
   * Returns the run storage.
   */
  protected function storage(): EntityStorageInterface {
    return $this->entityTypeManager->getStorage('ai_api_explorer_run');
  }

}
