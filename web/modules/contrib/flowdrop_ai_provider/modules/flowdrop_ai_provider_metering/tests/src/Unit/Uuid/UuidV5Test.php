<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_ai_provider_metering\Unit\Uuid;

use Drupal\flowdrop_ai_provider_metering\Uuid\UuidV5;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Tests the name-based (version 5) UUID generator.
 */
#[CoversClass(UuidV5::class)]
#[Group('flowdrop_ai_provider_metering')]
class UuidV5Test extends TestCase {

  /**
   * Tests a known RFC 4122 version 5 value.
   *
   * The expected value is uuid.uuid5(uuid.NAMESPACE_DNS, 'python.org') from
   * the Python standard library, where NAMESPACE_DNS is the RFC 4122
   * appendix C namespace 6ba7b810-9dad-11d1-80b4-00c04fd430c8.
   */
  public function testKnownVector(): void {
    $this->assertSame(
      '886313e1-3b8a-5372-9b90-0c9aee199e5d',
      UuidV5::generate('6ba7b810-9dad-11d1-80b4-00c04fd430c8', 'python.org'),
    );
  }

  /**
   * Tests that the result is stable, valid and depends on name and namespace.
   */
  public function testStableAndValid(): void {
    $namespace = '6cb32750-2855-48e1-89b8-b5a228ef68e4';
    $first = UuidV5::generate($namespace, 'exec_1700000000_abc');
    $this->assertSame($first, UuidV5::generate($namespace, 'exec_1700000000_abc'));
    $this->assertMatchesRegularExpression(
      '/^[0-9a-f]{8}-[0-9a-f]{4}-5[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
      $first,
    );
    $this->assertNotSame($first, UuidV5::generate($namespace, 'exec_1700000000_abd'));
    $this->assertNotSame($first, UuidV5::generate('6ba7b810-9dad-11d1-80b4-00c04fd430c8', 'exec_1700000000_abc'));
  }

  /**
   * Tests that a malformed namespace is rejected.
   */
  public function testInvalidNamespace(): void {
    $this->expectException(\InvalidArgumentException::class);
    UuidV5::generate('not-a-uuid', 'name');
  }

}
