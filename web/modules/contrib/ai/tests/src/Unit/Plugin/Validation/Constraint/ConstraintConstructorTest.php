<?php

declare(strict_types=1);

namespace Drupal\Tests\ai\Unit\Plugin\Validation\Constraint;

use Drupal\Component\Plugin\Discovery\DiscoveryInterface;
use Drupal\Core\Validation\ConstraintFactory;
use Drupal\Tests\UnitTestCase;
use Drupal\ai\Plugin\Validation\Constraint\AiJsonSchemaConstraint;
use Drupal\ai\Plugin\Validation\Constraint\ComplexToolItemsConstraint;
use Drupal\ai\Plugin\Validation\Constraint\FixedValue;
use Drupal\ai\Plugin\Validation\Constraint\ValidJsonSchemaStructure;
use Drupal\ai\Plugin\Validation\Constraint\ValidStructuredOutputSchema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Validator\Exception\InvalidOptionsException;
use Symfony\Component\Validator\Exception\MissingOptionsException;

/**
 * Tests legacy and named construction of the AI constraints.
 *
 * @group ai
 */
#[Group('ai')]
class ConstraintConstructorTest extends UnitTestCase {

  /**
   * Provides configurable options for each AI constraint.
   */
  public static function constraintOptions(): array {
    return [
      'fixed value' => [FixedValue::class, ['value' => FALSE]],
      'complex tool items' => [ComplexToolItemsConstraint::class, ['value' => ['ExampleTool']]],
      'AI validator' => [AiJsonSchemaConstraint::class, ['schema' => ['type' => 'string']]],
      'JSON schema structure' => [ValidJsonSchemaStructure::class, ['checkAiConstraints' => FALSE]],
      'structured output schema' => [ValidStructuredOutputSchema::class, ['checkAiConstraints' => FALSE]],
    ];
  }

  /**
   * Tests that options survive both constructor calling conventions.
   *
   * @dataProvider constraintOptions
   */
  #[DataProvider('constraintOptions')]
  public function testLegacyAndNamedOptions(string $class, array $options): void {
    $options += [
      'message' => 'Custom validation message.',
      'groups' => ['custom'],
      'payload' => ['source' => 'test'],
    ];
    $legacy = new $class($options);
    $named = new $class(...$options);
    foreach ($options as $property => $value) {
      $this->assertSame($value, $legacy->$property);
      $this->assertSame($value, $named->$property);
    }
  }

  /**
   * Tests that Drupal's constraint factory can configure the constraints.
   *
   * @dataProvider constraintOptions
   */
  #[DataProvider('constraintOptions')]
  public function testConstraintFactory(string $class, array $options): void {
    $discovery = $this->createMock(DiscoveryInterface::class);
    $discovery->method('getDefinition')->with('test')->willReturn(['class' => $class]);
    $factory = new ConstraintFactory($discovery);
    $constraint = $factory->createInstance('test', $options);
    foreach ($options as $property => $value) {
      $this->assertSame($value, $constraint->$property);
    }
  }

  /**
   * Tests that explicit named options override legacy array options.
   *
   * @dataProvider constraintOptions
   */
  #[DataProvider('constraintOptions')]
  public function testNamedOptionsTakePrecedence(string $class, array $options): void {
    $constraint = new $class(
      options: $options + [
        'message' => 'Legacy message.',
        'groups' => ['legacy'],
        'payload' => 'legacy',
      ],
      message: 'Named message.',
      groups: ['named'],
      payload: 'named',
    );
    $this->assertSame('Named message.', $constraint->message);
    $this->assertSame(['named'], $constraint->groups);
    $this->assertSame('named', $constraint->payload);
  }

  /**
   * Tests that misspelled options are rejected instead of silently ignored.
   *
   * @dataProvider constraintOptions
   */
  #[DataProvider('constraintOptions')]
  public function testUnknownOptions(string $class, array $options): void {
    $this->expectException(InvalidOptionsException::class);
    new $class($options + ['unknown' => TRUE]);
  }

  /**
   * Provides constraints with a required value.
   */
  public static function valueConstraints(): array {
    return [[FixedValue::class], [ComplexToolItemsConstraint::class]];
  }

  /**
   * Tests legacy scalar shorthand and values that could be mistaken as absent.
   *
   * @dataProvider valueConstraints
   */
  #[DataProvider('valueConstraints')]
  public function testValueOptions(string $class): void {
    $this->assertSame('node', (new $class('node'))->value);
    foreach ([NULL, FALSE, 0, '', [], ['ExampleTool']] as $value) {
      $this->assertSame($value, (new $class(['value' => $value]))->value);
      $this->assertSame($value, (new $class(value: $value))->value);
    }
    $this->assertSame('named', (new $class(['value' => 'legacy'], value: 'named'))->value);
  }

  /**
   * Tests that omitting a required value still raises an exception.
   *
   * @dataProvider valueConstraints
   */
  #[DataProvider('valueConstraints')]
  public function testMissingValue(string $class): void {
    $this->expectException(MissingOptionsException::class);
    new $class();
  }

  /**
   * Tests that default options remain unchanged.
   */
  public function testDefaults(): void {
    foreach ([ValidJsonSchemaStructure::class, ValidStructuredOutputSchema::class] as $class) {
      $constraint = new $class();
      $this->assertTrue($constraint->checkAiConstraints);
      $this->assertSame(['Default'], $constraint->groups);
      $this->assertNull($constraint->payload);
    }
    $this->assertFalse(isset((new AiJsonSchemaConstraint())->schema));
  }

}
