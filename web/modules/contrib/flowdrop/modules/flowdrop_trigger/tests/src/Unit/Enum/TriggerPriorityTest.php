<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_trigger\Unit\Enum;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop_trigger\Enum\TriggerPriority;
use Drupal\Tests\flowdrop\Unit\Traits\EnumContractTestTrait;

/**
 * Tests the TriggerPriority enum.
 *
 * @group flowdrop_trigger
 */
#[Group('flowdrop_trigger')]
#[CoversClass(TriggerPriority::class)]
class TriggerPriorityTest extends UnitTestCase {

  use EnumContractTestTrait;

  /**
   * Tests the covered class.
   */
  public function testCasesAndValues(): void {
    $this->assertBackedEnumValues(TriggerPriority::class, [
      'Low' => 'low',
      'Normal' => 'normal',
      'High' => 'high',
      'Critical' => 'critical',
    ]);
  }

  /**
   * Tests label().
   */
  public function testLabels(): void {
    $this->assertEquals('Low', TriggerPriority::Low->label());
    $this->assertEquals('Normal', TriggerPriority::Normal->label());
    $this->assertEquals('High', TriggerPriority::High->label());
    $this->assertEquals('Critical', TriggerPriority::Critical->label());
  }

}
