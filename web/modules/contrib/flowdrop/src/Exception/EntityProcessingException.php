<?php

declare(strict_types=1);

namespace Drupal\flowdrop\Exception;

/**
 * Thrown when entity operations fail during node processing.
 *
 * Examples: entity not found, bundle mismatch, entity save failure,
 * or invalid entity type.
 *
 * @api
 */
class EntityProcessingException extends FlowDropException {

}
