<?php

declare(strict_types=1);

namespace Drupal\Tests\webprofiler_tool\Kernel;

use Drupal\Component\Plugin\Definition\PluginDefinitionInterface;
use Drupal\Core\Config\Entity\ConfigEntityInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the MCP tool configurations shipped as optional config.
 *
 * @group webprofiler
 */
#[Group('webprofiler')]
#[RunTestsInSeparateProcesses]
final class McpToolConfigTest extends WebprofilerToolKernelTestBase {

  /**
   * Tests that the MCP bridge exposes every tool, until the module goes away.
   */
  public function testBridgeExposesEveryTool(): void {
    $info = \Drupal::service('extension.list.module')->get('mcp_server_tool_bridge')->info;
    if (($info['core_incompatible'] ?? FALSE) === TRUE) {
      self::markTestSkipped('MCP Server Tool Bridge does not support this Drupal core version.');
    }

    \Drupal::service('module_installer')->install(['mcp_server_tool_bridge']);

    $storage = \Drupal::entityTypeManager()->getStorage('mcp_tool_config');
    $tools = \array_keys(\array_filter(
      \Drupal::service('plugin.manager.tool')->getDefinitions(),
      static fn(PluginDefinitionInterface $definition): bool => $definition->getProvider() === 'webprofiler_tool',
    ));
    \sort($tools);

    $configs = $storage->loadMultiple();
    $mapped = [];
    foreach ($configs as $id => $config) {
      self::assertInstanceOf(ConfigEntityInterface::class, $config);
      self::assertSame($id, $config->get('tool_id'));
      self::assertTrue($config->status());
      $mapped[] = $config->get('tool_id');
    }
    \sort($mapped);
    self::assertCount(7, $tools);
    self::assertSame($tools, $mapped);

    // The user module clears this table when any module is uninstalled.
    $this->installSchema('user', ['users_data']);
    \Drupal::service('module_installer')->uninstall(['webprofiler_tool']);
    self::assertSame([], \Drupal::entityTypeManager()->getStorage('mcp_tool_config')->loadMultiple());
  }

}
