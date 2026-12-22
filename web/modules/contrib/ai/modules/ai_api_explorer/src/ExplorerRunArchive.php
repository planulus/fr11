<?php

declare(strict_types=1);

namespace Drupal\ai_api_explorer;

use Drupal\Core\Archiver\ArchiveTar;
use Drupal\Core\StringTranslation\ByteSizeMarkup;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Builds and reads the .tar.gz archives that hold a run and its files.
 *
 * The archive holds run.json, in the layout ExplorerRunExport describes, and
 * the files of the run under files/input/ and files/output/. Each file in
 * run.json is named by its path in the archive instead of its file ID, so
 * the archive opens on any site. A response too large for run.json is in
 * files/output/response.json instead.
 *
 * Nothing is ever written to disk while reading. Entries are listed, checked
 * and then pulled into a string one at a time, so a crafted archive cannot
 * place a file anywhere. Only plain files, each under a name of its own, are
 * accepted, so the file that is read is always the one that was checked.
 * Archive_Tar refuses a path that climbs out of the tree on its own, and
 * Drupal's ArchiveTar turns that refusal into an exception, which every call
 * here catches.
 */
final class ExplorerRunArchive {

  /**
   * The extension of an exported archive, without the dot.
   */
  public const EXTENSION = 'tar.gz';

  /**
   * The name of the run inside the archive.
   */
  public const RUN_FILE = 'run.json';

  /**
   * The folder that holds the files sent to the provider.
   */
  public const INPUT_DIRECTORY = 'files/input/';

  /**
   * The folder that holds the files the provider returned.
   */
  public const OUTPUT_DIRECTORY = 'files/output/';

  /**
   * Where the response goes when it is too large for run.json.
   *
   * The output files are named after their place in the run, such as
   * 0-image.png, so this name cannot be taken by one of them.
   */
  public const RESPONSE_FILE = self::OUTPUT_DIRECTORY . 'response.json';

  /**
   * The largest archive an import reads, in bytes.
   */
  public const MAX_BYTES = 33554432;

  /**
   * The most an archive may hold unpacked, in bytes.
   *
   * Checked against the sizes the archive declares before anything is read,
   * so an archive that unpacks to far more than it weighs is refused.
   */
  public const MAX_TOTAL_BYTES = 134217728;

  /**
   * The largest run.json an import reads, in bytes.
   *
   * It is decoded in memory, where it takes many times its own size, and a
   * megabyte of zeros packs to about a kilobyte. The input and settings of a
   * run stay far below this. The response can be larger, such as the full
   * vectors of an Embeddings run, so write() puts it in RESPONSE_FILE when it
   * would not fit.
   */
  public const MAX_RUN_BYTES = 1048576;

  /**
   * The longest file name an archive may hold, in bytes.
   *
   * A name over 100 bytes has a header of its own that holds the name as
   * data, which Archive_Tar reads into memory.
   */
  private const MAX_NAME_BYTES = 1024;

  /**
   * The most entries an archive may hold.
   */
  public const MAX_ENTRIES = 64;

  /**
   * Use self::open() to read an archive.
   *
   * @param \Drupal\Core\Archiver\ArchiveTar $archive
   *   The archive being read.
   * @param array $entries
   *   The entry sizes, keyed by path.
   * @param array $run
   *   The input and settings read from run.json.
   */
  private function __construct(
    private readonly ArchiveTar $archive,
    private readonly array $entries,
    private readonly array $run,
  ) {
  }

