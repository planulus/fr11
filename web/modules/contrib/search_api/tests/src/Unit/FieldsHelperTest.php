<?php

namespace Drupal\Tests\search_api\Unit;

use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeBundleInfoInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\TypedData\ComplexDataDefinitionInterface;
use Drupal\Core\TypedData\ComplexDataInterface;
use Drupal\Core\TypedData\DataDefinitionInterface;
use Drupal\Core\TypedData\TypedDataInterface;
use Drupal\search_api\Utility\DataTypeHelperInterface;
use Drupal\search_api\Utility\FieldsHelper;
use Drupal\search_api\Utility\ThemeSwitcherInterface;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the fields helper utility class.
 *
 * @group search_api
 */
#[Group('search_api')]
#[CoversMethod(FieldsHelper::class, 'extractFieldValues')]
class FieldsHelperTest extends UnitTestCase {

  /**
   * The field object being tested.
   */
  protected FieldsHelper $fieldsHelper;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $entity_type_manager = $this->createStub(EntityTypeManagerInterface::class);
    $entity_field_manager = $this->createStub(EntityFieldManagerInterface::class);
    $entity_type_info = $this->createStub(EntityTypeBundleInfoInterface::class);
    $data_type_helper = $this->createStub(DataTypeHelperInterface::class);
    $theme_switcher = $this->createStub(ThemeSwitcherInterface::class);
    $this->fieldsHelper = new FieldsHelper(
      $entity_type_manager,
      $entity_field_manager,
      $entity_type_info,
      $data_type_helper,
      $theme_switcher,
    );
  }

  /**
   * Tests extracting field values.
   */
  public function testExtractFieldValues(): void {
    $field_data = $this->createStub(ComplexDataInterface::class);

    $field_data_definition = $this->createStub(ComplexDataDefinitionInterface::class);
    $field_data_definition->method('isList')->willReturn(FALSE);

    $field_data_definition->method('getMainPropertyName')->willReturn('value');

    $field_data->method('getDataDefinition')->willReturn($field_data_definition);

    $value_definition = $this->createStub(DataDefinitionInterface::class);
    $value_definition->method('isList')->willReturn(FALSE);

    $value = $this->createStub(TypedDataInterface::class);
    $value->method('getValue')->willReturn('asd');

    $value->method('getDataDefinition')->willReturn($value_definition);

    // Stub variants for with and without computed data.
    $field_data->method('getProperties')->willReturnMap([
      [FALSE, []],
      [TRUE, ['value' => $value]],
    ]);

    $this->assertEquals(['asd'], $this->fieldsHelper->extractFieldValues($field_data));
  }

}
