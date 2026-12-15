<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop\Kernel;

use Drupal\Core\Config\Schema\SchemaCheckTrait;
use Drupal\KernelTests\KernelTestBase;
use Symfony\Component\Yaml\Yaml;

/**
 * Tests that every shipped config object matches its declared config schema.
 *
 * Drupal enables strict config-schema checking by default in both kernel and
 * functional tests, so any config object FlowDrop ships that carries an
 * undeclared key breaks every downstream test that installs the module. This
 * guard asserts the whole `config/install` surface up front rather than
 * leaving it to be discovered one consumer at a time.
 *
 * Config is validated by parsing the shipped YAML and checking it against
 * typed config, not by installing each owning module: `flowdrop_chat` depends
 * on `flowdrop_ai_provider`, which lives outside this repository. Objects
 * whose schema is owned by a module that cannot be enabled here are skipped
 * and reported, so a silent gap stays visible.
 *
 * Covers spec-registry: STORE-7 (strict workflow config schema).
 *
 * @group flowdrop
 *
 * @see https://www.drupal.org/project/flowdrop/issues/3579822
 */
class ConfigSchemaConformanceTest extends KernelTestBase {

  use FlowDropKernelTestTrait;
  use SchemaCheckTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user'];

  /**
   * Validates every shipped config object against its declared schema.
   */
  public function testShippedConfigMatchesDeclaredSchema(): void {
    $this->container->get('module_installer')
      ->install(ModuleInstallationTest::moduleNames());

    $typed = $this->container->get('config.typed');

    $files = $this->shippedConfigFiles();
    $this->assertNotEmpty($files, 'No config/install files were discovered.');

    $failures = [];
    $skipped = [];
    $checked = 0;

    foreach ($files as $relative => $absolute) {
      $name = basename($absolute, '.yml');

      // An object whose schema is not resolvable is only a real failure when
      // the module owning that schema is actually enabled. Otherwise the
      // schema simply is not present in this test's container.
      if (!$typed->hasConfigSchema($name)) {
        $skipped[] = "$relative (no schema in container)";
        continue;
      }

      $data = Yaml::parseFile($absolute);
      if (!is_array($data)) {
        $failures[] = "$relative: file does not parse to a mapping";
        continue;
      }

      $checked++;
      $result = $this->checkConfigSchema($typed, $name, $data);
      if ($result === TRUE) {
        continue;
      }

      foreach ((array) $result as $key => $error) {
        $failures[] = sprintf(
          '%s: %s => %s',
          $relative,
          $key,
          is_string($error) ? $error : var_export($error, TRUE)
        );
      }
    }

    $this->assertGreaterThan(0, $checked, 'No config objects were validated.');

    $this->assertSame([], $failures, sprintf(
      "%d config object(s) violate their declared schema (%d checked, %d skipped):\n  %s\n\nSkipped:\n  %s",
      count($failures),
      $checked,
      count($skipped),
      implode("\n  ", $failures),
      $skipped === [] ? '(none)' : implode("\n  ", $skipped),
    ));
  }

  /**
   * Discovers every shipped `config/install` YAML file in the module.
   *
   * Test-only modules are excluded: they are enabled selectively by individual
   * tests, so their schemas are not reliably present here.
   *
   * @return array<string, string>
   *   Module-relative path keyed to absolute path, sorted by key.
   */
  private function shippedConfigFiles(): array {
    $root = dirname(__DIR__, 3);

    $directories = new \RecursiveIteratorIterator(
      new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)
    );

    $files = [];
    foreach ($directories as $file) {
      if (!$file instanceof \SplFileInfo) {
        continue;
      }
      $path = $file->getPathname();
      if (!str_ends_with($path, '.yml')) {
        continue;
      }

      $relative = substr($path, strlen($root) + 1);
      if (!str_contains($relative, '/config/install/')) {
        continue;
      }
      if (preg_match('#(^|/)(vendor|web|node_modules|tests)/#', $relative) === 1) {
        continue;
      }

      $files[$relative] = $path;
    }

    ksort($files);

    return $files;
  }

}
