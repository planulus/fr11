<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop\Unit\Utility;

use Drupal\flowdrop\Utility\Duration;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Tests the unit ladder of Duration::formatMicroseconds().
 *
 * @group flowdrop
 */
#[Group('flowdrop')]
#[CoversClass(Duration::class)]
final class DurationTest extends TestCase {

  /**
   * Each step of the ladder picks its unit and its precision.
   */
  #[DataProvider('ladderProvider')]
  public function testUnitLadder(int $microseconds, string $expected): void {
    $this->assertSame($expected, Duration::formatMicroseconds($microseconds));
  }

  /**
   * Cases around each boundary: µs, ms, s, minutes, hours.
   *
   * @return array<string, array{int, string}>
   *   Microseconds and the expected text.
   */
  public static function ladderProvider(): array {
    return [
      'zero' => [0, '0µs'],
      'microseconds' => [287, '287µs'],
      'top of microseconds' => [999, '999µs'],
      'one millisecond' => [1000, '1ms'],
      'milliseconds, two decimals' => [7960, '7.96ms'],
      'milliseconds, one decimal' => [25400, '25.4ms'],
      'milliseconds, whole' => [150000, '150ms'],
      'top of milliseconds' => [999000, '999ms'],
      'seconds, two decimals' => [1500000, '1.5s'],
      'seconds, whole' => [29920000, '29s'],
      'minutes' => [90000000, '1m 30s'],
      'whole minutes' => [120000000, '2m'],
      'hours' => [5400000000, '1h 30m'],
      'whole hours' => [7200000000, '2h'],
    ];
  }

}
