<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop\Unit\DTO;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop\DTO\ValidationWarning;
use Drupal\Tests\flowdrop\Unit\Traits\DtoContractTestTrait;

/**
 * Tests the ValidationWarning DTO.
 *
 * @group flowdrop
 */
#[Group('flowdrop')]
#[CoversClass(ValidationWarning::class)]
class ValidationWarningTest extends UnitTestCase {

  use DtoContractTestTrait;

  /**
   * Tests __construct() and getParameter() and getMessage().
   */
  public function testConstructorAndGetters(): void {
    $warning = new ValidationWarning("timeout", "Value seems high");
    $this->assertEquals("timeout", $warning->getParameter());
    $this->assertEquals("Value seems high", $warning->getMessage());
  }

  /**
   * Tests toArray().
   */
  public function testToArray(): void {
    $warning = new ValidationWarning("retries", "Consider lowering");
    $this->assertEquals([
      "parameter" => "retries",
      "message" => "Consider lowering",
    ], $warning->toArray());
  }

  /**
   * Tests fromArray() and toArray().
   */
  public function testRoundTrip(): void {
    $warning = new ValidationWarning("delay", "High value");
    $this->assertRoundTripSerialization($warning);
  }

}