  /**
   * Writes an archive.
   *
   * @param string $destination
   *   The path to write to.
   * @param array $run
   *   What run.json holds.
   * @param array $files
   *   The contents of the files, keyed by their path in the archive.
   *
   * @throws \Drupal\ai_api_explorer\ExplorerRunArchiveTooLargeException
   *   When an import would refuse the archive.
   * @throws \RuntimeException
   *   When the archive cannot be written.
   */
  public static function write(string $destination, array $run, array $files): void {
    $json = self::encodeJson($run);
    // An import refuses a run.json over MAX_RUN_BYTES. When the response is
    // what makes it too large, as the full vectors of an Embeddings run do,
    // the response goes in a file of its own, which an import never reads.
    // An import never reads the response, so it is dropped when too large.
    if (strlen($json) > self::MAX_RUN_BYTES && array_key_exists('response', $run)) {
      $response = self::encodeJson($run['response']);
      if (strlen($response) <= self::MAX_BYTES) {
        $files = [self::RESPONSE_FILE => $response] + $files;
      }
      unset($run['response']);
      $json = self::encodeJson($run);
    }
    if (strlen($json) > self::MAX_RUN_BYTES) {
      throw new ExplorerRunArchiveTooLargeException((string) new TranslatableMarkup('The run cannot be exported: its input and settings take more than @max.', [
        '@max' => ByteSizeMarkup::create(self::MAX_RUN_BYTES),
      ]));
    }
    // Refuse what open() would refuse, so every export can be imported.
    if (count($files) + 1 > self::MAX_ENTRIES) {
      throw new ExplorerRunArchiveTooLargeException((string) new TranslatableMarkup('The run cannot be exported: it has more than @count files, and an import reads no more.', [
        '@count' => self::MAX_ENTRIES - 1,
      ]));
    }
    $total = strlen($json);
    foreach ($files as $path => $contents) {
      if (strlen($contents) > self::MAX_BYTES) {
        throw self::fileTooLarge(basename((string) $path));
      }
      $total += strlen($contents);
    }
    if ($total > self::MAX_TOTAL_BYTES) {
      throw new ExplorerRunArchiveTooLargeException((string) new TranslatableMarkup('The run cannot be exported: its files take @size together, and an import reads at most @max.', [
        '@size' => ByteSizeMarkup::create($total),
        '@max' => ByteSizeMarkup::create(self::MAX_TOTAL_BYTES),
      ]));
    }
    try {
      $archive = new ArchiveTar($destination, 'gz');
      $archive->addString(self::RUN_FILE, $json);
      foreach ($files as $path => $contents) {
        $archive->addString($path, $contents);
      }
    }
    catch (\Throwable $exception) {
      throw new \RuntimeException($exception->getMessage(), 0, $exception);
    }
    // Incompressible files can pass the limit together.
    clearstatcache(TRUE, $destination);
    $size = @filesize($destination);
    if ($size === FALSE || $size > self::MAX_BYTES) {
      @unlink($destination);
      throw new ExplorerRunArchiveTooLargeException((string) new TranslatableMarkup('The run cannot be exported: the archive would be @size, and an import reads at most @max.', [
        '@size' => ByteSizeMarkup::create((int) $size),
        '@max' => ByteSizeMarkup::create(self::MAX_BYTES),
      ]));
    }
  }

  /**
   * Builds the exception for a file too large to export.
   *
   * @param string $name
   *   The name of the file.
   *
   * @return \Drupal\ai_api_explorer\ExplorerRunArchiveTooLargeException
   *   The exception.
   */
  public static function fileTooLarge(string $name): ExplorerRunArchiveTooLargeException {
    return new ExplorerRunArchiveTooLargeException((string) new TranslatableMarkup('The run cannot be exported: @file is larger than @max, the largest file an import reads.', [
      '@file' => $name,
      '@max' => ByteSizeMarkup::create(self::MAX_BYTES),
    ]));
  }

  /**
   * Encodes JSON as it is written into an archive.
   *
   * @param mixed $data
   *   What run.json holds, or the response.
   *
   * @return string
   *   The JSON.
   */
  private static function encodeJson(mixed $data): string {
    return (string) json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
  }

