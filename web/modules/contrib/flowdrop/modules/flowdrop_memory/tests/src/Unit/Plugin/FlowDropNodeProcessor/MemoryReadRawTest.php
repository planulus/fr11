<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_memory\Unit\Plugin\FlowDropNodeProcessor;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\flowdrop\DTO\ParameterBagInterface;
use Drupal\flowdrop_memory\Plugin\FlowDropNodeProcessor\MemoryReadRaw;
use Drupal\flowdrop_memory\Service\MemoryManager;
use Drupal\Tests\UnitTestCase;
use Prophecy\PhpUnit\ProphecyTrait;
use Prophecy\Prophecy\ObjectProphecy;

/**
 * Tests the MemoryReadRaw node processor.
 *
 * @group flowdrop_memory
 */
#[Group('flowdrop_memory')]
#[CoversClass(MemoryReadRaw::class)]
class MemoryReadRawTest extends UnitTestCase {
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
   * @var \Drupal\flowdrop_memory\Plugin\FlowDropNodeProcessor\MemoryReadRaw
   */
  private MemoryReadRaw $processor;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->memoryManager = $this->prophesize(MemoryManager::class);
    $this->processor = new MemoryReadRaw(
      [],
      'memory_read_raw',
      ['id' => 'memory_read_raw'],
      $this->memoryManager->reveal(),
    );
  }

  /**
   * Stubs a ParameterBagInterface prophecy.
   *
   * @return \Prophecy\Prophecy\ObjectProphecy<\Drupal\flowdrop\DTO\ParameterBagInterface>
   *   The stubbed prophecy.
   */
  private function stubParams(string $scope, string $scopeId, string $key, mixed $default = NULL): ObjectProphecy {
    $params = $this->prophesize(ParameterBagInterface::class);
    $params->getString('scope')->willReturn($scope);
    $params->getString('scope_id', '')->willReturn($scopeId);
    $params->getString('key')->willReturn($key);
    $params->get('default_value')->willReturn($default);
    $params->getString('backend', 'static')->willReturn('static');
    return $params;
  }

  /**
   * Tests process().
   */
  public function testProcessReadWithExplicitScopeId(): void {
    $params = $this->stubParams('workflow', 'wf-explicit', 'counter');
    $this->memoryManager->get('workflow', 'wf-explicit', 'counter', NULL, 'static')->willReturn(10);
    $this->memoryManager->has('workflow', 'wf-explicit', 'counter', 'static')->willReturn(TRUE);

    $output = $this->processor->process($params->reveal());

    $this->assertSame(10, $output['value']);
    $this->assertTrue($output['found']);
  }

  /**
   * Tests process().
   */
  public function testProcessDefaultsToEmptyScopeId(): void {
    $params = $this->stubParams('global', '', 'key');
    $this->memoryManager->get('global', '', 'key', NULL, 'static')->willReturn('val');
    $this->memoryManager->has('global', '', 'key', 'static')->willReturn(TRUE);

    $output = $this->processor->process($params->reveal());

    $this->assertSame('val', $output['value']);
  }

  /**
   * Tests process().
   */
  public function testProcessReturnsDefaultWhenNotFound(): void {
    $params = $this->stubParams('global', '', 'missing', 'my_default');
    $this->memoryManager->get('global', '', 'missing', 'my_default', 'static')->willReturn('my_default');
    $this->memoryManager->has('global', '', 'missing', 'static')->willReturn(FALSE);

    $output = $this->processor->process($params->reveal());

    $this->assertSame('my_default', $output['value']);
    $this->assertFalse($output['found']);
  }

  /**
   * A stored NULL reads back as found, not as a miss.
   *
   * `value` comes from get() and `found` from a separate has() call, which
   * is exactly what lets the two disagree: a key deliberately holding NULL
   * is indistinguishable from a missing key on the value port alone, so
   * `found` is the only port that answers "was anything ever written".
   */
  public function testProcessReportsStoredNullAsFound(): void {
    $params = $this->stubParams('global', '', 'nulled', 'fallback');
    $this->memoryManager->get('global', '', 'nulled', 'fallback', 'static')->willReturn(NULL);
    $this->memoryManager->has('global', '', 'nulled', 'static')->willReturn(TRUE);

    $output = $this->processor->process($params->reveal());

    $this->assertNull($output['value']);
    $this->assertTrue($output['found']);
  }

  /**
   * The raw processor does NOT apply the identity-scope refusal.
   *
   * MEM-13 makes a `session` scope that cannot resolve a real session id
   * REFUSE, but that rule lives in ScopeResolutionTrait, which this
   * processor deliberately does not use — it has no execution context and
   * no logger at all. So `scope: session` with a blank `scope_id` reads
   * straight through, and the backend maps '' to the shared `__global__`
   * bucket. This is the documented administrator-tier semantic (see the
   * class docblock's SECURITY NOTE), pinned here because it is the one
   * place the raw and context-aware families disagree about identity.
   *
   * Covers spec-registry: MEM-13 (the raw counterpart of the refusal rule).
   */
  public function testProcessDoesNotRefuseSessionScopeWithBlankScopeId(): void {
    $params = $this->stubParams('session', '', 'chat_history');
    $this->memoryManager->get('session', '', 'chat_history', NULL, 'static')->willReturn('shared');
    $this->memoryManager->has('session', '', 'chat_history', 'static')->willReturn(TRUE);

    $output = $this->processor->process($params->reveal());

    $this->assertSame('shared', $output['value']);
    $this->assertTrue($output['found']);
    $this->assertSame('session', $output['scope']);
  }

  /**
   * Tests process().
   */
  public function testProcessReturnsScopeAndKeyInOutput(): void {
    $params = $this->stubParams('custom', 'id-1', 'my_key');
    $this->memoryManager->get('custom', 'id-1', 'my_key', NULL, 'static')->willReturn(NULL);
    $this->memoryManager->has('custom', 'id-1', 'my_key', 'static')->willReturn(FALSE);

    $output = $this->processor->process($params->reveal());

    $this->assertSame('custom', $output['scope']);
    $this->assertSame('my_key', $output['key']);
  }

  /**
   * Tests process().
   */
  public function testProcessDoesNotExposeResolvedScopeId(): void {
    // MemoryReadRaw does not auto-resolve scope_id from context.
    $params = $this->stubParams('global', '', 'key');
    $this->memoryManager->get('global', '', 'key', NULL, 'static')->willReturn(NULL);
    $this->memoryManager->has('global', '', 'key', 'static')->willReturn(FALSE);

    $output = $this->processor->process($params->reveal());

    $this->assertArrayNotHasKey('resolved_scope_id', $output);
  }

  /**
   * Tests process().
   */
  public function testProcessExposesAllRequiredOutputKeys(): void {
    $params = $this->stubParams('global', '', 'k');
    $this->memoryManager->get('global', '', 'k', NULL, 'static')->willReturn(NULL);
    $this->memoryManager->has('global', '', 'k', 'static')->willReturn(FALSE);

    $output = $this->processor->process($params->reveal());

    $this->assertArrayHasKey('value', $output);
    $this->assertArrayHasKey('found', $output);
    $this->assertArrayHasKey('key', $output);
    $this->assertArrayHasKey('scope', $output);
  }

}
