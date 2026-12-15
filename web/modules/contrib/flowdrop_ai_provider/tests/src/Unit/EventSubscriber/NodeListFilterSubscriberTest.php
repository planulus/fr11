<?php

declare(strict_types=1);

namespace Drupal\Tests\flowdrop_ai_provider\Unit\EventSubscriber;

use Drupal\flowdrop_ai_provider\EventSubscriber\NodeListFilterSubscriber;
use Drupal\flowdrop_ai_provider\Service\AiModelService;
use Drupal\flowdrop_ai_provider\Service\AiOperationAvailability;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Tests the node list API response filter.
 *
 * @coversDefaultClass \Drupal\flowdrop_ai_provider\EventSubscriber\NodeListFilterSubscriber
 * @group flowdrop_ai_provider
 */
class NodeListFilterSubscriberTest extends TestCase {

  /**
   * Tests unavailable AI node types are dropped, others kept.
   *
   * @covers ::onResponse
   */
  public function testUnavailableAiNodesAreRemoved(): void {
    $response = $this->dispatch(
      'flowdrop_node_type.api.nodes',
      new JsonResponse([
        'success' => TRUE,
        'data' => [
          ['node_type_id' => 'calculator', 'executor_plugin' => 'flowdrop_node_processor:calculator'],
          ['node_type_id' => 'rerank', 'executor_plugin' => 'flowdrop_ai_provider:rerank'],
          ['node_type_id' => 'chat', 'executor_plugin' => 'flowdrop_ai_provider:chat'],
        ],
      ]),
      // 'chat' has a provider, 'rerank' does not.
      ['chat' => TRUE, 'rerank' => FALSE],
    );

    $data = json_decode($response->getContent(), TRUE)['data'];
    $this->assertSame(['calculator', 'chat'], array_column($data, 'node_type_id'));
  }

  /**
   * Tests responses on unrelated routes are left untouched.
   *
   * @covers ::onResponse
   */
  public function testOtherRoutesAreIgnored(): void {
    $payload = [
      'success' => TRUE,
      'data' => [
        ['node_type_id' => 'rerank', 'executor_plugin' => 'flowdrop_ai_provider:rerank'],
      ],
    ];

    $response = $this->dispatch('some.other.route', new JsonResponse($payload), []);

    $this->assertSame($payload, json_decode($response->getContent(), TRUE));
  }

  /**
   * Tests a payload without a data list is left untouched.
   *
   * @covers ::onResponse
   */
  public function testUnexpectedPayloadShapeIsIgnored(): void {
    $payload = ['success' => FALSE, 'error' => 'Failed to fetch node types'];

    $response = $this->dispatch(
      'flowdrop_node_type.api.nodes',
      new JsonResponse($payload),
      [],
    );

    $this->assertSame($payload, json_decode($response->getContent(), TRUE));
  }

  /**
   * Tests non-JSON responses are left untouched.
   *
   * @covers ::onResponse
   */
  public function testNonJsonResponseIsIgnored(): void {
    $response = $this->dispatch(
      'flowdrop_node_type.api.nodes',
      new Response('plain body'),
      [],
    );

    $this->assertSame('plain body', $response->getContent());
  }

  /**
   * Runs the subscriber over a response and returns it.
   *
   * @param string $route
   *   The route name to put on the request.
   * @param \Symfony\Component\HttpFoundation\Response $response
   *   The response to filter.
   * @param array<string, bool> $providerAvailability
   *   Provider availability keyed by AI operation type.
   *
   * @return \Symfony\Component\HttpFoundation\Response
   *   The possibly filtered response.
   */
  private function dispatch(string $route, Response $response, array $providerAvailability): Response {
    $modelService = $this->createMock(AiModelService::class);
    $modelService->method('hasProvidersForOperationType')
      ->willReturnCallback(
        static fn(string $type): bool => $providerAvailability[$type] ?? FALSE,
      );

    // The operation types named in $providerAvailability must be registered,
    // or the availability gate treats those nodes as needing no provider.
    $modelService->method('isOperationType')
      ->willReturnCallback(
        static fn(string $type): bool => array_key_exists($type, $providerAvailability),
      );

    $request = new Request();
    $request->attributes->set('_route', $route);

    $subscriber = new NodeListFilterSubscriber(
      new AiOperationAvailability($modelService),
    );
    $subscriber->onResponse(new ResponseEvent(
      $this->createMock(HttpKernelInterface::class),
      $request,
      HttpKernelInterface::MAIN_REQUEST,
      $response,
    ));

    return $response;
  }

}
