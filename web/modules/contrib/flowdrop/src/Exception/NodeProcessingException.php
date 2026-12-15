<?php

declare(strict_types=1);

namespace Drupal\flowdrop\Exception;

/**
 * Thrown when a node processor encounters a runtime error during execution.
 *
 * Examples: HTTP request failure, external service error, or any
 * unrecoverable error during the process() method of a node processor.
 *
 * @api
 */
class NodeProcessingException extends FlowDropException {

}
