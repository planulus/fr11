<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_ui_components\Unit\Helper;

use Drupal\Core\Config\ConfigBase;
use Drupal\flowdrop_ui_components\Helper\UiConfigBuilder;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the assembly of the data-ui-config wire shape from module config.
 *
 * @group flowdrop_ui_components
 */
#[Group('flowdrop_ui_components')]
#[CoversClass(UiConfigBuilder::class)]
class UiConfigBuilderTest extends UnitTestCase {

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
   * Decodes the builder output for the given config data.
   *
   * @param array<string, mixed> $data
   *   Config values.
   *
   * @return array<string, mixed>
   *   The decoded wire shape.
   */
  private static function build(array $data): array {
    $json = UiConfigBuilder::fromConfig(self::config($data));
    $decoded = json_decode($json, TRUE);
    self::assertIsArray($decoded, 'Builder output is a JSON object');
    $out = [];
    foreach ($decoded as $key => $value) {
      $out[(string) $key] = $value;
    }
    return $out;
  }

  /**
   * One nested object of the wire shape, asserted to be an array.
   *
   * @param array<string, mixed> $out
   *   The decoded wire shape.
   * @param string $key
   *   The top-level key.
   *
   * @return array<mixed>
   *   The nested object.
   */
  private static function section(array $out, string $key): array {
    $section = $out[$key] ?? NULL;
    self::assertIsArray($section, "$key is an object");
    return $section;
  }

  /**
   * No config at all yields an empty string so the attribute is skipped.
   */
  public function testEmptyConfigYieldsEmptyString(): void {
    $this->assertSame('', UiConfigBuilder::fromConfig(self::config([])));
  }

  /**
   * Defaults, exposed categories and drafts keep their wire shape.
   */
  public function testDefaultsExposedAndDrafts(): void {
    $out = self::build([
      'default_settings' => '{"theme":{"preference":"dark"}}',
      'exposed_categories' => ['theme', 'ui'],
      'draft_auto_save' => FALSE,
      'draft_storage' => 'local',
    ]);
    $this->assertSame(['preference' => 'dark'], self::section($out, 'defaults')['theme']);
    $this->assertSame(['theme', 'ui'], $out['exposed']);
    $this->assertSame(['autoSave' => FALSE, 'storage' => 'local'], $out['drafts']);
  }

  /**
   * An empty defaults document serialises as an object, not a list.
   */
  public function testEmptyDefaultsSerialiseAsObject(): void {
    $json = UiConfigBuilder::fromConfig(self::config(['exposed_categories' => ['theme']]));
    $this->assertStringContainsString('"defaults":{}', $json);
  }

  /**
   * The WebMCP block follows the two settings, and the bridge needs the tools.
   *
   * @param array<string, mixed> $data
   *   Config values.
   * @param bool $tools
   *   Expected `webmcp.tools`.
   * @param bool $bridge
   *   Expected `webmcp.bridge` and webmcpBridgeEnabled().
   */
  #[DataProvider('webmcpProvider')]
  public function testWebmcp(array $data, bool $tools, bool $bridge): void {
    $out = self::build($data);
    $this->assertSame(['tools' => $tools, 'bridge' => $bridge], $out['webmcp']);
    $this->assertSame($bridge, UiConfigBuilder::webmcpBridgeEnabled(self::config($data)));
  }

  /**
   * Provides the WebMCP setting combinations.
   *
   * @return array<string, array{array<string, mixed>, bool, bool}>
   *   Config data, expected tools flag, expected bridge flag.
   */
  public static function webmcpProvider(): array {
    return [
      'shipped defaults' => [['webmcp_tools' => TRUE, 'webmcp_bridge' => FALSE], TRUE, FALSE],
      'bridge on' => [['webmcp_tools' => TRUE, 'webmcp_bridge' => TRUE], TRUE, TRUE],
      'tools off silences a stored bridge' => [['webmcp_tools' => FALSE, 'webmcp_bridge' => TRUE], FALSE, FALSE],
      'both off' => [['webmcp_tools' => FALSE, 'webmcp_bridge' => FALSE], FALSE, FALSE],
      'upgraded site without the keys' => [['exposed_categories' => ['theme']], TRUE, FALSE],
    ];
  }

  /**
   * The surface switches reach the wire shape; missing keys mean both tabs.
   *
   * @param array<string, mixed> $data
   *   Config values.
   * @param bool $console
   *   Expected `surfaces.console`.
   * @param bool $assistant
   *   Expected `surfaces.assistant`.
   */
  #[DataProvider('surfacesProvider')]
  public function testSurfaces(array $data, bool $console, bool $assistant): void {
    $out = self::build($data);
    $surfaces = self::section($out, 'surfaces');
    $this->assertSame($console, $surfaces['console']);
    $this->assertSame($assistant, $surfaces['assistant']);
  }

  /**
   * Provides the surface setting combinations.
   *
   * @return array<string, array{array<string, mixed>, bool, bool}>
   *   Config data, expected console flag, expected assistant flag.
   */
  public static function surfacesProvider(): array {
    return [
      'shipped defaults' => [['console_enabled' => FALSE, 'assistant_enabled' => TRUE], FALSE, TRUE],
      'both on' => [['console_enabled' => TRUE, 'assistant_enabled' => TRUE], TRUE, TRUE],
      'both off' => [['console_enabled' => FALSE, 'assistant_enabled' => FALSE], FALSE, FALSE],
      'upgraded site without the keys' => [['exposed_categories' => ['theme']], TRUE, TRUE],
    ];
  }

