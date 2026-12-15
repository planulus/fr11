<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop\Kernel;

use Drupal\Core\Config\Schema\SchemaCheckTrait;
use Drupal\KernelTests\KernelTestBase;

/**
 * Shared harness for the post-update hooks that strip removed config keys.
 *
 * A schema key cannot be deleted on its own: config saved before the deletion
 * still carries the key, and strict config-schema validation then rejects the
 * object on every existing site. Each module that lost keys therefore ships a
 * post-update hook, and each hook gets a subclass here proving three things —
 * the removed keys are gone, the surviving keys are untouched, and the trimmed
 * object validates against the trimmed schema.
 *
 * Strict schema checking is off for the class because the setUp of every case
 * has to write the pre-deletion shape on purpose; the schema assertion is made
 * explicitly instead, after the hook has run.
 */
abstract class DeadConfigKeyRemovalTestBase extends KernelTestBase {

  use FlowDropKernelTestTrait;
  use SchemaCheckTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system'];

  /**
   * {@inheritdoc}
   */
  protected $strictConfigSchema = FALSE;

  /**
   * Enables a module the way a real site would, importing its default config.
   *
   * @param string $module
   *   The module machine name.
   */
  protected function installModule(string $module): void {
    $this->container->get('module_installer')->install([$module]);
  }

  /**
   * Writes key/value pairs into a config object, bypassing the trimmed schema.
   *
   * @param string $name
   *   The config object name.
   * @param array<string, mixed> $values
   *   Dotted config keys mapped to the value they had before the deletion.
   */
  protected function seedLegacyKeys(string $name, array $values): void {
    $config = $this->config($name);
    foreach ($values as $key => $value) {
      $config->set($key, $value);
    }
    $config->save();
  }

  /**
   * Runs a post-update hook by name.
   *
   * @param string $module
   *   The module owning the hook.
   * @param string $function
   *   The fully qualified hook function name.
   */
  protected function runPostUpdate(string $module, string $function): void {
    $path = $this->container->get('extension.list.module')->getPath($module);
    $file = $this->root . '/' . $path . '/' . $module . '.post_update.php';
    $this->assertFileExists($file);
    require_once $file;

    $this->assertTrue(
      function_exists($function),
      sprintf('Post-update hook %s() is declared.', $function)
    );
    $function();
  }

  /**
   * Asserts the given dotted keys no longer exist in a config object.
   *
   * @param string $name
   *   The config object name.
   * @param array<int, string> $keys
   *   Dotted config keys expected to be gone.
   */
  protected function assertKeysRemoved(string $name, array $keys): void {
    $config = $this->config($name);
    foreach ($keys as $key) {
      $this->assertNull(
        $config->get($key),
        sprintf('%s no longer carries %s.', $name, $key)
      );
    }
  }

  /**
   * Asserts the given dotted keys kept their value in a config object.
   *
   * @param string $name
   *   The config object name.
   * @param array<string, mixed> $expected
   *   Dotted config keys mapped to the value they must still hold.
   */
  protected function assertKeysPreserved(string $name, array $expected): void {
    $config = $this->config($name);
    foreach ($expected as $key => $value) {
      $this->assertSame(
        $value,
        $config->get($key),
        sprintf('%s kept %s.', $name, $key)
      );
    }
  }

  /**
   * Asserts a config object validates against its declared schema.
   *
   * @param string $name
   *   The config object name.
   */
  protected function assertConfigMatchesSchema(string $name): void {
    $typed = $this->container->get('config.typed');
    $this->assertTrue(
      $typed->hasConfigSchema($name),
      sprintf('A config schema is declared for %s.', $name)
    );

    $configData = $this->config($name)->get();
    $this->assertIsArray($configData);
    $result = $this->checkConfigSchema($typed, $name, $configData);
    $this->assertTrue($result, sprintf(
      "%s does not match its declared schema:\n%s",
      $name,
      is_array($result) ? print_r($result, TRUE) : ''
    ));
  }

}