  /**
   * Opens an archive, checking that it belongs to this explorer.
   *
   * @param string $path
   *   The archive to read.
   * @param string $format
   *   The format name this explorer expects, from ExplorerRunExport::format().
   *
   * @return self
   *   The archive, ready to read files from.
   *
   * @throws \InvalidArgumentException
   *   When the archive is too large, holds an entry that is not allowed, or
   *   its run.json cannot be used.
   */
  public static function open(string $path, string $format): self {
    $size = @filesize($path);
    if ($size === FALSE || $size > self::MAX_BYTES) {
      throw new \InvalidArgumentException((string) new TranslatableMarkup('The archive is larger than @size.', [
        '@size' => ByteSizeMarkup::create(self::MAX_BYTES),
      ]));
    }
    self::checkStream($path);
    $archive = new ArchiveTar($path, 'gz');
    try {
      $listed = $archive->listContent();
    }
    catch (\Throwable $exception) {
      // The message from Archive_Tar names internals and is not translated,
      // so it is not shown. It says the same thing for a damaged archive and
      // for a crafted one, which is what the person importing needs to know.
      throw new \InvalidArgumentException((string) new TranslatableMarkup('The archive cannot be read. It is damaged, or it is not a .tar.gz file made with Export.'), 0, $exception);
    }
    if (!is_array($listed) || $listed === []) {
      throw new \InvalidArgumentException((string) new TranslatableMarkup('The archive is empty or is not a .tar.gz file.'));
    }
    $entries = self::checkEntries($listed);
    if (!isset($entries[self::RUN_FILE])) {
      throw new \InvalidArgumentException((string) new TranslatableMarkup('The archive has no @file. Use a file made with Export.', [
        '@file' => self::RUN_FILE,
      ]));
    }
    try {
      $json = $archive->extractInString(self::RUN_FILE);
    }
    catch (\Throwable $exception) {
      // The message from Archive_Tar names internals and is not translated,
      // so it is not shown. It says the same thing for a damaged archive and
      // for a crafted one, which is what the person importing needs to know.
      throw new \InvalidArgumentException((string) new TranslatableMarkup('The archive cannot be read. It is damaged, or it is not a .tar.gz file made with Export.'), 0, $exception);
    }
    return new self($archive, $entries, ExplorerRunExport::read((string) $json, $format));
  }

