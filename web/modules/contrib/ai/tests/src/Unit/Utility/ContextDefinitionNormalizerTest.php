<?php

declare(strict_types=1);

namespace Drupal\Tests\ai\Unit\Utility;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Component\Plugin\Factory\FactoryInterface;
use Drupal\Core\Plugin\Context\ContextDefinition;
use Drupal\Tests\UnitTestCase;
use Drupal\ai\OperationType\Chat\Tools\ToolsFunctionInput;
use Drupal\ai\OperationType\Chat\Tools\ToolsPropertyInput;
use Drupal\ai\Service\FunctionCalling\FunctionCallInterface;
use Drupal\ai\Service\FunctionCalling\FunctionCallPluginManager;
use Drupal\ai\Utility\ContextDefinitionNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests tool schemas generated from legacy and named constraint options.
 *
 * @group ai
 */
#[Group('ai')]
class ContextDefinitionNormalizerTest extends UnitTestCase {

  /**
   * Provides the legacy and named option formats.
   */
  public static function optionFormats(): array {
    return ['legacy' => [FALSE], 'named' => [TRUE]];
  }

  /**
   * Skips the test if ContextDefinition only accepts an array of options.
   *
   * Drupal 12 declares addConstraint(string $constraint_name, ?array $options),
   * so a single value like 'node' is a TypeError there.
   */
  private function skipIfOptionsMustBeArray(): void {
    $type = (new \ReflectionMethod(ContextDefinition::class, 'addConstraint'))->getParameters()[1]->getType();
    if ((string) $type === '?array') {
      $this->markTestSkipped('Drupal 12 only accepts constraint options as an array.');
    }
  }

  /**
   * Tests that fixed values retain their JSON Schema constant.
   *
   * @dataProvider optionFormats
   */
  #[DataProvider('optionFormats')]
  public function testFixedValue(bool $named): void {
    if (!$named) {
      $this->skipIfOptionsMustBeArray();
    }
    $definition = new ContextDefinition(
      data_type: 'string',
      constraints: ['FixedValue' => $named ? ['value' => 'node'] : 'node'],
    );
    $normalizer = new ContextDefinitionNormalizer($this->createStub(ModuleHandlerInterface::class));
    $schema = $normalizer->normalize(['entity_type' => $definition])[0]->renderPropertyArray();
    $this->assertSame('string', $schema['type']);
    $this->assertSame('node', $schema['const']);
    $this->assertSame(['node'], $schema['enum']);
  }

  /**
   * Tests that allowed choices retain their JSON Schema enumeration.
   *
   * @dataProvider optionFormats
   */
  #[DataProvider('optionFormats')]
  public function testChoice(bool $named): void {
    $choices = ['article', 'page', 'blog'];
    $definition = new ContextDefinition(
      data_type: 'string',
      constraints: ['Choice' => $named ? ['choices' => $choices] : $choices],
    );
    $normalizer = new ContextDefinitionNormalizer($this->createStub(ModuleHandlerInterface::class));
    $schema = $normalizer->normalize(['bundle' => $definition])[0]->renderPropertyArray();
    $this->assertSame('string', $schema['type']);
    $this->assertSame($choices, $schema['enum']);
  }

  /**
   * Tests that nested tools retain their object schema and required properties.
   *
   * @dataProvider optionFormats
   */
  #[DataProvider('optionFormats')]
  public function testComplexToolItems(bool $named): void {
    if (!$named) {
      $this->skipIfOptionsMustBeArray();
    }
    $function = new ToolsFunctionInput('nested_tool');
    $function->setProperties([new ToolsPropertyInput('title', ['type' => 'string', 'required' => TRUE])]);
    $tool = $this->createStub(FunctionCallInterface::class);
    $tool->method('normalize')->willReturn($function);
    $manager = new FunctionCallPluginManager(
      new \ArrayObject(),
      $this->createStub(CacheBackendInterface::class),
      $this->createStub(ModuleHandlerInterface::class),
    );
    (new \ReflectionProperty($manager, 'definitions'))->setValue($manager, [
      'example' => ['id' => 'example', 'class' => 'ExampleTool'],
    ]);
    $factory = $this->createMock(FactoryInterface::class);
    $factory->expects($this->once())->method('createInstance')->with('example', [])->willReturn($tool);
    (new \ReflectionProperty($manager, 'factory'))->setValue($manager, $factory);
    $container = new ContainerBuilder();
    $container->set('plugin.manager.ai.function_calls', $manager);
    \Drupal::setContainer($container);

    $definition = new ContextDefinition(
      data_type: 'list',
      constraints: ['ComplexToolItems' => $named ? ['value' => 'ExampleTool'] : 'ExampleTool'],
    );
    $normalizer = new ContextDefinitionNormalizer($this->createStub(ModuleHandlerInterface::class));
    $schema = $normalizer->normalize(['items' => $definition])[0]->renderPropertyArray();
    $this->assertSame('array', $schema['type']);
    $this->assertSame('object', $schema['items']['type']);
    $this->assertSame('string', $schema['items']['properties']['title']['type']);
    $this->assertSame(['title'], $schema['items']['required']);
  }

}
