<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_memory\Unit\Plugin\FlowDropNodeProcessor;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\flowdrop\DTO\ParameterBagInterface;
use Drupal\flowdrop_memory\Plugin\FlowDropNodeProcessor\MemoryWriteRaw;
use Drupal\flowdrop_memory\Service\MemoryManager;
use Drupal\Tests\UnitTestCase;
use Prophecy\PhpUnit\ProphecyTrait;
use Prophecy\Prophecy\ObjectProphecy;

/**
 * Tests the MemoryWriteRaw node processor.
 *
 * @group flowdrop_memory
 */
#[Group('flowdrop_memory')]
#[CoversClass(MemoryWriteRaw::class)]
class MemoryWriteRawTest extends UnitTestCase {
  use ProphecyTrait;

  /**
   * The memory manager mock.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\flowdrop_memory\Service\MemoryManager>
   */
  private $memoryManager;

  /**
   * The processor under test.
   *
   * @var \Drupal\flowdrop_memory\Plugin\FlowDropNodeProcessor\MemoryWriteRaw
   */
  private MemoryWriteRaw $processor;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->memoryManager = $this->prophesize(MemoryManager::class);
    $this->processor = new MemoryWriteRaw(
      [],
      'memory_write_raw',
      ['id' => 'memory_write_raw'],
      $this->memoryManager->reveal(),
    );
  }

  /**
   * Stubs a ParameterBagInterface prophecy.
   *
   * @return \Prophecy\Prophecy\ObjectProphecy<\Drupal\flowdrop\DTO\ParameterBagInterface>
   *   The stubbed prophecy.
   */
  private function stubParams(string $scope, string $scopeId, string $key, mixed $value, int $ttl = 0): ObjectProphecy {
    $params = $this->prophesize(ParameterBagInterface::class);
    $params->getString('scope')->willReturn($scope);
    $params->getString('scope_id', '')->willReturn($scopeId);
    $params->getString('key')->willReturn($key);
    $params->get('value')->willReturn($value);
    $params->getInt('ttl', 0)->willReturn($ttl);
    $params->getString('backend', 'static')->willReturn('static');
    return $params;
  }

  /**
   * Tests process().
   */
  public function testProcessWritesWithExplicitScopeId(): void {
    $params = $this->stubParams('workflow', 'wf-explicit', 'key', 'value');
    $this->memoryManager->set('workflow', 'wf-explicit', 'key', 'value', NULL, 'static')->shouldBeCalled();

    $this->processor->process($params->reveal());
  }

  /**
   * Tests process().
   */
  public function testProcessWritesWithEmptyScopeId(): void {
    $params = $this->stubParams('global', '', 'key', 'value');
    $this->memoryManager->set('global', '', 'key', 'value', NULL, 'static')->shouldBeCalled();

    $this->processor->process($params->reveal());
  }

  /**
   * Tests process().
   */
  public function testProcessPassesTtlToBackendWhenPositive(): void {
    $params = $this->stubParams('global', '', 'key', 'val', 600);
    $this->memoryManager->set('global', '', 'key', 'val', 600, 'static')->shouldBeCalled();

    $this->processor->process($params->reveal());
  }

  /**
   * Tests process().
   */
  public function testProcessPassesNullTtlWhenZero(): void {
    $params = $this->stubParams('global', '', 'key', 'val', 0);
    $this->memoryManager->set('global', '', 'key', 'val', NULL, 'static')->shouldBeCalled();

    $this->processor->process($params->reveal());
  }

  /**
   * A negative TTL is treated as "no expiry", not passed through.
   *
   * The guard is `$ttl > 0`, so every non-positive value collapses to NULL.
   * Only 0 and a positive value were exercised before; a negative TTL
   * reaching a backend that stores it verbatim would expire the row
   * immediately.
   */
  public function testProcessTreatsNegativeTtlAsNoExpiry(): void {
    $params = $this->stubParams('global', '', 'key', 'val', -30);
    $this->memoryManager->set('global', '', 'key', 'val', NULL, 'static')->shouldBeCalled();

    $output = $this->processor->process($params->reveal());

    $this->assertTrue($output['success']);
  }

  /**
   * The raw processor does NOT apply the identity-scope refusal.
   *
   * MEM-6 makes a `user` scope that cannot resolve a real uid REFUSE, but
   * that rule lives in ScopeResolutionTrait, which this processor
   * deliberately does not use — it has no execution context and no logger
   * at all. So `scope: user` with a blank `scope_id` is written straight
   * through, and the backend maps '' to the shared `__global__` bucket.
   * This is the documented administrator-tier semantic (see the class
   * docblock's SECURITY NOTE), pinned here because it is the one place the
   * raw and context-aware families disagree about identity.
   *
   * Covers spec-registry: MEM-6 (the raw counterpart of the refusal rule).
   */
  public function testProcessDoesNotRefuseUserScopeWithBlankScopeId(): void {
    $params = $this->stubParams('user', '', 'pref', 'dark-mode');
    $this->memoryManager->set('user', '', 'pref', 'dark-mode', NULL, 'static')->shouldBeCalled();

    $output = $this->processor->process($params->reveal());

    $this->assertTrue($output['success']);
    $this->assertSame('user', $output['scope']);
  }

  /**
   * Tests process().
   */
  public function testProcessReturnsTrueForSuccess(): void {
    $params = $this->stubParams('global', '', 'key', 'value');
    $this->memoryManager->set('global', '', 'key', 'value', NULL, 'static')->shouldBeCalled();

    $output = $this->processor->process($params->reveal());

    $this->assertTrue($output['success']);
  }

  /**
   * Tests process().
   */
  public function testProcessReturnsScopeAndKeyInOutput(): void {
    $params = $this->stubParams('custom', 'id-1', 'my_key', 'my_value');
    $this->memoryManager->set('custom', 'id-1', 'my_key', 'my_value', NULL, 'static')->shouldBeCalled();

    $output = $this->processor->process($params->reveal());

    $this->assertSame('custom', $output['scope']);
    $this->assertSame('my_key', $output['key']);
  }

  /**
   * Tests process().
   */
  public function testProcessDoesNotExposeResolvedScopeId(): void {
    // MemoryWriteRaw does not auto-resolve scope_id from context.
    $params = $this->stubParams('global', '', 'key', 'val');
    $this->memoryManager->set('global', '', 'key', 'val', NULL, 'static')->shouldBeCalled();

    $output = $this->processor->process($params->reveal());

    $this->assertArrayNotHasKey('resolved_scope_id', $output);
  }

  /**
   * Tests process().
   */
  public function testProcessExposesAllRequiredOutputKeys(): void {
    $params = $this->stubParams('global', '', 'k', 'v');
    $this->memoryManager->set('global', '', 'k', 'v', NULL, 'static')->shouldBeCalled();

    $output = $this->processor->process($params->reveal());

    $this->assertArrayHasKey('success', $output);
    $this->assertArrayHasKey('key', $output);
    $this->assertArrayHasKey('scope', $output);
  }

}
