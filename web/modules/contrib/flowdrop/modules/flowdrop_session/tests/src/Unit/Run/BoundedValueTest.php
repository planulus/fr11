<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_session\Unit\Run;

use Drupal\Tests\UnitTestCase;
use Drupal\flowdrop_session\Run\BoundedValue;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Pins that run data is cut to a bound and every cut says so.
 *
 * @group flowdrop_session
 */
#[Group('flowdrop_session')]
#[CoversClass(BoundedValue::class)]
class BoundedValueTest extends UnitTestCase {

  /**
   * A small value passes untouched and is not marked.
   */
  public function testSmallValueIsUntouched(): void {
    $truncated = FALSE;
    $value = ['a' => 'x', 'b' => [1, 2, NULL, TRUE]];
    $this->assertSame($value, BoundedValue::fit($value, 1000, 50, 10, 4, $truncated));
    $this->assertFalse($truncated);
  }

  /**
   * A long string ends in a note naming what was dropped, by characters.
   */
  public function testLongStringIsMarked(): void {
    $truncated = FALSE;
    $out = BoundedValue::text(str_repeat('é', 30), 10, $truncated);
    $this->assertTrue($truncated);
    $this->assertSame(str_repeat('é', 10) . ' … [20 more characters]', $out);
  }

  /**
   * A long list and a long map end in an entry naming how many were dropped.
   */
  public function testLongListsAndMapsAreMarked(): void {
    $truncated = FALSE;
    $list = BoundedValue::shrink(range(1, 10), 50, 3, 4, $truncated);
    $this->assertSame([1, 2, 3, '[7 more items omitted]'], $list);
    $this->assertTrue($truncated);

    $truncated = FALSE;
    $map = BoundedValue::shrink(['a' => 1, 'b' => 2, 'c' => 3], 50, 2, 4, $truncated);
    $this->assertSame(['a' => 1, 'b' => 2, '_omitted' => '1 more keys omitted'], $map);
    $this->assertTrue($truncated);
  }

  /**
   * Nesting past the depth is replaced by a note.
   */
  public function testDepthIsBounded(): void {
    $truncated = FALSE;
    $out = BoundedValue::shrink(['a' => ['b' => ['c' => 1]]], 50, 10, 2, $truncated);
    $this->assertSame(['a' => ['b' => '[nested data omitted]']], $out);
    $this->assertTrue($truncated);
  }

  /**
   * A value over the byte budget becomes a description of its keys.
   */
  public function testByteBudget(): void {
    $truncated = FALSE;
    $value = [];
    for ($i = 0; $i < 20; $i++) {
      $value["key$i"] = str_repeat('x', 100);
    }
    $out = BoundedValue::fit($value, 500, 100, 25, 4, $truncated);
    $this->assertTrue($truncated);
    $this->assertIsArray($out);
    $this->assertIsString($out['_truncated']);
    $this->assertStringContainsString('too large', $out['_truncated']);
    $this->assertIsArray($out['keys']);
    $this->assertSame('key0', $out['keys'][0]);

    $truncated = FALSE;
    $scalar = BoundedValue::fit(str_repeat('y', 600), 100, 1000, 25, 4, $truncated);
    $this->assertTrue($truncated);
    $this->assertIsString($scalar);
    $this->assertStringContainsString('too large', $scalar);
  }

  /**
   * Objects and unprintable values never break encoding.
   */
  public function testObjectsAndResources(): void {
    $truncated = FALSE;
    $out = BoundedValue::shrink((object) ['a' => 1], 50, 10, 4, $truncated);
    $this->assertSame(['a' => 1], $out);
    $this->assertSame('[unprintable value]', BoundedValue::shrink(fopen('php://memory', 'r'), 50, 10, 4, $truncated));
  }

}
