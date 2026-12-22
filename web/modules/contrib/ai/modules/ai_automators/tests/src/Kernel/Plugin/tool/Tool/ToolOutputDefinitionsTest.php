<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_automators\Kernel\Plugin\tool\Tool;

use Drupal\tool\Attribute\Tool;
use Drupal\tool\TypedData\OutputDefinitionInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the output definitions of the ai_automator tool plugins.
 *
 * @group ai_automators
 */
#[RunTestsInSeparateProcesses]
#[Group('ai_automators')]
class ToolOutputDefinitionsTest extends AutomatorToolTestBase {

  /**
   * Every output is a Tool API output definition with a description.
   *
   * @param string $plugin_id
   *   The tool plugin ID.
   */
  #[DataProvider('providerToolPluginIds')]
  public function testOutputDefinitions(string $plugin_id): void {
    $definition = $this->toolManager->getDefinition($plugin_id);

    // Check the outputs as declared on the plugin class. Tool API converts
    // deprecated core ContextDefinition outputs during discovery until
    // tool:1.0.0-rc1, so the discovered definition alone would not catch them.
    $attributes = (new \ReflectionClass($definition->getClass()))->getAttributes(Tool::class);
    $this->assertCount(1, $attributes);
    $declared = $attributes[0]->newInstance()->output_definitions;
    $this->assertNotEmpty($declared);
    foreach ($declared as $name => $output) {
      $this->assertInstanceOf(OutputDefinitionInterface::class, $output, sprintf('Output "%s" of %s is declared as a Tool API output definition.', $name, $plugin_id));
    }

    $outputs = $definition->getOutputDefinitions();
    $this->assertSame(array_keys($declared), array_keys($outputs));
    foreach ($outputs as $name => $output) {
      $this->assertNotEmpty((string) $output->getDescription(), sprintf('Output "%s" of %s has a description.', $name, $plugin_id));
    }
  }

  /**
   * Data provider for testOutputDefinitions().
   *
   * @return array<string, array{string}>
   *   The tool plugin IDs, keyed by plugin ID.
   */
  public static function providerToolPluginIds(): array {
    $ids = [
      'ai_automator:delete_automator',
      'ai_automator:get_automator',
      'ai_automator:list_automator_types',
      'ai_automator:list_automators',
      'ai_automator:list_tokens',
      'ai_automator:save_automator',
    ];
    return array_combine($ids, array_map(static fn (string $id): array => [$id], $ids));
  }

}
