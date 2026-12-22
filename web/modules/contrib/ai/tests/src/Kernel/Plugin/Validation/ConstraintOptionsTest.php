<?php

declare(strict_types=1);

namespace Drupal\Tests\ai\Kernel\Plugin\Validation;

use Drupal\KernelTests\KernelTestBase;
use Drupal\ai\Plugin\Validation\Constraint\AiJsonSchemaConstraint;
use Drupal\ai\Plugin\Validation\Constraint\ComplexToolItemsConstraint;
use Drupal\ai\Plugin\Validation\Constraint\FixedValue;
use Drupal\ai\Plugin\Validation\Constraint\ValidJsonSchemaStructure;
use Drupal\ai\Plugin\Validation\Constraint\ValidStructuredOutputSchema;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that the AI constraint plugins accept their options.
 *
 * Drupal 11.4 and later pass constraint options as named arguments, older
 * versions pass them as a single array. Both must keep working.
 *
 * @group ai
 */
#[Group('ai')]
#[RunTestsInSeparateProcesses]
class ConstraintOptionsTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'ai',
    'file',
    'key',
    'system',
  ];

  /**
   * Tests creating the constraints through the constraint manager.
   */
  public function testConstraintManager(): void {
    $constraint_manager = $this->container->get('validation.constraint');

    $fixed_value = $constraint_manager->create('FixedValue', ['value' => 'node']);
    $this->assertInstanceOf(FixedValue::class, $fixed_value);
    $this->assertSame('node', $fixed_value->value);

    $complex = $constraint_manager->create('ComplexToolItems', ['value' => 'Drupal\ai\Example']);
    $this->assertInstanceOf(ComplexToolItemsConstraint::class, $complex);
    $this->assertSame('Drupal\ai\Example', $complex->value);

    $schema = ['type' => 'object'];
    $ai_validator = $constraint_manager->create('AiValidator', ['schema' => $schema]);
    $this->assertInstanceOf(AiJsonSchemaConstraint::class, $ai_validator);
    $this->assertSame($schema, $ai_validator->schema);

    $structure = $constraint_manager->create('ValidJsonSchemaStructure', ['checkAiConstraints' => FALSE]);
    $this->assertInstanceOf(ValidJsonSchemaStructure::class, $structure);
    $this->assertFalse($structure->checkAiConstraints);

    $output_schema = $constraint_manager->create('ValidStructuredOutputSchema', ['message' => 'Custom']);
    $this->assertInstanceOf(ValidStructuredOutputSchema::class, $output_schema);
    $this->assertSame('Custom', $output_schema->message);
    $this->assertTrue($output_schema->checkAiConstraints);
  }

  /**
   * Tests the legacy option formats used before Drupal 11.4.
   */
  public function testLegacyOptions(): void {
    $this->assertSame('node', (new FixedValue('node'))->value);
    $this->assertSame('node', (new FixedValue(['value' => 'node']))->value);
    $this->assertSame(['a', 'b'], (new ComplexToolItemsConstraint(['a', 'b']))->value);
    $this->assertSame('a', (new ComplexToolItemsConstraint(['value' => 'a']))->value);
    $this->assertSame('schema', (new AiJsonSchemaConstraint(['schema' => 'schema']))->schema);
    $this->assertFalse((new ValidJsonSchemaStructure(['checkAiConstraints' => FALSE]))->checkAiConstraints);
    $this->assertSame('Custom', (new ValidStructuredOutputSchema(['message' => 'Custom']))->message);
  }

  /**
   * Tests that the FixedValue constraint validates against its value.
   */
  public function testFixedValueValidation(): void {
    $typed_data_manager = $this->container->get('typed_data_manager');
    $definition = $typed_data_manager->createDataDefinition('string')
      ->addConstraint('FixedValue', ['value' => 'node']);

    $this->assertCount(0, $typed_data_manager->create($definition, 'node')->validate());
    $this->assertCount(1, $typed_data_manager->create($definition, 'page')->validate());
  }

}
