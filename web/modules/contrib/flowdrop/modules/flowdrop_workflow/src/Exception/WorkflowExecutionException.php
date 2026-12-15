<?php

declare(strict_types=1);

namespace Drupal\flowdrop_workflow\Exception;

use Drupal\flowdrop\Exception\FlowDropException;

/**
 * Exception thrown when workflow execution fails.
 *
 * Used when a workflow encounters a runtime error during execution,
 * such as node processor failures, timeout exceeded, or dependency
 * resolution errors.
 *
 * @internal
 *   This class is not part of the public API and may change without notice.
 */
class WorkflowExecutionException extends FlowDropException {}
