<?php

declare(strict_types=1);

namespace Drupal\Tests\ai\Unit\Plugin\Validation\Constraint;

use Drupal\ai\Plugin\Validation\Constraint\ProviderModelDependencyConstraint;
use Drupal\ai\Plugin\Validation\Constraint\ProviderModelDependencyConstraintValidator;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Context\ExecutionContextInterface;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

/**
 * @coversDefaultClass \Drupal\ai\Plugin\Validation\Constraint\ProviderModelDependencyConstraintValidator
 * @group ai
 */
#[Group('ai')]
#[CoversMethod(\Drupal\ai\Plugin\Validation\Constraint\ProviderModelDependencyConstraintValidator::class, 'validate')]
class ProviderModelDependencyConstraintValidatorTest extends TestCase {

  /**
   * The validator instance.
   *
   * @var \Drupal\ai\Plugin\Validation\Constraint\ProviderModelDependencyConstraintValidator
   */
  protected $validator;

  /**
   * The constraint instance.
   *
   * @var \Drupal\ai\Plugin\Validation\Constraint\ProviderModelDependencyConstraint
   */
  protected $constraint;

  /**
   * The execution context mock.
   *
   * @var \Symfony\Component\Validator\Context\ExecutionContextInterface|\PHPUnit\Framework\MockObject\MockObject
   */
  protected $context;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->validator = new ProviderModelDependencyConstraintValidator();
    $this->constraint = new ProviderModelDependencyConstraint();
    $this->context = $this->createMock(ExecutionContextInterface::class);

    // Use reflection to set the protected context property.
    $reflection = new \ReflectionClass($this->validator);
    $property = $reflection->getProperty('context');
    $property->setValue($this->validator, $this->context);
  }

  /**
   * @covers ::validate
   */
  #[Test]
  public function testValidateWithBothFieldsSet(): void {
    $value = [
      'provider' => 'openai',
      'model' => 'gpt-4',
    ];

    $this->context->expects($this->never())->method('addViolation');
    $this->validator->validate($value, $this->constraint);
  }

  /**
   * @covers ::validate
   */
  #[Test]
  public function testValidateWithNeitherFieldSet(): void {
    $value = [
      'use_default' => TRUE,
    ];

    $this->context->expects($this->never())->method('addViolation');
    $this->validator->validate($value, $this->constraint);
  }

  /**
   * @covers ::validate
   */
  #[Test]
  public function testValidateWithEmptyArray(): void {
    $value = [];

    $this->context->expects($this->never())->method('addViolation');
    $this->validator->validate($value, $this->constraint);
  }

  /**
   * @covers ::validate
   */
  #[Test]
  public function testValidateWithModelButNoProvider(): void {
    $value = [
      'model' => 'gpt-4',
    ];

    $this->context->expects($this->once())
      ->method('addViolation')
      ->with($this->constraint->message);

    $this->validator->validate($value, $this->constraint);
  }

  /**
   * @covers ::validate
   */
  #[Test]
  public function testValidateWithProviderButNoModel(): void {
    $value = [
      'provider' => 'openai',
    ];

    $this->context->expects($this->once())
      ->method('addViolation')
      ->with($this->constraint->message);

    $this->validator->validate($value, $this->constraint);
  }

  /**
   * @covers ::validate
   */
  #[Test]
  public function testValidateWithEmptyStrings(): void {
    $value = [
      'provider' => '',
      'model' => '',
    ];

    $this->context->expects($this->never())->method('addViolation');
    $this->validator->validate($value, $this->constraint);
  }

  /**
   * @covers ::validate
   */
  #[Test]
  public function testValidateWithNullValue(): void {
    $this->context->expects($this->never())->method('addViolation');
    $this->validator->validate(NULL, $this->constraint);
  }

  /**
   * @covers ::validate
   */
  #[Test]
  public function testValidateWithNonArrayValue(): void {
    $this->context->expects($this->never())->method('addViolation');
    $this->validator->validate('string', $this->constraint);
  }

  /**
   * @covers ::validate
   */
  #[Test]
  public function testValidateWithEmptyModelButSetProvider(): void {
    $value = [
      'provider' => 'openai',
      'model' => '',
    ];

    $this->context->expects($this->once())
      ->method('addViolation')
      ->with($this->constraint->message);

    $this->validator->validate($value, $this->constraint);
  }

  /**
   * @covers ::validate
   */
  #[Test]
  public function testValidateWithEmptyProviderButSetModel(): void {
    $value = [
      'provider' => '',
      'model' => 'gpt-4',
    ];

    $this->context->expects($this->once())
      ->method('addViolation')
      ->with($this->constraint->message);

    $this->validator->validate($value, $this->constraint);
  }

  /**
   * @covers ::validate
   */
  #[Test]
  public function testValidateWithNullProviderButSetModel(): void {
    $value = [
      'provider' => NULL,
      'model' => 'gpt-4',
    ];

    $this->context->expects($this->once())
      ->method('addViolation')
      ->with($this->constraint->message);

    $this->validator->validate($value, $this->constraint);
  }

  /**
   * @covers ::validate
   */
  #[Test]
  public function testValidateWithNullModelButSetProvider(): void {
    $value = [
      'provider' => 'openai',
      'model' => NULL,
    ];

    $this->context->expects($this->once())
      ->method('addViolation')
      ->with($this->constraint->message);

    $this->validator->validate($value, $this->constraint);
  }

}
