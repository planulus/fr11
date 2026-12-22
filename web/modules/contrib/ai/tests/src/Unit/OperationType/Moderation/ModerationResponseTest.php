<?php

namespace Drupal\Tests\ai\Unit\OperationType\Moderation;

use Drupal\ai\OperationType\Moderation\ModerationResponse;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Tests the moderation response.
 */
#[CoversClass(ModerationResponse::class)]
#[Group('ai')]
final class ModerationResponseTest extends TestCase {

  /**
   * Tests the legacy and boolean return values.
   */
  public function testFlagReturnValues(): void {
    $response = new ModerationResponse(FALSE);
    $this->assertSame('', $response->isFlagged());
    $this->assertFalse($response->isFlaggedBoolean());
    $this->assertTrue((new ModerationResponse(TRUE))->isFlaggedBoolean());

    $response->setFlagged(TRUE);
    $this->assertSame('1', $response->isFlagged());
    $this->assertTrue($response->isFlaggedBoolean());
  }

  /**
   * Tests that a legacy override still controls the result.
   */
  public function testLegacyOverride(): void {
    $response = new class(FALSE) extends ModerationResponse {

      /**
       * {@inheritdoc}
       */
      public function isFlagged(): string {
        return '1';
      }

    };
    $this->assertSame('1', $response->isFlagged());
    $this->assertTrue($response->isFlaggedBoolean());
  }

}
