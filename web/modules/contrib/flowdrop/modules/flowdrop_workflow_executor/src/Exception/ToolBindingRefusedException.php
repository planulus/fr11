<?php

declare(strict_types=1);

namespace Drupal\flowdrop_workflow_executor\Exception;

/**
 * A caller's tool binding was refused before anything was created.
 *
 * Raised by the tool binding authorizer (ToolBindingAuthorizer) when the
 * acting user lacks the bind-tools permission, may not view a
 * workflow a bound reference points into, or claims parent provenance the
 * parent run's own plan does not back.
 */
final class ToolBindingRefusedException extends \RuntimeException {
}
