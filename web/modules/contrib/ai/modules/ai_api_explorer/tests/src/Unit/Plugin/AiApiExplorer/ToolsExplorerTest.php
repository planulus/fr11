<?php

declare(strict_types=1);

namespace Drupal\Tests\ai_api_explorer\Unit\Plugin\AiApiExplorer;

use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Plugin\Context\ContextDefinition;
use Drupal\Tests\UnitTestCase;
use Drupal\ai\Service\FunctionCalling\OverridableFunctionCallInterface;
use Drupal\ai\Utility\ContextDefinitionNormalizer;
use Drupal\ai_api_explorer\Plugin\AiApiExplorer\ToolsExplorer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests applying tool property limits in Tools Explorer.
 */
#[Group('ai_api_explorer')]
class ToolsExplorerTest extends UnitTestCase {

  /**
   * Provides supported property limits and their named constraint options.
   */
  public static function propertyLimits(): array {
    return [
      'force value' => ['force_value', ['FixedValue' => ['value' => 'node']]],
      'only allow' => ['only_allow', ['Choice' => ['choices' => ['node', 'media']]]],
    ];
  }

  /**
   * Tests that limits use named constraint options.
   *
   * Drupal 12 no longer accepts a constraint's default option without its
   * name, so the options must be keyed.
   */
  #[DataProvider('propertyLimits')]
  public function testPropertyLimits(string $action, array $expected_constraints): void {
    $definition = new ContextDefinition(data_type: 'string');
    $override = NULL;
    $tool = $this->createMock(OverridableFunctionCallInterface::class);
    $tool->method('getContextDefinition')->with('entity_type')->willReturn($definition);
    $tool->expects($this->once())
      ->method('setContextDefinitionOverride')
      ->with('entity_type', $this->callback(function (ContextDefinition $value) use (&$override): bool {
        $override = $value;
        return TRUE;
      }));

    $plugin = (new \ReflectionClass(ToolsExplorer::class))->newInstanceWithoutConstructor();
    (new \ReflectionMethod($plugin, 'applyLimits'))->invoke($plugin, $tool, [
      'entity_type' => ['action' => $action, 'values' => ['node', 'media']],
    ]);

    $this->assertInstanceOf(ContextDefinition::class, $override);
    $this->assertSame($expected_constraints, $override->getConstraints());
    // The shared definition of the tool is left alone.
    $this->assertSame([], $definition->getConstraints());

    $normalizer = new ContextDefinitionNormalizer($this->createStub(ModuleHandlerInterface::class));
    $schema = $normalizer->normalize(['entity_type' => $override])[0]->renderPropertyArray();
    if ($action === 'force_value') {
      $this->assertSame('node', $schema['const']);
      $this->assertSame('node', $override->getDefaultValue());
      $this->assertFalse($override->isRequired());
    }
    else {
      $this->assertSame(['node', 'media'], $schema['enum']);
    }
  }

}
