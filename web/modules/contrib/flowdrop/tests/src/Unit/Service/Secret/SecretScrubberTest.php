<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop\Unit\Service\Secret;

use Drupal\flowdrop\Service\Secret\ResolvedSecretRegistry;
use Drupal\flowdrop\Service\Secret\SecretScrubber;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Tests that resolved secret values are removed on the way into storage.
 */
#[CoversClass(SecretScrubber::class)]
#[Group('flowdrop')]
final class SecretScrubberTest extends TestCase {

  /**
   * Builds a scrubber over a registry primed with the given values.
   *
   * @param list<string> $secrets
   *   Values treated as substituted this request.
   */
  private function scrubber(array $secrets): SecretScrubber {
    $registry = new ResolvedSecretRegistry();
    foreach ($secrets as $secret) {
      $registry->record($secret);
    }
    return new SecretScrubber($registry);
  }

  /**
   * A secret echoed back in a node's output is replaced.
   */
  public function testScrubsSecretFromString(): void {
    $scrubber = $this->scrubber(['sk_live_abc']);

    $this->assertSame(
      'request failed: Bearer *** rejected',
      $scrubber->scrub('request failed: Bearer sk_live_abc rejected'),
    );
  }

  /**
   * Nested structures and array keys are both covered.
   */
  public function testScrubsNestedDataAndKeys(): void {
    $scrubber = $this->scrubber(['sk_live_abc']);

    $this->assertSame(
      ['headers' => ['auth' => '***'], '***' => 'keyed by the secret'],
      $scrubber->scrub([
        'headers' => ['auth' => 'sk_live_abc'],
        'sk_live_abc' => 'keyed by the secret',
      ]),
    );
  }

  /**
   * With nothing substituted the data is returned untouched.
   */
  public function testNoOpWhenNothingSubstituted(): void {
    $scrubber = $this->scrubber([]);
    $data = ['anything' => 'sk_live_abc'];

    $this->assertSame($data, $scrubber->scrub($data));
  }

  /**
   * A secret containing another is replaced whole, leaving no fragment.
   *
   * Registry order is longest-first precisely for this: scrubbing the shorter
   * value first would leave the remainder of the longer one exposed.
   */
  public function testOverlappingSecretsLeaveNoFragment(): void {
    $scrubber = $this->scrubber(['abc', 'abcdef']);

    $this->assertSame('***', $scrubber->scrub('abcdef'));
  }

  /**
   * Non-strings pass through unchanged.
   */
  public function testLeavesNonStringsAlone(): void {
    $scrubber = $this->scrubber(['sk_live_abc']);

    $this->assertSame(42, $scrubber->scrub(42));
    $this->assertNull($scrubber->scrub(NULL));
    $this->assertSame([1, TRUE], $scrubber->scrub([1, TRUE]));
  }

  /**
   * A purely numeric secret still scrubs.
   *
   * Guards the registry's key handling: PHP casts a numeric-string array key
   * to int, so storing values only as keys would make this silently fail.
   */
  public function testNumericSecretIsScrubbed(): void {
    $scrubber = $this->scrubber(['1234567890']);

    $this->assertSame('pin ***', $scrubber->scrub('pin 1234567890'));
  }

}
