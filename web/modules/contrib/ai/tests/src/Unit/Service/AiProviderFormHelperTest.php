<?php

declare(strict_types=1);

namespace Drupal\Tests\ai\Unit\Service;

use Drupal\Tests\UnitTestCase;
use Drupal\ai\Element\AiProviderConfiguration;
use Drupal\ai\Service\AiProviderFormHelper;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the mapping of provider schema types to form element types.
 */
#[Group('ai')]
#[CoversClass(AiProviderFormHelper::class)]
#[CoversClass(AiProviderConfiguration::class)]
class AiProviderFormHelperTest extends UnitTestCase {

  /**
   * Provides schema definitions and the form type they map to.
   *
   * @return array<string, array{array<string, mixed>, string}>
   *   The definition and the expected form element type.
   */
  public static function schemaTypeProvider(): array {
    return [
      'integer' => [['type' => 'integer'], 'number'],
      'int' => [['type' => 'int'], 'number'],
      'float' => [['type' => 'float'], 'number'],
      'boolean' => [['type' => 'boolean'], 'checkbox'],
      'string' => [['type' => 'string'], 'textfield'],
      'string_long' => [['type' => 'string_long'], 'textarea'],
      'options constraint' => [
        ['type' => 'integer', 'constraints' => ['options' => [1, 2]]],
        'select',
      ],
    ];
  }

  /**
   * Tests the mapping in the form helper.
   *
   * @param array<string, mixed> $definition
   *   The schema definition.
   * @param string $expected
   *   The expected form element type.
   */
  #[DataProvider('schemaTypeProvider')]
  public function testFormHelperMapping(array $definition, string $expected): void {
    $helper = (new \ReflectionClass(AiProviderFormHelper::class))->newInstanceWithoutConstructor();
    $this->assertSame($expected, $helper->mapSchemaTypeToFormType($definition));
  }

  /**
   * Tests the mapping in the provider configuration element.
   *
   * @param array<string, mixed> $definition
   *   The schema definition.
   * @param string $expected
   *   The expected form element type.
   */
  #[DataProvider('schemaTypeProvider')]
  public function testElementMapping(array $definition, string $expected): void {
    $method = new \ReflectionMethod(AiProviderConfiguration::class, 'mapSchemaTypeToFormType');
    $this->assertSame($expected, $method->invoke(NULL, $definition));
  }

}
