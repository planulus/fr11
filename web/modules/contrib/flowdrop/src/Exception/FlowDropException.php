<?php

declare(strict_types=1);

namespace Drupal\flowdrop\Exception;

/**
 * Base exception for all FlowDrop errors.
 *
 * All domain-specific FlowDrop exceptions should extend this class
 * so consumers can catch FlowDropException to handle any FlowDrop error.
 *
 * @api
 */
class FlowDropException extends \RuntimeException {

}
