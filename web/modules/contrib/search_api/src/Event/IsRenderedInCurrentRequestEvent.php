<?php

namespace Drupal\search_api\Event;

use Drupal\Component\EventDispatcher\Event;
use Drupal\search_api\Display\DisplayInterface;

/**
 * Wraps an "is rendered in current request" event.
 *
 * @see \Drupal\search_api\Event\SearchApiEvents::IS_RENDERED_IN_CURRENT_REQUEST
 */
final class IsRenderedInCurrentRequestEvent extends Event {

  /**
   * Constructs a new class instance.
   *
   * @param DisplayInterface $display
   *   The search display.
   * @param bool $rendered
   *   TRUE if the search display is currently thought to be rendered in the
   *   current request, FALSE otherwise.
   */
  public function __construct(
    protected DisplayInterface $display,
    protected bool $rendered,
  ) {
  }

  /**
   * Retrieves the search display in question.
   *
   * @return DisplayInterface
   *   The search display in question.
   */
  public function getDisplay(): DisplayInterface {
    return $this->display;
  }

  /**
   * Retrieves the current result of the detection process.
   *
   * @return bool
   *   TRUE if the search display is currently thought to be rendered in the
   *   current request, FALSE otherwise.
   */
  public function isRendered(): bool {
    return $this->rendered;
  }

  /**
   * Sets the result of the detection process.
   *
   * @param bool $rendered
   *   TRUE if the search display is currently thought to be rendered in the
   *   current request, FALSE otherwise.
   */
  public function setRendered(bool $rendered): void {
    $this->rendered = $rendered;
  }

}
