<?php

namespace Drupal\Tests\search_api\Unit;

use Drupal\search_api\DataType\DataTypeInterface;
use Drupal\search_api\DataType\DataTypePluginManager;
use Drupal\search_api\Entity\Index;
use Drupal\search_api\Item\Field;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests functionality of the field class.
 *
 * @group search_api
 */
#[Group('search_api')]
#[CoversMethod(Field::class, 'addValue')]
#[CoversMethod(Field::class, 'setValues')]
class ItemFieldTest extends UnitTestCase {

  /**
   * The field object being tested.
   */
  protected Field $field;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $data_type = $this->createStub(DataTypeInterface::class);
    $data_type->method('getValue')
      ->willReturnCallback(function ($v) {
        return "*$v";
      });

    /** @var DataTypePluginManager|\PHPUnit\Framework\MockObject\Stub\Stub $data_type_manager */
    $data_type_manager = $this->createStub(DataTypePluginManager::class);
    $data_type_manager->method('hasDefinition')->willReturn(TRUE);
    $data_type_manager->method('createInstance')->willReturn($data_type);

    $index = new Index([], 'search_api_index');

    $this->field = (new Field($index, 'field'))
      ->setType('test')
      ->setDataTypeManager($data_type_manager);
  }

  /**
   * Tests setting the Values.
   */
  public function testSetValues(): void {
    $values = ['*foo', '*bar'];
    $this->field->setValues($values);
    $this->assertEquals($values, $this->field->getValues());
  }

  /**
   * Tests adding a value.
   *
   * Ensures that a string passed to addValue() is processed by the data type
   * plugin.
   */
  public function testAddValue(): void {
    $this->field->setValues(['*foo']);
    $this->field->addValue('bar');
    $this->assertEquals(['*foo', '*bar'], $this->field->getValues());
  }

}