  /**
   * Walks the tar headers and stops at the first limit they pass.
   *
   * ArchiveTar::listContent() keeps every entry in memory and inflates every
   * byte the headers declare before it returns, so checkEntries() alone
   * would see the count and the sizes only once that work is done. A few
   * megabytes of gzip can hold over a million empty entries, enough to use
   * up the memory limit, or declare gigabytes of zeros. This reads one
   * header at a time and skips the data in small chunks, so neither memory
   * nor time grows past the limits. It reads on past empty blocks and
   * refuses the entries that the listing skips, so it sees every entry that
   * Archive_Tar can read. Damage is left to listContent() to report.
   *
   * Where Archive_Tar reads the blocks in another way than as one header
   * followed by its data, the archive is refused, so the walk and
   * Archive_Tar always see the same entries. Archive_Tar skips a header
   * whose name it reads as empty but not the data that header declares, and
   * it reads the block after a long name as a header whatever it holds.
   *
   * @param string $path
   *   The archive to read.
   *
   * @throws \InvalidArgumentException
   *   When the archive holds too many entries, declares too much data, holds
   *   an entry that is not a plain file, or is not laid out the way
   *   Archive_Tar reads it.
   */
  private static function checkStream(string $path): void {
    $stream = @gzopen($path, 'rb');
    if ($stream === FALSE) {
      throw new \InvalidArgumentException((string) new TranslatableMarkup('The archive cannot be read. It is damaged, or it is not a .tar.gz file made with Export.'));
    }
    try {
      $headers = 0;
      $total = 0;
      $walked = 0;
      // Whether the block just read follows a long name.
      $after_long_name = FALSE;
      $not_laid_out = new \InvalidArgumentException((string) new TranslatableMarkup('The archive cannot be read. It is damaged, or it is not a .tar.gz file made with Export.'));
      $too_large = new \InvalidArgumentException((string) new TranslatableMarkup('The archive unpacks to more than @size.', [
        '@size' => ByteSizeMarkup::create(self::MAX_TOTAL_BYTES),
      ]));
      while (strlen($header = (string) gzread($stream, 512)) === 512) {
        // Empty blocks end an archive, but Archive_Tar reads past them and
        // lists what follows, so the walk goes on as well. The blocks are
        // counted, or an archive of nothing else would be read without end.
        $walked += 512;
        if ($walked > self::MAX_TOTAL_BYTES + 1048576) {
          throw $too_large;
        }
        if (trim($header, "\0") === '') {
          // Archive_Tar takes the block after a long name as the header of
          // the file it names, even when that block is empty.
          if ($after_long_name) {
            throw $not_laid_out;
          }
          continue;
        }
        // Archive_Tar reads the name up to its first NUL byte, puts the
        // prefix of a ustar header in front, and skips a header whose name
        // comes out empty without skipping its data.
        $name = strstr(substr($header, 0, 100) . "\0", "\0", TRUE);
        $prefix = strstr(substr($header, 345, 131) . "\0", "\0", TRUE);
        if ($name === '' && $prefix === '') {
          throw new \InvalidArgumentException((string) new TranslatableMarkup('The archive holds an entry without a name.'));
        }
        // A long name has a header of its own, which listContent() folds
        // into the entry it names, so twice the entries may be seen.
        if (++$headers > 2 * self::MAX_ENTRIES) {
          throw new \InvalidArgumentException((string) new TranslatableMarkup('The archive holds more than @count files.', [
            '@count' => self::MAX_ENTRIES,
          ]));
        }
        $field = trim(substr($header, 124, 12), " \0");
        // A size that is not octal, such as the base-256 form used past
        // 8 GB, is more than any entry may hold.
        $size = preg_match('/^[0-7]*$/', $field) === 1 ? (int) octdec($field ?: '0') : PHP_INT_MAX;
        $total += min($size, self::MAX_TOTAL_BYTES + 1);
        if ($size > self::MAX_BYTES || $total > self::MAX_TOTAL_BYTES) {
          throw $too_large;
        }
        // Archive_Tar leaves pax headers out of its listing but returns one
        // by its name when a file is read, so checkEntries() never sees
        // them. They are refused here, with every other entry that is not a
        // plain file or the long name of one.
        $type = rtrim($header[156], "\0");
        // A long name names the file of the next header, never another
        // long name.
        if ($after_long_name && $type === 'L') {
          throw $not_laid_out;
        }
        $after_long_name = $type === 'L';
        if (!in_array($type, ['', '0', 'L'], TRUE) || ($type === 'L' && $size > self::MAX_NAME_BYTES)) {
          throw new \InvalidArgumentException((string) new TranslatableMarkup('The archive holds "@name", which is not a plain file.', [
            '@name' => rtrim(substr($header, 0, 100), "\0"),
          ]));
        }
        for ($left = (int) ceil($size / 512) * 512; $left > 0; $left -= strlen($chunk)) {
          $chunk = (string) gzread($stream, min($left, 65536));
          if ($chunk === '') {
            return;
          }
          $walked += strlen($chunk);
        }
      }
    }
    finally {
      gzclose($stream);
    }
  }

