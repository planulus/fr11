<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop\Unit\DTO;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop\DTO\ValidationError;
use Drupal\Tests\flowdrop\Unit\Traits\DtoContractTestTrait;

/**
 * Tests the ValidationError DTO.
 *
 * @group flowdrop
 */
#[Group('flowdrop')]
#[CoversClass(ValidationError::class)]
class ValidationErrorTest extends UnitTestCase {

  use DtoContractTestTrait;

  /**
   * Tests __construct() and getParameter() and getMessage() and getCode().
   */
  public function testConstructorAndGetters(): void {
    $error = new ValidationError("email", "Invalid format", "ERR_FMT");
    $this->assertEquals("email", $error->getParameter());
    $this->assertEquals("Invalid format", $error->getMessage());
    $this->assertEquals("ERR_FMT", $error->getCode());
  }

  /**
   * Tests __construct() and getCode().
   */
  public function testConstructorWithoutCode(): void {
    $error = new ValidationError("field", "Required");
    $this->assertNull($error->getCode());
  }

  /**
   * Tests toArray().
   */
  public function testToArray(): void {
    $error = new ValidationError("name", "Too long", "MAX_LEN");
    $this->assertEquals([
      "parameter" => "name",
      "message" => "Too long",
      "code" => "MAX_LEN",
    ], $error->toArray());
  }

  /**
   * Tests fromArray() and toArray().
   */
  public function testRoundTrip(): void {
    $error = new ValidationError("url", "Invalid URL", "BAD_URL");
    $this->assertRoundTripSerialization($error);
  }

}
