<?php

declare(strict_types=1);

namespace Drupal\flowdrop_chat\Turn;

/**
 * A server tool a site can switch off.
 *
 * The registry leaves an unavailable tool out of the catalogue the model is
 * offered and answers "no such tool" when it is asked for by name, so a site
 * setting decides, per request, what the model can reach. Implement this
 * next to ServerToolInterface; a tool that does not is always available.
 *
 * @api
 */
interface ConditionalServerToolInterface {

  /**
   * Whether the tool is on for this request.
   */
  public function isAvailable(): bool;

}
