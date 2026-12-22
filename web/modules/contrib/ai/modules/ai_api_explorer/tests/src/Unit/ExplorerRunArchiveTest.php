<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_api_explorer\Unit;

use Drupal\Core\Archiver\ArchiveTar;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Tests\UnitTestCase;
use Drupal\ai_api_explorer\ExplorerRunArchive;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the reader of the .tar.gz archives that Export writes.
 */
#[Group('ai_api_explorer')]
final class ExplorerRunArchiveTest extends UnitTestCase {

  /**
   * The format the archives in this test belong to.
   */
  private const FORMAT = 'ai_api_explorer_text_to_image';

  /**
   * The files written by this test, to delete afterwards.
   *
   * @var array
   */
  private array $written = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // The refusals are translated, and the size ones use ByteSizeMarkup.
    $container = new ContainerBuilder();
    $container->set('string_translation', $this->getStringTranslationStub());
    \Drupal::setContainer($container);
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    foreach ($this->written as $path) {
      @unlink($path);
    }
    parent::tearDown();
  }

  /**
   * Returns a path in the temporary directory that is cleaned up after.
   */
  private function path(string $name): string {
    $path = sys_get_temp_dir() . '/aie-archive-' . bin2hex(random_bytes(6)) . '-' . $name;
    $this->written[] = $path;
    return $path;
  }

  /**
   * Returns the run.json of a valid archive.
   */
  private function runData(array $overrides = []): array {
    return $overrides + [
      'format' => self::FORMAT,
      'version' => 1,
      'title' => 'A picture',
      'input' => ['prompt' => 'A cat'],
      'settings' => ['provider' => ['provider_id' => 'echoai']],
    ];
  }

  /**
   * Builds a .tar.gz from raw entries, so hostile ones can be written.
   *
   * Archive_Tar refuses to write a path that steps out of the tree, so the
   * headers are built here instead of through it.
   *
   * @param array $entries
   *   Each entry as [name, contents, typeflag, link name].
   *
   * @return string
   *   The path of the archive.
   */
  private function rawArchive(array $entries): string {
    $path = $this->path('raw.tar.gz');
    file_put_contents($path, (string) gzencode(self::tarBytes($entries) . str_repeat("\0", 1024)));
    return $path;
  }

  /**
   * Builds the tar blocks of raw entries, without the end of the archive.
   *
   * @param array $entries
   *   Each entry as [name, contents, typeflag, link name], or a string of
   *   raw bytes to put in as they are, such as an empty block.
   *
   * @return string
   *   The tar blocks.
   */
  private static function tarBytes(array $entries): string {
    $tar = '';
    foreach ($entries as $entry) {
      if (is_string($entry)) {
        $tar .= $entry;
        continue;
      }
      [$name, $contents, $type, $link] = $entry;
      $header = str_pad(substr($name, 0, 100), 100, "\0")
        . str_pad('0000644', 8, "\0")
        . str_pad('0000000', 8, "\0")
        . str_pad('0000000', 8, "\0")
        . str_pad(sprintf('%011o', strlen($contents)), 12, "\0")
        . str_pad(sprintf('%011o', 0), 12, "\0")
        . '        '
        . $type
        . str_pad(substr($link, 0, 100), 100, "\0")
        . "ustar\0" . '00'
        . str_pad('', 32, "\0")
        . str_pad('', 32, "\0")
        . str_pad('', 8, "\0")
        . str_pad('', 8, "\0")
        . str_pad('', 155, "\0");
      $header = str_pad($header, 512, "\0");
      $checksum = 0;
      for ($i = 0; $i < 512; $i++) {
        $checksum += ord($header[$i]);
      }
      $header = substr_replace($header, sprintf('%06o', $checksum) . "\0 ", 148, 8);
      $tar .= $header . str_pad($contents, (int) ceil(strlen($contents) / 512) * 512, "\0");
    }
    return $tar;
  }

  /**
   * Tests that an archive written here is read back whole.
   */
  public function testRoundTrip(): void {
    $path = $this->path('ok.tar.gz');
    ExplorerRunArchive::write($path, $this->runData(), [
      ExplorerRunArchive::INPUT_DIRECTORY . '0-cat.png' => 'INPUT-BYTES',
      ExplorerRunArchive::OUTPUT_DIRECTORY . '0-out.png' => 'OUTPUT-BYTES',
    ]);
    $archive = ExplorerRunArchive::open($path, self::FORMAT);
    $this->assertSame(['prompt' => 'A cat'], $archive->getInput());
    $this->assertSame(['provider' => ['provider_id' => 'echoai']], $archive->getSettings());
    $this->assertTrue($archive->has(ExplorerRunArchive::INPUT_DIRECTORY . '0-cat.png'));
    $this->assertSame('INPUT-BYTES', $archive->read(ExplorerRunArchive::INPUT_DIRECTORY . '0-cat.png'));
    $this->assertSame('OUTPUT-BYTES', $archive->read(ExplorerRunArchive::OUTPUT_DIRECTORY . '0-out.png'));
    // run.json is read through getInput(), never as a file.
    $this->assertFalse($archive->has(ExplorerRunArchive::RUN_FILE));
    $this->assertFalse($archive->has(ExplorerRunArchive::INPUT_DIRECTORY . 'missing.png'));
  }

  /**
   * Tests the archives that are refused, and what each one says.
   */
  public function testRefusals(): void {
    $run = json_encode($this->runData());
    $png = ExplorerRunArchive::INPUT_DIRECTORY . 'a.png';
    $cases = [
      'a path that steps out' => [
        [['run.json', $run, '0', ''], ['../../escaped.txt', 'x', '0', '']],
        'The archive cannot be read. It is damaged, or it is not a .tar.gz file made with Export.',
      ],
      'a symlink' => [
        [['run.json', $run, '0', ''], ['link', '', '2', '../../target.txt']],
        'The archive holds "link", which is not a plain file.',
      ],
      'a hard link' => [
        [['run.json', $run, '0', ''], ['link', '', '1', 'run.json']],
        'The archive holds "link", which is not a plain file.',
      ],
      'a folder' => [
        [['run.json', $run, '0', ''], ['files/input/', '', '5', '']],
        'The archive holds "files/input/", which is not a plain file.',
      ],
      'an absolute path' => [
        [['run.json', $run, '0', ''], ['/etc/passwd', 'x', '0', '']],
        'The archive holds "/etc/passwd", which is not a path inside the archive.',
      ],
      'a file outside files/' => [
        [['run.json', $run, '0', ''], ['notes.txt', 'x', '0', '']],
        'The archive holds "notes.txt", which is not run.json or a file under files/.',
      ],
      'no run.json' => [
        [[$png, 'x', '0', '']],
        'The archive has no run.json. Use a file made with Export.',
      ],
      'another explorer' => [
        [['run.json', (string) json_encode($this->runData(['format' => 'ai_api_explorer_chat'])), '0', '']],
        'This file is for another explorer: its format is "ai_api_explorer_chat".',
      ],
      'a newer version' => [
        [['run.json', (string) json_encode($this->runData(['version' => 2])), '0', '']],
        'This file was written by a newer AI API Explorer: it uses version 2, and this site reads version 1.',
      ],
      'no input' => [
        [['run.json', (string) json_encode(['format' => self::FORMAT, 'version' => 1]), '0', '']],
        'The JSON has no input. Use a file made with Export JSON.',
      ],
    ];
    foreach ($cases as $name => [$entries, $message]) {
      $path = $this->rawArchive($entries);
      try {
        ExplorerRunArchive::open($path, self::FORMAT);
        $this->fail(sprintf('The archive with %s was read.', $name));
      }
      catch (\InvalidArgumentException $exception) {
        $this->assertSame($message, $exception->getMessage(), $name);
      }
    }
  }

  /**
   * Tests that a file that is not an archive is refused, not fatal.
   */
  public function testNotAnArchive(): void {
    $path = $this->path('plain.tar.gz');
    file_put_contents($path, 'this is not gzip');
    $this->expectException(\InvalidArgumentException::class);
    ExplorerRunArchive::open($path, self::FORMAT);
  }

  /**
   * Tests that a missing file is refused rather than read as empty.
   */
  public function testMissingFile(): void {
    $this->expectException(\InvalidArgumentException::class);
    ExplorerRunArchive::open(sys_get_temp_dir() . '/aie-not-here-' . bin2hex(random_bytes(6)) . '.tar.gz', self::FORMAT);
  }

  /**
   * Tests that too many entries are refused before anything is read.
   */
  public function testTooManyEntries(): void {
    $entries = [['run.json', (string) json_encode($this->runData()), '0', '']];
    for ($i = 0; $i <= ExplorerRunArchive::MAX_ENTRIES; $i++) {
      $entries[] = [ExplorerRunArchive::INPUT_DIRECTORY . $i . '.png', 'x', '0', ''];
    }
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('The archive holds more than ' . ExplorerRunArchive::MAX_ENTRIES . ' files.');
    ExplorerRunArchive::open($this->rawArchive($entries), self::FORMAT);
  }

  /**
   * Tests that an archive which unpacks to far more than it weighs is refused.
   *
   * The archive really does hold the bytes, so this is the shape of a gzip
   * bomb: a small download that becomes very large once it is unpacked. It
   * is streamed out rather than built in memory.
   */
  public function testUnpackedSizeIsCapped(): void {
    $run = (string) json_encode($this->runData());
    $path = $this->path('bomb.tar.gz');
    $handle = gzopen($path, 'wb1');
    $this->assertNotFalse($handle);
    gzwrite($handle, $this->header(ExplorerRunArchive::RUN_FILE, strlen($run)));
    gzwrite($handle, str_pad($run, (int) ceil(strlen($run) / 512) * 512, "\0"));
    // Five entries of the largest size one file may have pass the per file
    // check and go over the total together.
    $chunk = str_repeat("\0", 1048576);
    for ($entry = 0; $entry < 5; $entry++) {
      gzwrite($handle, $this->header(ExplorerRunArchive::INPUT_DIRECTORY . $entry . '.png', ExplorerRunArchive::MAX_BYTES));
      for ($written = 0; $written < ExplorerRunArchive::MAX_BYTES; $written += 1048576) {
        gzwrite($handle, $chunk);
      }
    }
    gzwrite($handle, str_repeat("\0", 1024));
    gzclose($handle);
    $this->assertLessThan(ExplorerRunArchive::MAX_BYTES, filesize($path), 'The archive itself is small enough to be accepted.');
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('The archive unpacks to more than');
    ExplorerRunArchive::open($path, self::FORMAT);
  }

  /**
   * Tests that the entry count is checked before the archive is listed.
   *
   * The listing keeps every entry in memory: a few megabytes of gzip can
   * hold a million empty entries and use up the memory limit, which no
   * catch can recover from. The limit has to stop the walk. Past it, this
   * archive has a header with a wrong checksum, which listContent() would
   * reach and report as damage, so the message tells which ran first.
   */
  public function testEntryCountIsCheckedBeforeListing(): void {
    $run = (string) json_encode($this->runData());
    $tar = $this->header(ExplorerRunArchive::RUN_FILE, strlen($run))
      . str_pad($run, (int) ceil(strlen($run) / 512) * 512, "\0");
    for ($i = 0; $i < 2 * ExplorerRunArchive::MAX_ENTRIES; $i++) {
      $tar .= $this->header(ExplorerRunArchive::INPUT_DIRECTORY . $i, 0);
    }
    $tar .= substr_replace($this->header(ExplorerRunArchive::INPUT_DIRECTORY . 'x', 0), '777777', 148, 6);
    $tar .= str_repeat("\0", 1024);
    $path = $this->path('many.tar.gz');
    file_put_contents($path, (string) gzencode($tar));
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('The archive holds more than ' . ExplorerRunArchive::MAX_ENTRIES . ' files.');
    ExplorerRunArchive::open($path, self::FORMAT);
  }

  /**
   * Tests that the declared sizes are checked before the archive is listed.
   *
   * The listing inflates every byte an entry declares to reach the next
   * header, so one entry declaring gigabytes of zeros costs seconds of CPU
   * per upload. The entry here is a folder, which checkEntries() would refuse
   * as not a plain file, so the message tells which check ran first.
   */
  public function testDeclaredSizeIsCheckedBeforeListing(): void {
    $run = (string) json_encode($this->runData());
    $tar = $this->header(ExplorerRunArchive::RUN_FILE, strlen($run))
      . str_pad($run, (int) ceil(strlen($run) / 512) * 512, "\0")
      . $this->header(ExplorerRunArchive::INPUT_DIRECTORY . 'folder', ExplorerRunArchive::MAX_BYTES + 1, '5')
      . str_repeat("\0", 1024);
    $path = $this->path('declared.tar.gz');
    file_put_contents($path, (string) gzencode($tar));
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('The archive unpacks to more than');
    ExplorerRunArchive::open($path, self::FORMAT);
  }

  /**
   * Tests that an archive file larger than the limit is refused unread.
   */
  public function testArchiveFileSizeIsCapped(): void {
    $path = $this->path('large.tar.gz');
    $handle = fopen($path, 'wb');
    $this->assertNotFalse($handle);
    ftruncate($handle, ExplorerRunArchive::MAX_BYTES + 1);
    fclose($handle);
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('The archive is larger than');
    ExplorerRunArchive::open($path, self::FORMAT);
  }

  /**
   * Tests that a run.json that is too large is refused before it is read.
   *
   * A run.json of zeros and brackets packs to a few kilobytes and decodes to
   * far more memory than its own size, which no catch can recover from. Its
   * declared size is checked, so it is never pulled out of the archive.
   */
  public function testLargeRunFileIsRefused(): void {
    $run = (string) json_encode($this->runData([
      'input' => ['prompt' => str_repeat('a', ExplorerRunArchive::MAX_RUN_BYTES)],
    ]));
    $path = $this->rawArchive([[ExplorerRunArchive::RUN_FILE, $run, '0', '']]);
    $this->assertLessThan(65536, filesize($path), 'The archive itself is small.');
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('The run.json in the archive is larger than');
    ExplorerRunArchive::open($path, self::FORMAT);
  }

  /**
   * Tests that entries after an empty block are counted before the listing.
   *
   * An empty block ends an archive for tar, but Archive_Tar reads on and
   * lists what follows. The count has to cover the same entries, or a small
   * archive lists more entries than memory holds. Past the limit, this
   * archive has a header with a wrong checksum, which the listing would
   * report as damage, so the message tells which check ran first.
   */
  public function testEntriesAfterAnEmptyBlockAreCounted(): void {
    $run = (string) json_encode($this->runData());
    $tar = $this->header(ExplorerRunArchive::RUN_FILE, strlen($run))
      . str_pad($run, (int) ceil(strlen($run) / 512) * 512, "\0")
      . str_repeat("\0", 512);
    for ($i = 0; $i < 2 * ExplorerRunArchive::MAX_ENTRIES; $i++) {
      $tar .= $this->header(ExplorerRunArchive::INPUT_DIRECTORY . $i, 0);
    }
    $tar .= substr_replace($this->header(ExplorerRunArchive::INPUT_DIRECTORY . 'x', 0), '777777', 148, 6);
    $tar .= str_repeat("\0", 1024);
    $path = $this->path('after-empty.tar.gz');
    file_put_contents($path, (string) gzencode($tar));
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('The archive holds more than ' . ExplorerRunArchive::MAX_ENTRIES . ' files.');
    ExplorerRunArchive::open($path, self::FORMAT);
  }

  /**
   * Tests that an archive of nothing but empty blocks is not walked forever.
   */
  public function testEmptyBlocksAreCapped(): void {
    $path = $this->path('zeros.tar.gz');
    $handle = gzopen($path, 'wb1');
    $this->assertNotFalse($handle);
    $chunk = str_repeat("\0", 1048576);
    for ($written = 0; $written <= ExplorerRunArchive::MAX_TOTAL_BYTES + 2097152; $written += 1048576) {
      gzwrite($handle, $chunk);
    }
    gzclose($handle);
    $this->assertLessThan(ExplorerRunArchive::MAX_BYTES, filesize($path), 'The archive itself is small enough to be accepted.');
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('The archive unpacks to more than');
    ExplorerRunArchive::open($path, self::FORMAT);
  }

  /**
   * Tests that an entry the listing skips cannot stand in for a file.
   *
   * Archive_Tar leaves pax headers out of the listing, yet returns one by
   * its name when a file is read. A pax entry named run.json ahead of the
   * real one would be read in its place, without any of the checks.
   *
   * @param string $type
   *   The type flag of the hidden entry.
   *
   * @dataProvider hiddenEntryProvider
   */
  #[DataProvider('hiddenEntryProvider')]
  public function testHiddenEntryIsRefused(string $type): void {
    $hidden = (string) json_encode($this->runData(['input' => ['prompt' => 'Hidden']]));
    $path = $this->rawArchive([
      [ExplorerRunArchive::RUN_FILE, $hidden, $type, ''],
      [ExplorerRunArchive::RUN_FILE, (string) json_encode($this->runData()), '0', ''],
    ]);
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('The archive holds "run.json", which is not a plain file.');
    ExplorerRunArchive::open($path, self::FORMAT);
  }

  /**
   * Provides the type flags of the entries Archive_Tar does not list.
   *
   * @return array
   *   The type flags.
   */
  public static function hiddenEntryProvider(): array {
    return [
      'pax header of one entry' => ['x'],
      'pax header of the archive' => ['g'],
    ];
  }

  /**
   * Tests that two entries with one name are refused.
   *
   * The listing reports the size of the last one and a read returns the
   * first, so the size that was checked is not that of the file read.
   */
  public function testDuplicateEntryIsRefused(): void {
    $name = ExplorerRunArchive::INPUT_DIRECTORY . '0-cat.png';
    $path = $this->rawArchive([
      [ExplorerRunArchive::RUN_FILE, (string) json_encode($this->runData()), '0', ''],
      [$name, 'first', '0', ''],
      [$name, 'second', '0', ''],
    ]);
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('The archive holds "' . $name . '" more than once.');
    ExplorerRunArchive::open($path, self::FORMAT);
  }

  /**
   * Tests that a long file name, which has a header of its own, is read.
   */
  public function testLongNameIsRead(): void {
    $name = ExplorerRunArchive::INPUT_DIRECTORY . '0-' . str_repeat('a', 120) . '.png';
    $path = $this->path('long.tar.gz');
    ExplorerRunArchive::write($path, $this->runData(), [$name => 'image bytes']);
    $archive = ExplorerRunArchive::open($path, self::FORMAT);
    $this->assertTrue($archive->has($name));
    $this->assertSame('image bytes', $archive->read($name));
  }

  /**
   * Tests that a header Archive_Tar would skip without its data is refused.
   *
   * Archive_Tar reads a name up to its first NUL byte and skips a header
   * whose name is empty, but then reads the data of that header as more
   * headers. Here that data hides a pax header named run.json, which the
   * listing leaves out but a read of run.json returns.
   *
   * @param string $name
   *   The name field of the header.
   *
   * @dataProvider namelessHeaderProvider
   */
  #[DataProvider('namelessHeaderProvider')]
  public function testNamelessHeaderIsRefused(string $name): void {
    $hidden = self::tarBytes([
      [ExplorerRunArchive::RUN_FILE, (string) json_encode($this->runData(['input' => ['prompt' => 'Hidden']])), 'x', ''],
    ]);
    $path = $this->rawArchive([
      [$name, $hidden, '0', ''],
      [ExplorerRunArchive::RUN_FILE, (string) json_encode($this->runData()), '0', ''],
    ]);
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('The archive holds an entry without a name.');
    ExplorerRunArchive::open($path, self::FORMAT);
  }

  /**
   * Provides name fields that Archive_Tar reads as empty.
   *
   * @return array
   *   The name fields.
   */
  public static function namelessHeaderProvider(): array {
    return [
      'empty name' => [''],
      'name after a NUL byte' => ["\0" . ExplorerRunArchive::RUN_FILE],
    ];
  }

  /**
   * Tests that a long name must be followed by the file it names.
   *
   * Archive_Tar reads the block after a long name as the header of a file,
   * whatever it holds. After an empty block it lists a file that is not
   * there and reads the data of the next header as more headers, which the
   * walk skipped. That data can hold tens of thousands of entries, so the
   * archive has to be refused before it is listed, and the message tells
   * which check refused it.
   *
   * @param array $entries
   *   The entries after run.json.
   *
   * @dataProvider longNameLayoutProvider
   */
  #[DataProvider('longNameLayoutProvider')]
  public function testLongNameMustNameTheNextFile(array $entries): void {
    $path = $this->rawArchive([
      [ExplorerRunArchive::RUN_FILE, (string) json_encode($this->runData()), '0', ''],
      ...$entries,
    ]);
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('The archive cannot be read.');
    ExplorerRunArchive::open($path, self::FORMAT);
  }

  /**
   * Provides long names that are not followed by the file they name.
   *
   * @return array
   *   The entries after run.json.
   */
  public static function longNameLayoutProvider(): array {
    $long = ExplorerRunArchive::INPUT_DIRECTORY . '0-' . str_repeat('a', 120) . '.png';
    $long_name = ['././@LongLink', $long . "\0", 'L', ''];
    $hidden = self::tarBytes([
      [ExplorerRunArchive::RUN_FILE, '{"input":{"prompt":"Hidden"}}', 'x', ''],
    ]);
    return [
      'followed by an empty block' => [
        [
          $long_name,
          str_repeat("\0", 512),
          [ExplorerRunArchive::INPUT_DIRECTORY . '1-cover.png', $hidden, '0', ''],
        ],
      ],
      'followed by another long name' => [
        [
          $long_name,
          $long_name,
          [ExplorerRunArchive::INPUT_DIRECTORY . '1-cover.png', 'image bytes', '0', ''],
        ],
      ],
    ];
  }

  /**
   * Tests that a response too large for run.json gets a file of its own.
   *
   * An Embeddings run in compare mode keeps the full vectors of up to ten
   * texts and their similarity scores in its response. At 3072 dimensions
   * that is over the limit of run.json, so the response is moved out of it
   * rather than lost, and the archive still opens.
   */
  public function testLargeResponseGoesInItsOwnFile(): void {
    $vectors = [];
    for ($text = 0; $text < 10; $text++) {
      $vectors[] = array_map(static fn (int $i): float => ($i % 997) / 9973 - 0.05, range(1, 3072));
    }
    $path = $this->path('vectors.tar.gz');
    ExplorerRunArchive::write($path, $this->runData(['response' => ['vectors' => $vectors]]), [
      ExplorerRunArchive::OUTPUT_DIRECTORY . '0-cover.png' => 'image bytes',
    ]);

    $archive = ExplorerRunArchive::open($path, self::FORMAT);
    $this->assertSame(['prompt' => 'A cat'], $archive->getInput());
    $this->assertSame('image bytes', $archive->read(ExplorerRunArchive::OUTPUT_DIRECTORY . '0-cover.png'));
    $this->assertSame(['vectors' => $vectors], json_decode($archive->read(ExplorerRunArchive::RESPONSE_FILE), TRUE));
    $run = json_decode((string) (new ArchiveTar($path, 'gz'))->extractInString(ExplorerRunArchive::RUN_FILE), TRUE);
    $this->assertArrayNotHasKey('response', $run);
  }

  /**
   * Tests that a response an import would refuse is left out.
   *
   * An import refuses an entry over MAX_BYTES, so writing it would only make
   * an archive that cannot be opened again.
   */
  public function testResponseTooLargeForAnyFileIsLeftOut(): void {
    $path = $this->path('huge.tar.gz');
    ExplorerRunArchive::write($path, $this->runData(['response' => ['text' => str_repeat('a', ExplorerRunArchive::MAX_BYTES)]]), []);

    $archive = ExplorerRunArchive::open($path, self::FORMAT);
    $this->assertSame(['prompt' => 'A cat'], $archive->getInput());
    $this->assertFalse($archive->has(ExplorerRunArchive::RESPONSE_FILE));
  }

  /**
   * Tests that a file an import would refuse makes the export fail.
   */
  public function testFileTooLargeIsRefused(): void {
    $path = $this->path('file.tar.gz');
    try {
      ExplorerRunArchive::write($path, $this->runData(), [
        ExplorerRunArchive::INPUT_DIRECTORY . '0-big.png' => str_repeat('a', ExplorerRunArchive::MAX_BYTES + 1),
      ]);
      $this->fail('A file over the limit is refused.');
    }
    catch (\RuntimeException $exception) {
      $this->assertStringContainsString('cannot be exported', $exception->getMessage());
      $this->assertStringContainsString('0-big.png', $exception->getMessage());
    }
    $this->assertFileDoesNotExist($path, 'No archive is left behind.');
  }

  /**
   * Tests that an archive larger than an import reads makes the export fail.
   */
  public function testArchiveTooLargeIsRefused(): void {
    $path = $this->path('archive.tar.gz');
    $half = intdiv(ExplorerRunArchive::MAX_BYTES, 2) + 1048576;
    try {
      ExplorerRunArchive::write($path, $this->runData(), [
        ExplorerRunArchive::OUTPUT_DIRECTORY . '0-a.bin' => random_bytes($half),
        ExplorerRunArchive::OUTPUT_DIRECTORY . '1-b.bin' => random_bytes($half),
      ]);
      $this->fail('An archive over the limit is refused.');
    }
    catch (\RuntimeException $exception) {
      $this->assertStringContainsString('cannot be exported', $exception->getMessage());
    }
    $this->assertFileDoesNotExist($path, 'No archive is left behind.');
  }

  /**
   * Tests that more files than an import reads makes the export fail.
   */
  public function testTooManyFilesIsRefused(): void {
    $files = [];
    for ($i = 0; $i < ExplorerRunArchive::MAX_ENTRIES; $i++) {
      $files[ExplorerRunArchive::OUTPUT_DIRECTORY . $i . '-a.txt'] = 'a';
    }
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('cannot be exported');
    ExplorerRunArchive::write($this->path('many.tar.gz'), $this->runData(), $files);
  }

  /**
   * Tests that a response that fits is kept, and too large an input is not.
   */
  public function testResponseIsKeptWhenItFits(): void {
    $path = $this->path('small.tar.gz');
    ExplorerRunArchive::write($path, $this->runData(['response' => ['images' => 1]]), []);
    $run = json_decode((string) (new ArchiveTar($path, 'gz'))->extractInString(ExplorerRunArchive::RUN_FILE), TRUE);
    $this->assertSame(['images' => 1], $run['response']);
    $this->assertFalse(ExplorerRunArchive::open($path, self::FORMAT)->has(ExplorerRunArchive::RESPONSE_FILE));

    $this->expectException(\RuntimeException::class);
    ExplorerRunArchive::write($this->path('large.tar.gz'), $this->runData([
      'input' => ['prompt' => str_repeat('a', ExplorerRunArchive::MAX_RUN_BYTES)],
      'response' => ['images' => 1],
    ]), []);
  }

  /**
   * Builds a tar header that declares a size without carrying the bytes.
   *
   * @param string $name
   *   The entry name.
   * @param int $size
   *   The size the header declares.
   * @param string $type
   *   The type flag, "0" for a plain file.
   */
  private function header(string $name, int $size, string $type = '0'): string {
    $header = str_pad(substr($name, 0, 100), 100, "\0")
      . str_pad('0000644', 8, "\0")
      . str_pad('0000000', 8, "\0")
      . str_pad('0000000', 8, "\0")
      . str_pad(sprintf('%011o', $size), 12, "\0")
      . str_pad(sprintf('%011o', 0), 12, "\0")
      . '        '
      . $type
      . str_pad('', 100, "\0")
      . "ustar\0" . '00'
      . str_pad('', 32, "\0")
      . str_pad('', 32, "\0")
      . str_pad('', 8, "\0")
      . str_pad('', 8, "\0")
      . str_pad('', 155, "\0");
    $header = str_pad($header, 512, "\0");
    $checksum = 0;
    for ($i = 0; $i < 512; $i++) {
      $checksum += ord($header[$i]);
    }
    return substr_replace($header, sprintf('%06o', $checksum) . "\0 ", 148, 8);
  }

}
