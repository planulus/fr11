<?php

declare(strict_types=1);

namespace Drupal\flowdrop_chat\Exception;

/**
 * The turn a continuation names is not open: unknown, expired, or abandoned.
 *
 * The controller answers 404 with error_code NOT_FOUND; the panel shows the
 * message and the next user message opens a fresh turn.
 *
 * @internal
 */
final class ChatTurnNotFoundException extends \RuntimeException {}
