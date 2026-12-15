<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_ai_provider\Unit\Service;

use Drupal\flowdrop_ai_provider\Service\AiModelService;
use Drupal\flowdrop_ai_provider\Service\AiOperationAvailability;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Tests the AI operation availability decision.
 *
 * @coversDefaultClass \Drupal\flowdrop_ai_provider\Service\AiOperationAvailability
 * @group flowdrop_ai_provider
 */
class AiOperationAvailabilityTest extends TestCase {

  /**
   * A representative subset of drupal/ai's registered operation types.
   *
   * @var string[]
   */
  private const OPERATION_TYPES = [
    'chat',
    'embeddings',
    'rerank',
    'text_to_image',
    'speech_to_text',
  ];

  /**
   * Tests which executor plugins map to which AI operation type.
   *
   * @covers ::getOperationType
   */
  public function testGetOperationType(): void {
    $availability = $this->availability();

    // Plugin suffix is the operation type by default.
    $this->assertSame(
      'rerank',
      $availability->getOperationType('flowdrop_ai_provider:rerank'),
    );
    // Explicitly remapped plugin.
    $this->assertSame(
      'chat',
      $availability->getOperationType('flowdrop_ai_provider:simple_chat'),
    );
    // Suffix that isn't an operation type at all — no provider required.
    $this->assertNull(
      $availability->getOperationType('flowdrop_ai_provider:guardrails'),
    );
    // Another module's plugin is none of our business.
    $this->assertNull(
      $availability->getOperationType('flowdrop_node_processor:calculator'),
    );
  }

  /**
   * Tests availability follows the model service for real operation types.
   *
   * @covers ::isExecutorAvailable
   */
  public function testIsExecutorAvailableFollowsModelService(): void {
    $modelService = $this->createMock(AiModelService::class);
    $modelService->expects($this->once())
      ->method('hasProvidersForOperationType')
      ->with('rerank')
      ->willReturn(FALSE);

    $availability = $this->availability($modelService);

    $this->assertFalse(
      $availability->isExecutorAvailable('flowdrop_ai_provider:rerank'),
    );
  }

  /**
   * Tests nodes that wrap no AI operation type are never gated.
   *
   * Regression test: deriving the operation type from the plugin suffix alone
   * meant any node whose suffix wasn't an operation type — session_history,
   * guardrails, the vector-database nodes — was reported unavailable forever,
   * hiding node types this module ships. Unknown suffixes must fail open.
   *
   * @covers ::isExecutorAvailable
   * @covers ::getOperationType
   */
  public function testNonOperationTypeNodesAreAlwaysAvailable(): void {
    $modelService = $this->createMock(AiModelService::class);
    $modelService->expects($this->never())
      ->method('hasProvidersForOperationType');

    $availability = $this->availability($modelService);

    foreach (['session_history', 'guardrails', 'vdb_search', 'vdb_store'] as $suffix) {
      $this->assertTrue(
        $availability->isExecutorAvailable('flowdrop_ai_provider:' . $suffix),
        sprintf('%s wraps no AI operation type, so it must stay available.', $suffix),
      );
    }

    // Plugins belonging to other modules, and the empty case.
    $this->assertTrue(
      $availability->isExecutorAvailable('flowdrop_node_processor:calculator'),
    );
    $this->assertTrue($availability->isExecutorAvailable(''));
  }

  /**
   * Builds the service under test with a stubbed operation type registry.
   *
   * The OPERATION_TYPES constant stands in for what drupal/ai registers.
   *
   * @param \Drupal\flowdrop_ai_provider\Service\AiModelService|\PHPUnit\Framework\MockObject\MockObject|null $modelService
   *   The model service mock to use, or NULL for a bare one.
   *
   * @return \Drupal\flowdrop_ai_provider\Service\AiOperationAvailability
   *   The service under test.
   */
  private function availability(AiModelService|MockObject|null $modelService = NULL): AiOperationAvailability {
    $modelService ??= $this->createMock(AiModelService::class);
    $modelService->method('isOperationType')
      ->willReturnCallback(
        static fn(string $type): bool => in_array($type, self::OPERATION_TYPES, TRUE),
      );

    return new AiOperationAvailability($modelService);
  }

}
