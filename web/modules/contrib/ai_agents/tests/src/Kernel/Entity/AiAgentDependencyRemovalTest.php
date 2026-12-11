<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_agents\Kernel\Entity;

use Drupal\Component\Serialization\Yaml;
use Drupal\KernelTests\KernelTestBase;
use Drupal\ai_agents\Entity\AiAgent;
use Drupal\ai_agents\Entity\AiAgentOverride;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that uninstalling a tool module keeps the agents that use its tools.
 *
 * @group ai_agents
 * @see https://www.drupal.org/i/3586090
 */
#[RunTestsInSeparateProcesses]
final class AiAgentDependencyRemovalTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'file',
    'field',
    'filter',
    'text',
    'node',
    'key',
    'ai',
    'ai_agents',
    'ai_agents_tools_test',
  ];

  /**
   * {@inheritdoc}
   */
  protected static $configSchemaCheckerExclusions = [
    // The schema defines tool_settings and tool_usage_limits of an override
    // as an empty mapping, so a value for a tool has no schema.
    'ai_agents.ai_agent_override.tool_override',
    'ai_agents.ai_agent_override.mixed_override',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('user', ['users_data']);
  }

  /**
   * Tests uninstalling the module that provides a tool.
   */
  public function testUninstallToolProvider(): void {
    $this->createAgent('mixed_agent', [
      'ai_agents_tools_test:dummy_tool',
      'ai_agent:list_config_entities',
    ]);
    $this->createAgent('only_removed_tool_agent', [
      'ai_agents_tools_test:dummy_tool',
    ]);

    $this->assertContains('ai_agents_tools_test', AiAgent::load('mixed_agent')->getDependencies()['module']);

    $changes = $this->container->get('config.manager')
      ->getConfigEntitiesToChangeOnDependencyRemoval('module', ['ai_agents_tools_test']);
    $this->assertSame([], $changes['delete']);
    $updated = array_map(static fn (AiAgent $agent): string => $agent->id(), $changes['update']);
    sort($updated);
    $this->assertSame(['mixed_agent', 'only_removed_tool_agent'], $updated);

    $this->container->get('module_installer')->uninstall(['ai_agents_tools_test']);

    $agent = AiAgent::load('mixed_agent');
    $this->assertNotNull($agent, 'The agent was not deleted.');
    $this->assertSame('Instructions for mixed_agent.', $agent->get('system_prompt'));
    $this->assertSame(['ai_agent:list_config_entities' => TRUE], $agent->get('tools'));
    $this->assertSame(['ai_agent:list_config_entities'], array_keys($agent->get('tool_settings')));
    $this->assertSame(['ai_agent:list_config_entities'], array_keys($agent->get('tool_usage_limits')));
    $this->assertSame(['ai_agent:list_config_entities'], $this->getDefaultInformationToolIds($agent));
    $this->assertNotContains('ai_agents_tools_test', $agent->getDependencies()['module'] ?? []);

    $agent = AiAgent::load('only_removed_tool_agent');
    $this->assertNotNull($agent, 'The agent was not deleted.');
    $this->assertSame([], $agent->get('tools'));
    $this->assertSame([], $agent->get('tool_settings'));
    $this->assertSame([], $agent->get('tool_usage_limits'));
    $this->assertSame('', $agent->get('default_information_tools'));
  }

  /**
   * Tests uninstalling a module that is in the tool module dependencies.
   */
  public function testUninstallToolModuleDependency(): void {
    $this->createAgent('node_agent', [
      'ai_agent:get_content_type_info',
      'ai_agent:list_config_entities',
    ]);

    $this->assertContains('node', AiAgent::load('node_agent')->getDependencies()['module']);

    $this->container->get('module_installer')->uninstall(['node']);

    $agent = AiAgent::load('node_agent');
    $this->assertNotNull($agent, 'The agent was not deleted.');
    $this->assertSame(['ai_agent:list_config_entities' => TRUE], $agent->get('tools'));
    $this->assertSame(['ai_agent:list_config_entities'], array_keys($agent->get('tool_settings')));
    $this->assertSame(['ai_agent:list_config_entities'], array_keys($agent->get('tool_usage_limits')));
    $this->assertSame(['ai_agent:list_config_entities'], $this->getDefaultInformationToolIds($agent));
  }

  /**
   * Tests a stored module dependency that no tool definition matches.
   */
  public function testUninstallStaleDependency(): void {
    $this->createAgent('stale_agent', [
      'ai_agents_tools_test:missing_tool',
      'ai_agent:list_config_entities',
    ]);
    $this->config('ai_agents.ai_agent.stale_agent')
      ->set('dependencies.module', ['ai_agents', 'ai_agents_tools_test'])
      ->save();

    $this->container->get('module_installer')->uninstall(['ai_agents_tools_test']);

    $agent = AiAgent::load('stale_agent');
    $this->assertNotNull($agent, 'The agent was not deleted.');
    $this->assertSame([
      'ai_agents_tools_test:missing_tool' => TRUE,
      'ai_agent:list_config_entities' => TRUE,
    ], $agent->get('tools'));
    $this->assertNotContains('ai_agents_tools_test', $agent->getDependencies()['module'] ?? []);
  }

  /**
   * Tests default information tools that are a YAML list.
   */
  public function testUninstallWithListOfDefaultInformationTools(): void {
    $this->createAgent('list_agent', [
      'ai_agents_tools_test:dummy_tool',
      'ai_agent:list_config_entities',
    ]);
    $agent = AiAgent::load('list_agent');
    $entries = array_values(Yaml::decode($agent->get('default_information_tools')));
    $agent->set('default_information_tools', Yaml::encode($entries))->save();

    $this->container->get('module_installer')->uninstall(['ai_agents_tools_test']);

    $entries = Yaml::decode(AiAgent::load('list_agent')->get('default_information_tools'));
    $this->assertTrue(array_is_list($entries));
    $this->assertSame(['ai_agent:list_config_entities'], array_column($entries, 'tool'));
  }

  /**
   * Tests default information tools that are not valid YAML.
   */
  public function testUninstallWithInvalidDefaultInformationTools(): void {
    $this->createAgent('invalid_yaml_agent', [
      'ai_agents_tools_test:dummy_tool',
      'ai_agent:list_config_entities',
    ]);
    $invalid_yaml = "info:\n  tool: [ai_agents_tools_test:dummy_tool\n";
    AiAgent::load('invalid_yaml_agent')
      ->set('default_information_tools', $invalid_yaml)
      ->save();

    $this->container->get('module_installer')->uninstall(['ai_agents_tools_test']);

    $agent = AiAgent::load('invalid_yaml_agent');
    $this->assertNotNull($agent, 'The agent was not deleted.');
    $this->assertSame(['ai_agent:list_config_entities' => TRUE], $agent->get('tools'));
    $this->assertSame($invalid_yaml, $agent->get('default_information_tools'));
  }

  /**
   * Tests a removed tool that the agent uses only as default information.
   */
  public function testUninstallInformationToolOnly(): void {
    $this->createAgent('information_agent', ['ai_agent:list_config_entities']);
    $agent = AiAgent::load('information_agent');
    $entries = Yaml::decode($agent->get('default_information_tools'));
    $entries['removed'] = [
      'label' => 'Removed',
      'description' => 'Information from a tool that is not in tools',
      'tool' => 'ai_agents_tools_test:dummy_tool',
      'parameters' => [],
    ];
    $agent->set('default_information_tools', Yaml::encode($entries))->save();

    $this->assertContains('ai_agents_tools_test', AiAgent::load('information_agent')->getDependencies()['module']);

    $this->container->get('module_installer')->uninstall(['ai_agents_tools_test']);

    $agent = AiAgent::load('information_agent');
    $this->assertNotNull($agent, 'The agent was not deleted.');
    $this->assertSame(['ai_agent:list_config_entities' => TRUE], $agent->get('tools'));
    $this->assertSame(['ai_agent:list_config_entities'], $this->getDefaultInformationToolIds($agent));
    $this->assertNotContains('ai_agents_tools_test', $agent->getDependencies()['module'] ?? []);
  }

  /**
   * Tests that agent overrides lose the tools of an uninstalled module.
   */
  public function testUninstallOverrideTools(): void {
    $this->createAgent('parent_agent', ['ai_agent:list_config_entities']);
    $this->createAgent('orphan_parent_agent', ['ai_agent:list_config_entities']);
    AiAgentOverride::create([
      'id' => 'tool_override',
      'label' => 'Tool override',
      'parent_agent' => 'parent_agent',
      'tools_add' => ['ai_agents_tools_test:dummy_tool', 'ai_agent:list_config_entities'],
      'tool_settings' => [
        'ai_agents_tools_test:dummy_tool' => ['require_usage' => TRUE],
        'ai_agent:list_config_entities' => ['return_directly' => FALSE],
      ],
      'tool_usage_limits' => [
        'ai_agents_tools_test:dummy_tool' => [],
        'ai_agent:list_config_entities' => [],
      ],
    ])->save();
    // Removing a tool does not need its plugin, so this override does not
    // depend on the module, and the uninstall does not change it.
    AiAgentOverride::create([
      'id' => 'remove_override',
      'label' => 'Remove override',
      'parent_agent' => 'parent_agent',
      'tools_remove' => ['ai_agents_tools_test:dummy_tool'],
    ])->save();
    // An override that must fail without its parent, and whose parent is
    // gone, cannot be saved. Core deletes it, and the uninstall works.
    AiAgentOverride::create([
      'id' => 'orphan_override',
      'label' => 'Orphan override',
      'parent_agent' => 'orphan_parent_agent',
      'fail_if_parent_missing' => TRUE,
      'tools_add' => ['ai_agents_tools_test:dummy_tool'],
    ])->save();
    AiAgent::load('orphan_parent_agent')->delete();
    $this->assertNotNull(AiAgentOverride::load('orphan_override'));

    $this->assertContains('ai_agents_tools_test', AiAgentOverride::load('tool_override')->getDependencies()['module']);
    $this->assertNotContains('ai_agents_tools_test', AiAgentOverride::load('remove_override')->getDependencies()['module'] ?? []);
    $changes = $this->container->get('config.manager')
      ->getConfigEntitiesToChangeOnDependencyRemoval('module', ['ai_agents_tools_test']);
    $ids = static fn (array $entities): array => array_map(static fn ($entity): string => $entity->getConfigDependencyName(), $entities);
    $this->assertContains('ai_agents.ai_agent_override.tool_override', $ids($changes['update']));
    $this->assertSame(['ai_agents.ai_agent_override.orphan_override'], $ids($changes['delete']));

    $this->container->get('module_installer')->uninstall(['ai_agents_tools_test']);

    $override = AiAgentOverride::load('tool_override');
    $this->assertNotNull($override, 'The override was not deleted.');
    $this->assertSame(['ai_agent:list_config_entities'], $override->getToolsToAdd());
    $this->assertSame(['ai_agent:list_config_entities'], array_keys($override->getToolSettings()));
    // Usage limits do not need the plugin, so the override keeps them.
    $this->assertSame(['ai_agents_tools_test:dummy_tool', 'ai_agent:list_config_entities'], array_keys($override->getToolUsageLimits()));
    $this->assertNotContains('ai_agents_tools_test', $override->getDependencies()['module'] ?? []);
    $this->assertSame(['ai_agents_tools_test:dummy_tool'], AiAgentOverride::load('remove_override')->getToolsToRemove());
    $this->assertNull(AiAgentOverride::load('orphan_override'));

    // The overrides do not add the removed tool back at run time.
    $agent = $this->container->get('ai_agents.override_applier')
      ->applyOverrides(AiAgent::load('parent_agent'));
    $this->assertSame(['ai_agent:list_config_entities' => TRUE], $agent->get('tools'));
    $this->assertSame(['ai_agent:list_config_entities'], array_keys($agent->get('tool_settings')));
    // The usage limits of the removed tool can stay, but they are not used,
    // because the tool is not in the tools of the agent.
    $this->assertSame([
      'ai_agent:list_config_entities',
      'ai_agents_tools_test:dummy_tool',
    ], array_keys($agent->get('tool_usage_limits')));
  }

  /**
   * Tests a removed tool that the agent has only in its tool settings.
   */
  public function testUninstallToolSettingsOnly(): void {
    $this->createAgent('settings_agent', ['ai_agent:list_config_entities']);
    $agent = AiAgent::load('settings_agent');
    $tool_settings = $agent->get('tool_settings');
    $tool_settings['ai_agents_tools_test:dummy_tool'] = ['require_usage' => TRUE];
    $agent->set('tool_settings', $tool_settings)->save();

    $this->assertContains('ai_agents_tools_test', AiAgent::load('settings_agent')->getDependencies()['module']);

    $this->container->get('module_installer')->uninstall(['ai_agents_tools_test']);

    $agent = AiAgent::load('settings_agent');
    $this->assertNotNull($agent, 'The agent was not deleted.');
    $this->assertSame(['ai_agent:list_config_entities'], array_keys($agent->get('tool_settings')));
    // The run-time check of required tools does not load the removed plugin.
    $wrapper = $this->container->get('plugin.manager.ai_agents')->createInstance('settings_agent');
    $this->assertSame([], $wrapper->allRequiredToolsRan());
  }

  /**
   * Tests that an override keeps the tools that it removes or limits.
   */
  public function testUninstallKeepsOverrideToolRemovals(): void {
    $this->createAgent('node_parent_agent', ['ai_agent:list_config_entities']);
    // All three tools need the node module. The override depends on node
    // because of the tool that it adds, removes another one and limits a
    // third one.
    $limit = [
      'data_name' => [
        'action' => 'force_value',
        'hide_property' => TRUE,
        'values' => ['article'],
      ],
    ];
    AiAgentOverride::create([
      'id' => 'mixed_override',
      'label' => 'Mixed override',
      'parent_agent' => 'node_parent_agent',
      'tools_add' => ['ai_agent:get_content_type_info'],
      'tools_remove' => ['ai_agent:edit_content_type'],
      'tool_usage_limits' => ['ai_agent:create_content_type' => $limit],
    ])->save();

    $this->container->get('module_installer')->uninstall(['node']);

    $override = AiAgentOverride::load('mixed_override');
    $this->assertNotNull($override, 'The override was not deleted.');
    $this->assertSame([], $override->getToolsToAdd());
    $this->assertSame(['ai_agent:edit_content_type'], $override->getToolsToRemove());
    $this->assertSame(['ai_agent:create_content_type' => $limit], $override->getToolUsageLimits());

    // Install the module again and enable both tools on the parent agent. The
    // override still removes the one and limits the other.
    $this->container->get('module_installer')->install(['node']);
    $agent = AiAgent::load('node_parent_agent');
    $agent->set('tools', [
      'ai_agent:list_config_entities' => TRUE,
      'ai_agent:edit_content_type' => TRUE,
      'ai_agent:create_content_type' => TRUE,
    ])->save();
    $agent = $this->container->get('ai_agents.override_applier')->applyOverrides($agent);
    $this->assertArrayNotHasKey('ai_agent:edit_content_type', $agent->get('tools'));
    $this->assertArrayHasKey('ai_agent:create_content_type', $agent->get('tools'));
    $this->assertSame($limit, $agent->get('tool_usage_limits')['ai_agent:create_content_type']);
  }

  /**
   * Tests an orphan override that has third-party settings of the module.
   */
  public function testUninstallOrphanOverrideWithThirdPartySettings(): void {
    $this->createAgent('orphan_parent_agent', ['ai_agent:list_config_entities']);
    $override = AiAgentOverride::create([
      'id' => 'third_party_override',
      'label' => 'Third-party override',
      'parent_agent' => 'orphan_parent_agent',
      'fail_if_parent_missing' => TRUE,
    ]);
    $override->setThirdPartySetting('ai_agents_tools_test', 'example', TRUE);
    $override->save();
    AiAgent::load('orphan_parent_agent')->delete();

    $this->assertContains('ai_agents_tools_test', AiAgentOverride::load('third_party_override')->getDependencies()['module']);

    // Core cannot save this override, so it must delete it instead of
    // stopping the uninstall.
    $this->container->get('module_installer')->uninstall(['ai_agents_tools_test']);

    $this->assertNull(AiAgentOverride::load('third_party_override'));
  }

  /**
   * Tests that the post-update adds the new tool dependencies.
   */
  public function testPostUpdateAddsToolDependencies(): void {
    $this->createAgent('information_agent', ['ai_agent:list_config_entities']);
    $this->createAgent('orphan_parent_agent', ['ai_agent:list_config_entities']);
    $agent = AiAgent::load('information_agent');
    $entries = Yaml::decode($agent->get('default_information_tools'));
    $entries['removed'] = [
      'label' => 'Removed',
      'description' => 'Information from a tool that is not in tools',
      'tool' => 'ai_agents_tools_test:dummy_tool',
      'parameters' => [],
    ];
    $agent->set('default_information_tools', Yaml::encode($entries))->save();
    $this->createAgent('settings_agent', ['ai_agent:list_config_entities']);
    $agent = AiAgent::load('settings_agent');
    $tool_settings = $agent->get('tool_settings');
    $tool_settings['ai_agents_tools_test:dummy_tool'] = ['require_usage' => TRUE];
    $agent->set('tool_settings', $tool_settings)->save();
    AiAgentOverride::create([
      'id' => 'tool_override',
      'label' => 'Tool override',
      'parent_agent' => 'information_agent',
      'tools_add' => ['ai_agents_tools_test:dummy_tool'],
    ])->save();
    AiAgentOverride::create([
      'id' => 'orphan_override',
      'label' => 'Orphan override',
      'parent_agent' => 'orphan_parent_agent',
      'fail_if_parent_missing' => TRUE,
      'tools_add' => ['ai_agents_tools_test:dummy_tool'],
    ])->save();
    AiAgent::load('orphan_parent_agent')->delete();
    // Store the dependencies as the code before this fix calculated them.
    foreach (['information_agent', 'settings_agent'] as $id) {
      $this->config('ai_agents.ai_agent.' . $id)
        ->set('dependencies', ['module' => ['ai_agents']])
        ->save();
    }
    foreach (['tool_override', 'orphan_override'] as $id) {
      $this->config('ai_agents.ai_agent_override.' . $id)
        ->set('dependencies', [])
        ->save();
    }

    $path = $this->container->get('extension.list.module')->getPath('ai_agents');
    require_once $this->root . '/' . $path . '/ai_agents.post_update.php';
    ai_agents_post_update_tool_dependencies();

    $this->assertContains('ai_agents_tools_test', $this->config('ai_agents.ai_agent.information_agent')->get('dependencies.module'));
    $this->assertContains('ai_agents_tools_test', $this->config('ai_agents.ai_agent.settings_agent')->get('dependencies.module'));
    $this->assertContains('ai_agents_tools_test', $this->config('ai_agents.ai_agent_override.tool_override')->get('dependencies.module'));
    // The orphan override cannot be saved. The post-update logs it and goes
    // on with the other entities.
    $this->assertSame([], $this->config('ai_agents.ai_agent_override.orphan_override')->get('dependencies'));
  }

  /**
   * Creates an agent that uses the tools in all tool properties.
   *
   * @param string $id
   *   The agent ID.
   * @param string[] $tool_ids
   *   The tool plugin IDs.
   */
  private function createAgent(string $id, array $tool_ids): void {
    $tools = $tool_settings = $tool_usage_limits = $default_information_tools = [];
    foreach ($tool_ids as $delta => $tool_id) {
      $tools[$tool_id] = TRUE;
      $tool_settings[$tool_id] = ['return_directly' => FALSE];
      $tool_usage_limits[$tool_id] = [
        'input' => [
          'action' => '',
          'hide_property' => FALSE,
          'values' => [],
        ],
      ];
      $default_information_tools['info_' . $delta] = [
        'label' => 'Information ' . $delta,
        'description' => 'Information from ' . $tool_id,
        'tool' => $tool_id,
        'parameters' => [],
      ];
    }

    AiAgent::create([
      'id' => $id,
      'label' => $id,
      'description' => 'Agent for dependency removal tests.',
      'system_prompt' => 'Instructions for ' . $id . '.',
      'tools' => $tools,
      'tool_settings' => $tool_settings,
      'tool_usage_limits' => $tool_usage_limits,
      'default_information_tools' => Yaml::encode($default_information_tools),
      'max_loops' => 3,
    ])->save();
  }

  /**
   * Gets the tool IDs used in the default information tools of an agent.
   *
   * @param \Drupal\ai_agents\Entity\AiAgent $agent
   *   The agent.
   *
   * @return string[]
   *   The tool plugin IDs.
   */
  private function getDefaultInformationToolIds(AiAgent $agent): array {
    $entries = Yaml::decode($agent->get('default_information_tools'));
    return array_values(array_column($entries, 'tool'));
  }

}
