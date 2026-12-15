<?php

declare(strict_types=1);

namespace Drupal\Tests\webprofiler\Unit\Drush;

use Drupal\Tests\UnitTestCase;
use Drupal\webprofiler\DataCollector\DatabaseDataCollector;
use Drupal\webprofiler\Drush\Commands\ExportDatabaseDataCommands;
use Drupal\webprofiler\Profiler\Profiler;
use Drupal\webprofiler\Twig\Extension\DatabaseExtension;
use Drush\Commands\DrushCommands;
use Drush\Log\DrushLoggerManager;
use org\bovigo\vfs\vfsStream;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\HttpKernel\Profiler\Profile;

/**
 * Tests the export of the database data of a profile.
 *
 * @see https://www.drupal.org/project/webprofiler/issues/3579683
 */
#[Group('webprofiler')]
final class ExportDatabaseDataCommandsTest extends UnitTestCase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    // Drush loads dt() with its own bootstrap, which unit tests do not run.
    $drush_root = \dirname((string) (new \ReflectionClass(DrushCommands::class))->getFileName(), 3);
    require_once $drush_root . '/includes/output.inc';
  }

  /**
   * Tests that the export writes the queries as tab-separated values.
   */
  public function testExportWritesTabSeparatedFile(): void {
    $collector = $this->createStub(DatabaseDataCollector::class);
    $collector->method('getQueries')->willReturn([
      [
        'query' => 'SELECT name FROM users WHERE name = :name',
        'args' => [':name' => 'a\"b'],
        'database' => 'default',
        'target' => 'default',
        'time' => 0.5,
        'caller' => [
          'class' => 'Drupal\user\UserStorage',
          'function' => 'load',
        ],
      ],
    ]);

    $profile = $this->createStub(Profile::class);
    $profile->method('getCollector')->willReturn($collector);

    $profiler = $this->createStub(Profiler::class);
    $profiler->method('loadProfile')->willReturn($profile);

    // A backslash before a quote is kept as it is, without doubling the
    // quote, as fputcsv() has always written it.
    $database_extension = $this->createStub(DatabaseExtension::class);
    $database_extension->method('queryExecutable')->willReturn('SELECT name FROM users WHERE name = \'a\"b\'');

    $command = new ExportDatabaseDataCommands($profiler, $database_extension);
    $command->setLogger(new DrushLoggerManager());
    $command->setInput(new ArrayInput([]));
    $command->setOutput(new BufferedOutput());

    $folder = vfsStream::setup('export')->url();
    $command->exportDatabaseData('abc123', $folder);

    $expected = \implode("\n", [
      \implode("\t", ['Query', 'Database', 'Target', 'Time', '"Caller class"', '"Caller function"']),
      \implode("\t", ['"SELECT name FROM users WHERE name = \'a\"b\'"', 'default', 'default', '0.5', '"Drupal\user\UserStorage"', 'load']),
    ]) . "\n";
    self::assertSame($expected, \file_get_contents($folder . '/database_data_abc123.csv'));
  }

}
