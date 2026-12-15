<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_memory\Unit\Plugin\MemoryBackend;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Tests\UnitTestCase;

/**
 * Tests AbstractMemoryBackend key-building helpers.
 *
 * Uses a concrete subclass to expose the protected helper methods.
 *
 * @group flowdrop_memory
 */
#[Group('flowdrop_memory')]
#[CoversClass(\Drupal\flowdrop_memory\Plugin\MemoryBackend\AbstractMemoryBackend::class)]
class AbstractMemoryBackendTest extends UnitTestCase {

  /**
   * A testable concrete subclass exposing protected helpers.
   *
   * @var \Drupal\Tests\flowdrop_memory\Unit\Plugin\MemoryBackend\TestableMemoryBackend
   */
  private TestableMemoryBackend $backend;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->backend = new TestableMemoryBackend([], 'test', ['id' => 'test']);
  }

  /**
   * Tests buildStorageKey().
   */
  public function testBuildStorageKeyWithExplicitScopeId(): void {
    $key = $this->backend->publicBuildStorageKey('workflow', 'wf-123', 'counter');
    $this->assertSame('flowdrop_memory:workflow:wf-123:counter', $key);
  }

  /**
   * Tests buildStorageKey().
   */
  public function testBuildStorageKeyWithEmptyScopeIdUsesGlobalPlaceholder(): void {
    $key = $this->backend->publicBuildStorageKey('global', '', 'mykey');
    $this->assertSame('flowdrop_memory:global:__global__:mykey', $key);
  }

  /**
   * Tests buildStorageKey().
   */
  public function testBuildStorageKeyUsesAllFourSegments(): void {
    $key = $this->backend->publicBuildStorageKey('pipeline', 'p-456', 'some_key');
    $parts = explode(':', $key);
    $this->assertCount(4, $parts);
    $this->assertSame('flowdrop_memory', $parts[0]);
    $this->assertSame('pipeline', $parts[1]);
    $this->assertSame('p-456', $parts[2]);
    $this->assertSame('some_key', $parts[3]);
  }

  /**
   * Tests buildStorageKey().
   */
  public function testBuildStorageKeyIsUniquePerScopeId(): void {
    $key1 = $this->backend->publicBuildStorageKey('workflow', 'wf-1', 'x');
    $key2 = $this->backend->publicBuildStorageKey('workflow', 'wf-2', 'x');
    $this->assertNotSame($key1, $key2);
  }

  /**
   * Tests buildStorageKey().
   */
  public function testBuildStorageKeyIsUniquePerScope(): void {
    $key1 = $this->backend->publicBuildStorageKey('workflow', 'same', 'x');
    $key2 = $this->backend->publicBuildStorageKey('pipeline', 'same', 'x');
    $this->assertNotSame($key1, $key2);
  }

  /**
   * Tests buildStorageKey().
   */
  public function testBuildStorageKeyIsUniquePerKey(): void {
    $key1 = $this->backend->publicBuildStorageKey('global', '', 'key_a');
    $key2 = $this->backend->publicBuildStorageKey('global', '', 'key_b');
    $this->assertNotSame($key1, $key2);
  }

  /**
   * Tests buildScopePrefix().
   */
  public function testBuildScopePrefixWithExplicitScopeId(): void {
    $prefix = $this->backend->publicBuildScopePrefix('pipeline', 'p-456');
    $this->assertSame('flowdrop_memory:pipeline:p-456', $prefix);
  }

  /**
   * Tests buildScopePrefix().
   */
  public function testBuildScopePrefixWithEmptyScopeIdUsesGlobalPlaceholder(): void {
    $prefix = $this->backend->publicBuildScopePrefix('global', '');
    $this->assertSame('flowdrop_memory:global:__global__', $prefix);
  }

  /**
   * Tests buildScopePrefix().
   */
  public function testBuildScopePrefixIsConsistentWithStorageKey(): void {
    // The scope prefix should be a prefix of any key built for the same scope.
    $prefix = $this->backend->publicBuildScopePrefix('workflow', 'wf-1');
    $key = $this->backend->publicBuildStorageKey('workflow', 'wf-1', 'some_key');
    $this->assertStringStartsWith($prefix . ':', $key);
  }

}
