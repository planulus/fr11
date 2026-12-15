<?php

declare(strict_types=1);

namespace Drupal\flowdrop_ai_provider\EventSubscriber;

use Drupal\Core\Cache\CacheableResponseInterface;
use Drupal\flowdrop_ai_provider\Service\AiOperationAvailability;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Drops unusable AI node types from the workflow editor's node list API.
 *
 * A node type whose operation type has no configured provider can't run, so
 * offering it in the component sidebar only produces a workflow that fails at
 * execution time. FlowDrop invokes no alter hook on this list, so the response
 * is filtered on the way out — which keeps this module off the internals of
 * \Drupal\flowdrop_node_type\Controller\Api\NodesController (a final class).
 *
 * @internal
 */
final class NodeListFilterSubscriber implements EventSubscriberInterface {

  /**
   * Routes returning a node type list, keyed for O(1) lookup.
   *
   * @var array<string, true>
   */
  private const FILTERED_ROUTES = [
    'flowdrop_node_type.api.nodes' => TRUE,
    'flowdrop_node_type.api.nodes.category' => TRUE,
  ];

  public function __construct(
    protected readonly AiOperationAvailability $availability,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    // Priority 10 puts this ahead of the subscribers that would persist or
    // finalise the payload: DynamicPageCacheSubscriber::onResponse (7) and
    // FinishResponseSubscriber::onRespond (0). The margin is deliberately
    // small but must stay positive — filtering after DPC has stored the
    // response would cache the unfiltered node list.
    return [KernelEvents::RESPONSE => [['onResponse', 10]]];
  }

  /**
   * Filters provider-less AI node types out of the node list response.
   */
  public function onResponse(ResponseEvent $event): void {
    $response = $event->getResponse();
    if (!$response instanceof JsonResponse) {
      return;
    }

    $route = $event->getRequest()->attributes->get('_route');
    if (!isset(self::FILTERED_ROUTES[$route])) {
      return;
    }

    $payload = json_decode($response->getContent() ?: '', TRUE);
    if (!is_array($payload) || !is_array($payload['data'] ?? NULL)) {
      return;
    }

    // The list varies with provider configuration whether or not anything was
    // dropped this time — a provider added or removed changes the outcome.
    if ($response instanceof CacheableResponseInterface) {
      $response->getCacheableMetadata()->addCacheTags(['config:ai.settings']);
    }

    $filtered = array_values(array_filter(
      $payload['data'],
      fn(mixed $node): bool => !is_array($node)
        || $this->availability->isExecutorAvailable((string) ($node['executor_plugin'] ?? '')),
    ));

    if (count($filtered) === count($payload['data'])) {
      return;
    }

    $payload['data'] = $filtered;
    $response->setData($payload);
  }

}