  /**
   * Checks every entry and returns the sizes of the ones that may be read.
   *
   * Only run.json and regular files under files/ are kept. A link, a folder
   * or anything else is refused, as is a path that is absolute or steps up,
   * a name that is there twice, and a run.json over its own limit.
   *
   * @param array $listed
   *   What ArchiveTar::listContent() returned.
   *
   * @return array
   *   The entry sizes, keyed by path.
   *
   * @throws \InvalidArgumentException
   *   When an entry is not allowed.
   */
  private static function checkEntries(array $listed): array {
    if (count($listed) > self::MAX_ENTRIES) {
      throw new \InvalidArgumentException((string) new TranslatableMarkup('The archive holds more than @count files.', [
        '@count' => self::MAX_ENTRIES,
      ]));
    }
    $entries = [];
    $total = 0;
    foreach ($listed as $entry) {
      $name = (string) ($entry['filename'] ?? '');
      // Archive_Tar reports a regular file as "0", and as an empty string
      // for an archive written without a type. Everything else is a link, a
      // folder or a device, and none of those belong in an export.
      $type = (string) ($entry['typeflag'] ?? '');
      if ($type !== '' && $type !== '0') {
        throw new \InvalidArgumentException((string) new TranslatableMarkup('The archive holds "@name", which is not a plain file.', [
          '@name' => $name,
        ]));
      }
      if ($name === '' || str_starts_with($name, '/') || str_starts_with($name, '\\') || preg_match('#(^|/)\.\.(/|$)#', $name) === 1) {
        throw new \InvalidArgumentException((string) new TranslatableMarkup('The archive holds "@name", which is not a path inside the archive.', [
          '@name' => $name,
        ]));
      }
      if ($name !== self::RUN_FILE && !str_starts_with($name, self::INPUT_DIRECTORY) && !str_starts_with($name, self::OUTPUT_DIRECTORY)) {
        throw new \InvalidArgumentException((string) new TranslatableMarkup('The archive holds "@name", which is not @run or a file under files/.', [
          '@name' => $name,
          '@run' => self::RUN_FILE,
        ]));
      }
      if (isset($entries[$name])) {
        throw new \InvalidArgumentException((string) new TranslatableMarkup('The archive holds "@name" more than once.', [
          '@name' => $name,
        ]));
      }
      $size = (int) ($entry['size'] ?? 0);
      if ($name === self::RUN_FILE && $size > self::MAX_RUN_BYTES) {
        throw new \InvalidArgumentException((string) new TranslatableMarkup('The @file in the archive is larger than @size.', [
          '@file' => self::RUN_FILE,
          '@size' => ByteSizeMarkup::create(self::MAX_RUN_BYTES),
        ]));
      }
      $total += $size;
      if ($size < 0 || $size > self::MAX_BYTES || $total > self::MAX_TOTAL_BYTES) {
        throw new \InvalidArgumentException((string) new TranslatableMarkup('The archive unpacks to more than @size.', [
          '@size' => ByteSizeMarkup::create(self::MAX_TOTAL_BYTES),
        ]));
      }
      $entries[$name] = $size;
    }
    return $entries;
  }

  /**
   * Returns the input of the run.
   *
   * @return array
   *   The input.
   */
  public function getInput(): array {
    return $this->run['input'];
  }

  /**
   * Returns the settings of the run.
   *
   * @return array
   *   The settings, which may be empty.
   */
  public function getSettings(): array {
    return $this->run['settings'];
  }

  /**
   * Returns whether the archive holds a file.
   *
   * @param string $path
   *   The path in the archive.
   *
   * @return bool
   *   TRUE when the file is there and may be read.
   */
  public function has(string $path): bool {
    return $path !== self::RUN_FILE && isset($this->entries[$path]);
  }

  /**
   * Reads one file out of the archive.
   *
   * @param string $path
   *   The path in the archive, which self::has() accepted.
   *
   * @return string
   *   The contents of the file.
   *
   * @throws \InvalidArgumentException
   *   When the file is not in the archive or cannot be read.
   */
  public function read(string $path): string {
    if (!$this->has($path)) {
      throw new \InvalidArgumentException((string) new TranslatableMarkup('The archive has no "@name".', ['@name' => $path]));
    }
    try {
      $contents = $this->archive->extractInString($path);
    }
    catch (\Throwable $exception) {
      // The message from Archive_Tar names internals and is not translated,
      // so it is not shown. It says the same thing for a damaged archive and
      // for a crafted one, which is what the person importing needs to know.
      throw new \InvalidArgumentException((string) new TranslatableMarkup('The archive cannot be read. It is damaged, or it is not a .tar.gz file made with Export.'), 0, $exception);
    }
    if (!is_string($contents)) {
      throw new \InvalidArgumentException((string) new TranslatableMarkup('The archive has no "@name".', ['@name' => $path]));
    }
    return $contents;
  }

}
