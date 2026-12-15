<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop\Unit\Utility;

use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\flowdrop\Utility\RunTime;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Tests that RunTime asks the formatter for seconds.
 *
 * @group flowdrop
 */
#[Group('flowdrop')]
#[CoversClass(RunTime::class)]
final class RunTimeTest extends TestCase {

  /**
   * The custom format shows seconds and the time zone.
   */
  public function testFormatRequestsSecondsAndZone(): void {
    $formatter = $this->createMock(DateFormatterInterface::class);
    $formatter->expects($this->once())
      ->method('format')
      ->with(1700000000, 'custom', 'j M Y, H:i:s T')
      ->willReturn('14 Nov 2023, 22:13:20 UTC');

    $this->assertSame('14 Nov 2023, 22:13:20 UTC', RunTime::format($formatter, 1700000000));
  }

}
