<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_memory\Unit\Plugin\FlowDropNodeProcessor;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\flowdrop\DTO\ParameterBagInterface;
use Drupal\flowdrop_memory\Plugin\FlowDropNodeProcessor\MemoryDeleteRaw;
use Drupal\flowdrop_memory\Service\MemoryManager;
use Drupal\Tests\UnitTestCase;
use Prophecy\PhpUnit\ProphecyTrait;
use Prophecy\Prophecy\ObjectProphecy;

/**
 * Tests the MemoryDeleteRaw node processor.
 *
 * @group flowdrop_memory
 */
#[Group('flowdrop_memory')]
#[CoversClass(MemoryDeleteRaw::class)]
class MemoryDeleteRawTest extends UnitTestCase {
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
   * @var \Drupal\flowdrop_memory\Plugin\FlowDropNodeProcessor\MemoryDeleteRaw
   */
  private MemoryDeleteRaw $processor;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->memoryManager = $this->prophesize(MemoryManager::class);
    $this->processor = new MemoryDeleteRaw(
      [],
      'memory_delete_raw',
      ['id' => 'memory_delete_raw'],
      $this->memoryManager->reveal(),
    );
  }

  /**
   * Stubs a ParameterBagInterface prophecy.
   *
   * @return \Prophecy\Prophecy\ObjectProphecy<\Drupal\flowdrop\DTO\ParameterBagInterface>
   *   The stubbed prophecy.
   */
  private function stubParams(string $scope, string $scopeId, string $key): ObjectProphecy {
    $params = $this->prophesize(ParameterBagInterface::class);
    $params->getString('scope')->willReturn($scope);
    $params->getString('scope_id', '')->willReturn($scopeId);
    $params->getString('key')->willReturn($key);
    $params->getString('backend', 'static')->willReturn('static');
    return $params;
  }

  // ---------------------------------------------------------------------------
  // process — delete behaviour
  // ---------------------------------------------------------------------------

  /**
   * Tests process().
   */
  public function testProcessCallsDeleteWithExplicitScopeId(): void {
    $params = $this->stubParams('workflow', 'wf-explicit', 'my_key');
    $this->memoryManager->delete('workflow', 'wf-explicit', 'my_key', 'static')->shouldBeCalled();

    $this->processor->process($params->reveal());
  }

  /**
   * Tests process().
   */
  public function testProcessCallsDeleteWithEmptyScopeId(): void {
    $params = $this->stubParams('global', '', 'chat_history');
    $this->memoryManager->delete('global', '', 'chat_history', 'static')->shouldBeCalled();

    $this->processor->process($params->reveal());
  }

  /**
   * Tests process().
   */
  public function testProcessCallsDeleteWithCustomScope(): void {
    $params = $this->stubParams('user_data', 'user-42', 'preferences');
    $this->memoryManager->delete('user_data', 'user-42', 'preferences', 'static')->shouldBeCalled();

    $this->processor->process($params->reveal());
  }

  /**
   * The raw processor does NOT apply the identity-scope refusal.
   *
   * MEM-6 makes a `user` scope that cannot resolve a real uid REFUSE, but
   * that rule lives in ScopeResolutionTrait, which this processor
   * deliberately does not use — it has no execution context and no logger
   * at all. So `scope: user` with a blank `scope_id` deletes straight
   * through, and the backend maps '' to the shared `__global__` bucket.
   * This is the documented administrator-tier semantic (see the class
   * docblock's SECURITY NOTE), pinned here because it is the one place the
   * raw and context-aware families disagree about identity.
   *
   * Covers spec-registry: MEM-6 (the raw counterpart of the refusal rule).
   */
  public function testProcessDoesNotRefuseUserScopeWithBlankScopeId(): void {
    $params = $this->stubParams('user', '', 'pref');
    $this->memoryManager->delete('user', '', 'pref', 'static')->shouldBeCalled();

    $output = $this->processor->process($params->reveal());

    $this->assertTrue($output['success']);
    $this->assertSame('user', $output['scope']);
  }

  // ---------------------------------------------------------------------------
  // process — output shape
  // ---------------------------------------------------------------------------

  /**
   * Tests process().
   */
  public function testProcessReturnsTrueForSuccess(): void {
    $params = $this->stubParams('global', '', 'key');
    $this->memoryManager->delete('global', '', 'key', 'static')->shouldBeCalled();

    $output = $this->processor->process($params->reveal());

    $this->assertTrue($output['success']);
  }

  /**
   * Tests process().
   */
  public function testProcessReturnsKeyInOutput(): void {
    $params = $this->stubParams('global', '', 'chat_history');
    $this->memoryManager->delete('global', '', 'chat_history', 'static')->shouldBeCalled();

    $output = $this->processor->process($params->reveal());

    $this->assertSame('chat_history', $output['key']);
  }

  /**
   * Tests process().
   */
  public function testProcessReturnsScopeInOutput(): void {
    $params = $this->stubParams('custom', 'scope-id', 'key');
    $this->memoryManager->delete('custom', 'scope-id', 'key', 'static')->shouldBeCalled();

    $output = $this->processor->process($params->reveal());

    $this->assertSame('custom', $output['scope']);
  }

  /**
   * Tests process().
   */
  public function testProcessDoesNotExposeResolvedScopeId(): void {
    $params = $this->stubParams('global', '', 'key');
    $this->memoryManager->delete('global', '', 'key', 'static')->shouldBeCalled();

    $output = $this->processor->process($params->reveal());

    $this->assertArrayNotHasKey('resolved_scope_id', $output);
  }

  /**
   * Tests process().
   */
  public function testProcessExposesAllRequiredOutputKeys(): void {
    $params = $this->stubParams('global', '', 'key');
    $this->memoryManager->delete('global', '', 'key', 'static')->shouldBeCalled();

    $output = $this->processor->process($params->reveal());

    $this->assertArrayHasKey('success', $output);
    $this->assertArrayHasKey('key', $output);
    $this->assertArrayHasKey('scope', $output);
  }

}