  /**
   * Test mode reaches the wire shape; a missing key means on.
   *
   * @param array<string, mixed> $data
   *   Config values.
   * @param bool $expected
   *   Expected `surfaces.testMode`.
   */
  #[DataProvider('modeSwitchProvider')]
  public function testTestModeSurface(array $data, bool $expected): void {
    $out = self::build($data);
    $this->assertSame($expected, self::section($out, 'surfaces')['testMode']);
  }

  /**
   * Provides the Test mode setting combinations.
   *
   * @return array<string, array{array<string, mixed>, bool}>
   *   Config data and the expected flag.
   */
  public static function modeSwitchProvider(): array {
    return [
      'shipped default' => [['test_mode_enabled' => TRUE], TRUE],
      'switched off' => [['test_mode_enabled' => FALSE], FALSE],
      'upgraded site without the key' => [['console_enabled' => FALSE, 'assistant_enabled' => TRUE], TRUE],
    ];
  }

  /**
   * The Test mode key alone is enough to emit the attribute.
   */
  public function testTestModeKeyAloneEmitsAttribute(): void {
    $out = self::build(['test_mode_enabled' => FALSE]);
    $this->assertFalse(self::section($out, 'surfaces')['testMode']);
  }

  /**
   * The surface keys alone are enough to emit the attribute.
   */
  public function testSurfaceKeysAloneEmitAttribute(): void {
    $out = self::build(['console_enabled' => FALSE]);
    $this->assertFalse(self::section($out, 'surfaces')['console']);
    $this->assertSame([], $out['exposed']);
  }

  /**
   * The WebMCP keys alone are enough to emit the attribute.
   */
  public function testWebmcpKeysAloneEmitAttribute(): void {
    $out = self::build(['webmcp_tools' => FALSE]);
    $this->assertFalse(self::section($out, 'webmcp')['tools']);
    $this->assertSame([], $out['exposed']);
  }

  /**
   * The Theme select replaces `ui.theme` of the JSON and keeps other keys.
   */
  public function testThemeKeyWinsOverTheJson(): void {
    $json = json_encode(['ui' => ['theme' => 'minimal', 'compactMode' => TRUE], 'theme' => ['preference' => 'light']]);
    $out = self::build(['default_settings' => $json, 'theme' => 'graphite']);
    $defaults = self::section($out, 'defaults');
    $this->assertSame(['theme' => 'graphite', 'compactMode' => TRUE], $defaults['ui']);
    $this->assertSame(['preference' => 'light'], $defaults['theme']);
  }

  /**
   * An empty Theme select leaves the JSON's `ui.theme` in force.
   */
  public function testEmptyThemeKeyKeepsTheJson(): void {
    $json = json_encode(['ui' => ['theme' => 'drafter']]);
    $out = self::build(['default_settings' => $json, 'theme' => '']);
    $this->assertSame(['theme' => 'drafter'], self::section($out, 'defaults')['ui']);
  }

  /**
   * The theme alone creates the defaults; an unknown theme is ignored.
   */
  public function testThemeKeyAloneAndUnknownTheme(): void {
    $out = self::build(['theme' => 'graphite']);
    $this->assertSame(['ui' => ['theme' => 'graphite']], $out['defaults']);

    $this->assertSame('', UiConfigBuilder::fromConfig(self::config(['theme' => 'neon'])));
    $this->assertNull(UiConfigBuilder::theme(self::config(['theme' => 'neon'])));
  }

  /**
   * Branding is omitted when empty and keyed as the library option when set.
   */
  public function testBrandingWireShape(): void {
    $out = self::build(['exposed_categories' => ['ui'], 'branding' => ['logo' => '', 'name' => '  ', 'link' => '']]);
    $this->assertArrayNotHasKey('branding', $out);

    $branding = [
      'logo' => ' /core/misc/druplicon.png ',
      'name' => 'Acme Studio',
      'link' => 'https://acme.example/',
    ];
    $out = self::build(['branding' => $branding]);
    $this->assertSame([
      'logo' => '/core/misc/druplicon.png',
      'name' => 'Acme Studio',
      'href' => 'https://acme.example/',
    ], $out['branding']);

    $out = self::build(['branding' => ['name' => 'Acme Studio']]);
    $this->assertSame(['name' => 'Acme Studio'], $out['branding']);
  }

  /**
   * Only site paths and http(s) URLs pass as a logo or link.
   */
  #[DataProvider('urlProvider')]
  public function testIsSafeUrl(string $value, bool $expected): void {
    $this->assertSame($expected, UiConfigBuilder::isSafeUrl($value));
  }

  /**
   * Provides values for the URL check.
   *
   * @return array<string, array{string, bool}>
   *   Value and verdict.
   */
  public static function urlProvider(): array {
    return [
      'path' => ['/themes/acme/logo.svg', TRUE],
      'https' => ['https://example.com/a.png', TRUE],
      'http' => ['http://example.com/a.png', TRUE],
      'empty' => ['', FALSE],
      'relative without slash' => ['logo.svg', FALSE],
      'protocol relative' => ['//evil.example/a.png', FALSE],
      'javascript' => ['javascript:alert(1)', FALSE],
      'data' => ['data:image/svg+xml;base64,AAAA', FALSE],
      'backslash' => ['/\\evil.example', FALSE],
      'space' => ['/a b.png', FALSE],
    ];
  }

}
