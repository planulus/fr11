<?php

declare(strict_types=1);

namespace Drupal\flowdrop\ListBuilder;

use Symfony\Component\HttpFoundation\Request;

/**
 * Provides null-safe access to the current request for list builders.
 *
 * FlowDrop list builders read filter and tablesort parameters from the
 * current request's query string. RequestStack::getCurrentRequest() is
 * nullable, but every consumer treats a missing parameter and a missing
 * request identically (fall back to defaults), so an empty Request is a
 * faithful stand-in when no request is on the stack.
 *
 * Classes using this trait MUST have a $requestStack property of type
 * \Symfony\Component\HttpFoundation\RequestStack.
 *
 * @internal
 */
trait ListBuilderRequestTrait {

  /**
   * Returns the current request, or an empty request when none is active.
   *
   * @return \Symfony\Component\HttpFoundation\Request
   *   The current request, or an empty one outside a request context.
   */
  protected function currentRequest(): Request {
    return $this->requestStack->getCurrentRequest() ?? new Request();
  }

}
