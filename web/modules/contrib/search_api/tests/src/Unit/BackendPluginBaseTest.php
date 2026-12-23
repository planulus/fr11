<?php

namespace Drupal\Tests\search_api\Unit;

use Drupal\search_api\Backend\BackendPluginBase;
use Drupal\search_api\IndexInterface;
use Drupal\search_api\Query\QueryInterface;
use Drupal\search_api_test\Plugin\search_api\backend\TestBackend;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests methods provided by the backend plugin base class.
 *
 * @group search_api
 */
#[Group('search_api')]
#[CoversMethod(BackendPluginBase::class, 'getQueryFulltextFields')]
class BackendPluginBaseTest extends UnitTestCase {

  /**
   * Tests whether fulltext fields are correctly extracted from queries.
   *
   * @param string[]|null $query_fields
   *   The fulltext fields set explicitly on the query, if any.
   * @param string[] $expected
   *   The field IDs that are expected to be returned.
   *
   * @dataProvider getQueryFulltextFieldsDataProvider
   */
  #[DataProvider('getQueryFulltextFieldsDataProvider')]
  public function testGetQueryFulltextFields($query_fields, array $expected): void {
    $index = $this->createStub(IndexInterface::class);
    $index->method('getFulltextFields')->willReturn(['field1', 'field2']);

    $query = $this->createStub(QueryInterface::class);
    $query->method('getFulltextFields')->willReturn($query_fields);
    $query->method('getIndex')->willReturn($index);

    $backend = new TestBackend([], '', []);
    $class = new \ReflectionClass(TestBackend::class);
    $method = $class->getMethod('getQueryFulltextFields');
    $this->assertEquals($expected, $method->invokeArgs($backend, [$query]));
  }

  /**
   * Provides test data for testGetQueryFulltextFields().
   *
   * @return array[]
   *   An array of argument arrays for testGetQueryFulltextFields().
   */
  public static function getQueryFulltextFieldsDataProvider() {
    return [
      'null fields' => [NULL, ['field1', 'field2']],
      'field1' => [['field1'], ['field1']],
      'field2' => [['field2'], ['field2']],
      'all fields' => [['field1', 'field2'], ['field1', 'field2']],
      'invalid fields' => [['field1', 'foo'], ['field1']],
    ];
  }

}
