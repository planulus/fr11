<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_ui_components\Unit\Helper;

use Drupal\Core\Config\ConfigBase;
use Drupal\flowdrop_ui_components\Helper\EditorMode;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests how a request's `mode` query parameter becomes the editor's mode.
 *
 * @group flowdrop_ui_components
 */
#[Group('flowdrop_ui_components')]
#[CoversClass(EditorMode::class)]
class EditorModeTest extends UnitTestCase {

  /**
   * Builds a config object holding exactly the given data.
   *
   * @param array<string, mixed> $data
   *   Config values.
   */
  private static function config(array $data): ConfigBase {
    $config = new class() extends ConfigBase {};
    $config->setData($data);
    return $config;
  }

  /**
   * Only `test` is a mode to open in, and only where the site offers it.
   *
   * @param array<string, mixed> $data
   *   Config values.
   * @param mixed $requested
   *   The raw query value.
   * @param string|null $expected
   *   The resolved mode.
   */
  #[DataProvider('resolveProvider')]
  public function testResolve(array $data, mixed $requested, ?string $expected): void {
    $this->assertSame($expected, EditorMode::resolve(self::config($data), $requested));
  }

  /**
   * Provides config, query value and the resolved mode.
   *
   * @return array<string, array{array<string, mixed>, mixed, string|null}>
   *   The cases.
   */
  public static function resolveProvider(): array {
    return [
      'test, shipped default' => [['test_mode_enabled' => TRUE], 'test', 'test'],
      'test, site without the key' => [[], 'test', 'test'],
      'test, switched off' => [['test_mode_enabled' => FALSE], 'test', NULL],
      'no parameter' => [['test_mode_enabled' => TRUE], NULL, NULL],
      'edit is the default, not a request' => [['test_mode_enabled' => TRUE], 'edit', NULL],
      'unknown value' => [['test_mode_enabled' => TRUE], 'nonsense', NULL],
      'array value (?mode[]=test)' => [['test_mode_enabled' => TRUE], ['test'], NULL],
    ];
  }

  /**
   * The Test mode URL is the editor route with `?mode=test`.
   */
  public function testTestModeUrl(): void {
    $url = EditorMode::testModeUrl('my_workflow');
    $this->assertSame('flowdrop.workflow.editor', $url->getRouteName());
    $this->assertSame(['flowdrop_workflow' => 'my_workflow'], $url->getRouteParameters());
    $this->assertSame(['query' => ['mode' => 'test']], $url->getOptions());
  }

}
