<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_eca_interceptor\Kernel;

use Drupal\Component\Plugin\PluginManagerInterface;
use Drupal\eca\PluginManager\Action as EcaActionManager;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\Yaml\Yaml;

/**
 * Keeps the schema labels in step with the plugin labels.
 *
 * The plugin label is what a site builder sees in the modeler; the schema
 * label is what a developer reads when tracing config. They describe the same
 * plugin, so they must say the same thing. This test reads the shipped schema
 * file directly rather than resolving it through typed config, because an
 * entry that is missing altogether falls back to a generic definition and
 * would otherwise pass unnoticed.
 *
 * @group ai_eca_interceptor
 */
#[Group('ai_eca_interceptor')]
#[RunTestsInSeparateProcesses]
class ConfigSchemaLabelTest extends InterceptorKernelTestBase {

  /**
   * The parsed contents of the shipped schema file.
   *
   * @var array
   */
  protected array $schema;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $path = \Drupal::service('extension.list.module')->getPath('ai_eca_interceptor');
    $this->schema = Yaml::parseFile($path . '/config/schema/ai_eca_interceptor.schema.yml');
  }

  /**
   * Every interceptor action's schema label quotes its plugin label verbatim.
   */
  public function testActionLabels(): void {
    // ECA's action manager decorates the core one and hides ECA-only actions
    // from getDefinitions(), which is every action this module ships. The
    // decorated manager is the one that still lists them.
    $manager = \Drupal::service('plugin.manager.action');
    if ($manager instanceof EcaActionManager) {
      $manager = $manager->getDecoratedActionManager();
    }
    $definitions = $this->interceptorDefinitions($manager);
    $this->assertNotEmpty($definitions, 'No interceptor actions were discovered.');

    foreach ($definitions as $id => $definition) {
      $this->assertSchemaLabel(
        'action.configuration.' . $id,
        sprintf('Configuration for the "%s" action', (string) $definition['label']),
      );
    }
  }

  /**
   * Every interceptor condition's schema label matches its plugin label.
   *
   * Conditions follow a bare '<label>' pattern rather than the actions'
   * 'Configuration for the "..." action' form.
   */
  public function testConditionLabels(): void {
    $definitions = $this->interceptorDefinitions(\Drupal::service('plugin.manager.eca.condition'));
    $this->assertNotEmpty($definitions, 'No interceptor conditions were discovered.');

    foreach ($definitions as $id => $definition) {
      $this->assertSchemaLabel('eca.condition.plugin.' . $id, (string) $definition['label']);
    }
  }

  /**
   * Every interceptor event's schema label matches its plugin label.
   */
  public function testEventLabels(): void {
    $definitions = $this->interceptorDefinitions(\Drupal::service('plugin.manager.eca.event'));
    $this->assertNotEmpty($definitions, 'No interceptor events were discovered.');

    foreach ($definitions as $id => $definition) {
      $this->assertSchemaLabel('eca.event.plugin.' . $id, (string) $definition['label']);
    }
  }

  /**
   * Returns the definitions this module provides, keyed by plugin id.
   *
   * @param \Drupal\Component\Plugin\PluginManagerInterface $manager
   *   The plugin manager to filter.
   *
   * @return array
   *   Definitions whose plugin id belongs to this module, sorted by id.
   */
  protected function interceptorDefinitions(PluginManagerInterface $manager): array {
    $definitions = array_filter(
      $manager->getDefinitions(),
      static fn (string $id): bool => str_starts_with($id, 'ai_eca_interceptor'),
      ARRAY_FILTER_USE_KEY,
    );
    ksort($definitions);
    return $definitions;
  }

  /**
   * Asserts the schema entry exists and carries the expected label.
   *
   * @param string $name
   *   The schema key, e.g. "action.configuration.ai_eca_interceptor_reroute".
   * @param string $expected
   *   The label the plugin definition implies.
   */
  protected function assertSchemaLabel(string $name, string $expected): void {
    $this->assertArrayHasKey($name, $this->schema, "The schema file declares no '$name' entry.");
    $this->assertSame(
      $expected,
      $this->schema[$name]['label'] ?? NULL,
      "The '$name' schema label has drifted from the plugin label.",
    );
  }

}
