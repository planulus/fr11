<?php

declare(strict_types=1);

namespace Drupal\flowdrop\EventSubscriber;

use Drupal\Core\Cache\CacheableDependencyInterface;
use Drupal\Core\Cache\CacheableJsonResponse;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\ParamConverter\ParamNotConvertedException;
use Drupal\flowdrop\Controller\Api\ApiErrorCode;
use Drupal\flowdrop\Exception\RefusalCodeInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Renders 400/403/404/405 exceptions on the FlowDrop API surface as JSON.
 *
 * The `/api/flowdrop/*` endpoints are a machine contract consumed by fdnpm,
 * which lives in another repository on its own release cadence and parses the
 * response body. None of those routes declare a `_format`, so an uncaught
 * `AccessDeniedHttpException` / `NotFoundHttpException` /
 * `BadRequestHttpException` falls through to Drupal's non-JSON error path:
 * core's `ExceptionJsonSubscriber` only fires for the `json` request format,
 * and the request format here is `html`. What the caller then receives is
 * whatever core's remaining handlers produce — a themed HTML page on a real
 * site, `text/plain` where no theme is in play — and neither is parseable.
 * This subscriber restores the JSON error for that path family, and only for
 * that path family.
 *
 * The 400 arm is API-8's answer to the thrown refusal. A refusal a door
 * RETURNS names its reason at the call site; a refusal it THROWS cannot, and
 * most 400s on this surface are thrown — `decodeJsonRequest()` and
 * `scalarQueryParameter()` throw five of them from the shared trait, so every
 * door inherits them. Converting per door would mean ten copies of one catch
 * block, and would still miss the refusals no controller can catch: the
 * router's own 404 for an unmatched path, a failed parameter conversion, a
 * `_permission` denial. This class is the only place that sees all of them,
 * which is why the conversion is here. The code travels on the exception —
 * {@see \Drupal\flowdrop\Exception\RefusalCodeInterface} — because by the
 * time this runs, the frame that knew the reason is gone.
 *
 * The 405 arm closes the last refusal no door could name: the router throws
 * `MethodNotAllowedHttpException` for a path that exists under another
 * method, before any controller runs. It is answered `METHOD_NOT_ALLOWED`,
 * and the exception's `Allow` header (the methods the path does accept) is
 * carried onto the JSON response, since RFC 9110 requires it on a 405.
 *
 * Scoping is by **request path prefix**, not route name. Route names are the
 * weaker signal: a request that matches no route at all (the raw
 * `NotFoundHttpException` from the router) has no route name to test, and the
 * route *names* on this surface are not stable — the pipeline-scoped job
 * endpoints were renamed when they moved between modules while their paths,
 * which are the actual published contract, were deliberately kept. The path is
 * what fdnpm calls and what this class therefore keys on.
 *
 * Body shape. Two error envelopes exist on the FlowDrop API surface and this
 * class still deliberately does not unify them. API-8 does not ask it to:
 * the rule wants a code beside the human string, and both envelopes carry a
 * human string, so `error_code` is additive to each without either having to
 * become the other:
 * - `\Drupal\flowdrop\Controller\Api\ApiResponseTrait` emits
 *   `{success: false, error: "..."}`.
 * - The pipeline-scoped job endpoints emit `{error: "...", message: "..."}`.
 * The bodies that regressed belong to the second family, so that is the shape
 * emitted here, byte-compatible with the `accessDeniedResponse()` helper this
 * replaces. It is also the safer of the two for a path whose family cannot be
 * known from the path alone: a consumer of the first envelope reads a missing
 * `success` key as "not a success" and still finds a populated `error`,
 * whereas a consumer of the second envelope would break outright on a missing
 * `message`. Controllers keep emitting their own envelopes unchanged — this
 * class only ever handles an *exception*, never a response a controller
 * already produced.
 *
 * Priority. `\Drupal\user\EventSubscriber\AccessDeniedSubscriber` runs at 75
 * and converts some anonymous 403s into a redirect to the login form; the HTML
 * error subscribers run below it. This subscriber registers above all of them
 * and stops propagation, so no later handler can turn an API error into a
 * redirect or an HTML page.
 *
 * Cacheability. The router throws `CacheableAccessDeniedHttpException`, which
 * carries the access result's real cacheability (`user.permissions` contexts,
 * entity cache tags). Replacing the response must not discard it, so the
 * exception's cacheable metadata is transferred onto a `CacheableJsonResponse`
 * whenever the exception is a `CacheableDependencyInterface`.
 *
 * @internal This class is not part of the public API and may change without notice.
 */
final class FlowDropApiExceptionSubscriber implements EventSubscriberInterface {

  /**
   * Path prefix identifying the FlowDrop API surface.
   */
  private const API_PATH_PREFIX = '/api/flowdrop/';

