<?php

declare(strict_types=1);

namespace Drupal\flowdrop\EventSubscriber;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Routing\RouteObjectInterface;
use Drupal\Core\Routing\UrlGeneratorInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\ParameterBag;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Route;

/**
 * Tells a caller of a deprecated FlowDrop API path that it is deprecated.
 *
 * A route kept only as a deprecated alias declares the route that replaces it
 * in its `_flowdrop_successor_route` option (see the `.legacy` routes in
 * flowdrop_interrupt and flowdrop_runtime, deprecated by #3592420 and removed
 * in 3.0). An alias that answers exactly as before tells nobody anything, so
 * its callers would first learn of the move when 3.0 breaks them. Every
 * response such a route produces — the controller's, or a refusal thrown
 * before it ran — therefore carries:
 * - `Deprecation` (RFC 9745), the date the path was deprecated;
 * - `Link: <successor>; rel="successor-version"`, the path to call instead;
 * and the call is logged as a notice on the `flowdrop` channel, naming both
 * paths, so a site owner can find the caller in their own logs. The notice
 * is logged once per route per day, not per call: a deprecated poll (the
 * Playground's message poll runs every second or so) would otherwise flood
 * the log with one line per request.
 *
 * `Sunset` is not sent: the paths go in 3.0, which has no date.
 *
 * @see https://www.drupal.org/node/3628486
 *
 * @internal This class is not part of the public API and may change without notice.
 */
final class DeprecatedApiRouteSubscriber implements EventSubscriberInterface {

  /**
   * The route option naming the route that replaces a deprecated one.
   */
  public const SUCCESSOR_OPTION = '_flowdrop_successor_route';

  /**
   * The route option holding the RFC 9745 deprecation date (Unix time).
   */
  public const DEPRECATED_AT_OPTION = '_flowdrop_deprecated_at';

  /**
   * How long one logged notice silences the next for the same route.
   */
  private const LOG_QUIET_SECONDS = 86400;

  /**
   * Constructs a DeprecatedApiRouteSubscriber.
   *
   * @param \Drupal\Core\Routing\UrlGeneratorInterface $urlGenerator
   *   The URL generator, to build the successor path.
   * @param \Psr\Log\LoggerInterface $logger
   *   The flowdrop logger channel.
   * @param \Drupal\Core\Cache\CacheBackendInterface $cache
   *   Remembers which routes were logged recently.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   The time service.
   */
  public function __construct(
    private readonly UrlGeneratorInterface $urlGenerator,
    private readonly LoggerInterface $logger,
    private readonly CacheBackendInterface $cache,
    private readonly TimeInterface $time,
  ) {}

  /**
   * {@inheritdoc}
   *
   * @return array<string, array<int, array{0: string, 1: int}>>
   *   The subscribed events.
   */
  public static function getSubscribedEvents(): array {
    return [KernelEvents::RESPONSE => [['onResponse', 0]]];
  }

  /**
   * Marks a response from a deprecated route as deprecated.
   *
   * @param \Symfony\Component\HttpKernel\Event\ResponseEvent $event
   *   The response event.
   */
  public function onResponse(ResponseEvent $event): void {
    if (!$event->isMainRequest()) {
      return;
    }
    $request = $event->getRequest();
    $route = $request->attributes->get(RouteObjectInterface::ROUTE_OBJECT);
    if (!$route instanceof Route) {
      return;
    }
    $successor = $route->getOption(self::SUCCESSOR_OPTION);
    if (!is_string($successor) || $successor === '') {
      return;
    }

    $headers = $event->getResponse()->headers;
    $deprecatedAt = $route->getOption(self::DEPRECATED_AT_OPTION);
    if (is_int($deprecatedAt)) {
      $headers->set('Deprecation', '@' . $deprecatedAt);
    }

    $rawVariables = $request->attributes->get('_raw_variables');
    $parameters = $rawVariables instanceof ParameterBag ? $rawVariables->all() : [];
    try {
      $successorPath = $this->urlGenerator->generateFromRoute($successor, $parameters);
    }
    catch (\Exception $e) {
      // A successor that cannot be generated must not turn an answered
      // request into a failure; the Deprecation header still says enough.
      $successorPath = NULL;
    }
    if (is_string($successorPath)) {
      $headers->set('Link', sprintf('<%s>; rel="successor-version"', $successorPath), FALSE);
    }

    $routeName = $request->attributes->get(RouteObjectInterface::ROUTE_NAME);
    $cid = 'flowdrop:deprecated_api_route:' . (is_string($routeName) ? $routeName : $request->getPathInfo());
    if ($this->cache->get($cid) !== FALSE) {
      return;
    }
    $this->cache->set($cid, TRUE, $this->time->getRequestTime() + self::LOG_QUIET_SECONDS);

    $this->logger->notice('Deprecated FlowDrop API path @path was called; it is removed in 3.0. Use @successor instead. See https://www.drupal.org/node/3628486', [
      '@path' => $request->getPathInfo(),
      '@successor' => $successorPath ?? $successor,
    ]);
  }

}
