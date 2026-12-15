<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_trigger\Unit\Enum;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop_trigger\Enum\PipelineMode;
use Drupal\Tests\flowdrop\Unit\Traits\EnumContractTestTrait;

/**
 * Tests the PipelineMode enum.
 *
 * @group flowdrop_trigger
 */
#[Group('flowdrop_trigger')]
#[CoversClass(PipelineMode::class)]
class PipelineModeTest extends UnitTestCase {

  use EnumContractTestTrait;

  /**
   * Tests the covered class.
   */
  public function testCasesAndValues(): void {
    $this->assertBackedEnumValues(PipelineMode::class, [
      'New' => 'new',
      'Reuse' => 'reuse',
      'Singleton' => 'singleton',
    ]);
  }

  /**
   * Tests label().
   */
  public function testLabels(): void {
    $this->assertEquals('New Pipeline', PipelineMode::New->label());
    $this->assertEquals('Reuse Pipeline', PipelineMode::Reuse->label());
    $this->assertEquals('Singleton', PipelineMode::Singleton->label());
  }

}
