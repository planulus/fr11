<?php

declare(strict_types=1);

namespace Drupal\flowdrop_chat\Exception;

/**
 * A continuation carried results for calls the open turn is not waiting on.
 *
 * The controller answers 400 with error_code VALIDATION_FAILED.
 *
 * @internal
 */
final class ChatTurnInvalidResultsException extends \InvalidArgumentException {}