  /**
   * Path prefix of the pipeline-scoped endpoints.
   *
   * Only used to keep the denial message identical to the one the pipeline
   * job endpoints used to return themselves, on reads; the signal routes
   * under it take the generic message.
   */
  private const PIPELINE_PATH_PREFIX = '/api/flowdrop/pipeline/';

  /**
   * {@inheritdoc}
   *
   * @return array<string, array<int, array{0: string, 1: int}>>
   *   The subscribed events.
   */
  public static function getSubscribedEvents(): array {
    // Above Drupal\user\EventSubscriber\AccessDeniedSubscriber (75), which
    // would otherwise redirect an anonymous denial to the login form, and
    // above every HTML error subscriber, which all sit at or below 0.
    return [KernelEvents::EXCEPTION => [['onException', 100]]];
  }

  /**
   * Answers a 400/403/404/405 on the FlowDrop API surface with JSON.
   *
   * @param \Symfony\Component\HttpKernel\Event\ExceptionEvent $event
   *   The exception event.
   */
  public function onException(ExceptionEvent $event): void {
    if (!$event->isMainRequest()) {
      return;
    }

    $request = $event->getRequest();
    if (!$this->isApiRequest($request)) {
      return;
    }

    $exception = $event->getThrowable();
    if ($exception instanceof AccessDeniedHttpException) {
      $status = Response::HTTP_FORBIDDEN;
      $error = 'Access denied';
      $message = $this->deniedMessage($request);
      $errorCode = ApiErrorCode::ACCESS_DENIED;
    }
    elseif ($exception instanceof NotFoundHttpException || $exception instanceof ParamNotConvertedException) {
      // A route parameter that did not convert (an unknown entity id or
      // session UUID) is core's 404 too, but core only turns it into a
      // NotFoundHttpException at priority 75, below this subscriber.
      $status = Response::HTTP_NOT_FOUND;
      $error = 'Not found';
      $message = 'The requested resource does not exist.';
      $errorCode = ApiErrorCode::NOT_FOUND;
    }
    elseif ($exception instanceof MethodNotAllowedHttpException) {
      $status = Response::HTTP_METHOD_NOT_ALLOWED;
      $error = 'Method not allowed';
      $message = 'The requested resource does not accept this HTTP method.';
      $errorCode = ApiErrorCode::METHOD_NOT_ALLOWED;
    }
    elseif ($exception instanceof BadRequestHttpException) {
      // The refusal text is the door's own: unlike a 403 or a 404, a 400 says
      // something specific ('Request body is empty', 'The "search" query
      // parameter must be a single value') and replacing it with a generic
      // sentence would drop the only actionable part.
      $status = Response::HTTP_BAD_REQUEST;
      $error = 'Bad request';
      $message = $exception->getMessage();
      $errorCode = NULL;
    }
    else {
      return;
    }

    // A refusal that names its own reason overrides the mapping: the status
    // was never enough to identify a 400, and a door may refine a 403 or a
    // 404 it threw deliberately.
    if ($exception instanceof RefusalCodeInterface) {
      $errorCode = $exception->getErrorCode();
    }

    $body = [
      'error' => $error,
      'message' => $message,
    ];
    // Omitted rather than fabricated when the thrown refusal names no reason
    // — see RefusalCodeInterface. Additive either way: a consumer reading
    // `error`/`message` sees no change.
    if ($errorCode !== NULL) {
      $body['error_code'] = $errorCode;
    }

    $response = new CacheableJsonResponse($body, $status);
    // The 405's `Allow` header lives on the exception; keep it (RFC 9110).
    if ($exception instanceof MethodNotAllowedHttpException) {
      $response->headers->add($exception->getHeaders());
    }

    // The access result's cacheability travels on the exception; keep it.
    if ($exception instanceof CacheableDependencyInterface) {
      $response->addCacheableDependency(CacheableMetadata::createFromObject($exception));
    }

    $event->setResponse($response);
    // Nothing below may re-render this as HTML or redirect it to the login
    // form; the API surface answers JSON or nothing.
    $event->stopPropagation();
  }

  /**
   * Whether the request targets the FlowDrop API surface.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request.
   *
   * @return bool
   *   TRUE when the request path is under the API prefix.
   */
  private function isApiRequest(Request $request): bool {
    return str_starts_with($request->getPathInfo(), self::API_PATH_PREFIX);
  }

  /**
   * The human-readable denial message for a request path.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request.
   *
   * @return string
   *   The message.
   */
  private function deniedMessage(Request $request): string {
    // Reads only: the pipeline signal routes (POST …/cancel|pause|resume)
    // share the prefix, and "view" would misname what a denied signal asked
    // for.
    if ($request->isMethodSafe() && str_starts_with($request->getPathInfo(), self::PIPELINE_PATH_PREFIX)) {
      // Verbatim the body the pipeline job endpoints returned before their
      // own accessDeniedResponse() helper was removed.
      return 'You do not have permission to view this pipeline.';
    }
    return 'You do not have permission to access this resource.';
  }

}
