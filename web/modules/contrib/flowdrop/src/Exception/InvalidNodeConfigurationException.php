<?php

declare(strict_types=1);

namespace Drupal\flowdrop\Exception;

/**
 * Thrown when a node processor receives invalid configuration or parameters.
 *
 * Examples: missing required parameters, invalid URL, unknown operator,
 * unsupported entity type, or any parameter validation failure during
 * node processing.
 *
 * @api
 */
class InvalidNodeConfigurationException extends FlowDropException {

}
