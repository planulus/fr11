<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_trigger\Unit\Enum;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop_trigger\Enum\EventCategory;
use Drupal\Tests\flowdrop\Unit\Traits\EnumContractTestTrait;

/**
 * Tests the EventCategory enum.
 *
 * @group flowdrop_trigger
 */
#[Group('flowdrop_trigger')]
#[CoversClass(EventCategory::class)]
class EventCategoryTest extends UnitTestCase {

  use EnumContractTestTrait;

  /**
   * Tests the covered class.
   */
  public function testCasesAndValues(): void {
    $this->assertBackedEnumValues(EventCategory::class, [
      'Entity' => 'entity',
      'User' => 'user',
      'Form' => 'form',
      'Cron' => 'cron',
      'Integration' => 'integration',
    ]);
  }

  /**
   * Tests label().
   */
  public function testLabels(): void {
    $this->assertEquals('Entity', EventCategory::Entity->label());
    $this->assertEquals('User', EventCategory::User->label());
    $this->assertEquals('Form', EventCategory::Form->label());
    $this->assertEquals('Cron', EventCategory::Cron->label());
    $this->assertEquals('Integration', EventCategory::Integration->label());
  }

  /**
   * Tests enum can be constructed from string value.
   */
  public function testFromString(): void {
    $this->assertSame(EventCategory::Entity, EventCategory::from('entity'));
    $this->assertSame(EventCategory::Cron, EventCategory::from('cron'));
  }

}
